<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron;

use Codeception\Stub\Expected;
use MailPoet\Cron\CronHelper;
use MailPoet\Cron\CronWorkerRunner;
use MailPoet\Cron\Daemon;
use MailPoet\Cron\Workers\SimpleWorker;
use MailPoet\Cron\Workers\WorkersFactory;
use MailPoet\Entities\LogEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\SendingEnvironment;
use MailPoet\Mailer\SendingLimitReachedException;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WpFunctions;

class DaemonTest extends \MailPoetTest {
  /** @var SettingsController */
  private $settings;

  /** @var LogRepository */
  private $logRepository;

  /** @var WpFunctions */
  private $wp;

  public function _before() {
    parent::_before();
    $this->settings = SettingsController::getInstance();
    $this->logRepository = $this->diContainer->get(LogRepository::class);
    $this->wp = $this->diContainer->get(WpFunctions::class);
  }

  public function _after() {
    parent::_after();
    // drop logger instances cached with the DEBUG level enabled via the 'logging' setting in tests below
    $this->diContainer->get(LoggerFactory::class)->clearLoggerInstances();
  }

  public function testItCanRun() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, [
      'run' => null,
    ]);
    $data = [
      'token' => 123,
    ];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock(),
    ]);
    $daemon->run($data);
  }

  public function testItLogErrorFromWorker() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, [
      'run' => function () {
        throw new \Exception('Worker error!');
      },
    ]);
    $data = [
      'token' => 123,
    ];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock(),
    ]);
    $daemon->run($data);
    $log = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getMessage())->stringContainsString('Worker error!');
  }

  public function testItLogsSendingLimitReachedAsInfoAndNotAsError() {
    $this->settings->set('logging', 'everything');
    // loggers cache their handler's minimum level at creation, so drop instances created before the setting change
    $this->diContainer->get(LoggerFactory::class)->clearLoggerInstances();
    $message = 'Sending frequency limit has been reached.';
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, [
      'run' => function () use ($message) {
        throw new SendingLimitReachedException($message);
      },
    ]);
    $data = [
      'token' => 123,
    ];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock(),
    ]);
    $daemon->run($data);
    verify($this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]))->null();
    $infoLog = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 200]);
    $this->assertInstanceOf(LogEntity::class, $infoLog);
    verify($infoLog->getMessage())->stringContainsString($message);
    $daemonSetting = $this->settings->get(CronHelper::DAEMON_SETTING);
    verify($daemonSetting['last_error'] ?? null)->null();
  }

  public function testItLogsPausedSendingAsInfoAndNotAsError() {
    $this->settings->set('logging', 'everything');
    // loggers cache their handler's minimum level at creation, so drop instances created before the setting change
    $this->diContainer->get(LoggerFactory::class)->clearLoggerInstances();
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, [
      'run' => function () {
        MailerLog::pauseSending(MailerLog::getMailerLog());
        MailerLog::enforceExecutionRequirements();
      },
    ]);
    $data = [
      'token' => 123,
    ];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock(),
    ]);
    $daemon->run($data);
    verify($this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]))->null();
    $infoLog = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 200]);
    $this->assertInstanceOf(LogEntity::class, $infoLog);
    verify($infoLog->getMessage())->stringContainsString('Sending has been paused.');
  }

  public function testItTerminatesWhenExecutionLimitIsReached() {
    // Set execution limit to 0 to get limit exceeded exception
    $limitCallback = function () {
      return 0;
    };
    $this->wp->addFilter('mailpoet_cron_get_execution_limit', $limitCallback);
    $cronWorkerRunner = $this->diContainer->get(CronWorkerRunner::class);
    $data = [
      'token' => 123,
    ];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);

    // Factory should return only the first worker then we stop because of execution limit
    $factoryMock = $this->make(WorkersFactory::class, [
        'createStatsNotificationsWorker' => $this->createSimpleWorkerMock(),
        'createScheduleWorker' => function () {throw new \Exception('createScheduleWorker should not be called');
        },
    ]);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $factoryMock,
    ]);
    $daemon->run($data);
    $log = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]);
    verify($log)->null();
    $this->wp->removeFilter('mailpoet_cron_get_execution_limit', $limitCallback);
  }

  public function testItKeepsRunningWhenAWorkerCannotBeCreated() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, ['run' => null]);
    $data = ['token' => 123];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);

    // The queue worker is 3rd of 33. Every later worker must still run.
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock([
        'createQueueWorker' => function () {
          throw new \Exception('Unsupported Amazon SES region');
        },
      ]),
    ]);

    $daemon->run($data);

    $log = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getMessage())->stringContainsString('Unsupported Amazon SES region');
  }

  public function testItRecordsTheRunAsCompletedWhenAWorkerCannotBeCreated() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, ['run' => null]);
    $data = ['token' => 123];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock([
        'createQueueWorker' => function () {
          throw new \Exception('Unsupported Amazon SES region');
        },
      ]),
    ]);

    $daemon->run($data);

    $daemonData = $this->settings->get(CronHelper::DAEMON_SETTING);
    verify($daemonData['run_completed_at'])->notEmpty();
    verify($daemonData['last_error'][0]['worker'])->equals('createQueueWorker');
  }

  public function testItKeepsRunningWhenAWorkerConstructionThrowsAnError() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, ['run' => null]);
    $data = ['token' => 123];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);

    // A missing class or a type mismatch raises an Error, not an Exception.
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'workersFactory' => $this->createWorkersFactoryMock([
        'createQueueWorker' => function () {
          throw new \TypeError('Argument #1 must be of type SubscribersRepository, null given');
        },
      ]),
    ]);

    $daemon->run($data);

    $daemonData = $this->settings->get(CronHelper::DAEMON_SETTING);
    verify($daemonData['run_completed_at'])->notEmpty();
    verify($daemonData['last_error'][0]['worker'])->equals('createQueueWorker');
    $log = $this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getMessage())->stringContainsString('must be of type');
  }

  public function testItDoesNotBuildSendingWorkersWhenSendingIsPaused() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, ['run' => null]);
    $data = ['token' => 123];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'sendingEnvironment' => $this->createSendingEnvironment('staging'),
      'workersFactory' => $this->createWorkersFactoryMock([
        'createScheduleWorker' => Expected::never(),
        'createQueueWorker' => Expected::never(),
        'createStatsNotificationsWorker' => Expected::never(),
        'createStatsNotificationsWorkerForAutomatedEmails' => Expected::never(),
        'createBulkConfirmationEmailResendWorker' => Expected::never(),
        'createSubscriberLimitNotificationWorker' => Expected::never(),
        'createBounceWorker' => $this->createSimpleWorkerMock(),
      ]),
    ]);

    $daemon->run($data);

    verify($this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]))->null();
  }

  public function testItBuildsSendingWorkersWhenSendingIsAllowed() {
    $cronWorkerRunner = $this->make(CronWorkerRunner::class, ['run' => null]);
    $data = ['token' => 123];
    $this->settings->set(CronHelper::DAEMON_SETTING, $data);
    $this->diContainer->get(SendingEnvironment::class)->allowSending();
    $daemon = $this->getServiceWithOverrides(Daemon::class, [
      'cronWorkerRunner' => $cronWorkerRunner,
      'sendingEnvironment' => $this->createSendingEnvironment('staging'),
      'workersFactory' => $this->createWorkersFactoryMock($this->expectEveryGatedWorkerOnce()),
    ]);

    $daemon->run($data);

    verify($this->logRepository->findOneBy(['name' => 'cron', 'level' => 400]))->null();
  }

  public function testGatedWorkersMatchTheGatedTaskTypes() {
    verify(array_values(Daemon::GATED_WORKERS))->equalsCanonicalizing(SendingEnvironment::GATED_TASK_TYPES);
  }

  private function expectEveryGatedWorkerOnce(): array {
    $workers = [];
    foreach (array_keys(Daemon::GATED_WORKERS) as $factoryMethod) {
      $workers[$factoryMethod] = Expected::once($this->createSimpleWorkerMock());
    }
    return $workers;
  }

  private function createSendingEnvironment(string $environmentType): SendingEnvironment {
    return new SendingEnvironment(
      $this->settings,
      $this->make(WpFunctions::class, ['wpGetEnvironmentType' => $environmentType])
    );
  }

  private function createWorkersFactoryMock(array $workers = []) {
    return $this->make(WorkersFactory::class, $workers + [
      'createScheduleWorker' => $this->createSimpleWorkerMock(),
      'createQueueWorker' => $this->createSimpleWorkerMock(),
      'createStatsNotificationsWorker' => $this->createSimpleWorkerMock(),
      'createStatsNotificationsWorkerForAutomatedEmails' => $this->createSimpleWorkerMock(),
      'createSendingServiceKeyCheckWorker' => $this->createSimpleWorkerMock(),
      'createPremiumKeyCheckWorker' => $this->createSimpleWorkerMock(),
      'createSubscribersStatsReportWorker' => $this->createSimpleWorkerMock(),
      'createBounceWorker' => $this->createSimpleWorkerMock(),
      'createWooCommerceSyncWorker' => $this->createSimpleWorkerMock(),
      'createExportFilesCleanupWorker' => $this->createSimpleWorkerMock(),
      'createLogCleanupWorker' => $this->createSimpleWorkerMock(),
      'createSendingTaskSubscribersCleanupWorker' => $this->createSimpleWorkerMock(),
      'createBounceTaskSubscribersCleanupWorker' => $this->createSimpleWorkerMock(),
      'createSendingQueueBodyCleanupWorker' => $this->createSimpleWorkerMock(),
      'createInactiveSubscribersMaintenanceWorker' => $this->createSimpleWorkerMock(),
      'createUnconfirmedSubscribersCleanupWorker' => $this->createSimpleWorkerMock(),
      'createAuthorizedSendingEmailsCheckWorker' => $this->createSimpleWorkerMock(),
      'createWooCommercePastOrdersWorker' => $this->createSimpleWorkerMock(),
      'createUnsubscribeTokensWorker' => $this->createSimpleWorkerMock(),
      'createSubscriberLinkTokensWorker' => $this->createSimpleWorkerMock(),
      'createSubscribersEngagementScoreWorker' => $this->createSimpleWorkerMock(),
      'createSubscribersLastEngagementWorker' => $this->createSimpleWorkerMock(),
      'createSubscribersCountCacheRecalculationWorker' => $this->createSimpleWorkerMock(),
      'createReEngagementEmailsSchedulerWorker' => $this->createSimpleWorkerMock(),
      'createNewsletterTemplateThumbnailsWorker' => $this->createSimpleWorkerMock(),
      'createAbandonedCartWorker' => $this->createSimpleWorkerMock(),
      'createBackfillEngagementDataWorker' => $this->createSimpleWorkerMock(),
      'createSubscribersSegmentsCountSyncWorker' => $this->createSimpleWorkerMock(),
      'createOrphanedSubscriptionsCleanupWorker' => $this->createSimpleWorkerMock(),
      'createMixpanelWorker' => $this->createSimpleWorkerMock(),
      'createTracksWorker' => $this->createSimpleWorkerMock(),
      'createStatisticsExportWorker' => $this->createSimpleWorkerMock(),
      'createBulkConfirmationEmailResendWorker' => $this->createSimpleWorkerMock(),
      'createSubscriberLimitNotificationWorker' => $this->createSimpleWorkerMock(),
      ]);
  }

  private function createSimpleWorkerMock() {
    return $this->makeEmpty(SimpleWorker::class, [
      'process' => Expected::once(),
    ]);
  }
}
