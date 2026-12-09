<?php declare(strict_types = 1);

namespace MailPoet\Migrations\App;

use MailPoet\Migrator\AppMigration;
use MailPoet\Subscribers\SegmentsCountRecalculator;

class Migration_20261209_122503_App extends AppMigration {
  public function run(): void {
    // Fill the new unsubscribed_from_all_lists column for existing subscribers.
    $this->container->get(SegmentsCountRecalculator::class)->scheduleBackgroundRecalculation();
  }
}
