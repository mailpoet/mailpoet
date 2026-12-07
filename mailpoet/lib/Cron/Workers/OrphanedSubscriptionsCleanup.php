<?php declare(strict_types = 1);

namespace MailPoet\Cron\Workers;

use MailPoet\Doctrine\WPDB\Connection;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Util\DataInconsistency\DataInconsistencyRepository;

/**
 * One-time cleanup of list memberships whose subscriber or list no longer exists.
 * Older delete paths left them behind, and the list counts include them. It saves
 * its position after each batch, so a run cut short by the time limit continues
 * where it stopped.
 */
class OrphanedSubscriptionsCleanup extends SimpleWorker {
  const TASK_TYPE = 'orphaned_subscriptions_cleanup';
  const AUTOMATIC_SCHEDULING = false;
  const SUPPORT_MULTIPLE_INSTANCES = false;

  private DataInconsistencyRepository $dataInconsistencyRepository;

  public function __construct(
    DataInconsistencyRepository $dataInconsistencyRepository
  ) {
    parent::__construct();
    $this->dataInconsistencyRepository = $dataInconsistencyRepository;
  }

  public function processTaskStrategy(ScheduledTaskEntity $task, $timer): bool {
    // The cleanup deletes with a join, which the SQLite integration can't run.
    if (Connection::isSQLite()) {
      return true;
    }

    $meta = $task->getMeta() ?? [];
    $lastId = (int)($meta['last_id'] ?? 0);
    while (true) {
      $this->cronHelper->enforceExecutionLimit($timer);
      $batch = $this->dataInconsistencyRepository->cleanupOrphanedSubscriptionsBatch($lastId);
      if ($batch === null) {
        break;
      }
      $lastId = $batch['last_id'];
      $meta['last_id'] = $lastId;
      $task->setMeta($meta);
      $this->scheduledTasksRepository->persist($task);
      $this->scheduledTasksRepository->flush();
    }
    return true;
  }
}
