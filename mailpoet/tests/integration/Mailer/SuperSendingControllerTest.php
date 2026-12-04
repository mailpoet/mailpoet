<?php declare(strict_types = 1);

namespace MailPoet\Mailer;

use MailPoet\Analytics\TracksEventSender;
use MailPoet\Settings\SettingsController;

class SuperSendingControllerTest extends \MailPoetTest {
  private SettingsController $settings;

  public function _before() {
    parent::_before();
    $this->settings = $this->diContainer->get(SettingsController::class);
  }

  public function testItTracksWhenTheUserTurnsSuperSendingOn(): void {
    $tracksEventSender = $this->createMock(TracksEventSender::class);
    $tracksEventSender->expects($this->once())
      ->method('send')
      ->with(SuperSendingController::TOGGLED_EVENT, ['enabled' => true, 'from_source' => SuperSendingController::SOURCE_DEFAULT]);

    $this->settings->set(SuperSendingController::SETTING_NAME . '.enabled', '1');
    $this->getController($tracksEventSender)->onSettingSaved(['enabled' => false, 'source' => SuperSendingController::SOURCE_DEFAULT]);
  }

  public function testItTracksWhenTheUserTurnsSuperSendingOff(): void {
    $tracksEventSender = $this->createMock(TracksEventSender::class);
    $tracksEventSender->expects($this->once())
      ->method('send')
      ->with(SuperSendingController::TOGGLED_EVENT, ['enabled' => false, 'from_source' => SuperSendingController::SOURCE_MANUAL]);

    $this->settings->set(SuperSendingController::SETTING_NAME . '.enabled', '');
    $this->getController($tracksEventSender)->onSettingSaved(['enabled' => '1', 'source' => SuperSendingController::SOURCE_MANUAL]);
  }

  public function testItDoesNotTrackASaveThatKeepsTheValue(): void {
    $tracksEventSender = $this->createMock(TracksEventSender::class);
    $tracksEventSender->expects($this->never())->method('send');

    $this->settings->set(SuperSendingController::SETTING_NAME . '.enabled', '1');
    $this->getController($tracksEventSender)->onSettingSaved(['enabled' => '1', 'source' => SuperSendingController::SOURCE_MANUAL]);
  }

  private function getController(TracksEventSender $tracksEventSender): SuperSendingController {
    return $this->getServiceWithOverrides(SuperSendingController::class, ['tracksEventSender' => $tracksEventSender]);
  }
}
