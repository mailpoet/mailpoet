<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Mailer;

class MailerError {
  const OPERATION_CONNECT = 'connect';
  const OPERATION_SEND = 'send';
  const OPERATION_AUTHORIZATION = 'authorization';
  const OPERATION_DOMAIN_AUTHORIZATION = 'domain_authorization';
  const OPERATION_INSUFFICIENT_PRIVILEGES = 'insufficient_privileges';
  const OPERATION_SUBSCRIBER_LIMIT_REACHED = 'subscriber_limit_reached';
  const OPERATION_EMAIL_LIMIT_REACHED = 'email_limit_reached';
  const OPERATION_PENDING_APPROVAL = 'pending_approval';

  const LEVEL_HARD = 'hard';
  const LEVEL_SOFT = 'soft';

  // Why sending through the MailPoet Sending Service failed. Set only by that sending method.
  const ERROR_TYPE_TIMEOUT = 'timeout';
  const ERROR_TYPE_CONNECTION = 'connection';
  const ERROR_TYPE_HTTP_4XX = 'http_4xx';
  const ERROR_TYPE_HTTP_5XX = 'http_5xx';
  const ERROR_TYPE_INVALID_KEY = 'invalid_key';

  /** @var string */
  private $operation;

  /** @var string */
  private $level;

  /** @var string|null */
  private $message;

  /** @var int|null */
  private $retryInterval;

  /** @var array */
  private $subscribersErrors = [];

  /** @var string|null */
  private $errorType;

  /** @var string|null */
  private $serviceAnswer;

  /**
   * @param string $operation
   * @param string $level
   * @param null|string $message
   * @param int|null $retryInterval
   * @param array $subscribersErrors
   * @param string|null $errorType One of the ERROR_TYPE_* constants
   * @param string|null $serviceAnswer What the sending service answered, for the log
   */
  public function __construct(
    $operation,
    $level,
    $message = null,
    $retryInterval = null,
    array $subscribersErrors = [],
    ?string $errorType = null,
    ?string $serviceAnswer = null
  ) {
    $this->operation = $operation;
    $this->level = $level;
    $this->message = $message;
    $this->retryInterval = $retryInterval;
    $this->subscribersErrors = $subscribersErrors;
    $this->errorType = $errorType;
    $this->serviceAnswer = $serviceAnswer;
  }

  /**
   * @return string
   */
  public function getOperation() {
    return $this->operation;
  }

  /**
   * @return string
   */
  public function getLevel() {
    return $this->level;
  }

  /**
   * @return null|string
   */
  public function getMessage() {
    return $this->message;
  }

  /**
   * @return int|null
   */
  public function getRetryInterval() {
    return $this->retryInterval;
  }

  /**
   * @return SubscriberError[]
   */
  public function getSubscriberErrors() {
    return $this->subscribersErrors;
  }

  public function getErrorType(): ?string {
    return $this->errorType;
  }

  public function getServiceAnswer(): ?string {
    return $this->serviceAnswer;
  }

  public function getMessageWithFailedSubscribers() {
    $message = $this->message ?: '';
    if (!$this->subscribersErrors) {
      return $message;
    }

    $message .= $this->message ? ' ' : '';

    if (count($this->subscribersErrors) === 1) {
      $message .= __('Unprocessed subscriber:', 'mailpoet') . ' ';
    } else {
      $message .= __('Unprocessed subscribers:', 'mailpoet') . ' ';
    }

    $message .= implode(
      ', ',
      array_map(function (SubscriberError $subscriberError) {
        return "($subscriberError)";
      }, $this->subscribersErrors)
    );
    return $message;
  }
}
