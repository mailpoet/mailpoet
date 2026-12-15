<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron\Workers;

use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\Cron\Workers\SendingQueue\SendingErrorHandler;
use MailPoet\Cron\Workers\SendingQueue\SendingThrottlingHandler;
use MailPoet\Entities\LogEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\MssSendingIssueTracker;
use MailPoet\Mailer\SubscriberError;
use MailPoet\Newsletter\Sending\ScheduledTaskSubscribersRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoetVendor\Monolog\Logger;

class SendingErrorHandlerTest extends \MailPoetTest {
  public function testItShouldProcessSoftErrorCorrectly() {
    $subscribers = [
      'john@doe.com',
      'john@rambo.com',
    ];
    $subscriberIds = [1, 2];
    $subscriberErrors = [
      new SubscriberError('john@doe.com', 'Subscriber Message'),
      new SubscriberError('john@rambo.com', null),
    ];
    $error = new MailerError(
      MailerError::OPERATION_SEND,
      MailerError::LEVEL_SOFT,
      'Error Message',
      null,
      $subscriberErrors
    );

    $scheduledTaskSubscribersRepository = Stub::make(
      ScheduledTaskSubscribersRepository::class,
      [
        'saveError' => Expected::exactly(
          2,
          function ($task, $id, $message) {
            if ($id === 2) {
              verify($message)->equals('Error Message');
            } else {
              verify($message)->equals('Subscriber Message');
            }
          }
        ),
      ],
      $this
    );

    $errorHandler = $this->getServiceWithOverrides(
      SendingErrorHandler::class,
      [
        'scheduledTaskSubscribersRepository' => $scheduledTaskSubscribersRepository,
      ]
    );
    $errorHandler->processError($error, new ScheduledTaskEntity(), $subscriberIds, $subscribers);
  }

  public function testItShouldProcessSoftErrorForDomainAuthorizationCorrectly() {
    $error = new MailerError(
      MailerError::OPERATION_DOMAIN_AUTHORIZATION,
      MailerError::LEVEL_SOFT,
      'Email violates Sender Domain requirements. Please authenticate the sender domain.',
      null,
      []
    );
    $sendingQueuesRepository = Stub::make(
      SendingQueuesRepository::class,
      ['pause' => Expected::once()],
    );

    $errorHandler = $this->getServiceWithOverrides(
      SendingErrorHandler::class,
      [
        'sendingQueuesRepository' => $sendingQueuesRepository,
        'loggerFactory' => Stub::makeEmpty(
          LoggerFactory::class,
          ['getLogger' => Stub::makeEmpty(Logger::class, ['info' => Expected::once()])]
        ),
      ]
    );

    $sendingQueue = new SendingQueueEntity();
    $taskEntity = Stub::make(ScheduledTaskEntity::class, ['getSendingQueue' => $sendingQueue]);

    $errorHandler->processError($error, $taskEntity, [], []);
  }

  public function testItPausesTaskWithSenderDomainReasonAndClearsDomainCache() {
    $error = new MailerError(
      MailerError::OPERATION_DOMAIN_AUTHORIZATION,
      MailerError::LEVEL_SOFT,
      'Email violates Sender Domain requirements. Please authenticate the sender domain.',
      null,
      []
    );
    $senderDomainController = Stub::make(AuthorizedSenderDomainController::class, ['clearCache' => Expected::once()], $this);
    $errorHandler = $this->getServiceWithOverrides(
      SendingErrorHandler::class,
      ['senderDomainController' => $senderDomainController]
    );
    $task = $this->createTaskWithQueue();

    $errorHandler->processError($error, $task, [], []);

    $this->entityManager->refresh($task);
    verify($task->getStatus())->same(ScheduledTaskEntity::STATUS_PAUSED);
    verify($task->getPauseReason())->same(ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN);
  }

  public function testItDoesNotMarkTaskOrClearDomainCacheForOtherSoftErrors() {
    $error = new MailerError(
      MailerError::OPERATION_SEND,
      MailerError::LEVEL_SOFT,
      'Error Message',
      null,
      []
    );
    $senderDomainController = Stub::make(AuthorizedSenderDomainController::class, ['clearCache' => Expected::never()], $this);
    $errorHandler = $this->getServiceWithOverrides(
      SendingErrorHandler::class,
      ['senderDomainController' => $senderDomainController]
    );
    $task = $this->createTaskWithQueue();

    $errorHandler->processError($error, $task, [], []);

    $this->entityManager->refresh($task);
    verify($task->getStatus())->notEquals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($task->getPauseReason())->null();
  }

