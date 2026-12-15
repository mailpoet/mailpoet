<?php declare(strict_types = 1);

namespace MailPoet\Logging;

use MailPoet\Config\Env;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Monolog\Logger;

/**
 * A PHP fatal error ends the request without an exception, so nothing reaches the log.
 * PHP still runs shutdown functions, so the error is logged from here. Only errors in
 * MailPoet's own files are logged; other plugins' errors are theirs to report.
 */
class FatalErrorLogger {
  private const FATAL_ERROR_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
  private const MEMORY_RESERVE_BYTES = 64 * 1024;
  // A fatal error that repeats on every request or cron run is logged once per hour.
  private const REPEAT_INTERVAL = HOUR_IN_SECONDS;

  /** @var string|null */
  private static $memoryReserve = null;

  /** @var LoggerFactory */
  private $loggerFactory;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    LoggerFactory $loggerFactory,
    WPFunctions $wp
  ) {
    $this->loggerFactory = $loggerFactory;
    $this->wp = $wp;
  }

  public function register(): void {
    if (self::$memoryReserve !== null) {
      return;
    }
    // After an out-of-memory error the process has no room left to write the log.
    self::$memoryReserve = str_repeat(' ', self::MEMORY_RESERVE_BYTES);
    register_shutdown_function([$this, 'logFatalError']);
  }

  /**
   * @param array{type: int, message: string, file: string, line: int}|null $error Defaults to the last PHP error.
   */
  public function logFatalError(?array $error = null): void {
    $error = $error ?? error_get_last();
    if (!$error || !in_array($error['type'], self::FATAL_ERROR_TYPES, true)) {
      return;
    }
    self::$memoryReserve = null;
    try {
      if (!$this->isMailPoetFile($error['file'])) {
        return;
      }
      $key = 'mailpoet_fatal_error_' . md5($error['message'] . $error['file'] . $error['line']);
      if ($this->wp->getTransient($key)) {
        return;
      }
      $logger = $this->loggerFactory->getLogger(LoggerFactory::TOPIC_PHP_ERRORS);
      // With logging off nothing is stored, so there is nothing to skip later either
      if (!$logger->isHandling(Logger::ERROR)) {
        return;
      }
      $logger->error(
        sprintf('PHP fatal error: %s in %s:%d', $error['message'], $error['file'], $error['line'])
      );
      // Only after the row is written, so a failed write doesn't hide the error for an hour
      $this->wp->setTransient($key, 1, self::REPEAT_INTERVAL);
    } catch (\Throwable $e) {
      // The request is ending anyway; nothing more can be done here.
    }
  }

  private function isMailPoetFile(string $file): bool {
    $paths = [Env::$path];
    if (class_exists(\MailPoet\Premium\Config\Env::class)) {
      $paths[] = \MailPoet\Premium\Config\Env::$path;
    }
    // Windows paths use backslashes
    $file = $this->wp->wpNormalizePath($file);
    foreach ($paths as $path) {
      if (is_string($path) && strpos($file, rtrim($this->wp->wpNormalizePath($path), '/') . '/') === 0) {
        return true;
      }
    }
    return false;
  }
}
