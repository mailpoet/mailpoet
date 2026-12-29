<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Segments;

use MailPoet\Config\Env;
use MailPoet\Config\SubscriberChangesNotifier;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Doctrine\WPDB\Connection;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Newsletter\Scheduler\WelcomeScheduler;
use MailPoet\Services\Validator;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ConfirmationEmailMailer;
use MailPoet\Subscribers\SegmentsCountRecalculator;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SourceUrlResolver;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\WPUserSiteMembership;
use MailPoet\Subscribers\WPUserSubscriberLink;
use MailPoet\Util\DBCollationChecker;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\DBAL\ArrayParameterType;
use MailPoetVendor\Doctrine\DBAL\ParameterType;
use MailPoetVendor\Doctrine\ORM\EntityManager;

class WP {

  /** @var WPFunctions */
  private $wp;

  /** @var WelcomeScheduler */
  private $welcomeScheduler;

  /** @var WooCommerceHelper */
  private $wooHelper;

  /**
   * Per-request, keyed by WP user id: whether this sync created the subscriber
   * row or found one already there. See wasSubscriberCreatedBySync().
   *
   * @var array<int, bool>
   */
  private $syncCreatedSubscriber = [];

  /**
   * Per-request, keyed by WP user id: the account brought a former customer back from the trash.
   * wp_insert_user() syncs on set_user_role before user_register, so the link is made on the first.
   *
   * @var array<int, bool>
   */
  private $restoredFormerCustomer = [];

  /**
   * Per-request, keyed by WP user id: the account was registered in this request.
   *
   * @var array<int, bool>
   */
  private $registeredInRequest = [];

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SubscriberChangesNotifier */
  private $subscriberChangesNotifier;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentRepository;

  /** @var Validator */
  private $validator;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var EntityManager */
  private $entityManager;

  /** @var DBCollationChecker */
  private $collationChecker;

  /** @var string */
  private $subscribersTable;

  /** @var \MailPoetVendor\Doctrine\DBAL\Connection */
  private $databaseConnection;

  /** @var SegmentsCountRecalculator */
  private $segmentsCountRecalculator;

  /** @var SourceUrlResolver */
  private $sourceUrlResolver;

  /** @var WPUserSubscriberLink */
  private $wpUserSubscriberLink;

  /** @var WPUserSiteMembership */
  private $wpUserSiteMembership;

  public function __construct(
    WPFunctions $wp,
    WelcomeScheduler $welcomeScheduler,
    WooCommerceHelper $wooHelper,
    SubscribersRepository $subscribersRepository,
    SubscriberSegmentRepository $subscriberSegmentRepository,
    SubscriberChangesNotifier $subscriberChangesNotifier,
    Validator $validator,
    SegmentsRepository $segmentsRepository,
    EntityManager $entityManager,
    DBCollationChecker $collationChecker,
    SegmentsCountRecalculator $segmentsCountRecalculator,
    SourceUrlResolver $sourceUrlResolver,
    WPUserSubscriberLink $wpUserSubscriberLink,
    WPUserSiteMembership $wpUserSiteMembership
  ) {
    $this->wp = $wp;
    $this->welcomeScheduler = $welcomeScheduler;
    $this->wooHelper = $wooHelper;
    $this->subscribersRepository = $subscribersRepository;
    $this->subscriberSegmentRepository = $subscriberSegmentRepository;
    $this->subscriberChangesNotifier = $subscriberChangesNotifier;
    $this->validator = $validator;
    $this->segmentsRepository = $segmentsRepository;
    $this->entityManager = $entityManager;
    $this->collationChecker = $collationChecker;
    $this->segmentsCountRecalculator = $segmentsCountRecalculator;
    $this->sourceUrlResolver = $sourceUrlResolver;
    $this->wpUserSubscriberLink = $wpUserSubscriberLink;
    $this->wpUserSiteMembership = $wpUserSiteMembership;
    $this->databaseConnection = $this->entityManager->getConnection();
    $this->subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
  }

  /**
   * @param int $wpUserId
   * @param array|false $oldWpUserData
   */

  /**
   * Whether this request's sync created the subscriber row for the given WP
   * user, rather than finding one that was already there. Defaults to false,
   * meaning "treat as pre-existing", for a user this sync never saw: a missing
   * signal must never cause an unearned overwrite of an earlier consent choice.
   *
   * Needed because wp_insert_user() calls set_user_role() before it fires
   * user_register, and set_user_role is itself hooked to synchronizeUser. So by
   * the time anything runs on user_register — at any priority — the row already
   * exists, and a later lookup cannot tell a brand new registrant from someone
   * who was already on the list.
   */
  public function wasSubscriberCreatedBySync(int $wpUserId): bool {
    return $this->syncCreatedSubscriber[$wpUserId] ?? false;
  }

