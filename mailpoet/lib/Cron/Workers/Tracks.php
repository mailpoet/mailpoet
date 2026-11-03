<?php declare(strict_types = 1);

namespace MailPoet\Cron\Workers;

use MailPoet\Analytics\Analytics;
use MailPoet\Analytics\TracksEventSender;
use MailPoet\Entities\ScheduledTaskEntity;

class Tracks extends SimpleWorker {

  /** @var Analytics */
  private $analytics;

  /** @var TracksEventSender */
  private $tracksEventSender;

  const TASK_TYPE = 'tracks';

  public function __construct(
    Analytics $analytics,
    TracksEventSender $tracksEventSender
  ) {
    parent::__construct();
    $this->analytics = $analytics;
    $this->tracksEventSender = $tracksEventSender;
  }

  public function checkProcessingRequirements() {
    return $this->analytics->isEnabled();
  }

  public function processTaskStrategy(ScheduledTaskEntity $task, $timer) {
    return $this->maybeReportAnalyticsToTracks();
  }

  public function maybeReportAnalyticsToTracks(): bool {
    if (!$this->analytics->shouldSendToTracks()) {
      return true;
    }
    return $this->reportAnalyticsToTracks();
  }

  public function reportAnalyticsToTracks(): bool {
    $publicId = $this->analytics->getPublicId();

    if (strlen($publicId) < 1) {
      return true;
    }

    $data = $this->analytics->getAnalyticsData();

    // Analytics data keys are readable labels; Tracks property names must be snake_case.
    $success = $this->tracksEventSender->sendAndWait('mailpoet_user_profile', $this->convertKeysToSnakeCase($data));

    if ($success) {
      $this->analytics->recordTracksDataSent();
    }

    return $success;
  }

  private function convertKeysToSnakeCase(array $data): array {
    $converted = [];

    foreach ($data as $key => $value) {
      $snakeKey = $this->normalizeKeyToSnakeCase($key);
      $converted[$snakeKey] = $value;
    }

    return $converted;
  }

  private function normalizeKeyToSnakeCase(string $key): string {
    // Step 1: Convert to lowercase
    $key = strtolower($key);

    // Step 2: Remove quotes and apostrophes
    $key = str_replace(['\'', '"', '`'], '', $key);

    // Step 3: Replace dashes directly with underscores
    $key = str_replace(['-', '–', '.'], '_', $key);

    // Step 4: Replace other separators with spaces
    $key = preg_replace('/[_:>()<>\[\]{}|\\\\\/]+/', ' ', $key);

    // Step 5: Remove redundant spaces
    $key = preg_replace('/\s+/', ' ', trim((string)$key));

    // Step 6: Replace spaces with underscores
    $key = str_replace(' ', '_', (string)$key);

    return $key;
  }

  public function getNextRunDate() {
    return $this->analytics->getNextSendDateForTracks()->addMinutes(random_int(0, 59));
  }
}
