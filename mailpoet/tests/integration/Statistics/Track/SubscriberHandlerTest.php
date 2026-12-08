<?php declare(strict_types = 1);

namespace MailPoet\Statistics\Track;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoet\WP\Functions as WPFunctions;
use PHPUnit\Framework\MockObject\MockObject;

class SubscriberHandlerTest extends \MailPoetTest {
  /** @var SubscriberCookie & MockObject */
  private $subscriberCookie;

  /** @var SubscriberHandler */
  private $subscriberHandler;

  public function _before() {
    parent::_before();
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_FULL);
    $this->subscriberCookie = $this->createMock(SubscriberCookie::class);
    $this->subscriberHandler = new SubscriberHandler(
      $this->subscriberCookie,
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(WPFunctions::class)
    );
  }

  public function testItSetsCookieForSubscribedSubscriber(): void {
    $subscriber = $this->createSubscriber(SubscriberEntity::STATUS_SUBSCRIBED);
    $this->subscriberCookie->expects($this->once())->method('setSubscriberId')->with($subscriber->getId());
    $this->subscriberCookie->expects($this->never())->method('unsetSubscriberId');
    $this->subscriberHandler->identifyByEmail($subscriber->getEmail());
  }

  public function testItSetsCookieForInactiveSubscriber(): void {
    $subscriber = $this->createSubscriber(SubscriberEntity::STATUS_INACTIVE);
    $this->subscriberCookie->expects($this->once())->method('setSubscriberId')->with($subscriber->getId());
    $this->subscriberHandler->identifyByEmail($subscriber->getEmail());
  }

  public function testItDoesNotSetCookieForUnconfirmedSubscriber(): void {
    $subscriber = $this->createSubscriber(SubscriberEntity::STATUS_UNCONFIRMED);
    $this->subscriberCookie->expects($this->never())->method('setSubscriberId');
    $this->subscriberCookie->expects($this->once())->method('unsetSubscriberId');
    $this->subscriberHandler->identifyByEmail($subscriber->getEmail());
  }

  private function createSubscriber(string $status): SubscriberEntity {
    return (new Subscriber())->withStatus($status)->create();
  }
}
