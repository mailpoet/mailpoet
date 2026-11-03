<?php declare(strict_types = 1);

namespace MailPoet\Cron\Workers;

use Codeception\Stub\Expected;
use MailPoet\Analytics\Analytics;
use MailPoet\Analytics\TracksEventSender;
use MailPoet\Cron\CronHelper;
use MailPoet\Cron\CronWorkerRunner;
use MailPoet\Cron\CronWorkerScheduler;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoetVendor\Carbon\Carbon;

class TracksTest extends \MailPoetTest {
  /** @var SettingsController */
  private $settings;

  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;

  /** @var CronWorkerRunner */
  private $cronWorkerRunner;

  /** @var Tracks */
  private $worker;

  public function _before() {
    parent::_before();
    $this->settings = $this->diContainer->get(SettingsController::class);
    $this->scheduledTasksRepository = $this->diContainer->get(ScheduledTasksRepository::class);
    $this->cronWorkerRunner = new CronWorkerRunner(
      $this->diContainer->get(CronHelper::class),
      $this->diContainer->get(CronWorkerScheduler::class),
      $this->scheduledTasksRepository,
      $this->diContainer->get(LoggerFactory::class)
    );
    $this->worker = $this->diContainer->get(Tracks::class);
    $this->settings->set(Analytics::SETTINGS_LAST_SENT_TRACKS_KEY, Carbon::now()->subDays(30)->toDateTimeString());
  }

  public function testItRemovesDueTaskWithoutSchedulingAnotherWhileSharingIsOff(): void {
    $this->settings->set('analytics', ['enabled' => '']);
    (new ScheduledTaskFactory())->create(Tracks::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED, Carbon::now()->subMinute());

    $this->cronWorkerRunner->run($this->worker);
    $this->cronWorkerRunner->run($this->worker);

    verify($this->scheduledTasksRepository->findBy(['type' => Tracks::TASK_TYPE]))->empty();
  }

  public function testItSchedulesDueTaskWhenSharingIsOnAndDataIsOutdated(): void {
    $this->settings->set('analytics', ['enabled' => '1']);

    $this->cronWorkerRunner->run($this->worker);

    $tasks = $this->scheduledTasksRepository->findBy(['type' => Tracks::TASK_TYPE]);
    verify($tasks)->arrayCount(1);
    verify($tasks[0]->getStatus())->equals(ScheduledTaskEntity::STATUS_SCHEDULED);
    verify($tasks[0]->getScheduledAt())->lessThan(Carbon::now());
  }

  public function testItSendsTheUserProfileWithSnakeCaseKeys(): void {
    $analytics = $this->make(Analytics::class, [
      'getPublicId' => 'site-id',
      'getAnalyticsData' => ['Sending Method' => 'MailPoet', 'Plugin > WooCommerce' => true],
      'recordTracksDataSent' => Expected::once(),
    ]);
    $tracksEventSender = $this->createMock(TracksEventSender::class);
    $tracksEventSender->expects($this->once())
      ->method('sendAndWait')
      ->with('mailpoet_user_profile', ['sending_method' => 'MailPoet', 'plugin_woocommerce' => true])
      ->willReturn(true);

    verify((new Tracks($analytics, $tracksEventSender))->reportAnalyticsToTracks())->true();
  }

  public function testItDoesNotRecordAProfileThatTracksDidNotAccept(): void {
    $analytics = $this->make(Analytics::class, [
      'getPublicId' => 'site-id',
      'getAnalyticsData' => [],
      'recordTracksDataSent' => Expected::never(),
    ]);
    $tracksEventSender = $this->createMock(TracksEventSender::class);
    $tracksEventSender->method('sendAndWait')->willReturn(false);

    verify((new Tracks($analytics, $tracksEventSender))->reportAnalyticsToTracks())->false();
  }
}
