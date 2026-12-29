<?php declare(strict_types = 1);

namespace MailPoet\Statistics\Track;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoet\Test\DataFactories\User;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use PHPUnit\Framework\MockObject\MockObject;

class SubscriberActivityTrackerTest extends \MailPoetTest {
  /** @var SubscriberActivityTracker */
  private $tracker;

  /** @var SubscriberCookie & MockObject */
  private $subscriberCookie;

  /** @var PageViewCookie & MockObject */
  private $pageViewCookie;

  /** @var WPFunctions */
  private $wp;

  /** @var int */
  private $backupUserId;

  public function _before() {
    parent::_before();
    $this->pageViewCookie = $this->createMock(PageViewCookie::class);
    $this->subscriberCookie = $this->createMock(SubscriberCookie::class);
    $this->wp = $this->diContainer->get(WPFunctions::class);
    $this->tracker = new SubscriberActivityTracker(
      $this->pageViewCookie,
      $this->subscriberCookie,
      $this->diContainer->get(SubscribersRepository::class),
      $this->wp,
      $this->diContainer->get(TrackingConfig::class)
    );
    $this->cleanUp();
    $this->backupUserId = $this->wp->getCurrentUserId();
  }

  public function testItUpdatesPageViewCookieAndSubscriberEngagement() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    wp_set_current_user(0);
    $subscriber = $this->createSubscriber();
    $oldEngagementTime = Carbon::now()->subMinutes(2);
    $subscriber->setLastEngagementAt($oldEngagementTime);
    $this->entityManager->flush();
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 180; // 3 minutes ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber($subscriber);
    $this->pageViewCookie
      ->expects($this->once())
      ->method('setPageViewTimestamp');
    $result = $this->tracker->trackActivity();
    verify($result)->true();
    $this->entityManager->refresh($subscriber);
    verify($subscriber->getLastEngagementAt())->greaterThan($oldEngagementTime);
  }

  public function testItFiresActionWhenActivityIsTracked() {
    $callbackSubscriber = null;
    $callback = function (SubscriberEntity $subscriberEntity) use (&$callbackSubscriber) {
      $callbackSubscriber = $subscriberEntity;
    };
    $this->tracker->registerCallback('mailpoet_test', $callback);
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    wp_set_current_user(0);
    $subscriber = $this->createSubscriber();
    $oldEngagementTime = Carbon::now()->subMinutes(2);
    $subscriber->setLastEngagementAt($oldEngagementTime);
    $this->entityManager->flush();
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 180; // 3 minutes ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber($subscriber);
    $this->pageViewCookie
      ->expects($this->once())
      ->method('setPageViewTimestamp');
    $result = $this->tracker->trackActivity();
    verify($result)->true();
    $this->assertInstanceOf(SubscriberEntity::class, $callbackSubscriber);
  }

  public function testItUpdatesPageViewCookieAndSubscriberEngagementForWpUser() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    $wpUserEmail = 'pageview_track_user@test.com';
    $this->tester->deleteWordPressUser($wpUserEmail);
    $user = (new User())->createUser('tracking_enabled', 'editor', $wpUserEmail);
    wp_set_current_user($user->ID);
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 180; // 3 minutes ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber(null);
    $this->pageViewCookie
      ->expects($this->once())
      ->method('setPageViewTimestamp');
    $result = $this->tracker->trackActivity();
    verify($result)->true();
    $subscriber = $this->entityManager->getRepository(SubscriberEntity::class)->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getLastEngagementAt())->greaterThan(Carbon::now()->subMinute());
    verify($subscriber->getLastEngagementAt())->lessThan(Carbon::now()->addMinute());
    verify($subscriber->getLastPageViewAt())->greaterThan(Carbon::now()->subMinute());
    verify($subscriber->getLastPageViewAt())->lessThan(Carbon::now()->addMinute());
  }

  /**
   * @group woo
   */
  public function testItDoesntTrackGuestKnownOnlyByCheckoutEmail() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    wp_set_current_user(0);
    $subscriber = $this->createSubscriber();
    $oldEngagementTime = Carbon::now()->subDays(30)->millisecond(0);
    $subscriber->setLastEngagementAt($oldEngagementTime);
    $this->entityManager->flush();
    WC()->initialize_session();
    WC()->session->set('customer', ['email' => $subscriber->getEmail()]);
    $this->setPageViewCookieTimestamp(null);
    $this->setSubscriberCookieSubscriber(null);
    $this->pageViewCookie
      ->expects($this->never())
      ->method('setPageViewTimestamp');
    $trackedSubscribers = [];
    $this->tracker->registerCallback('mailpoet_test', function (SubscriberEntity $subscriber) use (&$trackedSubscribers) {
      $trackedSubscribers[] = $subscriber;
    });

    try {
      $result = $this->tracker->trackActivity();
    } finally {
      WC()->session->set('customer', null);
    }

    verify($result)->false();
    verify($trackedSubscribers)->empty();
    $this->entityManager->refresh($subscriber);
    verify($subscriber->getLastEngagementAt())->equals($oldEngagementTime);
    verify($subscriber->getLastPageViewAt())->null();
  }

  public function testItSkipsTrackingWhenTrackingConsentColumnIsMissing() {
    // Reproduce the plugin-update window: SubscriberEntity maps tracking_consent, but the
    // migration that adds it has not run yet on this request. The read in getSubscriber()
    // must degrade to "skip tracking" rather than throw, which would abort
    // Initializer::initialize() and take the whole mailpoet/v1 REST namespace down.
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $wpUserEmail = 'tracking_consent_missing@test.com';
    $this->tester->deleteWordPressUser($wpUserEmail);
    $user = (new User())->createUser('consent_missing', 'editor', $wpUserEmail);
    wp_set_current_user($user->ID);
    $this->setPageViewCookieTimestamp(null);
    $this->setSubscriberCookieSubscriber(null);

    $table = $this->entityManager->getClassMetadata(SubscriberEntity::class)->getTableName();
    $connection = $this->entityManager->getConnection();
    $dropped = false;
    try {
      $connection->executeStatement("ALTER TABLE `{$table}` DROP COLUMN `tracking_consent`");
      $dropped = true;

      // Must not throw an uncaught QueryException; the guard returns null and trackActivity bails.
      $result = $this->tracker->trackActivity();
      verify($result)->false();
    } finally {
      if ($dropped) {
        $connection->executeStatement("ALTER TABLE `{$table}` ADD COLUMN `tracking_consent` VARCHAR(20) NOT NULL DEFAULT 'unknown'");
      }
    }
  }

  public function testItUpdatesSubscriberEngagementForWpUserEvenWithDisabledCookieTracking() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $wpUserEmail = 'pageview_track_user@test.com';
    $this->tester->deleteWordPressUser($wpUserEmail);
    $user = (new User())->createUser('no_tracking', 'editor', $wpUserEmail);
    wp_set_current_user($user->ID);
    $subscriber = $this->entityManager->getRepository(SubscriberEntity::class)->findOneBy(['wpUserId' => $user->ID]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setLastEngagementAt(Carbon::now()->subMonth());
    $this->entityManager->flush();
    $this->setPageViewCookieTimestamp(null);
    $this->setSubscriberCookieSubscriber(null);
    $result = $this->tracker->trackActivity();
    verify($result)->true();
    $this->entityManager->refresh($subscriber);
    verify($subscriber->getLastEngagementAt())->greaterThan(Carbon::now()->subMinute());
    verify($subscriber->getLastEngagementAt())->lessThan(Carbon::now()->addMinute());
  }

  public function testItDoesntTrackWhenCookieTrackingIsDisabledAndThereInNoWPUser() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    wp_set_current_user(0);
    $result = $this->tracker->trackActivity();
    $subscriber = $this->createSubscriber();
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 180; // 3 minutes ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber($subscriber);
    verify($result)->false();
  }

  public function testItDoesntTrackWhenCalledWithinAMinute() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    $result = $this->tracker->trackActivity();
    $subscriber = $this->createSubscriber();
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 50; // 50 seconds  ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber($subscriber);
    verify($result)->false();
  }

  public function testItDoesntTrackWhenCantDetermineSubscriber() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    $result = $this->tracker->trackActivity();
    $oldPageViewTimestamp = $this->wp->currentTime('timestamp', true) - 180; // 3 minutes  ago
    $this->setPageViewCookieTimestamp($oldPageViewTimestamp);
    $this->setSubscriberCookieSubscriber(null);
    verify($result)->false();
  }

  private function createSubscriber(): SubscriberEntity {
    return (new Subscriber())->create();
  }

  private function setPageViewCookieTimestamp(?int $timestamp) {
    $this->pageViewCookie
      ->method('getPageViewTimestamp')
      ->willReturn($timestamp);
  }

  private function setSubscriberCookieSubscriber(?SubscriberEntity $subscriberEntity) {
    $this->subscriberCookie
      ->method('getSubscriberId')
      ->willReturn($subscriberEntity ? $subscriberEntity->getId() : null);
  }

  private function cleanUp() {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    $user = $this->wp->getUserBy('email', 'editoruser@test.com');
    if ($user) {
      wp_delete_user($user->ID);
    }
  }

  public function _after() {
    parent::_after();
    $this->cleanUp();
    wp_set_current_user($this->backupUserId);
  }
}
