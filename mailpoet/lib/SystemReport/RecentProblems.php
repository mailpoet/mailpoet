<?php declare(strict_types = 1);

namespace MailPoet\SystemReport;

use MailPoet\Automation\Engine\Control\ActionScheduler as AutomationActionScheduler;
use MailPoet\Cron\ActionScheduler\ActionScheduler as CronActionScheduler;
use MailPoet\Logging\LogRepository;
use MailPoet\Util\Helpers;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

/**
 * Failures from the last days, for System Info. Support gets System Info with most
 * tickets, but not the log, and the sending status only shows the current error.
 */
class RecentProblems {
  private const DAYS = 7;
  private const MAX_ERRORS = 5;
  private const MAX_MESSAGE_LENGTH = 300;

  /** @var LogRepository */
  private $logRepository;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    LogRepository $logRepository,
    WPFunctions $wp
  ) {
    $this->logRepository = $logRepository;
    $this->wp = $wp;
  }

  /** @return array<string, string> */
  public function getData(): array {
    return [
      'Recent errors (last 7 days)' => $this->getRecentErrors(),
      'Failed background tasks (last 7 days)' => $this->getFailedActions(),
    ];
  }

  private function getRecentErrors(): string {
    $errors = $this->logRepository->getRecentErrors(Carbon::now()->subDays(self::DAYS), self::MAX_ERRORS);
    if (!$errors) {
      return sprintf('None in the newest %d log rows', LogRepository::RECENT_ERRORS_SEARCHED_ROWS);
    }
    $lines = array_map(function (array $error): string {
      $date = new \DateTimeImmutable($error['created_at'], new \DateTimeZone('UTC'));
      return sprintf('%s [%s] %s', $this->formatDate($date), $error['name'] ?? '', $this->shorten($error['message'] ?? ''));
    }, $errors);
    return "\n- " . implode("\n- ", $lines);
  }

  private function getFailedActions(): string {
    if (!class_exists(\ActionScheduler_Store::class)) {
      return 'Unknown';
    }
    $store = \ActionScheduler_Store::instance();
    $count = 0;
    $lastId = null;
    $lastFailedAt = null;
    foreach ([CronActionScheduler::GROUP_ID, AutomationActionScheduler::GROUP_ID] as $group) {
      $query = [
        'group' => $group,
        'status' => \ActionScheduler_Store::STATUS_FAILED,
        // "modified" is the time of the last attempt, so the time it failed
        'modified' => Carbon::now()->subDays(self::DAYS),
        'modified_compare' => '>=',
      ];
      $count += (int)$store->query_actions($query, 'count');
      $ids = $store->query_actions($query + ['per_page' => 1, 'orderby' => 'modified', 'order' => 'DESC']);
      if (!isset($ids[0])) {
        continue;
      }
      // for a failed action, this is when it last ran
      $failedAt = $store->get_date((string)$ids[0]);
      if ($lastFailedAt === null || $failedAt > $lastFailedAt) {
        $lastId = (string)$ids[0];
        $lastFailedAt = $failedAt;
      }
    }
    if (!$count || $lastId === null || $lastFailedAt === null) {
      return 'None';
    }

    $logs = \ActionScheduler_Logger::instance()->get_logs($lastId);
    $lastLog = end($logs);
    return sprintf(
      '%d (last: %s, %s: %s)',
      $count,
      $store->fetch_action($lastId)->get_hook(),
      $this->formatDate($lastFailedAt),
      $lastLog ? $this->shorten($lastLog->get_message()) : 'no message'
    );
  }

  private function formatDate(\DateTimeInterface $date): string {
    return (new \DateTimeImmutable('@' . $date->getTimestamp()))
      ->setTimezone($this->wp->wpTimezone())
      ->format('Y-m-d H:i:s');
  }

  private function shorten(string $message): string {
    $message = trim(str_replace(["\r\n", "\n", "\r", "\t"], ' ', Helpers::maskEmailsInText($message)));
    return mb_strlen($message) > self::MAX_MESSAGE_LENGTH ? mb_substr($message, 0, self::MAX_MESSAGE_LENGTH) . '…' : $message;
  }
}
