<?php declare(strict_types = 1);

namespace MailPoet\Analytics;

use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;
use PHPUnit\Framework\MockObject\MockObject;

class TracksEventSenderTest extends \MailPoetUnitTest {
  /** @var WPFunctions & MockObject */
  private $wp;

  public function _before() {
    parent::_before();
    $this->wp = $this->createMock(WPFunctions::class);
  }

  public function testItSendsTheEventWithoutWaitingForTheResponse(): void {
    $this->wp->expects($this->once())
      ->method('wpRemotePost')
      ->with(
        'https://public-api.wordpress.com/rest/v1.1/tracks/record',
        $this->callback(function (array $args): bool {
          verify($args['blocking'])->false();
          verify($args['timeout'])->equals(1);
          verify(json_decode($args['body'], true))->equals([
            'commonProps' => [
              'public_id' => 'site-id',
              'mailpoet_free_version' => MAILPOET_VERSION,
              'mailpoet_premium_version' => 'N/A',
              'enabled' => true,
            ],
            'events' => [['_ut' => 'anon', '_ui' => 'site-id', '_en' => 'mailpoet_test_event']],
          ]);
          return true;
        })
      );

    $this->createSender('1', 'site-id')->send('mailpoet_test_event', ['enabled' => true, 'public_id' => 'other-id']);
  }

  public function testItSendsNothingWhenAnalyticsAreOff(): void {
    $this->wp->expects($this->never())->method('wpRemotePost');

    $sender = $this->createSender('', 'site-id');
    $sender->send('mailpoet_test_event');
    verify($sender->sendAndWait('mailpoet_test_event'))->false();
  }

  public function testItSendsNothingWithoutAPublicId(): void {
    $this->wp->expects($this->never())->method('wpRemotePost');

    $sender = $this->createSender('1', '');
    $sender->send('mailpoet_test_event');
    verify($sender->sendAndWait('mailpoet_test_event'))->false();
  }

  public function testItReportsWhetherTracksAcceptedTheEvent(): void {
    $this->wp->expects($this->exactly(2))
      ->method('wpRemotePost')
      ->with($this->anything(), $this->callback(function (array $args): bool {
        return $args['blocking'] === true && $args['timeout'] === 30;
      }))
      ->willReturn(['response' => []]);
    $this->wp->method('isWpError')->willReturn(false);
    $this->wp->method('wpRemoteRetrieveResponseCode')->willReturnOnConsecutiveCalls(200, 500);

    $sender = $this->createSender('1', 'site-id');
    verify($sender->sendAndWait('mailpoet_test_event'))->true();
    verify($sender->sendAndWait('mailpoet_test_event'))->false();
  }

  public function testItReportsAFailedRequest(): void {
    $this->wp->method('wpRemotePost')->willReturn(['error']);
    $this->wp->method('isWpError')->willReturn(true);

    verify($this->createSender('1', 'site-id')->sendAndWait('mailpoet_test_event'))->false();
  }

  private function createSender(string $analyticsEnabled, string $publicId): TracksEventSender {
    $settings = $this->createMock(SettingsController::class);
    $settings->method('get')->willReturnCallback(function (string $key) use ($analyticsEnabled, $publicId) {
      return ['analytics.enabled' => $analyticsEnabled, 'public_id' => $publicId][$key] ?? null;
    });
    return new TracksEventSender($settings, $this->wp);
  }
}
