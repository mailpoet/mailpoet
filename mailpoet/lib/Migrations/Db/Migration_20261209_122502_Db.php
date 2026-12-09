<?php declare(strict_types = 1);

namespace MailPoet\Migrations\Db;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Migrator\DbMigration;

class Migration_20261209_122502_Db extends DbMigration {
  public function run(): void {
    $subscribersTable = $this->getTableName(SubscriberEntity::class);

    // Remembers that a subscriber unsubscribed from every list they were on, so the
    // "all subscribers" audience still leaves them out after those list rows are deleted.
    // Maintained by SegmentsCountRecalculator; existing values come from its sweep
    // (scheduled by Migration_20261209_122503_App).
    if ($this->columnExists($subscribersTable, 'unsubscribed_from_all_lists')) {
      return;
    }
    $this->connection->executeStatement(
      "ALTER TABLE `{$subscribersTable}` ADD COLUMN `unsubscribed_from_all_lists` TINYINT(1) NOT NULL DEFAULT 0"
    );
  }
}
