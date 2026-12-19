<?php declare(strict_types = 1);

namespace MailPoet\Segments;

use MailPoet\Config\Env;
use MailPoet\Config\SubscriberChangesNotifier;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Services\Validator;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\SegmentsCountRecalculator;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberSaveController;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\WPUserSubscriberLink;
use MailPoet\WooCommerce\Helper as WCHelper;
use MailPoet\WooCommerce\Subscription;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\DBAL\ArrayParameterType;
use MailPoetVendor\Doctrine\DBAL\Connection;
use MailPoetVendor\Doctrine\DBAL\ParameterType;
use MailPoetVendor\Doctrine\ORM\EntityManager;

class WooCommerce {
  /** Sources of subscribers who were added on purpose, not created from an order or a WordPress account. */
  private const ADDED_ON_PURPOSE_SOURCES = [
    Source::FORM,
    Source::IMPORTED,
    Source::ADMINISTRATOR,
    Source::API,
    Source::WOOCOMMERCE_CHECKOUT,
  ];

  /**
   * A trashed subscriber with one of these sources and no WooCommerce flag comes back from the trash
   * on an order or a new account. Customers keep these sources when their account is deleted. Anyone already
   * in the trash when their account is deleted gets the deleted WP user source, so an order doesn't
   * bring them back (a new account with the same email still does). A guest an admin trashed whose
   * orders are later deleted can't be told apart and comes back too.
   */
  public const RESTORABLE_SOURCES = [
    Source::WOOCOMMERCE_USER,
    Source::WOOCOMMERCE_CHECKOUT,
  ];

  /**
   * Per-email record of whether synchronizeGuestCustomer() inserted a brand new
   * subscriber row this request, or found one that already existed.
   * insertSubscribers() uses INSERT IGNORE, so a caller looking at the row
   * afterwards cannot tell "just created" from "already there" — that is
   * captured at insert time instead. Read by WooCommerce\Subscription, which
   * runs on the same hook at a later priority and has no other way to know.
   *
   * @var array<string, bool>
   */
  private $guestSyncCreatedSubscriber = [];

  /** @var SettingsController */
  private $settings;

  /** @var WPFunctions */
  private $wp;

  /** @var WP */
  private $wpSegment;

  /** @var string|null */
  private $mailpoetEmailCollation;

  /** @var string|null */
  private $wpPostmetaValueCollation;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentRepository;

  /** @var SubscriberSaveController */
  private $subscriberSaveController;

  /** @var WCHelper */
  private $woocommerceHelper;

  /** @var EntityManager */
  private $entityManager;

  /** @var Connection */
  private $connection;

  /** @var SubscriberChangesNotifier */
  private $subscriberChangesNotifier;

  /** @var Validator */
  private $validator;

  /** @var SegmentsCountRecalculator */
  private $segmentsCountRecalculator;

  /** @var WPUserSubscriberLink */
  private $wpUserSubscriberLink;

  public function __construct(
    SettingsController $settings,
    WPFunctions $wp,
    WCHelper $woocommerceHelper,
    SubscribersRepository $subscribersRepository,
    SegmentsRepository $segmentsRepository,
    SubscriberSegmentRepository $subscriberSegmentRepository,
    SubscriberSaveController $subscriberSaveController,
    WP $wpSegment,
    EntityManager $entityManager,
    Connection $connection,
    SubscriberChangesNotifier $subscriberChangesNotifier,
    Validator $validator,
    SegmentsCountRecalculator $segmentsCountRecalculator,
    WPUserSubscriberLink $wpUserSubscriberLink
  ) {
    $this->settings = $settings;
    $this->wp = $wp;
    $this->wpSegment = $wpSegment;
    $this->subscribersRepository = $subscribersRepository;
    $this->segmentsRepository = $segmentsRepository;
    $this->subscriberSegmentRepository = $subscriberSegmentRepository;
    $this->subscriberSaveController = $subscriberSaveController;
    $this->woocommerceHelper = $woocommerceHelper;
    $this->entityManager = $entityManager;
    $this->connection = $connection;
    $this->subscriberChangesNotifier = $subscriberChangesNotifier;
    $this->validator = $validator;
    $this->segmentsCountRecalculator = $segmentsCountRecalculator;
    $this->wpUserSubscriberLink = $wpUserSubscriberLink;
  }

  public function shouldShowWooCommerceSegment(): bool {
    return $this->woocommerceHelper->isWooCommerceActive();
  }

  /**
   * The segment types a newsletter can be sent to. Empty means all types.
   *
   * @return string[]
   */
  public function getNewsletterSegmentTypes(): array {
    return $this->shouldShowWooCommerceSegment() ? [] : SegmentEntity::NON_WOO_RELATED_TYPES;
  }

