<?php declare(strict_types = 1);

namespace MailPoet\Migrations\App;

use MailPoet\Doctrine\WPDB\Connection;
use MailPoet\Migrator\AppMigration;
use MailPoet\Util\DataInconsistency\DataInconsistencyRepository;

/**
 * Some delete paths removed subscribers but kept their list memberships, and the
 * list counts include those memberships. This removes them so existing sites show
 * correct counts.
 */
class Migration_20261207_123159_App extends AppMigration {
  public function run(): void {
    // The cleanup deletes with a join, which the SQLite integration can't run.
    if (Connection::isSQLite()) {
      return;
    }
    $this->container->get(DataInconsistencyRepository::class)->cleanupOrphanedSubscriptions();
  }
}
