<?php declare(strict_types = 1);

namespace MailPoet\Migrations\App;

use MailPoet\Cron\Workers\SubscribersSegmentsCountSync;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;

//phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps
class Migration_20261209_122503_App_Test extends \MailPoetTest {
  public function testItSchedulesTheSweepThatFillsTheOptOutColumn(): void {
    (new Migration_20261209_122503_App($this->diContainer))->run();

    $task = $this->diContainer->get(ScheduledTasksRepository::class)
      ->findOneBy(['type' => SubscribersSegmentsCountSync::TASK_TYPE]);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
  }
}
