<?php declare(strict_types = 1);
// phpcs:ignoreFile - stubs for the PHPMailer classes WordPress core ships; the unit suite loads no WordPress

namespace PHPMailer\PHPMailer;

class Exception extends \Exception {
}

class PHPMailer {
  const STOP_MESSAGE = 0;
  const STOP_CONTINUE = 1;
  const STOP_CRITICAL = 2;
}

class SMTP {
  /** @var array */
  public $refusedAddresses = [];

  /** @var array */
  private $error = [];

  public function mail($from) {
    $this->error = [];
    return true;
  }

  public function recipient($address, $dsn = '') {
    if (isset($this->refusedAddresses[$address])) {
      $this->error = $this->refusedAddresses[$address];
      return false;
    }
    $this->error = [];
    return true;
  }

  public function getError() {
    return $this->error;
  }
}
