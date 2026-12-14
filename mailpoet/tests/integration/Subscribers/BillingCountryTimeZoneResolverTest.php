<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

/**
 * @group woo
 */
class BillingCountryTimeZoneResolverTest extends \MailPoetTest {
  private BillingCountryTimeZoneResolver $resolver;

  public function _before() {
    parent::_before();
    $this->resolver = $this->diContainer->get(BillingCountryTimeZoneResolver::class);
    $this->truncateCustomers();
  }

  public function _after() {
    parent::_after();
    $this->truncateCustomers();
  }

  public function testItUsesTheCountryOfTheMostRecentlyActiveCustomer(): void {
    $moved = $this->createSubscriber('moved@example.com');
    $movedToUs = $this->createSubscriber('moved-to-us@example.com');
    $withoutOrder = $this->createSubscriber('no-order@example.com');
    $this->createCustomer('moved@example.com', 'JP', '2026-06-01 10:00:00');
    $this->createCustomer('moved@example.com', 'CZ', '2025-01-01 10:00:00');
    $this->createCustomer('moved-to-us@example.com', 'US', '2026-06-01 10:00:00');
    $this->createCustomer('moved-to-us@example.com', 'CZ', '2025-01-01 10:00:00');

    $timeZones = $this->resolver->getTimeZones([
      (int)$moved->getId(),
      (int)$movedToUs->getId(),
      (int)$withoutOrder->getId(),
    ]);

    $this->assertSame([(int)$moved->getId() => 'Asia/Tokyo'], $timeZones);
  }

  public function testItCountsSubscribedCustomersWithoutTheirOwnTimeZone(): void {
    $this->createSubscriber('counted@example.com');
    $this->createSubscriber('unsubscribed@example.com', SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->createSubscriber('us@example.com');
    $this->createSubscriber('moved@example.com');
    $this->createSubscriber('moved-to-us@example.com');
    (new SubscriberFactory())->withEmail('known@example.com')->withTimeZone('Europe/Prague')->create();
    $this->createCustomer('counted@example.com', 'CZ');
    $this->createCustomer('unsubscribed@example.com', 'CZ');
    $this->createCustomer('us@example.com', 'US');
    $this->createCustomer('moved@example.com', 'JP', '2026-06-01 10:00:00');
    $this->createCustomer('moved@example.com', 'CZ', '2025-01-01 10:00:00');
    $this->createCustomer('moved-to-us@example.com', 'US', '2026-06-01 10:00:00');
    $this->createCustomer('moved-to-us@example.com', 'CZ', '2025-01-01 10:00:00');
    $this->createCustomer('known@example.com', 'CZ');

    $this->assertSame(2, $this->resolver->countSubscribers());
  }

  public function testItDoesNotUseTheCountryWhenCollectionIsOff(): void {
    $this->diContainer->get(SettingsController::class)->set('collect_subscriber_timezones.enabled', '');
    $subscriber = $this->createSubscriber('customer@example.com');
    $this->createCustomer('customer@example.com', 'CZ');

    $this->assertSame([], $this->resolver->getTimeZones([(int)$subscriber->getId()]));
  }

  private function createSubscriber(string $email, string $status = SubscriberEntity::STATUS_SUBSCRIBED): SubscriberEntity {
    return (new SubscriberFactory())->withEmail($email)->withStatus($status)->create();
  }

  private function createCustomer(string $email, string $country, string $lastActive = '2026-06-01 10:00:00'): void {
    global $wpdb;
    $this->entityManager->getConnection()->insert($wpdb->prefix . 'wc_customer_lookup', [
      'email' => $email,
      'country' => $country,
      'date_last_active' => $lastActive,
      'first_name' => '',
      'last_name' => '',
    ]);
  }

  private function truncateCustomers(): void {
    global $wpdb;
    $this->entityManager->getConnection()->executeStatement("TRUNCATE {$wpdb->prefix}wc_customer_lookup");
  }
}
