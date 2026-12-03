<?php declare(strict_types = 1);

namespace MailPoet\Mailer\Methods\ErrorMappers;

use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\SubscriberError;
use PHPMailer\PHPMailer\PHPMailer;

abstract class PHPMailerMapper {
  use ConnectionErrorMapperTrait;

  private const MAILBOX_REFUSAL_CODES = ['550', '551', '553'];

  /**
   * @param array{smtp_code?: string, smtp_code_ex?: string} $smtpError Server reply to the refused recipient
   */
  public function getErrorFromException(\Exception $e, $subscriber, array $smtpError = []) {
    $level = MailerError::LEVEL_HARD;
    if (strpos($e->getMessage(), 'Invalid address') === 0 || $this->isMailboxRefusal($e, $smtpError)) {
      $level = MailerError::LEVEL_SOFT;
    }

    $subscriberErrors = [new SubscriberError($subscriber, null)];
    return new MailerError(MailerError::OPERATION_SEND, $level, $e->getMessage(), null, $subscriberErrors);
  }

  private function isMailboxRefusal(\Exception $e, array $smtpError): bool {
    if ($e->getCode() !== PHPMailer::STOP_CONTINUE) {
      return false;
    }
    $code = (string)($smtpError['smtp_code'] ?? '');
    $extendedCode = (string)($smtpError['smtp_code_ex'] ?? '');
    // 5.7.x codes are policy refusals and 5.1.7/5.1.8 are about the sender address, not the mailbox
    return in_array($code, self::MAILBOX_REFUSAL_CODES, true)
      && strpos($extendedCode, '5.7.') !== 0
      && !in_array($extendedCode, ['5.1.7', '5.1.8'], true);
  }

  public function getErrorForSubscriber($subscriber) {
    // translators: %s is the name of the method.
    $message = sprintf(__('%s has returned an unknown error.', 'mailpoet'), $this->getMethodName());
    $subscriberErrors = [new SubscriberError($subscriber, null)];
    return new MailerError(MailerError::OPERATION_SEND, MailerError::LEVEL_HARD, $message, null, $subscriberErrors);
  }

  abstract protected function getMethodName(): string;
}
