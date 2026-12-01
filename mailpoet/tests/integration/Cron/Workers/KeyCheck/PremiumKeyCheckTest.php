<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron\Workers\KeyCheck;

use Codeception\Util\Stub;
use MailPoet\Cron\CronWorkerScheduler;
use MailPoet\Cron\Workers\KeyCheck\PremiumKeyCheck;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoetVendor\Carbon\Carbon;
use PHPUnit\Framework\MockObject\MockObject;

class PremiumKeyCheckTest extends \MailPoetTest {
  public $worker;
  public $premiumKey;

  /** @var SettingsController */
  private $settings;

  public function _before() {
    parent::_before();
    $this->settings = SettingsController::getInstance();
    $this->premiumKey = '123457890abcdef'; // test fixture, gitleaks:allow
    $cronWorkerScheduler = $this->diContainer->get(CronWorkerScheduler::class);
    $this->worker = new PremiumKeyCheck($this->settings, $cronWorkerScheduler);
  }

  public function testItRequiresPremiumKeyToBeSpecified() {
    verify($this->worker->checkProcessingRequirements())->false();
    $this->fillPremiumKey();
    verify($this->worker->checkProcessingRequirements())->true();
  }

  public function testItChecksPremiumKey() {
    $response = ['code' => Bridge::KEY_VALID];
    /** @var MockObject $bridge */
    $bridge = Stub::make(
      new Bridge,
      [
        'checkPremiumKey' => $response,
        'storePremiumKeyAndState' => null,
      ],
      $this
    );
    $this->worker->bridge = $bridge;
    $this->worker->bridge->expects($this->once())
      ->method('checkPremiumKey')
      ->with($this->equalTo($this->premiumKey));
    $this->worker->bridge->expects($this->once())
      ->method('storePremiumKeyAndState')
      ->with(
        $this->equalTo($this->premiumKey),
        $this->equalTo($response)
      );
    $this->fillPremiumKey();
    verify($this->worker->checkKey())->equals($response);
  }

  /**
   * @dataProvider expiringKeyNextRunProvider
   */
  public function testItChecksAnExpiringKeyAnHourAfterItsEndDate(string $expireAt, string $expectedNextRun) {
    // Midday, so the expected time stays before the daily check, which runs tomorrow between 00:00 and 06:00
    Carbon::setTestNow(Carbon::now()->setTime(12, 0));
    $this->settings->set(Bridge::PREMIUM_KEY_STATE_SETTING_NAME, [
      'state' => Bridge::KEY_EXPIRING,
      'data' => ['expire_at' => Carbon::parse($expireAt)->toIso8601String()],
    ]);
    $nextRunDate = $this->worker->getNextRunDate();
    $expected = Carbon::parse($expectedNextRun);
    verify($nextRunDate->getTimestamp())->greaterThanOrEqual($expected->getTimestamp() - 5);
    verify($nextRunDate->getTimestamp())->lessThanOrEqual($expected->getTimestamp() + 5);
  }

  public static function expiringKeyNextRunProvider(): array {
    return [
      'plan ends in 2 hours: check an hour after it ends' => ['+2 hours', '+3 hours'],
      'end date has passed: check every hour' => ['-3 days', '+1 hour'],
    ];
  }

  public function testItKeepsTheDailyCheckWhenTheEndDateIsAfterIt() {
    Carbon::setTestNow(Carbon::now()->setTime(12, 0));
    $this->settings->set(Bridge::PREMIUM_KEY_STATE_SETTING_NAME, [
      'state' => Bridge::KEY_EXPIRING,
      'data' => ['expire_at' => Carbon::now()->addDays(20)->toIso8601String()],
    ]);
    $nextRunDate = $this->worker->getNextRunDate();
    verify($nextRunDate)->greaterThanOrEqual(Carbon::now()->startOfDay()->addDay());
    verify($nextRunDate)->lessThan(Carbon::now()->startOfDay()->addDay()->addHours(6));
  }

  private function fillPremiumKey() {
    $this->settings->set(
      Bridge::PREMIUM_KEY_SETTING_NAME,
      $this->premiumKey
    );
  }
}
