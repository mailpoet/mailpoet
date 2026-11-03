<?php declare(strict_types = 1);

namespace MailPoet\Test\Mailer;

use MailPoet\Analytics\TracksEventSender;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MssSendingIssueTracker;
use PHPUnit\Framework\MockObject\MockObject;

class MssSendingIssueTrackerTest extends \MailPoetUnitTest {
  /** @var TracksEventSender & MockObject */
  private $tracksEventSender;

  public function _before() {
    parent::_before();
    $this->tracksEventSender = $this->createMock(TracksEventSender::class);
  }

  public function testItTracksAFallbackFromSuperSending(): void {
    $this->tracksEventSender->expects($this->once())
      ->method('send')
      ->with('mailpoet_mss_sending_issue', [
        'issue_type' => 'fallback',
        'mss_mode' => 'super_sending',
        'batch_size' => 100,
        'error_type' => 'template_mismatch',
      ]);

    (new MssSendingIssueTracker($this->tracksEventSender))->trackFallback(MssSendingIssueTracker::ERROR_TYPE_TEMPLATE_MISMATCH, 100);
  }

  public function testItTracksAPauseOfSuperSending(): void {
    $this->tracksEventSender->expects($this->once())
      ->method('send')
      ->with('mailpoet_mss_sending_issue', [
        'issue_type' => 'paused',
        'mss_mode' => 'super_sending',
        'batch_size' => 7,
        'error_type' => 'timeout',
      ]);

    (new MssSendingIssueTracker($this->tracksEventSender))->trackPause(MailerError::ERROR_TYPE_TIMEOUT, true, 7);
  }

  public function testItTracksAPauseOfRegularSendingWithoutAnErrorType(): void {
    $this->tracksEventSender->expects($this->once())
      ->method('send')
      ->with('mailpoet_mss_sending_issue', [
        'issue_type' => 'paused',
        'mss_mode' => 'regular',
        'batch_size' => 5,
      ]);

    (new MssSendingIssueTracker($this->tracksEventSender))->trackPause(null, false, 5);
  }
}
