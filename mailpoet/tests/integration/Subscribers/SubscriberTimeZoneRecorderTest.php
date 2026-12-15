<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

class SubscriberTimeZoneRecorderTest extends \MailPoetTest {
  private const PAGE = SubscriberEntity::TIME_ZONE_SOURCE_MANAGE_SUBSCRIPTION_PAGE;
  private const CONFIRMATION = SubscriberEntity::TIME_ZONE_SOURCE_CONFIRMATION_PAGE;
  private const CHECKOUT = SubscriberEntity::TIME_ZONE_SOURCE_WOOCOMMERCE_CHECKOUT;

  /**
   * @dataProvider dataForRecording
   */
  public function testItKeepsTheMoreReliableTimeZone(?int $currentConfidence, string $reported, string $source, ?string $expected): void {
    $subscriber = (new SubscriberFactory())->create();
    if ($currentConfidence !== null) {
      $subscriber->setTimeZone('Europe/Prague');
      $subscriber->setTimeZoneConfidence($currentConfidence);
      $this->entityManager->flush();
    }

    $this->diContainer->get(SubscriberTimeZoneRecorder::class)->record($subscriber, $reported, $source);

    $this->entityManager->refresh($subscriber);
    $this->assertSame($expected, $subscriber->getTimeZone());
  }

  public static function dataForRecording(): array {
    return [
      'a checkout fills a missing time zone' => [null, 'Asia/Tokyo', self::CHECKOUT, 'Asia/Tokyo'],
      'a checkout keeps the one from a form' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER, 'Asia/Tokyo', self::CHECKOUT, 'Europe/Prague'],
      'a page visit updates the one from a form' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER, 'Asia/Tokyo', self::PAGE, 'Asia/Tokyo'],
      'a Confirmation page visit keeps the one from a form' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER, 'Asia/Tokyo', self::CONFIRMATION, 'Europe/Prague'],
      'a Confirmation page visit replaces the one from checkout' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_CHECKOUT, 'Asia/Tokyo', self::CONFIRMATION, 'Asia/Tokyo'],
      'a page visit keeps the one set by an admin' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_MANUAL, 'Asia/Tokyo', self::PAGE, 'Europe/Prague'],
      'the zone faked by private browsers keeps the saved one' => [SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER, 'Atlantic/Reykjavik', self::PAGE, 'Europe/Prague'],
      'a visitor from Iceland' => [null, 'Atlantic/Reykjavik', self::PAGE, 'Atlantic/Reykjavik'],
      'UTC is ignored' => [null, 'UTC', self::PAGE, null],
    ];
  }

  public function testAPageVisitConfirmsTheTimeZoneFromCheckout(): void {
    $subscriber = (new SubscriberFactory())->create();
    $recorder = $this->diContainer->get(SubscriberTimeZoneRecorder::class);

    $recorder->record($subscriber, 'Atlantic/Reykjavik', self::CHECKOUT);
    $recorder->record($subscriber, 'Atlantic/Reykjavik', self::PAGE);

    $this->entityManager->refresh($subscriber);
    $this->assertSame(self::PAGE, $subscriber->getTimeZoneSource());
    $this->assertSame(SubscriberEntity::TIME_ZONE_CONFIDENCE_BROWSER, $subscriber->getTimeZoneConfidence());
  }

  public function testItRecordsNothingWhenCollectionIsOff(): void {
    $this->diContainer->get(SettingsController::class)->set('collect_subscriber_timezones.enabled', '');
    $subscriber = (new SubscriberFactory())->create();

    $this->diContainer->get(SubscriberTimeZoneRecorder::class)->record($subscriber, 'Asia/Tokyo', self::PAGE);

    $this->assertNull($subscriber->getTimeZone());
  }
}
