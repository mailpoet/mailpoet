<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Cron\Workers\SendingQueue;

use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\MssSendingIssueTracker;
use MailPoet\Newsletter\Sending\ScheduledTaskSubscribersRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Settings\SettingsController;
use MailPoet\Util\Helpers;

class SendingErrorHandler {
  /** @var ScheduledTaskSubscribersRepository */
  private $scheduledTaskSubscribersRepository;

  /** @var SendingThrottlingHandler */
  private $throttlingHandler;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var LoggerFactory */
  private $loggerFactory;

  /** @var AuthorizedSenderDomainController */
  private $senderDomainController;

  /** @var MssSendingIssueTracker */
  private $sendingIssueTracker;

  /** @var SettingsController */
  private $settings;

  public function __construct(
    ScheduledTaskSubscribersRepository $scheduledTaskSubscribersRepository,
    SendingThrottlingHandler $throttlingHandler,
    SendingQueuesRepository $sendingQueuesRepository,
    LoggerFactory $loggerFactory,
    AuthorizedSenderDomainController $senderDomainController,
    MssSendingIssueTracker $sendingIssueTracker,
    SettingsController $settings
  ) {
    $this->scheduledTaskSubscribersRepository = $scheduledTaskSubscribersRepository;
    $this->throttlingHandler = $throttlingHandler;
    $this->sendingQueuesRepository = $sendingQueuesRepository;
    $this->loggerFactory = $loggerFactory;
    $this->senderDomainController = $senderDomainController;
    $this->sendingIssueTracker = $sendingIssueTracker;
    $this->settings = $settings;
  }

  public function processError(
    MailerError $error,
    ScheduledTaskEntity $task,
    array $preparedSubscribersIds,
    array $preparedSubscribers
  ) {
    if ($error->getLevel() === MailerError::LEVEL_HARD) {
      return $this->processHardError($error, count($preparedSubscribers));
    }
    $this->processSoftError($error, $task, $preparedSubscribersIds, $preparedSubscribers);
  }

  private function processHardError(MailerError $error, int $batchSize) {
    // A hard error ends the sending run, so this logs at most once per run.
    // Addresses are masked: the log is kept for weeks and System Info goes to support.
    $serviceAnswer = $error->getServiceAnswer();
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_SENDING)->error(
      Helpers::maskEmailsInText('Sending failed: ' . $error->getMessage() . ($serviceAnswer ? ' Service answer: ' . $serviceAnswer : '')),
      [
        'operation' => $error->getOperation(),
        'error_type' => $error->getErrorType(),
        'retry_interval' => $error->getRetryInterval(),
      ]
    );
    if ($error->getRetryInterval() !== null) {
      MailerLog::processNonBlockingError($error->getOperation(), $error->getMessageWithFailedSubscribers(), $error->getRetryInterval());
    } else {
      $throttledBatchSize = null;
      if ($error->getOperation() === MailerError::OPERATION_CONNECT) {
        $throttledBatchSize = $this->throttlingHandler->throttleBatchSize();
      }
      try {
        MailerLog::processError($error->getOperation(), $error->getMessageWithFailedSubscribers(), null, false, $throttledBatchSize);
      } finally {
        // processError() always throws: sending either paused now or waits for a retry.
        if (MailerLog::isSendingPaused()) {
          $this->trackPause($error, $batchSize);
        }
      }
    }
  }

  private function trackPause(MailerError $error, int $batchSize): void {
    if ($this->settings->get('mta.method') !== Mailer::METHOD_MAILPOET) {
      return;
    }
    $this->sendingIssueTracker->trackPause($error->getErrorType(), $this->throttlingHandler->isUsingTemplatedSending(), $batchSize);
  }

  private function processSoftError(MailerError $error, ScheduledTaskEntity $task, $preparedSubscribersIds, $preparedSubscribers) {
    foreach ($error->getSubscriberErrors() as $subscriberError) {
      $subscriberIdIndex = array_search($subscriberError->getEmail(), $preparedSubscribers);
      $message = $subscriberError->getMessage() ?: $error->getMessage();
      $this->scheduledTaskSubscribersRepository->saveError($task, $preparedSubscribersIds[$subscriberIdIndex], $message ?? '');
    }

    $queue = $task->getSendingQueue();

    if ($queue instanceof SendingQueueEntity) {
      if ($error->getOperation() === MailerError::OPERATION_DOMAIN_AUTHORIZATION) {
        $this->loggerFactory->getLogger(LoggerFactory::TOPIC_NEWSLETTERS)->info(
          'A sender domain authorization error happened, so MailPoet pauses the sending task (Paused task in sending queue due to sender domain authorization error).',
          ['task_id' => $task->getId()]
        );
        $this->senderDomainController->clearCache();
        $this->sendingQueuesRepository->pause($queue, ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN);
        return;
      }
      $this->sendingQueuesRepository->updateCounts($queue);
    }
  }
}
