<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\DBCollationChecker;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoetVendor\Doctrine\DBAL\ArrayParameterType;
use MailPoetVendor\Doctrine\ORM\EntityManager;

/**
 * Finds a time zone for customers whose own time zone is unknown, from the billing country WooCommerce stores for them.
 */
class BillingCountryTimeZoneResolver {
  // Countries with one official time where the time zone database also lists another one
  private const OFFICIAL_TIME_ZONES = [
    'CN' => 'Asia/Shanghai',
    'UA' => 'Europe/Kiev', // Converted to Europe/Kyiv where PHP knows the new name
  ];

  private DBCollationChecker $collationChecker;
  private EntityManager $entityManager;
  private SettingsController $settings;
  private WooCommerceHelper $wooCommerceHelper;

  public function __construct(
    DBCollationChecker $collationChecker,
    EntityManager $entityManager,
    SettingsController $settings,
    WooCommerceHelper $wooCommerceHelper
  ) {
    $this->collationChecker = $collationChecker;
    $this->entityManager = $entityManager;
    $this->settings = $settings;
    $this->wooCommerceHelper = $wooCommerceHelper;
  }

  /**
   * @param int[] $subscriberIds
   * @return array<int,string> Time zones by subscriber ID. Subscribers without a usable billing country are left out.
   */
  public function getTimeZones(array $subscriberIds): array {
    if ($subscriberIds === [] || !$this->isAvailable()) {
      return [];
    }
    // An email can have a guest and a registered customer; the most recently active one is read last and wins
    $rows = $this->entityManager->getConnection()->executeQuery(
      "SELECT s.id, customer.country {$this->getCustomersJoin()}
      WHERE s.id IN (:ids) AND customer.country != ''
      ORDER BY customer.date_last_active, customer.customer_id",
      ['ids' => $subscriberIds],
      ['ids' => ArrayParameterType::INTEGER]
    )->fetchAllAssociative();

    $countries = array_filter(array_column($rows, 'country', 'id'), 'is_string');
    $countryTimeZones = [];
    foreach (array_unique($countries) as $country) {
      $countryTimeZones[$country] = self::getTimeZoneForCountry($country);
    }
    $timeZones = [];
    foreach ($countries as $subscriberId => $country) {
      if ($countryTimeZones[$country] !== null) {
        $timeZones[(int)$subscriberId] = $countryTimeZones[$country];
      }
    }
    return $timeZones;
  }

  /**
   * Counts subscribed subscribers without their own time zone whose billing country gives one.
   */
  public function countSubscribers(): int {
    if (!$this->isAvailable()) {
      return 0;
    }
    $rows = $this->entityManager->getConnection()->executeQuery(
      "SELECT latest.country, COUNT(*) AS subscribers FROM (
        SELECT SUBSTRING_INDEX(
          GROUP_CONCAT(customer.country ORDER BY customer.date_last_active DESC, customer.customer_id DESC), ',', 1
        ) AS country {$this->getCustomersJoin()}
        WHERE s.status = :status AND s.deleted_at IS NULL AND s.time_zone IS NULL AND customer.country != ''
        GROUP BY s.id
      ) latest
      GROUP BY latest.country",
      ['status' => SubscriberEntity::STATUS_SUBSCRIBED]
    )->fetchAllAssociative();

    $count = 0;
    foreach (array_column($rows, 'subscribers', 'country') as $country => $subscribers) {
      if (self::getTimeZoneForCountry((string)$country) !== null && is_numeric($subscribers)) {
        $count += (int)$subscribers;
      }
    }
    return $count;
  }

  /**
   * Returns a time zone only when the whole country has the same local time for the next year.
   */
  public static function getTimeZoneForCountry(string $country): ?string {
    if (isset(self::OFFICIAL_TIME_ZONES[$country])) {
      return SubscriberEntity::sanitizeTimeZone(self::OFFICIAL_TIME_ZONES[$country]);
    }
    if (strlen($country) !== 2) {
      return null;
    }
    $from = time();
    $to = (int)strtotime('+1 year', $from);
    $identifiers = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $country);
    $localTimes = [];
    foreach ($identifiers as $identifier) {
      $transitions = (new \DateTimeZone($identifier))->getTransitions($from, $to) ?: [];
      $localTimes[serialize(array_map(function (array $transition): array {
        return [$transition['ts'], $transition['offset']];
      }, $transitions))] = true;
    }
    return count($localTimes) === 1 ? $identifiers[0] : null;
  }

  private function isAvailable(): bool {
    return $this->settings->isSettingEnabled('collect_subscriber_timezones.enabled')
      && $this->wooCommerceHelper->isWooCommerceActive();
  }

  private function getCustomersJoin(): string {
    global $wpdb;
    $subscribersTable = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $customersTable = $wpdb->prefix . 'wc_customer_lookup';
    // The collation goes on the subscriber's email, so the email index of the customers table stays usable
    $collation = $this->collationChecker->getCollateIfNeeded($customersTable, 'email', $subscribersTable, 'email');
    return "FROM {$subscribersTable} s JOIN {$customersTable} customer ON customer.email = s.email {$collation}";
  }
}
