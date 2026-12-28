<?php declare(strict_types = 1);

namespace MailPoet\Test\DataFactories;

/**
 * Counts how many times it was restored from stored data.
 */
class StoredObject {
  /** @var int */
  public static $restoredCount = 0;

  /** @var string */
  public $name = "Stored 'object'";

  public function __wakeup() {
    self::$restoredCount++;
  }
}