  public function synchronizeRegisteredCustomer(int $wpUserId, ?string $currentFilter = null): bool {
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();

    $currentFilter = $currentFilter ?: $this->wp->currentFilter();
    switch ($currentFilter) {
      case 'woocommerce_delete_customer':
        // subscriber should be already deleted in WP users sync
        // unsubscribeUsersFromSegment() recomputes segments_count for the rows it
        // removes, so no whole-segment sweep is needed here.
        $this->unsubscribeUsersFromSegment(); // remove leftover association
        break;
      case 'woocommerce_new_customer':
      case 'woocommerce_created_customer':
        $newCustomer = true;
      case 'woocommerce_update_customer':
      default:
        $wpUser = $this->wp->getUserdata($wpUserId);
        $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $wpUserId]);

        if ($wpUser === false || $subscriber === null) {
          // registered customers should exist as WP users and WP segment subscribers
          return false;
        }

        $data = [
          'is_woocommerce_user' => 1,
        ];
        // Until the account confirms the address, keep the subscriber's own source and name.
        $isLinkUnconfirmed = $this->wpUserSubscriberLink->isUnconfirmed($wpUserId);
        // A subscriber the WP user sync created for the account has no source of its own to keep
        if (!empty($newCustomer) && (!$isLinkUnconfirmed || $subscriber->getSource() === Source::WORDPRESS_USER)) {
          $data['source'] = Source::WOOCOMMERCE_USER;
        }
        $data['id'] = $subscriber->getId();
        if ($wpUser->first_name && !$isLinkUnconfirmed) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $data['first_name'] = $wpUser->first_name; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        }
        if ($wpUser->last_name && !$isLinkUnconfirmed) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $data['last_name'] = $wpUser->last_name; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        }
        $subscriber = $this->subscriberSaveController->createOrUpdate($data, $subscriber);
        // add subscriber to the WooCommerce Customers segment when relation doesn't exist
        $subscriberSegment = $this->subscriberSegmentRepository->findOneBy(['subscriber' => $subscriber, 'segment' => $wcSegment]);

        if (!$subscriberSegment && $this->shouldSubscribeToWooSegment()) {
          $this->subscriberSegmentRepository->subscribeToSegments(
            $subscriber,
            [$wcSegment]
          );
        }
        break;
    }

    return true;
  }

  /**
   * Should subscribe to the Woo segment when creating a new woo customer and not on checkout
   * or when on checkout and MailPoet subscribe optin is enabled and checked.
   */
  protected function shouldSubscribeToWooSegment(): bool {
    $checkoutOptinEnabled = (bool)$this->settings->get(Subscription::OPTIN_ENABLED_SETTING_NAME);
    $checkoutOptinChecked = !empty($_POST[Subscription::CHECKOUT_OPTIN_INPUT_NAME]);

    return !$this->woocommerceHelper->isCheckoutRequest() || ($checkoutOptinEnabled && $checkoutOptinChecked);
  }

  /**
   * Whether the given email's subscriber row did not exist before the most
   * recent synchronizeGuestCustomer() call in this request. Defaults to false,
   * meaning "treat as pre-existing", for any email that call never saw: a
   * missing signal must never cause an unearned overwrite of an earlier
   * consent choice.
   */
  public function wasNewlyCreatedByGuestSync(string $email): bool {
    return $this->guestSyncCreatedSubscriber[$email] ?? false;
  }

  public function synchronizeGuestCustomer(int $orderId): void {
    $wcOrder = $this->woocommerceHelper->wcGetOrder($orderId);

    if (!$wcOrder instanceof \WC_Order) return;
    $signupConfirmation = $this->settings->get('signup_confirmation');
    $status = SubscriberEntity::STATUS_UNSUBSCRIBED;
    if ((bool)$signupConfirmation['enabled'] === false && $this->shouldSubscribeToWooSegment()) {
      $status = SubscriberEntity::STATUS_SUBSCRIBED;
    }

    $wasNewlyCreated = false;
    $email = $this->insertSubscriberFromOrder($wcOrder, $status, $wasNewlyCreated);

    if (empty($email)) {
      return;
    }
    $this->guestSyncCreatedSubscriber[$email] = $wasNewlyCreated;
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    if ($wasNewlyCreated && $subscriber) {
      $this->wpUserSubscriberLink->markCreatedForSignUp($subscriber);
    }

    // Billing names are used only for a subscriber without any name
    if (!$subscriber || $subscriber->getFirstName() !== '' || $subscriber->getLastName() !== '') {
      return;
    }
    $firstName = $wcOrder->get_billing_first_name(); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $lastName = $wcOrder->get_billing_last_name(); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $isChanged = false;
    // Use only names that pass the character check the subscription form also runs in the browser
    if ($firstName && strpbrk($firstName, '<>') === false) {
      $subscriber->setFirstName($firstName);
      $isChanged = true;
    }
    if ($lastName && strpbrk($lastName, '<>') === false) {
      $subscriber->setLastName($lastName);
      $isChanged = true;
    }
    if ($isChanged) {
      $this->subscribersRepository->flush();
    }
  }

  public function synchronizeCustomers(int $lastCheckedOrderId = 0, ?int $highestOrderId = null, int $batchSize = 1000): int {

    $this->wpSegment->synchronizeUsers(); // synchronize registered users

    $this->markRegisteredCustomers();

    $orders = $this->getOrdersWithEmail($lastCheckedOrderId, $batchSize);
    $processedOrders = $this->insertSubscribersFromOrders($orders);
    $this->updateNames($processedOrders);

    // An empty batch means there are no more orders to check
    $lastOrder = end($orders);
    $lastCheckedOrderId = $lastOrder ? $lastOrder['order_id'] : max($lastCheckedOrderId, (int)$highestOrderId);
    if (!$highestOrderId || $lastCheckedOrderId >= $highestOrderId) {
      $this->insertUsersToSegment();
      $this->keepSubscribersWithoutListOffSegment();
      // Unmarks former customers, so it runs before the step that takes unmarked ones off the list
      $this->removeOrphanedSubscribers();
      $this->unsubscribeUsersFromSegment();
      $this->updateStatus();
      $this->updateGlobalStatus();
      // The bulk operations above add/remove/restatus the WooCommerce segment's
      // memberships en masse via raw SQL, so refresh segments_count for all
      // members regardless of status — some may have just transitioned away
      // from subscribed and must be recomputed too.
      $this->segmentsCountRecalculator->recalculateForSegment((int)$this->segmentsRepository->getWooCommerceSegment()->getId(), false);
    }

    $this->subscribersRepository->invalidateTotalSubscribersCache();
    return $lastCheckedOrderId;
  }

  private function ensureColumnCollation(): void {
    if ($this->mailpoetEmailCollation && $this->wpPostmetaValueCollation) {
      return;
    }
    global $wpdb;

    $mailpoetEmailColumn = $wpdb->get_row($wpdb->prepare(
      "SHOW FULL COLUMNS FROM %i WHERE Field = 'email'",
      $this->subscribersRepository->getTableName()
    ));
    $this->mailpoetEmailCollation = $mailpoetEmailColumn->Collation; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $wpPostmetaValueColumn = $wpdb->get_row($wpdb->prepare(
      "SHOW FULL COLUMNS FROM %i WHERE Field = 'meta_value'",
      $wpdb->postmeta
    ));
    $this->wpPostmetaValueCollation = $wpPostmetaValueColumn->Collation; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  /**
   * In MySQL, if you have the same charset and collation in joined tables' columns it's perfect;
   * if you have different charsets, utf8 and utf8mb4, it works too; but if you have the same charset
   * with different collations, e.g. utf8mb4_unicode_ci and utf8mb4_unicode_520_ci, it will fail
   * with an 'Illegal mix of collations' error. That's why we need an optional COLLATE clause to fix this.
   */
  private function needsCollationChange(): bool {
    $this->ensureColumnCollation();
    $collation1 = (string)$this->mailpoetEmailCollation;
    $collation2 = (string)$this->wpPostmetaValueCollation;

    if ($collation1 === $collation2) {
      return false;
    }
    [$charset1] = explode('_', $collation1);
    [$charset2] = explode('_', $collation2);

    return $charset1 === $charset2;
  }

  private function markRegisteredCustomers(): void {
    // Mark WP users having a customer role as WooCommerce subscribers
    global $wpdb;
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    // Users who haven't confirmed the address of their linked subscriber keep its source,
    // unless the WP user sync created that subscriber for them
    $this->connection->executeQuery("
      UPDATE LOW_PRIORITY {$subscribersTable} mps
        JOIN {$wpdb->users} wu ON mps.wp_user_id = wu.id
        JOIN {$wpdb->usermeta} wpum ON wu.id = wpum.user_id AND wpum.meta_key = :capabilities
        LEFT JOIN {$wpdb->usermeta} linkMark ON wu.id = linkMark.user_id AND linkMark.meta_key = :unconfirmedLinkMetaKey
      SET is_woocommerce_user = 1, source = IF(linkMark.umeta_id IS NULL OR mps.source = :wpUserSource, :source, mps.source)
        WHERE wpum.meta_value LIKE '%\"customer\"%'
    ", [
      'capabilities' => $wpdb->prefix . 'capabilities',
      'unconfirmedLinkMetaKey' => $this->wpUserSubscriberLink->getUnconfirmedMetaKey(),
      'source' => Source::WOOCOMMERCE_USER,
      'wpUserSource' => Source::WORDPRESS_USER,
    ]);
  }

  private function insertSubscriberFromOrder(\WC_Order $wcOrder, string $status, bool &$wasNewlyCreated = false): ?string {
    $email = $wcOrder->get_billing_email();

    if (!$email || !$this->validator->validateEmail($email)) {
      return null;
    }

    $wasNewlyCreated = $this->insertSubscribers([$email], $status) > 0;
    return $email;
  }

  /**
   * @return array<array{order_id: int, email: string}>
   */
  private function getOrdersWithEmail(int $lastCheckedOrderId, int $batchSize): array {
    global $wpdb;

    // Order IDs may have large gaps, so the batch is limited by the number of orders, not by an ID range
    if ($this->woocommerceHelper->isWooCommerceCustomOrdersTableEnabled()) {
      $ordersTable = $this->woocommerceHelper->getOrdersTableName();
      $query = "SELECT id AS order_id, billing_email AS email
        FROM `{$ordersTable}`
        WHERE type = 'shop_order' AND billing_email != '' AND id > :lastCheckedOrderId
        ORDER BY id
        LIMIT :batchSize";
    } else {
      $query = "SELECT wpp.id AS order_id, wppm.meta_value AS email
        FROM `{$wpdb->posts}` wpp
        JOIN `{$wpdb->postmeta}` wppm ON wpp.ID = wppm.post_id AND wppm.meta_key = '_billing_email' AND wppm.meta_value != ''
        WHERE wpp.post_type = 'shop_order' AND wpp.ID > :lastCheckedOrderId
        ORDER BY wpp.id
        LIMIT :batchSize";
    }

    /** @var array<array{order_id: int|string, email: string}> $rows */
    $rows = $this->connection->executeQuery(
      $query,
      ['lastCheckedOrderId' => $lastCheckedOrderId, 'batchSize' => $batchSize],
      ['lastCheckedOrderId' => ParameterType::INTEGER, 'batchSize' => ParameterType::INTEGER]
    )->fetchAllAssociative();

    return array_map(function (array $row): array {
      return ['order_id' => (int)$row['order_id'], 'email' => $row['email']];
    }, $rows);
  }

  /**
   * @param array<array{order_id: int, email: string}> $orders
   * @return array<string, int>
   */
  private function insertSubscribersFromOrders(array $orders): array {
    $processedOrders = [];
    foreach ($orders as $order) {
      if (!$this->validator->validateEmail($order['email'])) {
        continue;
      }
      // because orders are sorted by id, we can replace the previous order id
      $processedOrders[$order['email']] = $order['order_id'];
    }

    if (count($processedOrders)) {
      $this->insertSubscribers(array_keys($processedOrders));
    }

    return $processedOrders;
  }

  private function insertSubscribers(array $emails, string $status = SubscriberEntity::STATUS_SUBSCRIBED): int {
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscribersValues = [];
    $now = Carbon::now()->format('Y-m-d H:i:s');
    $source = Source::WOOCOMMERCE_USER;
    foreach ($emails as $email) {
      /** @var string $email */
      $email = $this->connection->quote($email);
      $email = strval($email);
      $subscribersValues[] = "(1, {$email}, '{$status}', '{$now}', '{$now}', '{$source}')";
    }

    // Save timestamp about changes before insert
    $this->subscriberChangesNotifier->subscribersBatchUpdate();
    // Take former customers who ordered again out of the trash. Those who sign up come
    // back when the account links to them, see WP::handleCreatingOrUpdatingSubscriber().
    $this->connection->executeStatement('
      UPDATE ' . $subscribersTable . ' mps
      SET mps.deleted_at = NULL
      WHERE mps.email IN (:emails) AND mps.is_woocommerce_user = 0 AND mps.wp_user_id IS NULL AND mps.deleted_at IS NOT NULL
        AND mps.source IN (:sources)
    ', ['emails' => $emails, 'sources' => self::RESTORABLE_SOURCES], ['emails' => ArrayParameterType::STRING, 'sources' => ArrayParameterType::STRING]);
    // Update existing subscribers
    $this->connection->executeQuery('
      UPDATE ' . $subscribersTable . ' mps
      SET mps.is_woocommerce_user = 1
      WHERE mps.email IN (:emails)
    ', ['emails' => $emails], ['emails' => ArrayParameterType::STRING]);

    // Save timestamp about new subscribers before insert
    $this->subscriberChangesNotifier->subscribersBatchCreate();
    // Insert new subscribers
    // executeStatement, not executeQuery: the affected-row count is what tells
    // a caller whether INSERT IGNORE actually inserted or silently discarded.
    $insertedCount = $this->connection->executeStatement('
      INSERT IGNORE INTO ' . $subscribersTable . ' (`is_woocommerce_user`, `email`, `status`, `created_at`, `last_subscribed_at`, `source`) VALUES
      ' . implode(',', $subscribersValues) . '
    ');

    return (int)$insertedCount;
  }

  /**
   * @param array<string, int> $orders
   */
  private function updateNames(array $orders): void {
    global $wpdb;
    if (!$orders) {
      return;
    }
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();

    if ($this->woocommerceHelper->isWooCommerceCustomOrdersTableEnabled()) {
      $addressesTableName = $this->woocommerceHelper->getAddressesTableName();
      $metaData = [];
      $results = $this->connection->executeQuery(
        "
        SELECT order_id, first_name, last_name
        FROM {$addressesTableName}
        WHERE order_id IN (:orderIds) and address_type = 'billing'",
        ['orderIds' => array_values($orders)],
        ['orderIds' => ArrayParameterType::INTEGER]
      )->fetchAllAssociative();

      // format data in the same format that is used when querying wp_postmeta (see below).
      foreach ($results as $result) {
        $firstNameData['post_id'] = $result['order_id'];
        $firstNameData['meta_key'] = '_billing_first_name';
        $firstNameData['meta_value'] = $result['first_name'];
        $metaData[] = $firstNameData;

        $lastNameData['post_id'] = $result['order_id'];
        $lastNameData['meta_key'] = '_billing_last_name';
        $lastNameData['meta_value'] = $result['last_name'];
        $metaData[] = $lastNameData;
      }
    } else {
      $metaKeys = [
        '_billing_first_name',
        '_billing_last_name',
      ];
      $metaData = $this->connection->executeQuery(
        "
        SELECT post_id, meta_key, meta_value
        FROM {$wpdb->postmeta}
        WHERE meta_key IN ('_billing_first_name', '_billing_last_name') AND post_id IN (:postIds)
      ",
        ['metaKeys' => $metaKeys, 'postIds' => array_values($orders)],
        ['metaKeys' => ArrayParameterType::STRING, 'postIds' => ArrayParameterType::INTEGER]
      )->fetchAllAssociative();
    }

    $subscribersData = [];
    foreach ($orders as $email => $postId) {
      $subscribersData[$postId]['email'] = $email;
    }

    foreach ($metaData as $row) {
      if (!$row['meta_value']) {
        continue;
      }
      // Use only names that pass the character check the subscription form also runs in the browser
      if (is_string($row['meta_value']) && strpbrk($row['meta_value'], '<>') !== false) {
        continue;
      }
      $postId = is_numeric($row['post_id']) ? (int)$row['post_id'] : 0;
      $metaKey = is_string($row['meta_key']) ? $row['meta_key'] : '';
      if ($postId === 0 || $metaKey === '') {
        continue;
      }
      $subscribersData[$postId][$metaKey] = $row['meta_value'];
    }

    $now = (Carbon::now())->format('Y-m-d H:i:s');
    foreach ($subscribersData as $subscriber) {
      $this->connection->update($subscribersTable, ['woocommerce_synced_at' => $now], ['email' => $subscriber['email']]);
      $names = [];
      if (!empty($subscriber['_billing_first_name'])) $names['first_name'] = $subscriber['_billing_first_name'];
      if (!empty($subscriber['_billing_last_name'])) $names['last_name'] = $subscriber['_billing_last_name'];
      if (!$names) {
        continue;
      }
      // Billing names are used only for a subscriber without any name
      $this->connection->update(
        $subscribersTable,
        $names,
        ['email' => $subscriber['email'], 'first_name' => '', 'last_name' => '']
      );
    }
  }

  private function insertUsersToSegment(): void {
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    // Subscribe WC users to segment
    $this->connection->executeQuery(
      "
      INSERT IGNORE INTO {$subscriberSegmentsTable} (subscriber_id, segment_id, status, created_at)
      SELECT id, :segmentId, :status, CURRENT_TIMESTAMP()
      FROM {$subscribersTable}
      WHERE is_woocommerce_user = 1
    ",
      ['segmentId' => $wcSegment->getId(), 'status' => SubscriberEntity::STATUS_SUBSCRIBED],
      ['segmentId' => ParameterType::INTEGER, 'status' => ParameterType::STRING]
    );
  }

  private function unsubscribeUsersFromSegment(): void {
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();

    // Capture the affected subscriber ids before the DELETE: once the membership
    // rows are gone, recalculateForSegment() can no longer see these subscribers,
    // so a surviving subscriber would keep a stale segments_count. Recompute them
    // explicitly afterwards (same pattern as SegmentsRepository::bulkDelete()).
    $affectedIds = $this->connection->executeQuery(
      "
      SELECT mpss.subscriber_id FROM {$subscriberSegmentsTable} mpss
      LEFT JOIN {$subscribersTable} mps ON mpss.subscriber_id = mps.id
      WHERE mpss.segment_id = :segmentId AND mpss.status = :subscribedStatus
        AND (mps.is_woocommerce_user = 0 OR mps.email = '' OR mps.email IS NULL)
    ",
      ['segmentId' => $wcSegment->getId(), 'subscribedStatus' => SubscriberEntity::STATUS_SUBSCRIBED],
      ['segmentId' => ParameterType::INTEGER, 'subscribedStatus' => ParameterType::STRING]
    )->fetchFirstColumn();

    // Unsubscribe non-WC or invalid users from segment
    $this->connection->executeQuery(
      "
      DELETE mpss FROM {$subscriberSegmentsTable} mpss
      LEFT JOIN {$subscribersTable} mps ON mpss.subscriber_id = mps.id
      WHERE mpss.segment_id = :segmentId AND (mps.is_woocommerce_user = 0 OR mps.email = '' OR mps.email IS NULL)
    ",
      ['segmentId' => $wcSegment->getId()],
      ['segmentId' => ParameterType::INTEGER]
    );

    $subscriberIds = array_map(function ($id): int {
      return is_numeric($id) ? (int)$id : 0;
    }, $affectedIds);
    $this->segmentsCountRecalculator->recalculateForSubscribers($subscriberIds);
  }

  /**
   * With "Subscribe old WooCommerce customers" off, updateStatus() and updateGlobalStatus() unsubscribe customers
   * who are only on the WooCommerce list. Subscribers who were added on purpose keep their status by staying off it.
   * An unsubscribed membership would also keep them out of campaigns sent to all subscribers.
   */
  private function keepSubscribersWithoutListOffSegment(): void {
    if ($this->shouldSubscribeOldCustomers()) {
      return;
    }
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $memberships = "
      FROM {$subscriberSegmentsTable} mpss
      JOIN {$subscribersTable} mps ON mpss.subscriber_id = mps.id
      LEFT JOIN {$subscriberSegmentsTable} otherMpss ON otherMpss.subscriber_id = mps.id AND otherMpss.segment_id != mpss.segment_id
      WHERE mpss.segment_id = :segmentId
        AND mpss.status = :subscribedStatus
        AND otherMpss.id IS NULL
        AND mps.confirmed_at IS NULL
        AND mps.confirmed_ip IS NULL
        AND mps.status NOT IN (:excludedStatuses)
        AND mps.source IN (:sources)
        AND mps.unsubscribed_from_all_lists = 0
    ";
    $params = [
      'segmentId' => $this->segmentsRepository->getWooCommerceSegment()->getId(),
      'subscribedStatus' => SubscriberEntity::STATUS_SUBSCRIBED,
      'excludedStatuses' => [SubscriberEntity::STATUS_UNSUBSCRIBED, SubscriberEntity::STATUS_UNCONFIRMED],
      'sources' => self::ADDED_ON_PURPOSE_SOURCES,
    ];
    $types = [
      'segmentId' => ParameterType::INTEGER,
      'excludedStatuses' => ArrayParameterType::STRING,
      'sources' => ArrayParameterType::STRING,
    ];

    $subscriberIds = $this->connection->executeQuery("SELECT mps.id {$memberships}", $params, $types)->fetchFirstColumn();
    $this->connection->executeStatement("DELETE mpss {$memberships}", $params, $types);
    $this->segmentsCountRecalculator->recalculateForSubscribers(array_map(function ($id): int {
      return is_numeric($id) ? (int)$id : 0;
    }, $subscriberIds));
  }

  private function updateGlobalStatus(): void {
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    // Set global status unsubscribed to woocommerce users without an email, they are never on the segment
    $this->connection->executeQuery(
      "
      UPDATE {$subscribersTable} mps
      LEFT JOIN {$subscriberSegmentsTable} mpss ON mpss.subscriber_id = mps.id
      SET mps.status = :statusUnsubscribed
      WHERE mpss.id IS NULL
        AND mps.is_woocommerce_user = 1
        AND (mps.email = '' OR mps.email IS NULL)
    ",
      ['statusUnsubscribed' => SubscriberEntity::STATUS_UNSUBSCRIBED],
      ['statusUnsubscribed' => ParameterType::STRING]
    );
    // SET global status unsubscribed to all woocommerce users who have only 1 segment and it is woocommerce segment and they are not subscribed
    // You can't specify target table 'mps' for update in FROM clause
    $this->connection->executeQuery(
      "
      UPDATE {$subscribersTable} mps
      JOIN {$subscriberSegmentsTable} mpss ON mps.id = mpss.subscriber_id AND mpss.segment_id = :segmentId AND mpss.status = :statusUnsubscribed
      SET mps.status = :statusUnsubscribed
      WHERE mps.id IN (
        SELECT s.id -- get all subscribers with exactly 1 segment
        FROM (SELECT id FROM {$subscribersTable} WHERE is_woocommerce_user = 1) s
        JOIN {$subscriberSegmentsTable} ss on s.id = ss.subscriber_id
        GROUP BY s.id
        HAVING COUNT(ss.id) = 1
      )
    ",
      ['statusUnsubscribed' => SubscriberEntity::STATUS_UNSUBSCRIBED, 'segmentId' => $wcSegment->getId()],
      ['statusUnsubscribed' => ParameterType::STRING, 'segmentId' => ParameterType::INTEGER]
    );
  }

  private function removeOrphanedSubscribers(): void {
    // Unmark orphaned WooCommerce segment subscribers (not having a matching WC customer email),
    // e.g. if WC orders were deleted directly from the database
    // or a customer role was revoked and a user has no orders
    global $wpdb;

    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();

    // Insert WC customer emails to a temporary table and ensure matching collations
    // between MailPoet and WooCommerce emails for left join to use an index
    $tmpEmailsTableName = Env::$dbPrefix . 'tmp_wc_emails';
    if ($this->needsCollationChange()) {
      $collation = "COLLATE $this->mailpoetEmailCollation";
    } else {
      $collation = "COLLATE $this->wpPostmetaValueCollation";
    }

    $guestCustomersSubQuery = $this->woocommerceHelper->getCustomerEmailsQuery();
    $this->connection->executeQuery("
      CREATE TEMPORARY TABLE {$tmpEmailsTableName}
        (`email` varchar(150) NOT NULL, UNIQUE(`email`), PRIMARY KEY (`email`)) {$collation}
      {$guestCustomersSubQuery}
    ");

    // Unmark registered customers

    // Insert WC customer IDs to a temporary table for left join to use an index
    $tmpTableName = Env::$dbPrefix . 'tmp_wc_ids';
    // Registered users with orders
    if ($this->woocommerceHelper->isWooCommerceCustomOrdersTableEnabled()) {
      $ordersTable = $this->woocommerceHelper->getOrdersTableName();
      // Exclude guest orders (customer_id = 0) as they are not registered users
      $registeredCustomersSubQuery = "SELECT DISTINCT customer_id AS id FROM `{$ordersTable}` WHERE type = 'shop_order' AND customer_id > 0";
    } else {
      // Exclude guest orders (meta_value = 0 or empty) as they are not registered users
      $registeredCustomersSubQuery = "SELECT DISTINCT wppm.meta_value AS id FROM {$wpdb->postmeta} wppm
        JOIN {$wpdb->posts} wpp ON wppm.post_id = wpp.ID
        AND wpp.post_type = 'shop_order'
        WHERE wppm.meta_key = '_customer_user' AND wppm.meta_value > 0";
    }

    $this->connection->executeQuery("
      CREATE TEMPORARY TABLE {$tmpTableName}
        (`id` int(11) unsigned NOT NULL, UNIQUE(`id`), PRIMARY KEY (`id`)) AS
      {$registeredCustomersSubQuery}
    ");
    // On multisite a subscriber is unlinked when its account leaves the site, but the account's orders stay,
    // so the account's email counts as a customer email
    $this->connection->executeStatement("
      INSERT IGNORE INTO {$tmpEmailsTableName} (`email`)
      SELECT wu.user_email FROM {$tmpTableName} wctmp
      INNER JOIN {$wpdb->users} wu ON wu.ID = wctmp.id
      WHERE wu.user_email != ''
    ");
    // Registered users with a customer role
    $this->connection->executeQuery("
      INSERT IGNORE INTO {$tmpTableName}
      SELECT DISTINCT wpum.user_id AS id FROM {$wpdb->usermeta} wpum
      WHERE wpum.meta_key = :capabilities AND wpum.meta_value LIKE '%\"customer\"%'
    ", ['capabilities' => $wpdb->prefix . 'capabilities']);

    // Unmark WC list registered users which aren't WC customers anymore
    $subQb = $this->connection->createQueryBuilder();
    $subQb->select('mps.id')
      ->from($subscribersTable, 'mps')
      ->join('mps', $subscriberSegmentsTable, 'mpss', 'mps.id = mpss.subscriber_id AND mpss.segment_id = :segmentId')
      ->leftJoin('mps', $tmpTableName, 'wctmp', 'mps.wp_user_id = wctmp.id')
      // Every order's billing email counts, also a guest order with the account's address
      ->leftJoin('mps', $tmpEmailsTableName, 'wcemails', 'mps.email = wcemails.email')
      ->where('mps.is_woocommerce_user = 1')
      ->andWhere('wctmp.id IS NULL')
      ->andWhere('wcemails.email IS NULL')
      ->andWhere('mps.wp_user_id IS NOT NULL');
    $qb = $this->connection->createQueryBuilder();
    $qb->update($subscribersTable)
      ->set('is_woocommerce_user', '0')
      ->where("id IN (SELECT id FROM ({$subQb->getSQL()}) AS sq) ")
      ->setParameter('segmentId', $wcSegment->getId());
    $qb->execute();

    $this->connection->executeQuery("DROP TABLE {$tmpTableName}");

    // Unmark guest customers

    // Unmark guests kept off the WC list by keepSubscribersWithoutListOffSegment() who aren't WC customers anymore
    $this->connection->executeStatement(
      "
      UPDATE {$subscribersTable} mps
      LEFT JOIN {$subscriberSegmentsTable} mpss ON mpss.subscriber_id = mps.id AND mpss.segment_id = :segmentId
      LEFT JOIN {$tmpEmailsTableName} wctmp ON wctmp.email = mps.email
      SET mps.is_woocommerce_user = 0
      WHERE mps.is_woocommerce_user = 1
        AND mps.wp_user_id IS NULL
        AND mps.email != ''
        AND mpss.id IS NULL
        AND wctmp.email IS NULL
    ",
      ['segmentId' => $wcSegment->getId()],
      ['segmentId' => ParameterType::INTEGER]
    );

    // Trash WC list guest users on no other list and unmark all which aren't WC customers anymore
    $subQb = $this->connection->createQueryBuilder();
    $subQb->select('mps.id')
      ->from($subscribersTable, 'mps')
      ->join('mps', $subscriberSegmentsTable, 'mpss', 'mps.id = mpss.subscriber_id AND mpss.segment_id = :segmentId')
      ->leftJoin('mps', $tmpEmailsTableName, 'wctmp', 'mps.email = wctmp.email')
      ->where('mps.is_woocommerce_user = 1')
      ->andWhere('wctmp.email IS NULL')
      ->andWhere('mps.wp_user_id IS NULL');
    $segmentsTable = $this->entityManager->getClassMetadata(SegmentEntity::class)->getTableName();
    $this->connection->executeStatement(
      "
      UPDATE {$subscribersTable} s
      SET
        s.is_woocommerce_user = 0,
        s.deleted_at = IF(
          s.deleted_at IS NULL AND NOT EXISTS (
            SELECT 1 FROM {$subscriberSegmentsTable} otherMpss
            JOIN {$segmentsTable} otherSegment ON otherSegment.id = otherMpss.segment_id
            WHERE otherMpss.subscriber_id = s.id AND otherMpss.segment_id != :segmentId AND otherSegment.deleted_at IS NULL
          ),
          :now,
          s.deleted_at
        )
      WHERE s.id IN (SELECT id FROM ({$subQb->getSQL()}) AS sq)
    ",
      ['segmentId' => $wcSegment->getId(), 'now' => Carbon::now()->format('Y-m-d H:i:s')],
      ['segmentId' => ParameterType::INTEGER]
    );

    $this->connection->executeQuery("DROP TABLE {$tmpEmailsTableName}");
  }

  private function shouldSubscribeOldCustomers(): bool {
    return $this->settings->get('mailpoet_subscribe_old_woocommerce_customers.enabled', false) === '1';
  }

  private function updateStatus(): void {
    $status = $this->shouldSubscribeOldCustomers() ? SubscriberEntity::STATUS_SUBSCRIBED : SubscriberEntity::STATUS_UNSUBSCRIBED;
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();

    $this->connection->executeQuery(
      "
      UPDATE LOW_PRIORITY {$subscriberSegmentsTable} AS mpss
      JOIN {$subscribersTable} AS mps ON mpss.subscriber_id = mps.id
      SET mpss.status = :status
      WHERE
        mpss.segment_id = :segmentId
        AND mps.confirmed_at IS NULL
        AND mps.confirmed_ip IS NULL
        AND mps.is_woocommerce_user = 1
    ",
      ['status' => $status, 'segmentId' => $wcSegment->getId()],
      ['status' => ParameterType::STRING, 'segmentId' => ParameterType::INTEGER]
    );
  }
}
