<?php declare(strict_types = 1);

namespace MailPoet\Mailer;

use MailPoet\Analytics\TracksEventSender;

/**
 * Reports to Tracks when MailPoet Sending Service sending changes state because of an error:
 * one event per change, not per failed request.
 */
class MssSendingIssueTracker {
  public const EVENT = 'mailpoet_mss_sending_issue';
  public const ISSUE_TYPE_FALLBACK = 'fallback';
  public const ISSUE_TYPE_PAUSED = 'paused';
  public const MSS_MODE_SUPER_SENDING = 'super_sending';
  public const MSS_MODE_REGULAR = 'regular';
  // The other error types are MailerError::ERROR_TYPE_*
  public const ERROR_TYPE_TEMPLATE_MISMATCH = 'template_mismatch';

  private TracksEventSender $tracksEventSender;

  public function __construct(
    TracksEventSender $tracksEventSender
  ) {
    $this->tracksEventSender = $tracksEventSender;
  }

  /**
   * A campaign switched from Super Sending to regular sending.
   */
  public function trackFallback(string $errorType, int $batchSize): void {
    $this->send(self::ISSUE_TYPE_FALLBACK, $errorType, true, $batchSize);
  }

  /**
   * All sending paused after the retry limit.
   */
  public function trackPause(?string $errorType, bool $isSuperSending, int $batchSize): void {
    $this->send(self::ISSUE_TYPE_PAUSED, $errorType, $isSuperSending, $batchSize);
  }

  private function send(string $issueType, ?string $errorType, bool $isSuperSending, int $batchSize): void {
    $properties = [
      'issue_type' => $issueType,
      'mss_mode' => $isSuperSending ? self::MSS_MODE_SUPER_SENDING : self::MSS_MODE_REGULAR,
      'batch_size' => $batchSize,
    ];
    if ($errorType !== null) {
      $properties['error_type'] = $errorType;
    }
    $this->tracksEventSender->send(self::EVENT, $properties);
  }
}
