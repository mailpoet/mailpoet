<?php declare(strict_types = 1);

namespace MailPoet\Newsletter;

use MailPoet\Config\Env;
use MailPoet\ConflictException;
use MailPoetVendor\Doctrine\DBAL\Exception as DBALException;
use MailPoetVendor\Doctrine\ORM\EntityManager;

/**
 * Keeps requests that check a newsletter and then write it from overlapping. The callback has to load
 * the newsletter itself, because another request may have changed it during the wait for the lock.
 * Throws ConflictException when another request holds the lock for too long.
 */
class NewsletterLock {
  private const TIMEOUT_SECONDS = 10;

  private EntityManager $entityManager;

  public function __construct(
    EntityManager $entityManager
  ) {
    $this->entityManager = $entityManager;
  }

  /**
   * @template T
   * @param callable(): T $callback
   * @return T
   */
  public function runForNewsletter(int $newsletterId, callable $callback) {
    return $this->run('newsletter_' . $newsletterId, $callback);
  }

  /**
   * @template T
   * @param callable(): T $callback
   * @return T
   */
  public function run(string $key, callable $callback, int $timeout = self::TIMEOUT_SECONDS) {
    $name = $this->getName($key);
    $acquired = $this->acquire($name, $timeout);
    try {
      return $callback();
    } finally {
      if ($acquired) {
        $this->release($name);
      }
    }
  }

  /** Names are shared by the whole database server and can have at most 64 characters. */
  public function getName(string $key): string {
    $database = defined('DB_NAME') ? DB_NAME : '';
    return 'mailpoet_' . md5($database . '|' . Env::$dbPrefix . '|' . $key);
  }

  private function acquire(string $name, int $timeout): bool {
    try {
      $result = $this->entityManager->getConnection()->executeQuery(
        'SELECT GET_LOCK(:name, :timeout)',
        ['name' => $name, 'timeout' => $timeout]
      )->fetchOne();
    } catch (DBALException $e) {
      // Some databases don't support locks (SQLite, some clusters). Sending has to work there too.
      return false;
    }
    // 0 is a timeout and NULL an error.
    if (is_numeric($result) && (int)$result === 0) {
      throw ConflictException::create()->withMessage('The newsletter is locked by another request.');
    }
    return is_numeric($result);
  }

  private function release(string $name): void {
    try {
      $this->entityManager->getConnection()->executeQuery('SELECT RELEASE_LOCK(:name)', ['name' => $name]);
    } catch (DBALException $e) {
      // The database releases the lock when the connection closes.
    }
  }
}
