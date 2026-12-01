<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron\Workers\KeyCheck;

use Codeception\Stub;
use MailPoet\Config\ServicesChecker;
use MailPoet\Cron\CronWorkerScheduler;
use MailPoet\Cron\Workers\KeyCheck\SendingServiceKeyCheck;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MailerLog;
use MailPoet\Services\Bridge;
use MailPoet\Services\Bridge\API;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Settings as SettingsFactory;
use MailPoetVendor\Carbon\Carbon;
use PHPUnit\Framework\MockObject\MockObject;

class SendingServiceKeyCheckTest extends \MailPoetTest {
  public $worker;
  public $mssKey;

  public function _before() {
    parent::_before();
    $this->mssKey = 'some_key';
    $this->worker = new SendingServiceKeyCheck(
      $this->diContainer->get(SettingsController::class),
      $this->diContainer->get(ServicesChecker::class),
      $this->diContainer->get(CronWorkerScheduler::class)
    );
  }

  public function testItRequiresMailPoetMethodToBeSetUp() {
    verify($this->worker->checkProcessingRequirements())->false();
    $this->setMailPoetSendingMethod();
    verify($this->worker->checkProcessingRequirements())->true();
  }

  public function testItRunsEveryHourWhenKeyPendingApproval() {
    // normally next run is scheduled at the next day in first six hours
    $nextRun = $this->worker->getNextRunDate();
    $nextDay = Carbon::now()->startOfDay()->addDay()->addHours(6);
    verify($nextRun->format('Y-m-d'))->equals($nextDay->format('Y-m-d'));
    verify($nextRun)->lessThan($nextDay);

    // when pending key approval, next run is scheduled in an hour
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET]);
    $settings->set(Bridge::API_KEY_SETTING_NAME, 'key');
    $settings->set(Bridge::API_KEY_STATE_SETTING_NAME, [
      'state' => Bridge::KEY_VALID,
      'data' => ['is_approved' => false],
    ]);

    $nextRunDate = $this->worker->getNextRunDate();
    verify($nextRunDate)->greaterThan(Carbon::now()->addMinutes(55));
    verify($nextRunDate)->lessThan(Carbon::now()->addMinutes(65));
  }

  public function testItChecksEveryHourWhenTheSendingPlanEndDateHasPassed() {
    Carbon::setTestNow(Carbon::now()->setTime(12, 0));
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET]);
    $settings->set(Bridge::API_KEY_SETTING_NAME, 'key');
    $settings->set(Bridge::API_KEY_STATE_SETTING_NAME, [
      'state' => Bridge::KEY_EXPIRING,
      'data' => ['expire_at' => Carbon::now()->subDays(3)->toIso8601String(), 'is_approved' => true],
    ]);

    $nextRunDate = $this->worker->getNextRunDate();
    verify($nextRunDate)->greaterThan(Carbon::now()->addMinutes(55));
    verify($nextRunDate)->lessThan(Carbon::now()->addMinutes(65));
  }

  public function testItResumesSendingWhenKeyApproved() {
    $this->setMailPoetSendingMethod();
    $this->storeMssKeyState(['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]]);
    (new SettingsFactory())->withSendingError('pending approval', MailerError::OPERATION_PENDING_APPROVAL);
    verify(MailerLog::isSendingPaused())->true();

    $this->worker->bridge = $this->createBridgeReturning(['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => true]]);
    $this->worker->checkKey();
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItResumesSendingPausedForPendingApprovalWhenStoredKeyStateIsAlreadyApproved() {
    $this->setMailPoetSendingMethod();
    $this->storeMssKeyState(['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => true]]);
    (new SettingsFactory())->withSendingError('pending approval', MailerError::OPERATION_PENDING_APPROVAL);
    verify(MailerLog::isSendingPaused())->true();

    $this->worker->bridge = $this->createBridgeReturning(['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => true]]);
    $this->worker->checkKey();
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItResumesSendingPausedForPendingApprovalWhenKeyBecomesInvalid() {
    $this->setMailPoetSendingMethod();
    $this->storeMssKeyState(['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]]);
    (new SettingsFactory())->withSendingError('pending approval', MailerError::OPERATION_PENDING_APPROVAL);
    verify(MailerLog::isSendingPaused())->true();

    $this->worker->bridge = $this->createBridgeReturning(['state' => Bridge::KEY_INVALID]);
    $this->worker->checkKey();
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItChecksMSSKey() {
    $response = ['code' => Bridge::KEY_VALID];
    /** @var MockObject $bridge */
    $bridge = Stub::make(
      new Bridge,
      [
        'checkMSSKey' => $response,
        'storeMSSKeyAndState' => null,
      ],
      $this
    );
    $this->worker->bridge = $bridge;
    $this->worker->bridge->expects($this->once())
      ->method('checkMSSKey')
      ->with($this->equalTo($this->mssKey));
    $this->worker->bridge->expects($this->once())
      ->method('storeMSSKeyAndState')
      ->with(
        $this->equalTo($this->mssKey),
        $this->equalTo($response)
      );
    $this->setMailPoetSendingMethod();
    verify($this->worker->checkKey())->equals($response);
  }

  private function storeMssKeyState(array $state): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set(Bridge::API_KEY_SETTING_NAME, $this->mssKey);
    $settings->set(Bridge::API_KEY_STATE_SETTING_NAME, $state);
  }

  private function createBridgeReturning(array $state): Bridge {
    return $this->make(Bridge::class, [
      'settings' => $this->diContainer->get(SettingsController::class),
      'checkMSSKey' => $state,
      'getApi' => $this->makeEmpty(API::class),
    ]);
  }

  private function setMailPoetSendingMethod() {
    $settings = SettingsController::getInstance();
    $settings->set(
      Mailer::MAILER_CONFIG_SETTING_NAME,
      [
        'method' => 'MailPoet',
        'mailpoet_api_key' => $this->mssKey,
      ]
    );
  }
}
