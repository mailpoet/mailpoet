<?php declare(strict_types = 1);

namespace MailPoet\Mailer\Methods\Common;

use PHPMailer\PHPMailer\SMTP;

/**
 * PHPMailer clears the SMTP error when it closes the connection, before it reports refused recipients.
 * This class keeps the server reply of each refused recipient.
 */
class RecipientRefusalSMTP extends SMTP {
  /** @var array<string, array{smtp_code?: string, smtp_code_ex?: string}> */
  private $refusals = [];

  public function mail($from) {
    $this->refusals = [];
    return parent::mail($from);
  }

  public function recipient($address, $dsn = '') {
    $result = parent::recipient($address, $dsn);
    if (!$result) {
      $this->refusals[strtolower(trim($address))] = $this->getError();
    }
    return $result;
  }

  /**
   * @return array{smtp_code?: string, smtp_code_ex?: string}
   */
  public function getRefusal(string $address): array {
    return $this->refusals[strtolower(trim($address))] ?? [];
  }
}
