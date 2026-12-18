<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter;

use MailPoet\ConflictException;
use MailPoet\Newsletter\NewsletterLock;

class NewsletterLockTest extends \MailPoetTest {
  public function testItRefusesToRunWhileAnotherConnectionHoldsTheLock(): void {
    $lock = $this->diContainer->get(NewsletterLock::class);
    [$user, $password, $database, $host] = array_map('strval', array_map('constant', ['DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST']));
    $other = new \wpdb($user, $password, $database, $host);
    $name = $lock->getName('newsletter_1');
    $other->query("SELECT GET_LOCK('$name', 0)");
    $ran = false;
    $callback = function () use (&$ran): string {
      $ran = true;
      return 'result';
    };

    $exception = null;
    try {
      $lock->run('newsletter_1', $callback, 0);
    } catch (ConflictException $e) {
      $exception = $e;
    }
    verify($exception)->notNull();
    verify($ran)->false();

    $other->query("SELECT RELEASE_LOCK('$name')");
    $other->close();
    verify($lock->run('newsletter_1', $callback, 0))->equals('result');
  }

  public function testItReleasesTheLockWhenTheCallbackFails(): void {
    $lock = $this->diContainer->get(NewsletterLock::class);

    $message = null;
    try {
      $lock->run('newsletter_1', function (): int {
        return intdiv(1, 0);
      });
    } catch (\DivisionByZeroError $e) {
      $message = $e->getMessage();
    }
    verify($message)->equals('Division by zero');

    global $wpdb;
    verify($wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock->getName('newsletter_1'))))->equals('1');
  }
}
