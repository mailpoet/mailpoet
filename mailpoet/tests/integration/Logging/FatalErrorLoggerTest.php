<?php declare(strict_types = 1);

namespace MailPoet\Test\Logging;

use MailPoet\Config\Env;
use MailPoet\Entities\LogEntity;
use MailPoet\Logging\FatalErrorLogger;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Settings\SettingsController;

class FatalErrorLoggerTest extends \MailPoetTest {
  /** @var FatalErrorLogger */
  private $fatalErrorLogger;

  /** @var LogRepository */
  private $logRepository;

  public function _before() {
    parent::_before();
    $this->fatalErrorLogger = $this->diContainer->get(FatalErrorLogger::class);
    $this->logRepository = $this->diContainer->get(LogRepository::class);
    $this->deleteRepeatGuards();
  }

  public function _after() {
    $this->deleteRepeatGuards();
    parent::_after();
  }

  public function testItLogsAFatalErrorInMailPoetOnce(): void {
    $error = [
      'type' => E_ERROR,
      'message' => 'Allowed memory size exhausted',
      'file' => Env::$path . '/lib/Cron/Daemon.php',
      'line' => 42,
    ];

    $this->fatalErrorLogger->logFatalError($error);
    $this->fatalErrorLogger->logFatalError($error);

    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $log = reset($logs);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getLevel())->equals(400);
    verify($log->getRawMessage())->equals('PHP fatal error: Allowed memory size exhausted in ' . Env::$path . '/lib/Cron/Daemon.php:42');
  }

  public function testItLogsAFatalErrorThatRepeatsAfterLoggingIsTurnedOn(): void {
    $error = [
      'type' => E_ERROR,
      'message' => 'Allowed memory size exhausted',
      'file' => Env::$path . '/lib/Cron/Daemon.php',
      'line' => 42,
    ];
    $settings = $this->diContainer->get(SettingsController::class);
    $loggerFactory = $this->diContainer->get(LoggerFactory::class);
    $settings->set('logging', 'nothing');
    $loggerFactory->clearLoggerInstances();
    $this->fatalErrorLogger->logFatalError($error);

    $settings->set('logging', 'errors');
    $loggerFactory->clearLoggerInstances();
    $this->fatalErrorLogger->logFatalError($error);

    verify($this->logRepository->findAll())->arrayCount(1);
  }

  public function testItMatchesWindowsPaths(): void {
    $this->fatalErrorLogger->logFatalError([
      'type' => E_ERROR,
      'message' => 'Maximum execution time exceeded',
      'file' => str_replace('/', '\\', Env::$path) . '\\lib\\Cron\\Daemon.php',
      'line' => 7,
    ]);

    verify($this->logRepository->findAll())->arrayCount(1);
  }

  public function testItIgnoresOtherPluginsAndNonFatalErrors(): void {
    $this->fatalErrorLogger->logFatalError([
      'type' => E_ERROR,
      'message' => 'Call to undefined function',
      'file' => WP_PLUGIN_DIR . '/other-plugin/other-plugin.php',
      'line' => 1,
    ]);
    $this->fatalErrorLogger->logFatalError([
      'type' => E_ERROR,
      'message' => 'Call to undefined method',
      'file' => Env::$path . '-add-on/add-on.php',
      'line' => 1,
    ]);
    $this->fatalErrorLogger->logFatalError([
      'type' => E_WARNING,
      'message' => 'Undefined variable',
      'file' => Env::$path . '/lib/Cron/Daemon.php',
      'line' => 1,
    ]);

    verify($this->logRepository->findAll())->arrayCount(0);
  }

  /**
   * The once-an-hour guards are transients, and the test cleanup empties only MailPoet's tables.
   */
  private function deleteRepeatGuards(): void {
    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%transient%mailpoet\\_fatal\\_error\\_%'");
    wp_cache_flush();
  }
}
