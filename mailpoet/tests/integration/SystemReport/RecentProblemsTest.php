<?php declare(strict_types = 1);

namespace MailPoet\Test\SystemReport;

use MailPoet\SystemReport\RecentProblems;
use MailPoet\Test\DataFactories\Log;

class RecentProblemsTest extends \MailPoetTest {
  /** @var RecentProblems */
  private $recentProblems;

  /** @var string[] */
  private $createdActionIds = [];

  public function _before() {
    parent::_before();
    $this->recentProblems = $this->diContainer->get(RecentProblems::class);
  }

  public function testItReportsNoneWhenNothingFailed(): void {
    verify($this->recentProblems->getData())->equals([
      'Recent errors (last 7 days)' => 'None in the newest 10000 log rows',
      'Failed background tasks (last 7 days)' => 'None',
    ]);
  }

  public function testItListsRecentErrorsOnOneLineEach(): void {
    (new Log())->withName('sending')->withLevel(400)->withRawMessage("Sending failed for jane@example.com:\nHTTP 503")->create();

    $errors = $this->recentProblems->getData()['Recent errors (last 7 days)'];

    verify($errors)->stringContainsString('[sending] Sending failed for j***@e***.com: HTTP 503');
    verify(substr_count($errors, "\n"))->equals(1);
  }

  public function testItCountsFailedMailPoetActionsAndShowsTheLastFailure(): void {
    $this->createFailedAction('mailpoet/test-cron-hook', 'mailpoet-cron', 'Latest failure', time() - HOUR_IN_SECONDS);
    // created later, so it has the higher ID, but it failed earlier
    $this->createFailedAction('mailpoet/test-automation-hook', 'mailpoet-automation', 'Earlier failure', time() - DAY_IN_SECONDS);
    $this->createFailedAction('other-plugin/hook', 'other-plugin', 'Not ours', time());
    $this->createFailedAction('mailpoet/test-old-hook', 'mailpoet-cron', 'Too old', time() - 8 * DAY_IN_SECONDS);

    $failed = $this->recentProblems->getData()['Failed background tasks (last 7 days)'];

    verify($failed)->stringStartsWith('2 (last: mailpoet/test-cron-hook');
    verify($failed)->stringContainsString('Latest failure');
  }

  public function _after() {
    // Action Scheduler's tables aren't MailPoet's, so the test cleanup doesn't empty them
    foreach ($this->createdActionIds as $id) {
      \ActionScheduler_Store::instance()->delete_action($id);
    }
    $this->createdActionIds = [];
    parent::_after();
  }

  private function createFailedAction(string $hook, string $group, string $message, int $failedAt): void {
    // Scheduled ahead so the test runner doesn't pick the action up.
    $id = (string)as_schedule_single_action(time() + HOUR_IN_SECONDS, $hook, [], $group);
    $this->createdActionIds[] = $id;
    \ActionScheduler_Store::instance()->mark_failure($id);
    \ActionScheduler_Logger::instance()->log($id, $message);
    global $wpdb;
    $wpdb->update($wpdb->prefix . 'actionscheduler_actions', ['last_attempt_gmt' => gmdate('Y-m-d H:i:s', $failedAt)], ['action_id' => $id]);
  }
}