  /**
   * A password reset or WooCommerce's email verification proves the user can read
   * the account's current address, so a subscriber waiting on it can follow it now.
   *
   * @param \WP_User|int|string $wpUser
   */
  public function confirmUserAddress($wpUser): void {
    $wpUser = $wpUser instanceof \WP_User ? $wpUser : $this->wp->getUserdata((int)$wpUser);
    if (!$wpUser instanceof \WP_User) {
      return;
    }
    $wpUserId = (int)$wpUser->ID; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if (!$this->wpUserSiteMembership->isMember($wpUserId)) {
      return;
    }
    if (!$this->wpUserSubscriberLink->confirm($wpUserId, $wpUser->user_email)) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return;
    }
    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $wpUserId]);
    if ($subscriber instanceof SubscriberEntity) {
      $this->handleCreatingOrUpdatingSubscriber($this->wp->currentFilter(), $wpUser, $subscriber);
    }
  }

  /**
   * Runs on add_user_role, which doesn't say if the user is new. Passing the other roles
   * marks them as an existing user; for a new one, set_user_role and user_register follow.
   */
  public function synchronizeUserWithAddedRole(int $wpUserId, string $role): void {
    $wpUser = $this->wp->getUserdata($wpUserId);
    $roles = $wpUser instanceof \WP_User ? $wpUser->roles : [];
    $this->synchronizeUser($wpUserId, ['roles' => array_diff($roles, [$role])]);
  }

  /**
   * Runs on set_user_role. A user without previous roles is new to the site.
   */
  public function synchronizeUserWithNewRole(int $wpUserId, string $role, array $oldRoles = []): void {
    $this->synchronizeUser($wpUserId, $oldRoles ? ['roles' => $oldRoles] : false);
  }

  public function synchronizeUser(int $wpUserId, $oldWpUserData = false): void {
    $wpUser = $this->wp->getUserdata($wpUserId);
    if ($wpUser === false) return;

    $subscriber = $this->subscribersRepository->findOneBy(['wpUserId' => $wpUserId]);
    if (!isset($this->syncCreatedSubscriber[$wpUserId])) {
      $this->syncCreatedSubscriber[$wpUserId] = !$subscriber instanceof SubscriberEntity
        && $this->subscribersRepository->findOneBy(['email' => $wpUser->user_email]) === null; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }

    $currentFilter = $this->wp->currentFilter();
    if ($currentFilter === 'user_register') {
      $this->registeredInRequest[$wpUserId] = true;
    }
    // Delete
    if (in_array($currentFilter, ['delete_user', 'deleted_user', 'remove_user_from_blog'])) {
      $isLinkUnconfirmed = $this->wpUserSubscriberLink->isUnconfirmed($wpUserId);
      $ownsSubscriber = $subscriber instanceof SubscriberEntity && $this->wpUserSubscriberLink->ownsSubscriber($wpUser, $subscriber);
      $this->wpUserSubscriberLink->clear($wpUserId);
      if ($subscriber instanceof SubscriberEntity) {
        $this->unlinkSubscriberFromWpUser($subscriber, $wpUser, $isLinkUnconfirmed, $ownsSubscriber);
      }
      return;
    }
    if (!$this->wpUserSiteMembership->isMember($wpUserId)) {
      // A new account can get its role on this site later in the request, as in a REST user create
      if (!empty($this->registeredInRequest[$wpUserId])) {
        return;
      }
      // While switched, the link marks belong to the other site
      if (!$this->isSwitchedToAnotherSite()) {
        $this->wpUserSubscriberLink->clear($wpUserId);
      }
      if ($subscriber instanceof SubscriberEntity) {
        $this->releaseFromSite($subscriber);
      }
      return;
    }
    $this->handleCreatingOrUpdatingSubscriber($currentFilter, $wpUser, $subscriber, $oldWpUserData);

    // In WP::synchronizeUser, after the subscriber is created
    $this->wp->doAction('mailpoet_user_registered', $wpUserId, $subscriber);
  }

  private function deleteSubscriber(SubscriberEntity $subscriber): void {
    $this->entityManager->wrapInTransaction(function() use ($subscriber): void {
      $this->subscriberSegmentRepository->deleteAllBySubscriber($subscriber);
      $this->subscribersRepository->remove($subscriber);
      $this->subscribersRepository->flush();
    });
  }

  private function unlinkSubscriberFromWpUser(SubscriberEntity $subscriber, \WP_User $wpUser, bool $isLinkUnconfirmed, bool $ownsSubscriber): void {
    // Backwards-compat escape hatch for sites that need the legacy hard-delete behavior
    // (e.g. GDPR-driven account deletion flows). Returning true deletes the user's own subscriber;
    // someone else's subscriber is never deleted with the account, see WPUserSubscriberLink::ownsSubscriber().
    $hardDelete = $ownsSubscriber && (bool)$this->wp->applyFilters(
      'mailpoet_delete_subscriber_on_wp_user_delete',
      false,
      $subscriber,
      (int)$wpUser->ID // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    );
    if ($hardDelete) {
      $this->deleteSubscriber($subscriber);
      return;
    }

    // The account never confirmed the subscriber's address, so only the link
    // and the lists it added are undone. The subscriber's status stays.
    if ($isLinkUnconfirmed) {
      $this->releaseSubscriber($subscriber);
      return;
    }

    $isFormerCustomer = $subscriber->getIsWoocommerceUser()
      && $this->wooHelper->isWooCommerceActive()
      && !$this->hasWooCommerceOrders((string)$subscriber->getEmail());

    $this->entityManager->wrapInTransaction(function() use ($subscriber, $wpUser, $isFormerCustomer): void {
      $wpSegment = $this->segmentsRepository->getWPUsersSegment();

      // Remove the WP-Users segment membership and, for a customer without orders, the
      // WooCommerce one; other list subscriptions stay intact.
      $segments = $isFormerCustomer ? [$wpSegment, $this->segmentsRepository->getWooCommerceSegment()] : [$wpSegment];
      $this->entityManager->createQueryBuilder()
        ->delete(SubscriberSegmentEntity::class, 'ss')
        ->where('ss.subscriber = :subscriber AND ss.segment IN (:segments)')
        ->setParameter('subscriber', $subscriber)
        ->setParameter('segments', $segments)
        ->getQuery()
        ->execute();

      $subscriber->setWpUserId(null);
      if ($isFormerCustomer) {
        $subscriber->setIsWoocommerceUser(false);
      }

      // If the subscriber was only on the WP-Users list and is not a WC customer,
      // they had no list of their own to remain on — trash them instead of leaving a floating row.
      // Skip when the subscriber was already trashed (e.g. manually by an admin) so we keep
      // the original deleted_at and status as audit information.
      $hasOtherActiveSegments = $this->hasOtherActiveSegments($subscriber);
      // A customer keeps the WooCommerce source, so an order brings them back if MailPoet trashes them now or later.
      // Anyone already in the trash may have been trashed by an admin, so they get the deleted WP user source.
      $keepsSource = $subscriber->getDeletedAt() === null && in_array($subscriber->getSource(), WooCommerce::RESTORABLE_SOURCES, true);
      $isWooCustomer = !$isFormerCustomer && $this->wooHelper->isWooCommerceActive() && in_array('customer', $wpUser->roles, true); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      if (!$hasOtherActiveSegments && !$isWooCustomer && $subscriber->getDeletedAt() === null) {
        // A former customer keeps the status, as in the WooCommerce Customers sync
        if (!$isFormerCustomer) {
          $subscriber->setStatus(SubscriberEntity::STATUS_UNCONFIRMED);
        }
        $subscriber->setDeletedAt(Carbon::now()->millisecond(0));
      }
      if (!$keepsSource) {
        $subscriber->setSource(Source::WORDPRESS_USER_DELETED);
      }

      $this->subscribersRepository->persist($subscriber);
      $this->subscribersRepository->flush();
    });
    $this->segmentsCountRecalculator->recalculateForSubscribers([(int)$subscriber->getId()]);
  }

  /**
   * MailPoet's tables belong to the site it loaded on; WordPress can switch to another one meanwhile.
   */
  private function isSwitchedToAnotherSite(): bool {
    global $wpdb;
    return Env::$dbPrefix !== $wpdb->prefix . Env::$pluginPrefix;
  }

  private function hasWooCommerceOrders(string $email): bool {
    // On multisite, WordPress may be switched to another site and its orders. The customer
    // can't be checked there, so it counts as having orders and is left to the next sync.
    if ($this->isSwitchedToAnotherSite()) {
      return true;
    }
    if (!$this->wooHelper->isWooCommerceActive() || $email === '') {
      return false;
    }
    return $this->databaseConnection->fetchOne($this->wooHelper->getCustomerEmailsQuery('= :email'), ['email' => $email]) !== false;
  }

  /**
   * Linked to another existing WP user who confirmed the subscriber's email.
   */
  private function isLinkedToAnotherWpUser(SubscriberEntity $subscriber, int $wpUserId): bool {
    $linkedWpUserId = $subscriber->getWpUserId();
    return $linkedWpUserId !== null
      && $linkedWpUserId !== $wpUserId
      && $this->wp->getUserdata($linkedWpUserId) !== false
      && !$this->wpUserSubscriberLink->isUnconfirmed($linkedWpUserId);
  }

  /**
   * Unlinks the subscriber and takes it off the WP Users list. It also leaves
   * the WooCommerce Customers list unless its email has orders. Its status,
   * other lists and custom fields stay. A subscriber with the WP user source,
   * or one with a WooCommerce source and no orders, goes to the
   * trash without lists left, as on a regular unlink. The first gets the deleted
   * WP user source, and so does the second if it was already in the trash.
   */
  private function releaseSubscriber(SubscriberEntity $subscriber): void {
    $hasOrders = $this->hasWooCommerceOrders((string)$subscriber->getEmail());
    $segmentTypes = $hasOrders ? [SegmentEntity::TYPE_WP_USERS] : [SegmentEntity::TYPE_WP_USERS, SegmentEntity::TYPE_WC_USERS];
    $subscriberSegmentsTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $segmentsTable = $this->entityManager->getClassMetadata(SegmentEntity::class)->getTableName();
    $this->entityManager->wrapInTransaction(function() use ($subscriber, $hasOrders, $segmentTypes, $subscriberSegmentsTable, $segmentsTable): void {
      $this->databaseConnection->executeStatement(
        "DELETE ss FROM {$subscriberSegmentsTable} ss
          INNER JOIN {$segmentsTable} seg ON seg.id = ss.segment_id
          WHERE ss.subscriber_id = :subscriberId AND seg.type IN (:types)",
        ['subscriberId' => $subscriber->getId(), 'types' => $segmentTypes],
        ['subscriberId' => ParameterType::INTEGER, 'types' => ArrayParameterType::STRING]
      );
      $subscriber->setWpUserId(null);
      if (!$hasOrders) {
        $subscriber->setIsWoocommerceUser(false);
      }
      // The link set this source on a subscriber of an earlier deleted WP user, e.g. one taken out of the trash
      $source = $subscriber->getSource();
      $isFormerCustomer = in_array($source, WooCommerce::RESTORABLE_SOURCES, true) && !$hasOrders && $this->wooHelper->isWooCommerceActive();
      if ($source === Source::WORDPRESS_USER || $isFormerCustomer) {
        $wasTrashed = $subscriber->getDeletedAt() !== null;
        // A former customer keeps the source, so an order brings them back, unless they were already in the trash
        if (!$isFormerCustomer || $wasTrashed) {
          $subscriber->setSource(Source::WORDPRESS_USER_DELETED);
        }
        if (!$wasTrashed && !$this->hasOtherActiveSegments($subscriber)) {
          $subscriber->setDeletedAt(Carbon::now()->millisecond(0));
        }
      }
      $this->subscribersRepository->persist($subscriber);
      $this->subscribersRepository->flush();
    });
    $this->segmentsCountRecalculator->recalculateForSubscribers([(int)$subscriber->getId()]);
  }

  /**
   * Takes a user who doesn't belong to this site off the WP Users list, with the same rules as the
   * bulk cleanup. The account still exists, so the subscriber keeps its status, other lists and
   * WooCommerce flag. Only a subscriber the sync made, on no other list and not a customer, goes to the trash.
   */
  private function releaseFromSite(SubscriberEntity $subscriber): void {
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $this->entityManager->wrapInTransaction(function() use ($subscriber, $wpSegment): void {
      $this->entityManager->createQueryBuilder()
        ->delete(SubscriberSegmentEntity::class, 'ss')
        ->where('ss.subscriber = :subscriber AND ss.segment = :segment')
        ->setParameter('subscriber', $subscriber)
        ->setParameter('segment', $wpSegment)
        ->getQuery()
        ->execute();
      $subscriber->setWpUserId(null);
      // A subscriber already in the trash may have been trashed by an admin, so it keeps its source and stays there
      if ($subscriber->getSource() === Source::WORDPRESS_USER && $subscriber->getDeletedAt() === null) {
        $subscriber->setSource(Source::WORDPRESS_USER_DELETED);
        if (!$subscriber->getIsWoocommerceUser() && !$this->hasOtherActiveSegments($subscriber)) {
          $subscriber->setDeletedAt(Carbon::now()->millisecond(0));
        }
      }
      $this->subscribersRepository->persist($subscriber);
      $this->subscribersRepository->flush();
    });
    $this->segmentsCountRecalculator->recalculateForSubscribers([(int)$subscriber->getId()]);
  }

  private function hasOtherActiveSegments(SubscriberEntity $subscriber): bool {
    $subscriberId = $subscriber->getId();
    if ($subscriberId === null) {
      return false;
    }

    $count = $this->entityManager->createQueryBuilder()
      ->select('COUNT(segment.id)')
      ->from(SubscriberSegmentEntity::class, 'subscriberSegment')
      ->innerJoin('subscriberSegment.segment', 'segment')
      ->where('subscriberSegment.subscriber = :subscriber')
      ->andWhere('segment.type != :wpType')
      ->andWhere('segment.deletedAt IS NULL')
      ->setParameter('subscriber', $subscriber)
      ->setParameter('wpType', SegmentEntity::TYPE_WP_USERS)
      ->getQuery()
      ->getSingleScalarResult();

    return is_numeric($count) && (int)$count > 0;
  }

  /**
   * @param string $currentFilter
   * @param \WP_User $wpUser
   * @param ?SubscriberEntity $subscriber
   * @param array|false $oldWpUserData
   */
  private function handleCreatingOrUpdatingSubscriber(string $currentFilter, \WP_User $wpUser, ?SubscriberEntity $subscriber = null, $oldWpUserData = false): void {
    // Add or update
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();

    $wpUserId = (int)$wpUser->ID; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $currentUserId = (int)$this->wp->getCurrentUserId();
    // Accounts set up or edited by their own user (e.g. sign-up forms, profile pages) haven't confirmed the address.
    // Admins, including WP-CLI, don't need to.
    $isChangedByUser = !(defined('WP_CLI') && WP_CLI) && ($currentUserId === 0 || $currentUserId === $wpUserId);
    $isAddressUnconfirmed = $isChangedByUser && !$this->isEmailConfirmedOnProfilePage($wpUser);
    $isEmailChange = $oldWpUserData instanceof \WP_User
      && strtolower($oldWpUserData->user_email) !== strtolower($wpUser->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    if ($subscriber instanceof SubscriberEntity && $isEmailChange) {
      $subscriberEmail = strtolower((string)$subscriber->getEmail());
      if ($this->wpUserSubscriberLink->getUnconfirmedEmail($wpUserId) === $subscriberEmail) {
        // An account that never confirmed its subscriber's address doesn't take that subscriber to a new address
        if ($this->wpUserSubscriberLink->ownsSubscriber($wpUser, $subscriber)) {
          // Keep it on the list of the user's own, for a 5.48.0 link that has no list yet
          $this->wpUserSubscriberLink->markOwnSubscriber($wpUserId, (int)$subscriber->getId());
        }
        $this->releaseSubscriber($subscriber);
        $subscriber = null;
        // Only a subscriber the sync creates for the new address counts as created in this request
        $this->syncCreatedSubscriber[$wpUserId] = $this->subscribersRepository->findOneBy(['email' => $wpUser->user_email]) === null; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      } elseif ($isAddressUnconfirmed && strtolower($wpUser->user_email) !== $subscriberEmail) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        // The subscriber keeps its confirmed address until the user confirms the new one
        if (!$this->wpUserSubscriberLink->isUnconfirmed($wpUserId)) {
          // and stays the user's own meanwhile
          $this->wpUserSubscriberLink->markOwnSubscriber($wpUserId, (int)$subscriber->getId());
        }
        $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, $wpUser->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      } else {
        $this->wpUserSubscriberLink->clear($wpUserId);
      }
    }

    // find subscriber by email when is null
    if (is_null($subscriber)) {
      $subscriber = $this->subscribersRepository->findOneBy(['email' => $wpUser->user_email]); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      if ($subscriber instanceof SubscriberEntity && $this->isLinkedToAnotherWpUser($subscriber, (int)$wpUser->ID)) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        $logger = LoggerFactory::getInstance()->getLogger();
        $logger->warning(
          'Cannot link subscriber: it is linked to another WordPress user. The subscriber was not linked to this user.',
          ['subscriber_id' => $subscriber->getId()]
        );
        $this->wpUserSubscriberLink->clear($wpUserId);
        return;
      }
      if ($isAddressUnconfirmed) {
        $this->wpUserSubscriberLink->markUnconfirmed($wpUserId, $wpUser->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        if ($subscriber instanceof SubscriberEntity) {
          if ($this->wpUserSubscriberLink->wasCreatedForSignUp($subscriber)) {
            $this->wpUserSubscriberLink->markOwnSubscriber($wpUserId, (int)$subscriber->getId());
          } else {
            $this->wpUserSubscriberLink->markLinkedToExistingSubscriber($wpUserId);
          }
        }
      } else {
        $this->wpUserSubscriberLink->clear($wpUserId);
      }
    }

    // get first name & last name
    $firstName = $this->decodeUserName($wpUser->first_name); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $lastName = $this->decodeUserName($wpUser->last_name); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if (empty($wpUser->first_name) && empty($wpUser->last_name)) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $firstName = $this->decodeUserName($wpUser->display_name); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
    $signupConfirmationEnabled = SettingsController::getInstance()->get('signup_confirmation.enabled');
    $status = $signupConfirmationEnabled ? SubscriberEntity::STATUS_UNCONFIRMED : SubscriberEntity::STATUS_SUBSCRIBED;
    // we want to mark a new subscriber as unsubscribe when the checkbox from registration is unchecked
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- type narrowing only, value is read as bool
    $mailpoetPost = isset($_POST['mailpoet']) && is_array($_POST['mailpoet']) ? $_POST['mailpoet'] : [];
    if (isset($mailpoetPost['subscribe_on_register_active']) && (bool)$mailpoetPost['subscribe_on_register_active'] === true) {
      $status = SubscriberEntity::STATUS_UNSUBSCRIBED;
    }

    // subscriber data
    $data = [
      'wp_user_id' => $wpUserId,
      'email' => $wpUser->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      'first_name' => $firstName,
      'last_name' => $lastName,
      'status' => $status,
      'source' => Source::WORDPRESS_USER,
    ];

    $isRelinkingDeletedWpUser = $subscriber !== null
      && $subscriber->getSource() === Source::WORDPRESS_USER_DELETED
      && $subscriber->getWpUserId() !== $wpUserId;
    // A former customer MailPoet trashed comes back on signing up, as on an order
    $isLinkingFormerCustomer = $subscriber !== null
      && $subscriber->getWpUserId() !== $wpUserId
      && $subscriber->getDeletedAt() !== null
      && !$subscriber->getIsWoocommerceUser()
      && in_array($subscriber->getSource(), WooCommerce::RESTORABLE_SOURCES, true);
    if (!is_null($subscriber)) {
      $data['id'] = $subscriber->getId();
      unset($data['status']); // don't override status for existing users
      unset($data['source']); // don't override source for existing users
      if ($isRelinkingDeletedWpUser) {
        // Restore the live WP-user source on any re-link, not only the auto-trashed case.
        // Only revive deleted_at when the subscriber was actually trashed by the unlink
        // (subscribers kept on other lists were never trashed and must keep deleted_at IS NULL).
        $data['source'] = Source::WORDPRESS_USER;
        if ($subscriber->getDeletedAt() !== null) {
          $data['deleted_at'] = null;
        }
      }
      if ($isLinkingFormerCustomer) {
        $data['deleted_at'] = null;
        $this->restoredFormerCustomer[$wpUserId] = true;
      }
    }

    // Until the account confirms the address, keep the subscriber's own details.
    $isLinkUnconfirmed = $subscriber instanceof SubscriberEntity && $this->wpUserSubscriberLink->isUnconfirmed($wpUserId);
    if ($isLinkUnconfirmed) {
      $data['email'] = $subscriber->getEmail();
      unset($data['first_name'], $data['last_name']);
    }

    $addingNewUserToDisabledWPSegment = $wpSegment->getDeletedAt() !== null && $currentFilter === 'user_register';

    $otherActiveSegments = [];
    if ($subscriber) {
      $otherActiveSegments = array_filter($subscriber->getSegments()->toArray() ?? [], function (SegmentEntity $segment) {
          return $segment->getType() !== SegmentEntity::TYPE_WP_USERS && $segment->getDeletedAt() === null;
      });
    }
    $isWooCustomer = $this->wooHelper->isWooCommerceActive() && in_array('customer', $wpUser->roles, true);
    // When WP Segment is disabled force trashed state and unconfirmed status for new WPUsers without active segment
    // or who are not WooCommerce customers at the same time since customers are added to the WooCommerce list
    // A subscriber linked to an account that hasn't confirmed its address isn't the account's to trash,
    // unless the sync created it for the account in this request
    $isOthersSubscriber = $isLinkUnconfirmed && !$this->wasSubscriberCreatedBySync($wpUserId);
    if ($addingNewUserToDisabledWPSegment && !$isRelinkingDeletedWpUser && empty($this->restoredFormerCustomer[$wpUserId]) && !$isOthersSubscriber && !$otherActiveSegments && !$isWooCustomer) {
      $data['deleted_at'] = Carbon::now()->millisecond(0);
      $data['status'] = SubscriberEntity::STATUS_UNCONFIRMED;
    }

    // Apply filter to allow modifying subscriber data before save
    $data = $this->wp->applyFilters('mailpoet_subscriber_data_before_save', $data);

    // Ensure data is an array
    if (!is_array($data)) {
      // If the filter returned a non-array, log it and use the original data
      $logger = LoggerFactory::getInstance()->getLogger();
      $logger->error(
        'Filter mailpoet_subscriber_data_before_save returned non-array data. MailPoet did not save the subscriber.',
        ['data_type' => gettype($data)]
      );
      return;
    }

    // When the new email already belongs to another subscriber, keep the
    // current email to avoid a unique constraint violation and sync the rest.
    if ($subscriber !== null && $subscriber->getEmail() !== $data['email']) {
      $existingSubscriber = $this->subscribersRepository->findOneBy(['email' => $data['email']]);
      if ($existingSubscriber !== null && $existingSubscriber->getId() !== $subscriber->getId()) {
        $logger = LoggerFactory::getInstance()->getLogger();
        $logger->warning(
          'Cannot update subscriber email: another subscriber already uses the new email. The subscriber kept its current email.',
          ['subscriber_id' => $subscriber->getId(), 'existing_subscriber_id' => $existingSubscriber->getId()]
        );
        $data['email'] = $subscriber->getEmail();
      }
    }

    try {
      $subscriber = $this->createOrUpdateSubscriber($data, $subscriber);
    } catch (\Exception $e) {
      return; // fails silently as this was the behavior before the Doctrine refactor.
    }
    if ($this->wasSubscriberCreatedBySync($wpUserId) && $this->wpUserSubscriberLink->isUnconfirmed($wpUserId)) {
      $this->wpUserSubscriberLink->markOwnSubscriber($wpUserId, (int)$subscriber->getId());
    }

    // A membership saved without a status doesn't say what the subscriber chose, so the sync leaves it alone
    $wpSubscriberSegment = $this->subscriberSegmentRepository->findOneBy(['subscriber' => $subscriber, 'segment' => $wpSegment]);
    $isMembershipStatusUnknown = $wpSubscriberSegment instanceof SubscriberSegmentEntity && $wpSubscriberSegment->getStatus() === '';

    if (!$isMembershipStatusUnknown) {
      // add subscriber to the WP Users segment
      $this->subscriberSegmentRepository->subscribeToSegments(
        $subscriber,
        [$wpSegment]
      );

      if (!$signupConfirmationEnabled && $subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED && $currentFilter === 'user_register') {
        $subscriberSegment = $this->subscriberSegmentRepository->findOneBy([
          'subscriber' => $subscriber->getId(),
          'segment' => $wpSegment->getId(),
        ]);

        if (!is_null($subscriberSegment)) {
          $this->wp->doAction('mailpoet_segment_subscribed', $subscriberSegment);
        }
      }
    }

    $subscribeOnRegisterEnabled = SettingsController::getInstance()->get('subscribe.on_register.enabled');
    $sendConfirmationEmail =
      $signupConfirmationEnabled
      && $subscribeOnRegisterEnabled
      && !in_array($currentFilter, ['profile_update', 'password_reset', 'woocommerce_customer_email_verified'], true)
      && !$addingNewUserToDisabledWPSegment;

    if ($sendConfirmationEmail && ($subscriber->getStatus() === SubscriberEntity::STATUS_UNCONFIRMED)) {
      /** @var ConfirmationEmailMailer $confirmationEmailMailer */
      $confirmationEmailMailer = ContainerWrapper::getInstance()->get(ConfirmationEmailMailer::class);
      try {
        // Per-list confirmation settings are not resolved here because this path
        // subscribes to the WordPress Users segment (TYPE_WP_USERS),
        // which does not support custom confirmation overrides.
        $confirmationEmailMailer->sendConfirmationEmailOnce($subscriber);
      } catch (\Exception $e) {
        // ignore errors
      }
    }

    // welcome email
    $scheduleWelcomeNewsletter = false;
    if (in_array($currentFilter, ['profile_update', 'user_register', 'add_user_role', 'set_user_role'])) {
      $scheduleWelcomeNewsletter = true;
    }
    if ($scheduleWelcomeNewsletter === true) {
      $this->welcomeScheduler->scheduleWPUserWelcomeNotification(
        $subscriber->getId(),
        (array)$wpUser,
        (array)$oldWpUserData
      );
    }
  }

  /**
   * WordPress confirms an email change made on the profile page with a link sent
   * to the new address, and saves the address when that link is opened.
   */
  private function isEmailConfirmedOnProfilePage(\WP_User $wpUser): bool {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the hash in WordPress's confirmation link stands in for a nonce
    $hash = isset($_GET['newuseremail']) && is_string($_GET['newuseremail']) ? sanitize_text_field(wp_unslash($_GET['newuseremail'])) : '';
    $newEmail = $this->wp->getUserMeta((int)$wpUser->ID, '_new_email', true); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $hash !== ''
      && is_array($newEmail)
      && is_string($newEmail['hash'] ?? null)
      && is_string($newEmail['newemail'] ?? null)
      && hash_equals($newEmail['hash'], $hash)
      && strtolower(trim($newEmail['newemail'])) === strtolower($wpUser->user_email); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  /**
   * WordPress stores user names entity-encoded (see the `pre_user_first_name`,
   * `pre_user_last_name` and `pre_user_display_name` filters). We decode them so a
   * name such as "Family & friends" is stored the way it was written, then run the
   * same text sanitizer the other subscriber write paths use, so decoding can never
   * turn encoded markup back into markup.
   *
   * @param mixed $name
   */
  private function decodeUserName($name): string {
    $decoded = html_entity_decode(is_string($name) ? $name : '', ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);

    return $this->wp->sanitizeTextField($decoded);
  }

  private function createOrUpdateSubscriber(array $data, ?SubscriberEntity $subscriber = null): SubscriberEntity {
    if (is_null($subscriber)) {
      $subscriber = new SubscriberEntity();
      $subscriber->setSourceUrl($this->sourceUrlResolver->resolve());
    }

    $subscriber->setWpUserId($data['wp_user_id']);
    $subscriber->setEmail($data['email']);

    // Only set first_name if it's present in the data array
    if (isset($data['first_name'])) {
      $subscriber->setFirstName($data['first_name']);
    }

    // Only set last_name if it's present in the data array
    if (isset($data['last_name'])) {
      $subscriber->setLastName($data['last_name']);
    }

    if (isset($data['status'])) {
      $subscriber->setStatus($data['status']);
    }

    if (isset($data['source'])) {
      $subscriber->setSource($data['source']);
    }

    if (array_key_exists('deleted_at', $data)) {
      $subscriber->setDeletedAt($data['deleted_at']);
    }

    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();

    return $subscriber;
  }

  public function synchronizeUsers(): bool {
    // Temporarily skip synchronization in WP Playground.
    // Some of the queries are not yet supported by the SQLite integration.
    if (Connection::isSQLite()) {
      return true;
    }

    // Save timestamp about changes and update before insert
    $this->subscriberChangesNotifier->subscribersBatchCreate();
    $this->subscriberChangesNotifier->subscribersBatchUpdate();

    $updatedUsersEmails = $this->updateSubscribersEmails();
    $insertedUsersEmails = $this->insertSubscribers();
    $this->removeUpdatedSubscribersWithInvalidEmail(array_merge($updatedUsersEmails, $insertedUsersEmails));
    // There is high chance that an update will be made
    $this->subscriberChangesNotifier->subscribersBatchUpdate();
    unset($updatedUsersEmails);
    unset($insertedUsersEmails);
    $this->updateFirstNames();
    $this->updateLastNames();
    $this->updateFirstNameIfMissing();
    $this->insertUsersToSegment();
    $this->removeOrphanedSubscribers();
    // insertUsersToSegment adds WP users to the WP-Users segment via raw SQL,
    // so refresh segments_count for that segment's members.
    // recalculateForSegment() only sees subscribers that still have a membership
    // row. Orphans that are hard-deleted by removeOrphanedSubscribers() are fine
    // (row gone, count moot). Orphans whose membership is deleted but who survive
    // (soft-trashed or still on other lists) are recalculated explicitly inside
    // removeOrphanedSubscribersFromWpSegment() before the membership DELETE.
    $this->segmentsCountRecalculator->recalculateForSegment((int)$this->segmentsRepository->getWPUsersSegment()->getId());
    $this->subscribersRepository->invalidateTotalSubscribersCache();
    $this->subscribersRepository->refreshAll();

    return true;
  }

  private function removeUpdatedSubscribersWithInvalidEmail(array $updatedEmails): void {
    $invalidWpUserIds = array_map(function($item) {
      return $item['id'];
    },
    array_filter($updatedEmails, function($updatedEmail) {
      return !$this->validator->validateEmail($updatedEmail['email']) && $updatedEmail['id'] !== null;
    }));
    if (!$invalidWpUserIds) {
      return;
    }

    $this->subscribersRepository->removeByWpUserIds($invalidWpUserIds);
  }

  private function updateSubscribersEmails(): array {
    global $wpdb;

    $stmt = $this->databaseConnection->executeQuery('SELECT NOW();');
    $startTime = $stmt->fetchOne();

    if (!is_string($startTime)) {
      throw new \RuntimeException("Failed to fetch the current time.");
    }

    $updateSql =
      "UPDATE IGNORE {$this->subscribersTable} s
        INNER JOIN {$wpdb->users} as wu ON s.wp_user_id = wu.id
        {$this->getUnconfirmedLinkJoin()}
        SET s.email = wu.user_email
        WHERE unconfirmed_link.umeta_id IS NULL
        {$this->getSiteMemberFilter('wu.id')}";
    $this->databaseConnection->executeStatement($updateSql, $this->getSyncParams());

    $selectSql =
      "SELECT wp_user_id as id, email FROM {$this->subscribersTable}
        WHERE updated_at >= '{$startTime}'";
    $updatedEmails = $this->databaseConnection->fetchAllAssociative($selectSql);

    return $updatedEmails;
  }

  private function insertSubscribers(): array {
    global $wpdb;
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();

    if ($wpSegment->getDeletedAt() !== null) {
      $subscriberStatus = SubscriberEntity::STATUS_UNCONFIRMED;
      $deletedAt = 'CURRENT_TIMESTAMP()';
    } else {
      $signupConfirmationEnabled = SettingsController::getInstance()->get('signup_confirmation.enabled');
      $subscriberStatus = $signupConfirmationEnabled ? SubscriberEntity::STATUS_UNCONFIRMED : SubscriberEntity::STATUS_SUBSCRIBED;
      $deletedAt = 'null';
    }

    // Fetch users that are not in the subscribers table
    $selectSql =
      "SELECT u.id, u.user_email as email
        FROM {$wpdb->users} u
        LEFT JOIN {$this->subscribersTable} AS s ON s.wp_user_id = u.id
        WHERE s.wp_user_id IS NULL AND u.user_email != ''
        {$this->getSiteMemberFilter('u.id')}";
    $insertedUserIds = $this->databaseConnection->fetchAllAssociative($selectSql, $this->wpUserSiteMembership->getParams());

    // Insert new users into the subscribers table.
    // The email-based joins can cross a collation boundary when wp_users.user_email and
    // mailpoet_subscribers.email use different (but compatible) collations — force a
    // matching collation to avoid "Illegal mix of collations" errors. Use the subscribers
    // email collation, which is what the unique key behind the insert uses. Apply it to
    // wu.user_email, because on the subscribers column MariaDB can't use that key for lookups.
    // Users whose address already belongs to a subscriber get linked to it below,
    // so mark them first, as the per-user sync does.
    $subscriberEmailCollation = $this->collationChecker->getCollateIfNeeded(
      $this->subscribersTable,
      'email',
      $wpdb->users,
      'user_email'
    );
    // Don't link a subscriber that is linked to another existing WP user who confirmed its email
    $canLink = '(existingSubscriber.wp_user_id IS NULL OR linkedUser.ID IS NULL OR linkedUserMark.umeta_id IS NOT NULL)';
    $linkedUserJoins =
      "LEFT JOIN {$wpdb->users} linkedUser ON linkedUser.ID = existingSubscriber.wp_user_id
        LEFT JOIN {$wpdb->usermeta} linkedUserMark ON linkedUserMark.user_id = existingSubscriber.wp_user_id
          AND linkedUserMark.meta_key = :unconfirmedLinkMetaKey";
    // STRAIGHT_JOIN pins the join order to users -> subscribers, so each unlinked user is looked
    // up by email. Without it MariaDB 11 may lead with all subscribers and compare them against
    // every user, which takes about a minute with 350k users.
    $linkingSql =
      "SELECT STRAIGHT_JOIN wu.id, wu.user_email AS email
        FROM {$wpdb->users} wu
        LEFT JOIN {$this->subscribersTable} s ON wu.id = s.wp_user_id
        INNER JOIN {$this->subscribersTable} existingSubscriber ON wu.user_email {$subscriberEmailCollation} = existingSubscriber.email
        {$linkedUserJoins}
        WHERE s.wp_user_id IS NULL AND wu.user_email != ''
        AND {$canLink}
        {$this->getSiteMemberFilter('wu.id')}";
    $linkingUsers = $this->databaseConnection->fetchAllAssociative($linkingSql, $this->getSyncParams());
    foreach ($linkingUsers as $linkingUser) {
      if (is_numeric($linkingUser['id']) && is_string($linkingUser['email'])) {
        $this->wpUserSubscriberLink->markUnconfirmed((int)$linkingUser['id'], $linkingUser['email']);
        $this->wpUserSubscriberLink->resetOwnSubscribers((int)$linkingUser['id']);
      }
    }

    $customerSources = implode(', ', array_map(function (int $index): string {
      return ':customerSource' . $index;
    }, array_keys(WooCommerce::RESTORABLE_SOURCES)));
    $insertSql =
      "INSERT IGNORE INTO {$this->subscribersTable} (wp_user_id, email, status, created_at, `source`, deleted_at)
        SELECT wu.id, wu.user_email, :subscriberStatus, CURRENT_TIMESTAMP(), :source, {$deletedAt}
        FROM {$wpdb->users} wu
        LEFT JOIN {$this->subscribersTable} s ON wu.id = s.wp_user_id
        LEFT JOIN {$this->subscribersTable} existingSubscriber ON wu.user_email {$subscriberEmailCollation} = existingSubscriber.email
        {$linkedUserJoins}
        WHERE s.wp_user_id IS NULL AND wu.user_email != ''
        {$this->getSiteMemberFilter('wu.id')}
        ON DUPLICATE KEY UPDATE
          wp_user_id = IF({$canLink}, wu.id, existingSubscriber.wp_user_id),
          deleted_at = IF(
            {$canLink} AND existingSubscriber.deleted_at IS NOT NULL AND (
              existingSubscriber.`source` = :deletedSource
              OR (existingSubscriber.`source` IN ({$customerSources}) AND existingSubscriber.is_woocommerce_user = 0)
            ),
            NULL,
            existingSubscriber.deleted_at
          ),
          `source` = IF(
            {$canLink} AND existingSubscriber.`source` = :deletedSource,
            :source,
            existingSubscriber.`source`
          )";
    $stmt = $this->databaseConnection->prepare($insertSql);
    $stmt->bindValue('subscriberStatus', $subscriberStatus);
    $stmt->bindValue('source', Source::WORDPRESS_USER);
    $stmt->bindValue('deletedSource', Source::WORDPRESS_USER_DELETED);
    foreach (WooCommerce::RESTORABLE_SOURCES as $index => $customerSource) {
      $stmt->bindValue('customerSource' . $index, $customerSource);
    }
    foreach ($this->getSyncParams() as $name => $value) {
      $stmt->bindValue($name, $value);
    }
    $stmt->executeStatement();

    // Users who carried the mark and got a subscriber of their own haven't confirmed its address either.
    $markedUserIds = array_flip($this->toUserIds($this->databaseConnection->fetchFirstColumn(
      "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = :unconfirmedLinkMetaKey",
      $this->getUnconfirmedLinkParams()
    )));
    $linkingUserIds = array_flip($this->toUserIds(array_column($linkingUsers, 'id')));
    $createdForUserIds = [];
    foreach ($insertedUserIds as $insertedUser) {
      $userId = is_numeric($insertedUser['id']) ? (int)$insertedUser['id'] : 0;
      if (isset($markedUserIds[$userId]) && !isset($linkingUserIds[$userId]) && is_string($insertedUser['email'])) {
        $this->wpUserSubscriberLink->markUnconfirmed($userId, $insertedUser['email']);
        $createdForUserIds[] = $userId;
      }
    }
    if ($createdForUserIds) {
      $createdSubscribers = $this->databaseConnection->fetchAllAssociative(
        // Rows the insert created have its source; one another request created meanwhile and the insert linked doesn't
        "SELECT id, wp_user_id FROM {$this->subscribersTable} WHERE wp_user_id IN (:userIds) AND `source` = :source",
        ['userIds' => $createdForUserIds, 'source' => Source::WORDPRESS_USER],
        ['userIds' => ArrayParameterType::INTEGER, 'source' => ParameterType::STRING]
      );
      foreach ($createdSubscribers as $createdSubscriber) {
        if (is_numeric($createdSubscriber['wp_user_id']) && is_numeric($createdSubscriber['id'])) {
          $this->wpUserSubscriberLink->markOwnSubscriber((int)$createdSubscriber['wp_user_id'], (int)$createdSubscriber['id']);
        }
      }
      // Users the insert linked to a subscriber another request created
      foreach ($createdForUserIds as $userId) {
        $this->wpUserSubscriberLink->markLinkedToExistingSubscriber($userId);
      }
    }

    return $insertedUserIds;
  }

  private function updateFirstNames(): void {
    global $wpdb;

    $sql =
      "UPDATE {$this->subscribersTable} s
        JOIN {$wpdb->usermeta} as wpum ON s.wp_user_id = wpum.user_id AND wpum.meta_key = 'first_name'
        {$this->getUnconfirmedLinkJoin()}
        SET s.first_name = SUBSTRING(wpum.meta_value, 1, 255)
        WHERE s.first_name = ''
        AND s.wp_user_id IS NOT NULL
        AND wpum.meta_value IS NOT NULL
        AND unconfirmed_link.umeta_id IS NULL
        {$this->getSiteMemberFilter('s.wp_user_id')}";

    $this->databaseConnection->executeStatement($sql, $this->getSyncParams());
  }

  private function updateLastNames(): void {
    global $wpdb;

    $sql =
      "UPDATE {$this->subscribersTable} s
        JOIN {$wpdb->usermeta} as wpum ON s.wp_user_id = wpum.user_id AND wpum.meta_key = 'last_name'
        {$this->getUnconfirmedLinkJoin()}
        SET s.last_name = SUBSTRING(wpum.meta_value, 1, 255)
        WHERE s.last_name = ''
        AND s.wp_user_id IS NOT NULL
        AND wpum.meta_value IS NOT NULL
        AND unconfirmed_link.umeta_id IS NULL
        {$this->getSiteMemberFilter('s.wp_user_id')}";

    $this->databaseConnection->executeStatement($sql, $this->getSyncParams());
  }

  private function updateFirstNameIfMissing(): void {
    global $wpdb;

    $sql =
      "UPDATE {$this->subscribersTable} s
        JOIN {$wpdb->users} wu ON s.wp_user_id = wu.id
        {$this->getUnconfirmedLinkJoin()}
        SET s.first_name = wu.display_name
        WHERE s.first_name = ''
        AND s.wp_user_id IS NOT NULL
        AND unconfirmed_link.umeta_id IS NULL
        {$this->getSiteMemberFilter('wu.id')}";

    $this->databaseConnection->executeStatement($sql, $this->getSyncParams());
  }

  /**
   * @param mixed[] $values
   * @return int[]
   */
  private function toUserIds(array $values): array {
    $userIds = [];
    foreach ($values as $value) {
      if (is_numeric($value)) {
        $userIds[] = (int)$value;
      }
    }
    return $userIds;
  }

  /**
   * Joins the users whose link to an existing subscriber isn't confirmed yet,
   * so bulk updates can keep that subscriber's own details.
   */
  private function getUnconfirmedLinkJoin(): string {
    global $wpdb;
    return "LEFT JOIN {$wpdb->usermeta} AS unconfirmed_link
      ON unconfirmed_link.user_id = s.wp_user_id AND unconfirmed_link.meta_key = :unconfirmedLinkMetaKey";
  }

  /**
   * @return array{unconfirmedLinkMetaKey: string}
   */
  private function getUnconfirmedLinkParams(): array {
    return ['unconfirmedLinkMetaKey' => $this->wpUserSubscriberLink->getUnconfirmedMetaKey()];
  }

  /**
   * @return array<string, string>
   */
  private function getSyncParams(): array {
    return $this->getUnconfirmedLinkParams() + $this->wpUserSiteMembership->getParams();
  }

  private function getSiteMemberFilter(string $userIdColumn): string {
    $condition = $this->wpUserSiteMembership->getMemberCondition($userIdColumn);
    return $condition === '' ? '' : "AND {$condition}";
  }

  private function insertUsersToSegment(): void {
    $wpSegment = $this->segmentsRepository->getWPUsersSegment();
    $subscribersSegmentTable = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();

    $sql =
      "INSERT IGNORE INTO {$subscribersSegmentTable} (subscriber_id, segment_id, status, created_at)
        SELECT s.id, '{$wpSegment->getId()}', :status, CURRENT_TIMESTAMP() FROM {$this->subscribersTable} s
        WHERE s.wp_user_id > 0
        {$this->getSiteMemberFilter('s.wp_user_id')}";

    $this->databaseConnection->executeStatement($sql, ['status' => SubscriberEntity::STATUS_SUBSCRIBED] + $this->wpUserSiteMembership->getParams());
  }

  private function removeOrphanedSubscribers(): void {
    $this->subscribersRepository->removeOrphanedSubscribersFromWpSegment();
  }
}