  public function testItTracksWhenAnMssErrorPausesSending() {
    SettingsController::getInstance()->set('mta.method', Mailer::METHOD_MAILPOET);
    $this->setRetryAttempt(MailerLog::RETRY_ATTEMPTS_LIMIT - 1);
    $tracker = $this->createMock(MssSendingIssueTracker::class);
    $tracker->expects($this->once())->method('trackPause')->with(MailerError::ERROR_TYPE_HTTP_4XX, true, 2);
    $errorHandler = $this->getErrorHandlerWithTracker($tracker, true);

    $this->expectExceptionMessage('Sending has been paused.');
    $this->processHardError($errorHandler);
  }

  public function testItDoesNotTrackRetriesBeforeSendingPauses() {
    SettingsController::getInstance()->set('mta.method', Mailer::METHOD_MAILPOET);
    $this->setRetryAttempt(MailerLog::RETRY_ATTEMPTS_LIMIT - 2);
    $tracker = $this->createMock(MssSendingIssueTracker::class);
    $tracker->expects($this->never())->method('trackPause');
    $errorHandler = $this->getErrorHandlerWithTracker($tracker, true);

    $this->expectExceptionMessage('Sending is waiting to be retried.');
    $this->processHardError($errorHandler);
  }

  public function testItDoesNotTrackPausesOfOtherSendingMethods() {
    SettingsController::getInstance()->set('mta.method', Mailer::METHOD_SMTP);
    $this->setRetryAttempt(MailerLog::RETRY_ATTEMPTS_LIMIT - 1);
    $tracker = $this->createMock(MssSendingIssueTracker::class);
    $tracker->expects($this->never())->method('trackPause');
    $errorHandler = $this->getErrorHandlerWithTracker($tracker, false);

    $this->expectExceptionMessage('Sending has been paused.');
    $this->processHardError($errorHandler);
  }

  public function testItLogsAHardErrorWithTheServiceAnswer() {
    $error = new MailerError(MailerError::OPERATION_SEND, MailerError::LEVEL_HARD, 'SMTP Error: The following recipients failed: jane@example.com: 550 5.7.1 Relay denied', 120, [new SubscriberError('john@doe.com', null)], MailerError::ERROR_TYPE_HTTP_5XX, 'HTTP 503: Service Unavailable for jane@example.com');
    $errorHandler = $this->diContainer->get(SendingErrorHandler::class);

    try {
      $errorHandler->processError($error, new ScheduledTaskEntity(), [1], ['a@example.com']);
    } catch (\Exception $e) {
      // processError() ends the sending run with an exception
    }

    $logs = $this->diContainer->get(LogRepository::class)->findAll();
    verify($logs)->arrayCount(1);
    $log = reset($logs);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getLevel())->equals(Logger::ERROR);
    verify($log->getName())->equals(LoggerFactory::TOPIC_SENDING);
    verify($log->getMessage())->stringContainsString('The following recipients failed: j***@e***.com: 550 5.7.1 Relay denied');
    verify($log->getMessage())->stringContainsString('HTTP 503: Service Unavailable for j***@e***.com');
    verify($log->getMessage())->stringNotContainsString('john@doe.com');
    verify($log->getMessage())->stringNotContainsString('jane@example.com');
  }

  private function getErrorHandlerWithTracker(MssSendingIssueTracker $tracker, bool $isUsingTemplatedSending): SendingErrorHandler {
    return $this->getServiceWithOverrides(
      SendingErrorHandler::class,
      [
        'sendingIssueTracker' => $tracker,
        'throttlingHandler' => Stub::makeEmpty(SendingThrottlingHandler::class, ['isUsingTemplatedSending' => $isUsingTemplatedSending]),
      ]
    );
  }

  private function setRetryAttempt(int $retryAttempt): void {
    $mailerLog = MailerLog::getMailerLog();
    $mailerLog['retry_attempt'] = $retryAttempt;
    MailerLog::updateMailerLog($mailerLog);
  }

  private function processHardError(SendingErrorHandler $errorHandler): void {
    $error = new MailerError(MailerError::OPERATION_SEND, MailerError::LEVEL_HARD, 'Bad request', null, [], MailerError::ERROR_TYPE_HTTP_4XX);
    $errorHandler->processError($error, new ScheduledTaskEntity(), [1, 2], ['a@example.com', 'b@example.com']);
  }

  private function createTaskWithQueue(): ScheduledTaskEntity {
    $newsletter = (new NewsletterFactory())->withSendingQueue()->create();
    $queue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $queue->setCountTotal(2);
    $queue->setCountProcessed(0);
    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    $task->setStatus(null);
    $this->entityManager->flush();
    $this->entityManager->refresh($queue);
    $this->entityManager->refresh($task);
    return $task;
  }
}
