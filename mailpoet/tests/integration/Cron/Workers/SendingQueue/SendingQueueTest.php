<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron\Workers\SendingQueue;

use Codeception\Stub;
use Codeception\Stub\Expected;
use Codeception\Util\Fixtures;
use MailPoet\Config\Populator;
use MailPoet\Cron\CronHelper;
use MailPoet\Cron\Workers\Bounce;
use MailPoet\Cron\Workers\SendingQueue\SendingErrorHandler;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue as SendingQueueWorker;
use MailPoet\Cron\Workers\SendingQueue\SendingThrottlingHandler;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Links as TasksLinks;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Mailer as MailerTask;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Newsletter as NewsletterTask;
use MailPoet\Cron\Workers\StatsNotifications\Scheduler as StatsNotificationsScheduler;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\LogEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterLinkEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\ScheduledTaskSubscriberEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\StatisticsNewsletterEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Entities\WpPostEntity;
use MailPoet\InvalidStateException;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MailerFactory;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\MssSendingIssueTracker;
use MailPoet\Mailer\SubscriberError;
use MailPoet\Mailer\SuperSendingController;
use MailPoet\Newsletter\Links\Links;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Sending\NewsletterReplayMetadata;
use MailPoet\Newsletter\Sending\OverdueCampaignHold;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sending\ScheduledTaskSubscribersRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Newsletter\Sending\TemplateBatch;
use MailPoet\Newsletter\Sending\TimeZoneCampaignScheduler;
use MailPoet\Newsletter\Statistics\NewsletterStatisticsRepository;
use MailPoet\Newsletter\Url as NewsletterUrl;
use MailPoet\Router\Endpoints\Track;
use MailPoet\Router\Router;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\SubscribersFinder;
use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Statistics\StatisticsNewslettersRepository;
use MailPoet\Subscribers\LinkTokens;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Subscription\SubscriptionUrlFactory;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\NewsletterOption as NewsletterOptionFactory;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\Util\License\Features\Subscribers;
use MailPoet\Util\Security;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Monolog\Logger;

class SendingQueueTest extends \MailPoetTest {
  /** @var SendingQueueWorker */
  public $sendingQueueWorker;
  public $cronHelper;
  public $newsletterLink;
  /* @var SendingQueueEntity */
  public $sendingQueue;
  public $newsletterSegment;

  /** @var NewsletterEntity */
  public $newsletter;
  public $subscriberSegment;
  /** @var SegmentEntity */
  public $segment;
  /** @var SubscriberEntity */
  public $subscriber;
  private $mailerTaskDummyResponse = ['response' => true];
  /** @var SendingThrottlingHandler */
  private $sendingThrottlingHandler;
  /** @var SendingErrorHandler */
  private $sendingErrorHandler;
  /** @var SettingsController */
  private $settings;
  /** @var StatsNotificationsScheduler */
  private $statsNotificationsWorker;
  /** @var LoggerFactory */
  private $loggerFactory;
  /** @var NewslettersRepository */
  private $newslettersRepository;
  /** @var SubscribersFinder */
  private $subscribersFinder;
  /** @var SegmentsRepository */
  private $segmentsRepository;
  /** @var WPFunctions */
  private $wp;
  /** @var TasksLinks */
  private $tasksLinks;
  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;
  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var ScheduledTaskSubscribersRepository */
  private $scheduledTaskSubscribersRepository;

  /** @var ScheduledTaskEntity */
  private $scheduledTask;

  /** @var StatisticsNewslettersRepository */
  private $statisticsNewslettersRepository;

  /** @var AuthorizedEmailsController */
  private $authorizedEmailsController;

  /** @var SuperSendingController */
  private $superSendingController;

  public function _before() {
    parent::_before();
    $wpUsers = get_users();
    wp_set_current_user($wpUsers[0]->ID);
    $this->settings = $this->diContainer->get(SettingsController::class);
    $populator = $this->diContainer->get(Populator::class);
    $populator->up();
    $this->wp = $this->diContainer->get(WPFunctions::class);
    $this->newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    $this->scheduledTaskSubscribersRepository = $this->diContainer->get(ScheduledTaskSubscribersRepository::class);
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->segment = (new SegmentFactory())->withName('segment')->create();
    $this->subscriber = $this->createSubscriber('john@doe.com', 'John', 'Doe', [$this->segment]);

    $this->newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(Fixtures::get('newsletter_body_template'))
      ->withSegments([$this->segment])
      ->create();

    $this->sendingQueue = $this->createQueueWithTask($this->newsletter);
    $scheduledTask = $this->sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTask = $scheduledTask;
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, [$this->subscriber->getId()]);

    $queue = $this->newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $queue);
    $this->newsletterLink = new NewsletterLinkEntity(
      $this->newsletter,
      $queue,
      '[link:subscription_instant_unsubscribe_url]',
      'abcde'
    );
    $this->entityManager->persist($this->newsletterLink);
    $this->entityManager->flush();

    $this->authorizedEmailsController = $this->diContainer->get(AuthorizedEmailsController::class);
    $this->subscribersFinder = $this->diContainer->get(SubscribersFinder::class);
    $this->sendingErrorHandler = $this->diContainer->get(SendingErrorHandler::class);
    $this->sendingThrottlingHandler = $this->diContainer->get(SendingThrottlingHandler::class);
    $this->statsNotificationsWorker = $this->makeEmpty(StatsNotificationsScheduler::class);
    $this->loggerFactory = LoggerFactory::getInstance();
    $this->cronHelper = $this->diContainer->get(CronHelper::class);
    $this->tasksLinks = $this->diContainer->get(TasksLinks::class);
    $this->scheduledTasksRepository = $this->diContainer->get(ScheduledTasksRepository::class);
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->sendingQueuesRepository = $this->diContainer->get(SendingQueuesRepository::class);
    $this->statisticsNewslettersRepository = $this->diContainer->get(StatisticsNewslettersRepository::class);
    $this->superSendingController = $this->diContainer->get(SuperSendingController::class);
    $this->sendingQueueWorker = $this->getSendingQueueWorker();
  }

  public function _after() {
    $this->disableMssTemplatedSending();
    parent::_after();
  }

  private function getDirectUnsubscribeURL() {
    return SubscriptionUrlFactory::getInstance()->getUnsubscribeUrl($this->subscriber, (int)$this->sendingQueue->getId());
  }

  private function getTrackedUnsubscribeURL() {
    $linkTokens = $this->diContainer->get(LinkTokens::class);
    $links = $this->diContainer->get(Links::class);
    $data = $links->createUrlDataObject(
      $this->subscriber->getId(),
      $linkTokens->getToken($this->subscriber),
      $this->sendingQueue->getId(),
      $this->newsletterLink->getHash(),
      false
    );
    return Router::buildRequest(
      Track::ENDPOINT,
      Track::ACTION_CLICK,
      $data
    );
  }

  public function testItConstructs() {
    expect($this->sendingQueueWorker->mailerTask instanceof MailerTask);
    expect($this->sendingQueueWorker->newsletterTask instanceof NewsletterTask);
  }

  public function testItReturnsCorrectBatchSize(): void {
    verify($this->sendingQueueWorker->getBatchSize())->equals(SendingThrottlingHandler::BATCH_SIZE);
  }

  public function testItEnforcesExecutionLimitsBeforeQueueProcessing() {
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker(),
      [
        'processQueue' => Expected::never(),
        'enforceSendingAndExecutionLimits' => Expected::exactly(1, function() {
          throw new \Exception();
        }),
      ]
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $this->diContainer->get(MailerTask::class),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );
    try {
      $sendingQueueWorker->process();
      self::fail('Execution limits function was not called.');
    } catch (\Exception $e) {
      // No exception handling needed
    }
  }

  public function testItEnforcesExecutionLimitsAfterSendingWhenQueueStatusIsNotSetToComplete() {
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker(),
      [
        'enforceSendingAndExecutionLimits' => Expected::exactly(1),
      ]
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $this->make(
        new MailerTask($this->diContainer->get(MailerFactory::class)),
        [
          'sendBulk' => $this->mailerTaskDummyResponse,
        ]
      ),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );
    $sendingQueueWorker->sendNewsletters(
      $this->scheduledTask,
      $preparedSubscribers = [],
      $preparedNewsletters = [],
      $preparedSubscribers = [],
      $statistics[] = [
        'newsletter_id' => 1,
        'subscriber_id' => 1,
        'queue_id' => $this->sendingQueue->getId(),
      ],
      microtime(true)
    );
  }

  public function testItDoesNotEnforceExecutionLimitsAfterSendingWhenQueueStatusIsSetToComplete() {
    // when sending is done and there are no more subscribers to process, continue
    // without enforcing execution limits. this allows the newsletter to be marked as sent
    // in the process() method and after that execution limits will be enforced
    $this->scheduledTask->setStatus(SendingQueueEntity::STATUS_COMPLETED);
    $this->entityManager->persist($this->scheduledTask);
    $this->entityManager->flush();
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker(),
      [
        'enforceSendingAndExecutionLimits' => Expected::never(),
      ]
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $this->make(
        new MailerTask($this->diContainer->get(MailerFactory::class)),
        [
          'sendBulk' => $this->mailerTaskDummyResponse,
        ]
      ),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );
    $sendingQueueWorker->sendNewsletters(
      $this->scheduledTask,
      $preparedSubscribers = [],
      $preparedNewsletters = [],
      $preparedSubscribers = [],
      $statistics[] = [
        'newsletter_id' => 1,
        'subscriber_id' => 1,
        'queue_id' => $this->sendingQueue->getId(),
      ],
      microtime(true)
    );
  }

  public function testItEnforcesExecutionLimitsAfterQueueProcessing() {
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker(),
      [
        'processQueue' => function() {
          // this function returns a queue object
          return (object)['status' => null, 'taskId' => 0];
        },
        'enforceSendingAndExecutionLimits' => Expected::exactly(2),
      ]
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $this->diContainer->get(MailerTask::class),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );
    $sendingQueueWorker->process();
  }

  public function testItPassesExtraParametersToMailerWhenTrackingIsDisabled() {
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    $directUnsubscribeURL = $this->getDirectUnsubscribeURL();
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams) use ($directUnsubscribeURL) {
            verify(isset($extraParams['unsubscribe_url']))->true();
            verify($extraParams['unsubscribe_url'])->equals($directUnsubscribeURL);
            verify(isset($extraParams['meta']))->true();
            verify($extraParams['meta']['email_type'])->equals('newsletter');
            verify($extraParams['meta']['subscriber_status'])->equals('subscribed');
            verify($extraParams['meta']['subscriber_source'])->equals('administrator');
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
  }

  public function testItPassesExtraParametersToMailerWhenTrackingIsEnabled() {
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $trackedUnsubscribeURL = $this->getTrackedUnsubscribeURL();
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams) use ($trackedUnsubscribeURL) {
            verify(isset($extraParams['unsubscribe_url']))->true();
            verify($extraParams['unsubscribe_url'])->equals($trackedUnsubscribeURL);
            verify(isset($extraParams['meta']))->true();
            verify($extraParams['meta']['email_type'])->equals('newsletter');
            verify($extraParams['meta']['subscriber_status'])->equals('subscribed');
            verify($extraParams['meta']['subscriber_source'])->equals('administrator');
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
  }

  public function testItCanProcessSubscribersOneByOne() {
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $this->subscriber->setEngagementScoreUpdatedAt(Carbon::now()->subDays(5));
    $this->entityManager->flush();
    $this->entityManager->refresh($this->subscriber);
    verify($this->subscriber->getLastSendingAt())->null();
    verify($this->subscriber->getEngagementScoreUpdatedAt())->notNull();
    $sendingQueueWorker->process();
    $this->subscribersRepository->refresh($this->subscriber);
    verify($this->subscriber->getLastSendingAt())->notNull();
    verify($this->subscriber->getEngagementScoreUpdatedAt())->null();

    // newsletter status is set to sent
    verify($this->newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);

    // queue subscriber processed/to process count is updated
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->arrayCount(0);
    $processedSubscribers = $scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED);
    verify($processedSubscribers)->equals([$this->subscriber]);
    verify($sendingQueue->getCountTotal())->equals(1);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created
    $statistics = $this->statisticsNewslettersRepository->findOneBy([
      'newsletter' => $this->newsletter,
      'subscriber' => $this->subscriber,
      'queue' => $this->sendingQueue,
    ]);
    verify($statistics)->notEquals(false);
  }

  public function testItSendCorrectDataToSubscribersOneByOne() {
    $subscribersRepository = ContainerWrapper::getInstance()->get(SubscribersRepository::class);

    $subscriber1 = $this->createSubscriber('1@localhost.com', 'firstName', 'lastName');
    $subscriber1->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber1->setSource('form');
    $subscriber1->setEmail('1@localhost.com');
    $subscribersRepository->persist($subscriber1);

    $subscriber2 = $this->createSubscriber('2@lcoalhost.com', 'first', 'last');
    $subscriber2->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber2->setSource('form');
    $subscriber2->setEmail('2@localhost.com');
    $subscribersRepository->persist($subscriber2);

    $sendingQueue = $this->createQueueWithTask($this->newsletter);

    $sendingQueue->setNewsletterRenderedBody(['html' => '<p>Hello [subscriber:email]</p>', 'text' => 'Hello [subscriber:email]']);
    $sendingQueue->setNewsletterRenderedSubject('News for [subscriber:email]');
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTaskSubscribersRepository->setSubscribers($scheduledTask, [$subscriber1->getId(), $subscriber2->getId()]);

    $this->settings->set('tracking.level', TrackingConfig::LEVEL_BASIC);

    $newsletter = $this->newsletter;
    $timer = 1000000000000000000;

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->make(
        MailerTask::class,
        [
          'prepareSubscriberForSending' => function($subscriber) {
            return $subscriber->getEmail();
          },
          'getProcessingMethod' => 'individual',
          'send' => Expected::exactly(2, function($newsletter, $subscriberEmail, $extraParams) use ($subscribersRepository, $sendingQueue) {

            $subscriber = $subscribersRepository->findOneBy(['email' => $subscriberEmail]);
            $subscriptionUrlFactory = SubscriptionUrlFactory::getInstance();
            $unsubscribeUrl = $subscriptionUrlFactory->getUnsubscribeUrl($subscriber, (int)$sendingQueue->getId());
            verify($newsletter['subject'])->equals('News for ' . $subscriberEmail);
            verify($newsletter['body']['html'])->equals('<p>Hello ' . $subscriberEmail . '</p>');
            verify($newsletter['body']['text'])->equals('Hello ' . $subscriberEmail);
            verify($extraParams['meta']['email_type'])->equals('newsletter');
            verify($extraParams['meta']['subscriber_status'])->equals(SubscriberEntity::STATUS_SUBSCRIBED);
            verify($extraParams['meta']['subscriber_source'])->equals('form');
            verify($extraParams['unsubscribe_url'])->equals($unsubscribeUrl);

            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );

    $sendingQueueWorker->processQueue($scheduledTask, $newsletter, [$subscriber1, $subscriber2], $timer);
  }

  public function testItCanProcessSubscribersInBulk() {
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => Expected::exactly(1, function($newsletter, $subscriber) {
            // newsletter body should not be empty
            $this->assertIsArray($newsletter);
            $this->assertCount(1, $newsletter);
            $firstNewsletter = $newsletter[0] ?? null;
            $this->assertIsArray($firstNewsletter);
            $firstNewsletterBody = $firstNewsletter['body'] ?? null;
            $this->assertIsArray($firstNewsletterBody);
            verify(!empty($firstNewsletterBody['html']))->true();
            verify(!empty($firstNewsletterBody['text']))->true();
            return $this->mailerTaskDummyResponse;
          }),
          'getProcessingMethod' => Expected::exactly(1, function() {
            return 'bulk';
          }),
        ]
      )
    );
    verify($this->subscriber->getLastSendingAt())->null();
    $sendingQueueWorker->process();
    $this->subscribersRepository->refresh($this->subscriber);
    verify($this->subscriber->getLastSendingAt())->notNull();

    // newsletter status is set to sent
    verify($this->newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);

    // queue subscriber processed/to process count is updated
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->arrayCount(0);
    $processedSubscribers = $scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED);
    verify($processedSubscribers)->equals([$this->subscriber]);
    verify($sendingQueue->getCountTotal())->equals(1);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created
    $statistics = $this->statisticsNewslettersRepository->findOneBy([
      'newsletter' => $this->newsletter,
      'subscriber' => $this->subscriber,
      'queue' => $this->sendingQueue,
    ]);
    verify($statistics)->notEquals(false);
  }

  public function testItCanProcessSubscribersInTemplatedBulk(): void {
    $this->enableMssTemplatedSending();

    $subscriber2 = $this->createSubscriber('jane@doe.com', 'Jane', 'Doe', [$this->segment]);
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, [
      $this->subscriber->getId(),
      $subscriber2->getId(),
    ]);
    $this->sendingQueue->setNewsletterRenderedSubject('Newsletter for [subscriber:firstname]');
    $this->sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hello [subscriber:firstname]</p>',
      'text' => 'Hello [subscriber:firstname]',
    ]);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams) {
            verify($newsletter)->instanceOf(TemplateBatch::class);
            $template = $newsletter->getTemplate();
            $substitutions = $newsletter->getSubstitutions();
            verify($template['body']['html'])->stringContainsString('{{mailpoet_mss_');
            $this->assertCount(2, $substitutions);
            $this->assertNotSame($substitutions[0], $substitutions[1]);
            $this->assertSame('Newsletter for John', strtr($template['subject'], $substitutions[0]['subject']));
            $this->assertSame('Newsletter for Jane', strtr($template['subject'], $substitutions[1]['subject']));
            $this->assertStringContainsString('Hello John', strtr($template['body']['html'], $substitutions[0]['html']));
            $this->assertStringContainsString('Hello Jane', strtr($template['body']['html'], $substitutions[1]['html']));
            $this->assertStringContainsString('Hello John', strtr($template['body']['text'], $substitutions[0]['text']));
            $this->assertStringContainsString('Hello Jane', strtr($template['body']['text'], $substitutions[1]['text']));
            verify($subscriber)->arrayCount(2);
            verify($extraParams['unsubscribe_url'])->notEmpty();
            return $this->mailerTaskDummyResponse;
          }),
          'getProcessingMethod' => Expected::exactly(1, function() {
            return 'bulk';
          }),
        ]
      )
    );

    $sendingQueueWorker->process();

    verify($this->sendingThrottlingHandler->getBatchSize())->equals(SendingThrottlingHandler::TEMPLATED_INITIAL_BATCH_SIZE);
  }

  public function testItFallsBackToStandardSendingWhenTemplatedBatchTemplatesDiverge(): void {
    $this->enableMssTemplatedSending();

    $subscriber2 = $this->createSubscriber('jane@doe.com', 'Jane', 'Doe', [$this->segment]);
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, [
      $this->subscriber->getId(),
      $subscriber2->getId(),
    ]);
    // Once for the switch to standard sending, not again for the standard run.
    $sendingIssueTracker = $this->createMock(MssSendingIssueTracker::class);
    $sendingIssueTracker->expects($this->once())
      ->method('trackFallback')
      ->with(MssSendingIssueTracker::ERROR_TYPE_TEMPLATE_MISMATCH, 2);

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          // Only the second, standard run sends: one rendered email per subscriber.
          'sendBulk' => Expected::once(function($newsletters, $subscribers) {
            verify($newsletters)->isArray();
            verify($newsletters)->arrayCount(2);
            verify($subscribers)->arrayCount(2);
            return $this->mailerTaskDummyResponse;
          }),
          'prepareSubscriberForSending' => function($subscriber) {
            return $subscriber->getEmail();
          },
        ]
      ),
      null,
      $sendingIssueTracker
    );
    $renderedNewsletter = ['id' => $this->newsletter->getId(), 'subject' => 'Subject', 'body' => ['html' => '', 'text' => '']];
    // Each subscriber produces a different template, which must abort the templated batch.
    $sendingQueueWorker->newsletterTask = $this->make(NewsletterTask::class, [
      'prepareNewsletterForTemplatedSending' => function($newsletter, $subscriber) {
        return [
          'newsletter' => ['id' => $newsletter->getId(), 'subject' => 'Subject for ' . $subscriber->getId(), 'body' => ['html' => '', 'text' => '']],
          'substitutions' => ['subject' => [], 'html' => [], 'text' => []],
        ];
      },
      'prepareNewsletterForSending' => $renderedNewsletter,
      'isSentWithTracking' => false,
    ]);

    try {
      $sendingQueueWorker->processQueue($this->scheduledTask, $this->newsletter, [$this->subscriber, $subscriber2], 1000000000000000000, 'bulk');
      $this->fail('Templated batch mismatch did not throw.');
    } catch (InvalidStateException $exception) {
      verify($exception->getMessage())->stringContainsString('produced a different email template (subject)');
    }

    // The queue is not paused; it only loses templated sending.
    $this->entityManager->refresh($this->scheduledTask);
    $this->entityManager->refresh($this->sendingQueue);
    verify($this->scheduledTask->getStatus())->notEquals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($this->sendingQueue->getMeta()[SendingQueueEntity::META_TEMPLATED_SENDING_DISABLED] ?? null)->true();
    verify($this->sendingQueue->getCountProcessed())->equals(0);

    // The next run sends the same subscribers in the standard way.
    $sendingQueueWorker->processQueue($this->scheduledTask, $this->newsletter, [$this->subscriber, $subscriber2], 1000000000000000000, 'bulk');
    $this->entityManager->refresh($this->sendingQueue);
    verify($this->sendingQueue->getCountProcessed())->equals(2);
  }

  public function testItCanProcessAutomationSubscribersInTemplatedBulkWithoutDeprecatedFilters(): void {
    $this->enableMssTemplatedSending();

    $postId = $this->wp->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Automation email',
      'post_content' => '<!-- wp:paragraph --><p>Automation email</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $subscriber2 = $this->createSubscriber('jane@doe.com', 'Jane', 'Doe', [$this->segment]);
    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $sendingQueue = $this->createQueueWithTask($newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Newsletter for [subscriber:firstname]');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hello [subscriber:firstname]</p>',
      'text' => 'Hello [subscriber:firstname]',
    ]);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTaskSubscribersRepository->setSubscribers($scheduledTask, [
      $this->subscriber->getId(),
      $subscriber2->getId(),
    ]);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams) {
            verify($newsletter)->instanceOf(TemplateBatch::class);
            $template = $newsletter->getTemplate();
            $substitutions = $newsletter->getSubstitutions();
            verify($template['body']['html'])->stringContainsString('{{mailpoet_mss_');
            $this->assertCount(2, $substitutions);
            $this->assertNotSame($substitutions[0], $substitutions[1]);
            $this->assertSame('Newsletter for John', strtr($template['subject'], $substitutions[0]['subject']));
            $this->assertSame('Newsletter for Jane', strtr($template['subject'], $substitutions[1]['subject']));
            $this->assertStringContainsString('Hello John', strtr($template['body']['html'], $substitutions[0]['html']));
            $this->assertStringContainsString('Hello Jane', strtr($template['body']['html'], $substitutions[1]['html']));
            $this->assertStringContainsString('Hello John', strtr($template['body']['text'], $substitutions[0]['text']));
            $this->assertStringContainsString('Hello Jane', strtr($template['body']['text'], $substitutions[1]['text']));
            verify($subscriber)->arrayCount(2);
            verify($extraParams['unsubscribe_url'])->notEmpty();
            return $this->mailerTaskDummyResponse;
          }),
          'getProcessingMethod' => Expected::exactly(1, function() {
            return 'bulk';
          }),
        ]
      )
    );

    $sendingQueueWorker->processQueue($scheduledTask, $newsletter, [$this->subscriber, $subscriber2], 1000000000000000000);
  }

  public function testItUsesRenderedBulkWhenDeprecatedAutomationPersonalizationFiltersAreRegistered(): void {
    $this->enableMssTemplatedSending();

    $postId = $this->wp->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Automation email',
      'post_content' => '<!-- wp:paragraph --><p>Automation email</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $subscriber2 = $this->createSubscriber('jane@doe.com', 'Jane', 'Doe', [$this->segment]);
    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $sendingQueue = $this->createQueueWithTask($newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Newsletter for [subscriber:firstname]');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hello [subscriber:firstname]</p>',
      'text' => 'Hello [subscriber:firstname]',
    ]);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTaskSubscribersRepository->setSubscribers($scheduledTask, [
      $this->subscriber->getId(),
      $subscriber2->getId(),
    ]);
    $this->entityManager->flush();

    $htmlFilter = function(string $html, array $context): string {
      return $html . '<p>Legacy HTML for ' . $context['recipient_email'] . '</p>';
    };
    $textFilter = function(string $text, array $context): string {
      return $text . "\nLegacy text for " . $context['recipient_email'];
    };
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => Expected::exactly(1, function($newsletter, $subscriber) {
            $this->assertIsArray($newsletter);
            $this->assertCount(2, $newsletter);
            $firstNewsletter = $newsletter[0] ?? null;
            $secondNewsletter = $newsletter[1] ?? null;
            $this->assertIsArray($firstNewsletter);
            $this->assertIsArray($secondNewsletter);
            $firstNewsletterBody = $firstNewsletter['body'] ?? null;
            $secondNewsletterBody = $secondNewsletter['body'] ?? null;
            $this->assertIsArray($firstNewsletterBody);
            $this->assertIsArray($secondNewsletterBody);
            $this->assertSame('Newsletter for John', $firstNewsletter['subject']);
            $this->assertSame('Newsletter for Jane', $secondNewsletter['subject']);
            $this->assertSame('<p>Hello John</p><p>Legacy HTML for john@doe.com</p>', $firstNewsletterBody['html']);
            $this->assertSame('<p>Hello Jane</p><p>Legacy HTML for jane@doe.com</p>', $secondNewsletterBody['html']);
            $this->assertSame("Hello John\nLegacy text for john@doe.com", $firstNewsletterBody['text']);
            $this->assertSame("Hello Jane\nLegacy text for jane@doe.com", $secondNewsletterBody['text']);
            verify($subscriber)->arrayCount(2);
            return $this->mailerTaskDummyResponse;
          }),
          'getProcessingMethod' => Expected::exactly(1, function() {
            return 'bulk';
          }),
        ]
      )
    );
    $wp = Stub::make(new WPFunctions, [
      'deprecatedHook' => Expected::exactly(4, function() {
      }),
    ]);
    $sendingQueueWorker->newsletterTask = new NewsletterTask($wp);

    try {
      add_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0, 2);
      add_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0, 2);

      $sendingQueueWorker->processQueue($scheduledTask, $newsletter, [$this->subscriber, $subscriber2], 1000000000000000000);
    } finally {
      remove_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0);
      remove_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0);
    }
  }

  public function testItFallsBackToDefaultBatchSizeWhenDeprecatedAutomationPersonalizationFiltersAreRegistered(): void {
    $this->enableMssTemplatedSending();

    // Pause the default standard-newsletter task so process() only picks up the automation task below.
    $this->scheduledTask->setStatus(ScheduledTaskEntity::STATUS_PAUSED);
    $this->entityManager->flush();

    $postId = $this->wp->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Automation email',
      'post_content' => '<!-- wp:paragraph --><p>Automation email</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($postId);

    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $sendingQueue = $this->createQueueWithTask($newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Newsletter for [subscriber:firstname]');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hello [subscriber:firstname]</p>',
      'text' => 'Hello [subscriber:firstname]',
    ]);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTaskSubscribersRepository->setSubscribers($scheduledTask, [$this->subscriber->getId()]);
    $this->entityManager->flush();

    // Spy on the batch-size decision: with deprecated filters registered, the send falls back to the
    // old per-subscriber path, so the batch size must be told NOT to use templated (fast) sending.
    $this->sendingThrottlingHandler = $this->construct(
      SendingThrottlingHandler::class,
      [$this->loggerFactory, $this->diContainer->get(SettingsController::class), $this->wp],
      [
        'setUseTemplatedSending' => Expected::once(function($useTemplatedSending) {
          verify($useTemplatedSending)->false();
        }),
      ]
    );

    $htmlFilter = function(string $html, array $context): string {
      return $html;
    };
    $textFilter = function(string $text, array $context): string {
      return $text;
    };
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => function() {
            return $this->mailerTaskDummyResponse;
          },
          'getProcessingMethod' => function() {
            return 'bulk';
          },
        ]
      )
    );
    $wp = Stub::make(new WPFunctions, [
      'deprecatedHook' => function() {
      },
    ]);
    $sendingQueueWorker->newsletterTask = new NewsletterTask($wp);

    try {
      add_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0, 2);
      add_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0, 2);

      $sendingQueueWorker->process();
    } finally {
      remove_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0);
      remove_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0);
    }
  }

  public function testItProcessesStandardNewsletters() {
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);

    // newsletter status is set to sent and sent_at date is populated
    $updatedNewsletter = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $updatedNewsletter);
    verify($updatedNewsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
    verify($updatedNewsletter->getSentAt())->equalsWithDelta($scheduledTask->getProcessedAt(), 1);

    // queue subscriber processed/to process count is updated
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->arrayCount(0);
    $processedSubscribers = $scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED);
    verify($processedSubscribers)->equals([$this->subscriber]);
    verify($sendingQueue->getCountTotal())->equals(1);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created
    $statistics = $this->statisticsNewslettersRepository->findOneBy([
      'newsletter' => $this->newsletter,
      'subscriber' => $this->subscriber,
      'queue' => $this->sendingQueue,
    ]);
    verify($statistics)->notEquals(false);
  }

  public function testItHandlesSendingErrorCorrectly() {
    $wrongSubscriber = $this->createSubscriber('doe@john.com>', 'Doe', 'John');

    $sendingQueue = $this->createQueueWithTask($this->newsletter);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->scheduledTaskSubscribersRepository->setSubscribers($scheduledTask, [$this->subscriber->getId(), $wrongSubscriber->getId()]);

    // Error that simulates sending error from the bridge
    $mailerError = new MailerError(
      MailerError::OPERATION_SEND,
      MailerError::LEVEL_SOFT,
      'Error while sending.',
      null,
      [new SubscriberError($wrongSubscriber->getEmail(), 'must be an email')]
    );
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker()
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $this->make(
        new MailerTask($this->diContainer->get(MailerFactory::class)),
        [
          'sendBulk' => Stub::consecutive(['response' => false, 'error' => $mailerError], $this->mailerTaskDummyResponse),
        ]
      ),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );

    $sendingQueueWorker->sendNewsletters(
      $scheduledTask,
      [$this->subscriber->getId(), $wrongSubscriber->getId()],
      [],
      [$this->subscriber->getEmail(), $wrongSubscriber->getEmail()],
      ['newsletter_id' => 1, 'subscriber_id' => 1, 'queue_id' => $sendingQueue->getId()],
      microtime(true)
    );

    // compare data after first sending
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))->equals([$this->subscriber]);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))->equals([$wrongSubscriber]);
    verify($sendingQueue->getCountTotal())->equals(2);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(1);

    $sendingQueueWorker->sendNewsletters(
      $scheduledTask,
      [$this->subscriber->getId()],
      [],
      [$this->subscriber->getEmail()],
      ['newsletter_id' => 1, 'subscriber_id' => 1, 'queue_id' => $sendingQueue->getId()],
      microtime(true)
    );

    // load queue and compare data after second sending
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))->equals([]);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))->equals([$this->subscriber, $wrongSubscriber]);
    verify($sendingQueue->getCountTotal())->equals(2);
    verify($sendingQueue->getCountProcessed())->equals(2);
    verify($sendingQueue->getCountToProcess())->equals(0);
  }

  public function testItUpdatesUpdateTime() {
    $originalUpdated = Carbon::now()->millisecond(0)->subHours(5);
    $this->setUpdatedAtForEntity($this->scheduledTask, $originalUpdated);

    $this->newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $this->newsletter->getNewsletterSegments()->clear();
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->makeEmpty(MailerTask::class, [])
    );
    $sendingQueueWorker->process();

    verify($this->scheduledTask->getUpdatedAt())->notEquals($originalUpdated);
  }

  public function testItCanProcessWelcomeNewsletters() {
    $this->newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $this->newsletter->getNewsletterSegments()->clear();
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );

    $sendingQueueWorker->process();

    // newsletter status is set to sent
    verify($this->newsletter->getStatus())->equals(NewsletterEntity::STATUS_ACTIVE);

    // queue status is set to completed
    verify($this->scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);

    // queue subscriber processed/to process count is updated
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);
    verify($this->sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created
    $statistics = $this->statisticsNewslettersRepository->findOneBy([
      'newsletter' => $this->newsletter,
      'subscriber' => $this->subscriber,
      'queue' => $this->sendingQueue,
    ]);
    verify($statistics)->notEquals(false);
  }

  public function testItPreventsSendingWelcomeEmailWhenSubscriberIsUnsubscribed() {
    $this->newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->newsletter->getNewsletterSegments()->clear();
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(0),
        ]
      )
    );
    $sendingQueueWorker->process();

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);

    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([]);
    verify($sendingQueue->getCountTotal())->equals(0);
    verify($sendingQueue->getCountProcessed())->equals(0);
    verify($sendingQueue->getCountToProcess())->equals(0);
  }

  public function testItPreventsSendingNewsletterToRecipientWhoIsUnsubscribed() {
    $subscriberFactory = new \MailPoet\Test\DataFactories\Subscriber();
    $unsubscribedSubscriber = $subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();

    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId(), $unsubscribedSubscriber->getId()]
    );

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function() {
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);

    // Unprocessable subscribers were removed
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]); // subscriber that should be processed
    verify($sendingQueue->getCountTotal())->equals(1);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(0);
  }

  public function testItCompletesEverythingProperlyWhenThereIsNoSubscribedSubscriberToSendTo() {
    // Set the only scheduled task subscriber to unsubscribed
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::never(),
        ]
      )
    );
    $sendingQueueWorker->process();

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    $newsletter = $sendingQueue->getNewsletter();
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);

    verify($sendingQueue->getCountTotal())->equals(0);
    verify($sendingQueue->getCountProcessed())->equals(0);
    verify($sendingQueue->getCountToProcess())->equals(0);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
  }

  public function testItCompletesEverythingProperlyWhenThereIsNoOneToSendTo() {
    // No subscribers in queue
    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      []
    );

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::never(),
        ]
      )
    );
    $sendingQueueWorker->process();

    // queue status is set to completed
    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    $newsletter = $sendingQueue->getNewsletter();
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);

    verify($sendingQueue->getCountTotal())->equals(0);
    verify($sendingQueue->getCountProcessed())->equals(0);
    verify($sendingQueue->getCountToProcess())->equals(0);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
  }

  public function testItRemovesSubscribersFromProcessingListWhenNewsletterHasSegmentAndSubscriberIsNotPartOfIt() {
    $subscriberNotPartOfNewsletterSegment = $this->createSubscriber('subscriber1@mailpoet.com', 'Subscriber', 'One');

    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId(), $subscriberNotPartOfNewsletterSegment->getId()]
    );

    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      [
        'send' => Expected::exactly(1, function() {
          return $this->mailerTaskDummyResponse;
        }),
      ]
    );
    $sendingQueueWorker->process();

    // queue subscriber processed/to process count is updated
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);
    verify($this->sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created only for 1 subscriber
    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(1);
  }

  public function testItRemovesSubscribersFromProcessingListWhenNewsletterHasNoSegment() {
    $this->newsletter->getNewsletterSegments()->clear();
    $invalidSubscriberId = 99999;

    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId(), $invalidSubscriberId]
    );

    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      [
        'send' => Expected::exactly(1, function() {
          return $this->mailerTaskDummyResponse;
        }),
      ]
    );
    $sendingQueueWorker->process();

    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($this->sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    // queue subscriber processed/to process count is updated
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);
    verify($this->sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created only for 1 subscriber
    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(1);
  }

  public function testItAllowsExtensionsToExcludeSubscribersFromSending() {
    // Must be in the newsletter's segment so it reaches the filter instead of being
    // dropped earlier by segment resolution (which would make this test a no-op).
    $excludedSubscriber = $this->createSubscriber('subscriber1@mailpoet.com', 'Subscriber', 'One', [$this->segment]);

    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId(), $excludedSubscriber->getId()]
    );

    $excludedSubscriberId = $excludedSubscriber->getId();
    $filter = function(array $subscribers) use ($excludedSubscriberId) {
      return array_values(array_filter($subscribers, function(SubscriberEntity $subscriber) use ($excludedSubscriberId) {
        return $subscriber->getId() !== $excludedSubscriberId;
      }));
    };
    $this->wp->addFilter('mailpoet_sending_queue_subscribers_to_process', $filter);

    try {
      $sendingQueueWorker = $this->sendingQueueWorker;
      $sendingQueueWorker->mailerTask = $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function() {
            return $this->mailerTaskDummyResponse;
          }),
        ]
      );
      $sendingQueueWorker->process();
    } finally {
      $this->wp->removeFilter('mailpoet_sending_queue_subscribers_to_process', $filter);
    }

    // the filtered-out subscriber is dropped from the task, same as a "not found" subscriber
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);
    verify($this->sendingQueue->getCountToProcess())->equals(0);

    // statistics entry should be created only for the non-excluded subscriber
    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(1);
  }

  public function testItAllowsExtensionsToExcludeTheEntireBatch() {
    // A legitimate callback can exclude every subscriber in the batch (e.g. a
    // frequency cap that applies to all of them). This must be respected as-is,
    // not treated as if the filter had misbehaved and the original batch restored.
    $filter = function() {
      return [];
    };
    $this->wp->addFilter('mailpoet_sending_queue_subscribers_to_process', $filter);

    try {
      $sendingQueueWorker = $this->sendingQueueWorker;
      $sendingQueueWorker->mailerTask = $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(0),
        ]
      );
      $sendingQueueWorker->process();
    } finally {
      $this->wp->removeFilter('mailpoet_sending_queue_subscribers_to_process', $filter);
    }

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);

    // the whole batch is dropped, same as if none of the subscribers were found
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([]);
    verify($sendingQueue->getCountTotal())->equals(0);
    verify($sendingQueue->getCountProcessed())->equals(0);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);

    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(0);
  }

  public function testItIgnoresSubscribersInjectedByExtensionsThatWereNotInTheResolvedBatch() {
    $strangerSubscriber = $this->createSubscriber('stranger@mailpoet.com', 'Stranger', 'Danger');

    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId()]
    );

    // A misbehaving callback returns a subscriber that was never part of this
    // task's resolved batch, plus a non-SubscriberEntity value and a duplicate.
    // None of this should reach mailer/processQueue.
    $filter = function(array $subscribers) use ($strangerSubscriber) {
      return array_merge($subscribers, $subscribers, [$strangerSubscriber, 'not-a-subscriber', null]);
    };
    $this->wp->addFilter('mailpoet_sending_queue_subscribers_to_process', $filter);

    try {
      $sendingQueueWorker = $this->sendingQueueWorker;
      $sendingQueueWorker->mailerTask = $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function() {
            return $this->mailerTaskDummyResponse;
          }),
        ]
      );
      $sendingQueueWorker->process();
    } finally {
      $this->wp->removeFilter('mailpoet_sending_queue_subscribers_to_process', $filter);
    }

    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);

    // only the originally resolved subscriber should have received the email
    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(1);
    verify($statistics[0]->getSubscriber())->equals($this->subscriber);
  }

  public function testItDoesNotDropTheBatchWhenFilterCallbackReturnsNonArray() {
    // A misbehaving callback (e.g. a forgotten `return`) returns null instead of
    // an array. Casting that to an array used to silently empty the whole batch,
    // which made the "not found" logic remove every subscriber from the task.
    $filter = function() {
      return null;
    };
    $this->wp->addFilter('mailpoet_sending_queue_subscribers_to_process', $filter);

    try {
      $sendingQueueWorker = $this->sendingQueueWorker;
      $sendingQueueWorker->mailerTask = $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function() {
            return $this->mailerTaskDummyResponse;
          }),
        ]
      );
      $sendingQueueWorker->process();
    } finally {
      $this->wp->removeFilter('mailpoet_sending_queue_subscribers_to_process', $filter);
    }

    // the batch is processed as if no filter had run, instead of being dropped
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($this->sendingQueue->getCountTotal())->equals(1);
    verify($this->sendingQueue->getCountProcessed())->equals(1);
    verify($this->sendingQueue->getCountToProcess())->equals(0);

    $statistics = $this->statisticsNewslettersRepository->findAll();
    verify(count($statistics))->equals(1);
    verify($statistics[0]->getSubscriber())->equals($this->subscriber);
  }

  public function testItDoesNotCallMailerWithEmptyBatch() {
    $subscribers = [];
    while (count($subscribers) < 2 * SendingThrottlingHandler::BATCH_SIZE) {
      $subscribers[] = 1234564545 + count($subscribers);
    }
    $subscribers[] = $this->subscriber->getId();

    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, $subscribers);
    $this->sendingQueue->setCountTotal(count($subscribers));
    $this->entityManager->persist($this->sendingQueue);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      [
        'send' => Expected::exactly(1, function() {
          return $this->mailerTaskDummyResponse;
        }),
      ]
    );
    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    $this->scheduledTasksRepository->refresh($scheduledTask);
    // queue subscriber processed/to process count is updated
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([$this->subscriber]);
    verify($sendingQueue->getCountTotal())->equals(1);
    verify($sendingQueue->getCountProcessed())->equals(1);
    verify($sendingQueue->getCountToProcess())->equals(0);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  public function testItUpdatesQueueSubscriberCountWhenNoneOfSubscribersExist() {
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, [123, 456,]);
    $this->sendingQueue->setCountTotal(2);
    $this->entityManager->persist($this->sendingQueue);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );
    $sendingQueueWorker->process();

    // queue subscriber processed/to process count is updated
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_UNPROCESSED))
      ->equals([]);
    verify($this->scheduledTask->getSubscribersByProcessed(ScheduledTaskSubscriberEntity::STATUS_PROCESSED))
      ->equals([]);
    verify($this->sendingQueue->getCountTotal())->equals(0);
    verify($this->sendingQueue->getCountProcessed())->equals(0);
    verify($this->sendingQueue->getCountToProcess())->equals(0);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotSendToTrashedSubscribers() {
    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );

    // newsletter is not sent to trashed subscriber
    $subscriber = $this->subscriber;
    $subscriber->setDeletedAt(Carbon::now());
    $this->entityManager->flush();
    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    verify($sendingQueue->getCountTotal())->equals(0);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  /**
   * @dataProvider dataForTestItSendsTransactionalEmails
   */
  public function testItSendsTransactionalEmails(string $subscriberStatus, bool $expectSending) {
    $this->newsletter->setType(NewsletterEntity::TYPE_AUTOMATION_TRANSACTIONAL);
    $this->newsletter->getNewsletterSegments()->clear();
    $this->entityManager->flush();

    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );

    $subscriber = $this->subscriber;
    $subscriber->setStatus($subscriberStatus);
    $this->entityManager->flush();
    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    verify($sendingQueue->getCountTotal())->equals($expectSending ? 1 : 0);
    // Transactional emails shouldn't update last sending at
    $this->subscribersRepository->refresh($subscriber);
    verify($subscriber->getLastSendingAt())->null();
  }

  public function dataForTestItSendsTransactionalEmails(): array {
    return [
      SubscriberEntity::STATUS_UNCONFIRMED => [SubscriberEntity::STATUS_UNCONFIRMED, true],
      SubscriberEntity::STATUS_SUBSCRIBED => [SubscriberEntity::STATUS_SUBSCRIBED, true],
      SubscriberEntity::STATUS_UNSUBSCRIBED => [SubscriberEntity::STATUS_UNSUBSCRIBED, true],
      SubscriberEntity::STATUS_BOUNCED => [SubscriberEntity::STATUS_BOUNCED, false],
      SubscriberEntity::STATUS_INACTIVE => [SubscriberEntity::STATUS_INACTIVE, true],
    ];
  }

  public function testItDoesNotSendToGloballyUnsubscribedSubscribers() {
    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );

    // newsletter is not sent to globally unsubscribed subscriber
    $subscriber = $this->subscriber;
    $subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();
    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    verify($sendingQueue->getCountTotal())->equals(0);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotSendToSubscribersUnsubscribedFromSegments() {
    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );

    // newsletter is not sent to subscriber unsubscribed from segment
    $subscriberSegment = $this->subscriber->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->persist($subscriberSegment);

    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    verify($sendingQueue->getCountTotal())->equals(0);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotSendToAllSubscribersRecipientWhoUnsubscribedFromEveryList(): void {
    $this->newsletter->getNewsletterSegments()->clear();
    (new NewsletterOptionFactory())->create($this->newsletter, NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS, '1');
    $subscriberSegment = $this->subscriber->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();
    $this->sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => Expected::never()]
    );

    $this->sendingQueueWorker->process();

    $this->sendingQueuesRepository->refresh($this->sendingQueue);
    verify($this->sendingQueue->getCountTotal())->equals(0);
  }

  public function testItDoesNotSendToInactiveSubscribers() {
    $sendingQueueWorker = $this->sendingQueueWorker;
    $sendingQueueWorker->mailerTask = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse]
    );

    // newsletter is not sent to inactive subscriber
    $subscriber = $this->subscriber;
    $subscriber->setStatus(SubscriberEntity::STATUS_INACTIVE);
    $this->entityManager->flush();
    $sendingQueueWorker->process();

    $sendingQueue = $this->sendingQueuesRepository->findOneById($this->sendingQueue->getId());
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $this->sendingQueuesRepository->refresh($sendingQueue);
    verify($sendingQueue->getCountTotal())->equals(0);
    $scheduledTask = $this->scheduledTasksRepository->findOneBySendingQueue($this->sendingQueue);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    verify($scheduledTask->getStatus())->equals(SendingQueueEntity::STATUS_COMPLETED);
  }

  public function testItPausesSendingWhenProcessedSubscriberListCannotBeUpdated() {
    $scheduledTaskSubscribersRepository = $this->createMock(ScheduledTaskSubscribersRepository::class);
    $scheduledTaskSubscribersRepository
      ->method('updateProcessedSubscribers')
      ->willThrowException(new \Exception());
    $sendingQueueWorker = $this->make(
      $this->getSendingQueueWorker()
    );
    $sendingQueueWorker->__construct(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $scheduledTaskSubscribersRepository,
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'sendBulk' => $this->mailerTaskDummyResponse,
        ]
      ),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $this->authorizedEmailsController,
      $this->superSendingController,
      $this->diContainer->get(MssSendingIssueTracker::class)
    );
    try {
      $sendingQueueWorker->sendNewsletters(
        $this->scheduledTask,
        $preparedSubscribers = [],
        $preparedNewsletters = [],
        $preparedSubscribers = [],
        $statistics = [],
        microtime(true)
      );
      $this->fail('Paused sending exception was not thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('Sending has been paused.');
    }
    $mailerLog = MailerLog::getMailerLog();
    verify($mailerLog['status'])->equals(MailerLog::STATUS_PAUSED);
    verify($mailerLog['error'])->equals(
      [
        'operation' => 'processed_list_update',
        'error_message' => "QUEUE-{$this->sendingQueue->getId()}-PROCESSED-LIST-UPDATE",
      ]
    );
  }

  public function testItDoesNotUpdateNewsletterHashDuringSending() {
    $originalHash = $this->newsletter->getHash();
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::once($this->mailerTaskDummyResponse),
        ]
      )
    );
    $sendingQueueWorker->process();

    // newsletter is sent and hash remains intact
    verify($this->newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
    verify($this->newsletter->getHash())->equals($originalHash);
  }

  public function testItAllowsSettingCustomBatchSize() {
    $customBatchSizeValue = 10;
    $filter = function() use ($customBatchSizeValue) {
      return $customBatchSizeValue;
    };
    $wp = new WPFunctions;
    $wp->addFilter('mailpoet_cron_worker_sending_queue_batch_size', $filter);
    $sendingQueueWorker = $this->getSendingQueueWorker();
    verify($sendingQueueWorker->getBatchSize())->equals($customBatchSizeValue);
    $wp->removeFilter('mailpoet_cron_worker_sending_queue_batch_size', $filter);
  }

  public function testItReschedulesBounceTaskWhenPlannedInFarFuture() {
    $task = (new ScheduledTaskFactory())->create(
      Bounce::TASK_TYPE,
      ScheduledTaskEntity::STATUS_SCHEDULED,
      Carbon::now()->millisecond(0)->addMonths(1)
    );

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(MailerTask::class, [$this->diContainer->get(MailerFactory::class)], [
        'send' => $this->mailerTaskDummyResponse,
      ])
    );
    $sendingQueueWorker->process();

    verify($task->getScheduledAt())->lessThan(Carbon::createFromTimestamp(WPFunctions::get()->currentTime('timestamp'))->addHours(42));
  }

  public function testDoesNotRescheduleBounceTaskWhenPlannedInNearFuture() {
    $inOneHour = Carbon::now()->millisecond(0)->addHours(1);
    $task = (new ScheduledTaskFactory())->create(
      Bounce::TASK_TYPE,
      ScheduledTaskEntity::STATUS_SCHEDULED,
      $inOneHour
    );

    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(MailerTask::class, [$this->diContainer->get(MailerFactory::class)], [
        'send' => $this->mailerTaskDummyResponse,
      ])
    );
    $sendingQueueWorker->process();

    verify($task->getScheduledAt())->equals($inOneHour);
  }

  public function testItPauseSendingTaskThatHasTrashedSegment() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, 'Subject With Trashed', NewsletterEntity::STATUS_SENDING);
    $queue = $this->createQueueWithTask($newsletter, null, ['html' => 'Hello', 'text' => 'Hello']);
    $segment = $this->createSegment('Segment test', SegmentEntity::TYPE_DEFAULT);
    $segment->setDeletedAt(new \DateTime());
    $this->entityManager->flush();
    $this->addSegmentToNewsletter($newsletter, $segment);

    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();

    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    $this->entityManager->refresh($task);
    $this->entityManager->refresh($newsletter);
    verify($task->getStatus())->equals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);
    verify($this->wp->getTransient(SendingQueueWorker::EMAIL_WITH_INVALID_SEGMENT_OPTION))->equals('Subject With Trashed');
  }

  public function testItPauseSendingTaskThatHasDeletedSegment() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, 'Subject With Deleted', NewsletterEntity::STATUS_SENDING);
    $queue = $this->createQueueWithTask($newsletter, null, ['html' => 'Hello', 'text' => 'Hello']);
    $segment = $this->createSegment('Segment test', SegmentEntity::TYPE_DEFAULT);
    $this->addSegmentToNewsletter($newsletter, $segment);
    $this->entityManager->createQueryBuilder()->delete(SegmentEntity::class, 's')
      ->where('s.id = :id')
      ->setParameter('id', $segment->getId())
      ->getQuery()
      ->execute();
    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();

    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    $this->entityManager->refresh($task);
    $this->entityManager->refresh($newsletter);
    verify($task->getStatus())->equals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);
    verify($this->wp->getTransient(SendingQueueWorker::EMAIL_WITH_INVALID_SEGMENT_OPTION))->equals('Subject With Deleted');
  }

  public function testItPausesSendingTaskWhenSenderAddressDoesNotMeetRequirements() {
    $contexts = [];
    $authorizedEmailControllerMock = $this->make(
      AuthorizedEmailsController::class,
      [
        'isSenderAddressValid' => function ($newsletter, $context = 'activation') use (&$contexts) {
          $contexts[] = $context;
          return false;
        },
      ]
    );
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker(null, $authorizedEmailControllerMock);
    $sendingQueueWorker->process();

    $this->entityManager->refresh($this->scheduledTask);
    $this->entityManager->refresh($this->newsletter);
    verify($contexts)->same(['sending', 'recheck']);
    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($this->scheduledTask->getPauseReason())->same(ScheduledTaskEntity::PAUSE_REASON_SENDER_DOMAIN);
    verify($this->newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);
  }

  public function testItDoesNotPauseSendingTaskWhenFreshSenderCheckPasses() {
    $contexts = [];
    $authorizedEmailControllerMock = $this->make(
      AuthorizedEmailsController::class,
      [
        'isSenderAddressValid' => function ($newsletter, $context = 'activation') use (&$contexts) {
          $contexts[] = $context;
          return $context === 'recheck';
        },
      ]
    );
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();

    $mailerMock = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => Expected::once($this->mailerTaskDummyResponse)]
    );
    $sendingQueueWorker = $this->getSendingQueueWorker($mailerMock, $authorizedEmailControllerMock);
    $sendingQueueWorker->process();

    $this->entityManager->refresh($this->scheduledTask);
    verify($contexts)->same(['sending', 'recheck']);
    verify($this->scheduledTask->getStatus())->notEquals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItDoesNotRequestFreshSenderCheckWhenCachedCheckPasses() {
    $contexts = [];
    $authorizedEmailControllerMock = $this->make(
      AuthorizedEmailsController::class,
      [
        'isSenderAddressValid' => function ($newsletter, $context = 'activation') use (&$contexts) {
          $contexts[] = $context;
          return true;
        },
      ]
    );
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();

    $mailerMock = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => Expected::once($this->mailerTaskDummyResponse)]
    );
    $sendingQueueWorker = $this->getSendingQueueWorker($mailerMock, $authorizedEmailControllerMock);
    $sendingQueueWorker->process();

    verify($contexts)->same(['sending']);
  }

  public function testItBacksOffFromTheShopWhenSenderDomainsCannotBeLoaded() {
    $this->settings->set('mta', ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'key']);
    $this->settings->set(Bridge::SUBSCRIPTION_TYPE_SETTING_NAME, null);
    set_transient(Subscribers::SUBSCRIBERS_COUNT_CACHE_KEY, AuthorizedSenderDomainController::UPPER_LIMIT + 1);
    set_transient(AuthorizedSenderDomainController::SENDER_DOMAINS_KEY, []);
    delete_transient(AuthorizedSenderDomainController::SENDER_DOMAINS_RELOAD_FAILED_KEY);

    $bridgeCalls = 0;
    $bridge = $this->make(Bridge::class, [
      'getRawSenderDomainData' => function () use (&$bridgeCalls) {
        $bridgeCalls++;
        return null;
      },
    ]);
    $senderDomainController = new AuthorizedSenderDomainController(
      $bridge,
      $this->diContainer->get(NewsletterStatisticsRepository::class),
      $this->settings,
      $this->diContainer->get(Subscribers::class),
      $this->wp
    );
    $authorizedEmailsController = new AuthorizedEmailsController(
      $this->settings,
      $bridge,
      $this->newslettersRepository,
      $senderDomainController,
      $this->wp
    );
    $this->newsletter->setSenderAddress('contact@unverified.com');
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();

    $mailerMock = $this->construct(
      MailerTask::class,
      [$this->diContainer->get(MailerFactory::class)],
      ['send' => $this->mailerTaskDummyResponse, 'sendBulk' => $this->mailerTaskDummyResponse]
    );
    $this->getSendingQueueWorker($mailerMock, $authorizedEmailsController)->process();

    $this->entityManager->refresh($this->scheduledTask);
    $this->scheduledTask->setStatus(null);
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();
    $this->getSendingQueueWorker($mailerMock, $authorizedEmailsController)->process();

    $this->entityManager->refresh($this->scheduledTask);
    delete_transient(Subscribers::SUBSCRIBERS_COUNT_CACHE_KEY);
    delete_transient(AuthorizedSenderDomainController::SENDER_DOMAINS_KEY);
    delete_transient(AuthorizedSenderDomainController::SENDER_DOMAINS_RELOAD_FAILED_KEY);
    verify($bridgeCalls)->same(1);
    verify($this->scheduledTask->getStatus())->notEquals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItGeneratesPartOfAnMD5CampaignIdStoredAsSendingQueueMeta() {
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    $meta = $this->sendingQueue->getMeta();
    verify(isset($meta['campaignId']))->true();
    $campaignId = $meta['campaignId'];
    verify(strlen($campaignId))->equals(16);
  }

  public function testItPassesCampaignIdToMailerViaExtraParamsMeta() {
    $mailerTaskExtraParams = [];
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams = []) use (&$mailerTaskExtraParams) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            $mailerTaskExtraParams = $extraParams;
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    $meta = $this->sendingQueue->getMeta();
    verify(isset($meta['campaignId']))->true();
    $campaignId = $meta['campaignId'];
    verify($mailerTaskExtraParams['meta']['campaign_id'])->equals($campaignId);
  }

  public function testItPassesTrackingConsentToMailerViaExtraParamsMeta() {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK,
      'By clicking here you opt out of open and click tracking.'
    );
    $this->entityManager->flush();

    $mailerTaskExtraParams = [];
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams = []) use (&$mailerTaskExtraParams) {
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            $mailerTaskExtraParams = $extraParams;
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    verify($mailerTaskExtraParams['meta']['tracking_consent'])->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
  }

  public function testItPassesAnonymousPreviewUrlToMailerViaExtraParamsMeta() {
    $mailerTaskExtraParams = [];
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(1, function($newsletter, $subscriber, $extraParams = []) use (&$mailerTaskExtraParams) {
            $mailerTaskExtraParams = $extraParams;
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    $expected = $this->diContainer->get(NewsletterUrl::class)
      ->getViewInBrowserUrl($this->newsletter, null, $this->sendingQueue, false);
    verify($mailerTaskExtraParams['meta']['preview_url'])->equals($expected);
    verify($mailerTaskExtraParams['meta']['preview_url'])->stringNotContainsString((string)$this->subscriber->getEmail());
  }

  public function testCampaignIdsAreTheSameForDifferentSubscribers() {
    $mailerTaskCampaignIds = [];
    $secondSubscriber = $this->createSubscriber('sub2@example.com', 'Subscriber', 'Two', [$this->segment]);
    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      [$this->subscriber->getId(), $secondSubscriber->getId()]
    );
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'send' => Expected::exactly(2, function($newsletter, $subscriber, $extraParams = []) use (&$mailerTaskCampaignIds) {
            // newsletter body should not be empty
            verify(!empty($newsletter['body']['html']))->true();
            verify(!empty($newsletter['body']['text']))->true();
            $mailerTaskCampaignIds[$subscriber] = $extraParams['meta']['campaign_id'];
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    $meta = $this->sendingQueue->getMeta();
    verify(isset($meta['campaignId']))->true();
    $campaignId = $meta['campaignId'];
    verify(count($mailerTaskCampaignIds))->equals(2);
    foreach (array_values($mailerTaskCampaignIds) as $mailerTaskCampaignId) {
      verify($mailerTaskCampaignId)->equals($campaignId);
    }
  }

  public function testItMarksNonCampaignEmailWithNoSubscribersToSendToAsInvalid() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_WELCOME, 'Subject With Deleted', NewsletterEntity::STATUS_SENDING);
    [$segment, $subscriber] = $this->createListWithSubscriber();
    $this->addSegmentToNewsletter($newsletter, $segment);
    $queue = $this->createQueueWithTask($newsletter, null, ['html' => 'Hello', 'text' => 'Hello']);
    $subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->persist($subscriber);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();

    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);

    verify($task->getStatus())->equals(ScheduledTaskEntity::STATUS_INVALID);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);
  }

  public function testItLogsWhenSendingReachesEndAndTaskHasAnUnexpectedState() {
    // No subscribers in queue to skip batch processing
    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      []
    );

    // To emulate unexpected task status change we switch task status to paused in mailer task mock
    $task = $this->scheduledTask;
    $em = $this->entityManager;
    $mailerTaskMock = $this->createMock(MailerTask::class);
    $mailerTaskMock
      ->expects($this->once())
      ->method('configureMailer')
      ->willReturnCallback(function() use ($task, $em) {
        $task->setStatus(ScheduledTaskEntity::STATUS_PAUSED);
        $em->flush();
      });

    $sendingQueueWorker = $this->getSendingQueueWorker($mailerTaskMock);
    $sendingQueueWorker->process();

    $logs = $this->entityManager->getRepository(LogEntity::class)->findAll();
    $log = $logs[0] ?? null;
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getLevel())->equals(Logger::ERROR);
    verify($log->getMessage())->stringContainsString('The sending task finished in an unexpected state and was left as it is (Sending task reached end of processing in sending queue worker in an unexpected state.).');
    verify($log->getMessage())->stringContainsString('"task_id":' . $task->getId());
  }

  public function testProcessMarksScheduledTaskInProgressAsFalseWhenProperlyProcessingTask() {
    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();
    $this->assertSame(false, $this->scheduledTask->getInProgress());
  }

  public function testProcessMarksScheduledTaskProgressAsFinishedWhenThereIsAnErrorProcessingTask() {
    $mailerTask = $this->createMock(MailerTask::class);
    $mailerTask
      ->method('send')
      ->willThrowException(new \Exception());
    $mailerTask
      ->method('getProcessingMethod')
      ->willReturn('individual');
    $sendingQueueWorker = $this->getSendingQueueWorker($mailerTask);

    try {
      $sendingQueueWorker->process();
    } catch (\Exception $e) {
      // do nothing
    }

    $this->assertSame(false, $this->scheduledTask->getInProgress());
  }

  public function testItCanProcessPostNotificationHistoryWithoutPosts() {
    // Cleanup data from self::before
    $this->truncateEntity(NewsletterEntity::class);
    $this->truncateEntity(SendingQueueEntity::class);
    $this->truncateEntity(ScheduledTaskEntity::class);
    $this->entityManager->clear();

    // Prepare post notification history for sending
    // The body added via createNewsletter doesn't contain ALC block so there will be no posts inserted and the newsletter will be deleted
    $parentNewsletter = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, 'Post Notification', NewsletterEntity::STATUS_ACTIVE);
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, 'To Delete', NewsletterEntity::STATUS_SENDING);
    $newsletter->setParent($parentNewsletter);
    $queue = $this->createQueueWithTask($newsletter);
    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();

    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    // Re-fetch newsletter, task and queue from DB and verify they were deleted
    verify($this->entityManager->find(ScheduledTaskEntity::class, $task->getId()))->null();
    verify($this->entityManager->find(SendingQueueEntity::class, $queue->getId()))->null();
    verify($this->entityManager->find(NewsletterEntity::class, $newsletter->getId()))->null();
  }

  public function testItMarksPostNotificationAsSentWhenSendingStoppedAfterTheLastSubscriber(): void {
    $processedAt = Carbon::now()->millisecond(0)->subDay();
    $this->completeTaskOfUnfinishedPostNotification($processedAt);

    $this->getWorkerExpectingSends(0)->process();

    $this->entityManager->refresh($this->newsletter);
    $this->entityManager->refresh($this->sendingQueue);
    verify($this->newsletter->getStatus())->same(NewsletterEntity::STATUS_SENT);
    verify($this->newsletter->getSentAt())->equals($processedAt);
    verify($this->sendingQueue->getCountProcessed())->same(3);
    verify($this->sendingQueue->getCountToProcess())->same(0);
    verify($this->sendingQueue->getCountTotal())->same(3);
  }

  public function testItKeepsTheDatesOfAnInterruptedPostNotification(): void {
    $processedAt = Carbon::now()->millisecond(0)->subDays(2);
    $updatedAt = Carbon::now()->millisecond(0)->subDay();
    $this->completeTaskOfUnfinishedPostNotification($processedAt, $updatedAt);

    $this->getWorkerExpectingSends(0)->process();

    $this->entityManager->refresh($this->newsletter);
    $this->entityManager->refresh($this->scheduledTask);
    verify($this->newsletter->getSentAt())->equals($processedAt);
    verify($this->scheduledTask->getUpdatedAt())->equals($updatedAt);
    verify($this->scheduledTask->getInProgress())->false();
  }

  public function testItMarksInterruptedPostNotificationAsSentWhenAnotherPluginFailsOnPostUpdates(): void {
    $this->completeTaskOfUnfinishedPostNotification(Carbon::now()->millisecond(0)->subDay());
    $postId = $this->wp->wpInsertPost(['post_title' => 'Email', 'post_type' => 'mailpoet_email']);
    $this->newsletter->setWpPost($this->entityManager->getReference(WpPostEntity::class, $postId));
    $this->entityManager->flush();
    $fail = function() {
      throw new \Exception('Another plugin failed');
    };

    $this->wp->addAction('save_post', $fail);
    try {
      $this->getWorkerExpectingSends(0)->process();
    } finally {
      $this->wp->removeAction('save_post', $fail);
    }

    $this->entityManager->refresh($this->newsletter);
    verify($this->newsletter->getStatus())->same(NewsletterEntity::STATUS_SENT);
  }

  public function testItDoesNotTouchPostNotificationThatAnotherWorkerMayBeFinishing(): void {
    $this->completeTaskOfUnfinishedPostNotification(Carbon::now()->millisecond(0)->subSeconds(10));

    $this->getWorkerExpectingSends(0)->process();

    $this->entityManager->refresh($this->newsletter);
    verify($this->newsletter->getStatus())->same(NewsletterEntity::STATUS_SENDING);
  }

  public function testItTriggersAutomationEmailSentHook(): void {
    $hookTriggered = false;
    $hook = function() use (&$hookTriggered) {
      $hookTriggered = true;
    };
    $this->wp->addAction('mailpoet_automation_email_sent', $hook, 1);

    $this->scheduledTask->setMeta(['automation' => ['id' => 1, 'run_id' => 1, 'step_id' => 'abc', 'run_number' => 1]]);
    $this->entityManager->flush();

    $sendingQueueWorker = $this->getSendingQueueWorker();
    $sendingQueueWorker->process();

    $this->assertSame(true, $hookTriggered);
  }

  public function testItStampsEachSentRowWithWhetherTheOpenPixelWentOut() {
    $this->settings->set(TrackingConsentController::SETTING_SUBSCRIBER_CHOICE, TrackingConsentController::CHOICE_ASK_NEW);
    $granted = $this->createSubscriberWithConsent('granted@example.com', SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $denied = $this->createSubscriberWithConsent('denied@example.com', SubscriberEntity::TRACKING_CONSENT_DENIED);
    $unknown = $this->createSubscriberWithConsent('unknown@example.com', SubscriberEntity::TRACKING_CONSENT_UNKNOWN);

    $pixelSent = $this->processAndRecordPixels([$granted, $denied, $unknown]);

    verify($this->getStoredSentWithTracking($granted))->equals(1);
    verify($this->getStoredSentWithTracking($denied))->equals(0);
    verify($this->getStoredSentWithTracking($unknown))->equals(1);
    foreach ([$granted, $denied, $unknown] as $subscriber) {
      verify($this->getStoredSentWithTracking($subscriber))->equals($pixelSent[$subscriber->getEmail()] ? 1 : 0);
    }
  }

  public function testItStampsNeverAskedRecipientsAsNotTrackedWhenAskingEveryone() {
    $this->settings->set(TrackingConsentController::SETTING_SUBSCRIBER_CHOICE, TrackingConsentController::CHOICE_ASK_ALL);
    $unknown = $this->createSubscriberWithConsent('unknown@example.com', SubscriberEntity::TRACKING_CONSENT_UNKNOWN);

    $pixelSent = $this->processAndRecordPixels([$unknown]);

    verify($pixelSent[$unknown->getEmail()])->false();
    verify($this->getStoredSentWithTracking($unknown))->equals(0);
  }

  public function testItStampsEveryRecipientAsNotTrackedWhenSiteWideTrackingIsOff() {
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    $granted = $this->createSubscriberWithConsent('granted@example.com', SubscriberEntity::TRACKING_CONSENT_GRANTED);

    $pixelSent = $this->processAndRecordPixels([$granted]);

    verify($pixelSent[$granted->getEmail()])->false();
    verify($this->getStoredSentWithTracking($granted))->equals(0);
  }

  /**
   * During a plugin update new code can run before the migration adds the column.
   */
  public function testItFinishesSendingAndKeepsTheSentRowsWhenTheColumnDoesNotExistYet() {
    $granted = $this->createSubscriberWithConsent('granted@example.com', SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $denied = $this->createSubscriberWithConsent('denied@example.com', SubscriberEntity::TRACKING_CONSENT_DENIED);
    $table = $this->entityManager->getClassMetadata(StatisticsNewsletterEntity::class)->getTableName();
    $connection = $this->entityManager->getConnection();
    $connection->executeStatement("ALTER TABLE `{$table}` DROP INDEX `newsletter_id_sent_with_tracking`, DROP COLUMN `sent_with_tracking`");

    try {
      ob_start();
      $this->processAndRecordPixels([$granted, $denied]);
      $output = ob_get_clean();
      $sentRows = $connection->fetchOne("SELECT COUNT(*) FROM `{$table}` WHERE newsletter_id = ?", [$this->newsletter->getId()]);
    } finally {
      $connection->executeStatement(
        "ALTER TABLE `{$table}` ADD COLUMN `sent_with_tracking` tinyint(1) NOT NULL DEFAULT 1, ADD INDEX `newsletter_id_sent_with_tracking` (`newsletter_id`, `sent_with_tracking`, `queue_id`)"
      );
    }

    verify($output)->equals('');
    verify($sentRows)->equals(2);
    $this->entityManager->clear();
    $task = $this->scheduledTasksRepository->findOneById($this->scheduledTask->getId());
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    verify($task->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
    $newsletter = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
  }

  private function createSubscriberWithConsent(string $email, string $consent): SubscriberEntity {
    $subscriber = $this->createSubscriber($email, 'First', 'Last', [$this->segment]);
    $subscriber->setTrackingConsent($consent);
    $this->entityManager->flush();
    return $subscriber;
  }

  /**
   * @param SubscriberEntity[] $subscribers
   * @return array<string, bool> email => whether the sent HTML carried the open pixel
   */
  private function processAndRecordPixels(array $subscribers): array {
    $this->scheduledTaskSubscribersRepository->setSubscribers(
      $this->scheduledTask,
      array_map(fn(SubscriberEntity $subscriber) => (int)$subscriber->getId(), $subscribers)
    );
    $emails = array_map(fn(SubscriberEntity $subscriber) => (string)$subscriber->getEmail(), $subscribers);
    $pixelSent = [];
    $sendingQueueWorker = $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        [
          'getProcessingMethod' => 'individual',
          'send' => Expected::exactly(count($subscribers), function($newsletter, $subscriber) use (&$pixelSent, $emails) {
            foreach ($emails as $email) {
              if (strpos($subscriber, $email) !== false) {
                $pixelSent[$email] = strpos($newsletter['body']['html'], 'action=' . Track::ACTION_OPEN) !== false;
              }
            }
            return $this->mailerTaskDummyResponse;
          }),
        ]
      )
    );
    $sendingQueueWorker->process();
    return $pixelSent;
  }

  private function getStoredSentWithTracking(SubscriberEntity $subscriber): int {
    $table = $this->entityManager->getClassMetadata(StatisticsNewsletterEntity::class)->getTableName();
    $value = $this->entityManager->getConnection()->fetchOne(
      "SELECT sent_with_tracking FROM `{$table}` WHERE newsletter_id = ? AND subscriber_id = ?",
      [$this->newsletter->getId(), $subscriber->getId()]
    );
    $this->assertIsNumeric($value, 'No sent row was written for this recipient.');
    return (int)$value;
  }

  private function createNewsletter(string $type, $subject, string $status = NewsletterEntity::STATUS_DRAFT): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setType($type);
    $newsletter->setSubject($subject);
    $newsletter->setBody(Fixtures::get('newsletter_body_template'));
    $newsletter->setStatus($status);
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    return $newsletter;
  }

  private function createSubscriber(string $email, string $firstName, string $lastName, $segments = []): SubscriberEntity {
    $subscriber = (new SubscriberFactory())
      ->withEmail($email)
      ->withFirstName($firstName)
      ->withLastName($lastName)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSource(Source::ADMINISTRATOR)
      ->withSegments($segments)
      ->create();

    return $subscriber;
  }

  private function createSegment(string $name, string $type): SegmentEntity {
    $segment = new SegmentEntity($name, $type, 'Description');
    $this->entityManager->persist($segment);
    $this->entityManager->flush();
    return $segment;
  }

  private function addSegmentToNewsletter(NewsletterEntity $newsletter, SegmentEntity $segment) {
    $newsletterSegment = new NewsletterSegmentEntity($newsletter, $segment);
    $newsletter->getNewsletterSegments()->add($newsletterSegment);
    $this->entityManager->persist($newsletterSegment);
    $this->entityManager->flush();
  }

  public function testItHoldsStandardNewsletterOverdueByMoreThanThreshold() {
    $this->makeTaskDueHoursAgo(25);

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
    verify($this->scheduledTask->getInProgress())->false();
    verify($this->sendingQueue->getNewsletterRenderedBody())->null();
    verify($this->sendingQueue->getCountProcessed())->equals(0);
  }

  public function testItSendsNewsletterOverdueByLessThanThreshold() {
    $this->makeTaskDueHoursAgo(23);

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotTouchOverdueTaskThatIsStillScheduled() {
    $this->makeTaskDueHoursAgo(25);
    $this->scheduledTask->setStatus(ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(0)->process();

    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_SCHEDULED);
    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItDoesNotHoldCampaignThatAlreadySentToSomeone() {
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setCountProcessed(1);
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getPauseReason())->null();
    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  public function testItSendsConfirmedOverdueCampaign() {
    $this->makeTaskDueHoursAgo(25);
    $this->scheduledTask->setOverdueSendConfirmed(true);
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
    verify($this->scheduledTask->isOverdueSendConfirmed())->true();
  }

  public function testItSendsHeldCampaignOnceItIsConfirmedAndResumed() {
    $this->makeTaskDueHoursAgo(25);
    $this->getWorkerExpectingSends(0)->process();
    $this->assertTaskHeld($this->scheduledTask);

    $this->scheduledTask->setOverdueSendConfirmed(true);
    $this->scheduledTask->setStatus(null);
    $this->entityManager->flush();
    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
    verify($this->scheduledTask->isOverdueSendConfirmed())->true();
  }

  public function testItDoesNotHoldLatestNewsletterReplay() {
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setMeta([NewsletterReplayMetadata::LATEST_NEWSLETTER_REPLAY => true]);
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItDoesNotHoldWelcomeEmail() {
    $this->newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $this->newsletter->getNewsletterSegments()->clear();
    $this->makeTaskDueHoursAgo(25);

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItHoldsPostNotificationHistoryBeforeAllocatingPosts() {
    $parent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, 'Post Notification', NewsletterEntity::STATUS_ACTIVE);
    $this->newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $this->newsletter->setParent($parent);
    $this->makeTaskDueHoursAgo(25);

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
    verify($this->sendingQueue->getNewsletterRenderedBody())->null();
    $postsTable = $this->entityManager->getClassMetadata(\MailPoet\Entities\NewsletterPostEntity::class)->getTableName();
    verify($this->entityManager->getConnection()->fetchOne("SELECT COUNT(*) FROM $postsTable"))->equals(0);
  }

  public function testItHoldsReEngagementEmail() {
    $this->newsletter->setType(NewsletterEntity::TYPE_RE_ENGAGEMENT);
    $this->makeTaskDueHoursAgo(25);

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
  }

  public function testItHoldsLegacyTaskWithoutScheduledTimeByCreationTime() {
    $this->scheduledTask->setScheduledAt(null);
    $this->scheduledTask->setCreatedAt(Carbon::now()->subDays(2));
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
  }

  public function testItDoesNotHoldWhenTheHoldIsFilteredOff() {
    $this->makeTaskDueHoursAgo(25);
    $callback = '__return_false';
    add_filter('mailpoet_hold_overdue_campaigns', $callback);
    try {
      $this->getWorkerExpectingSends(1)->process();
    } finally {
      remove_filter('mailpoet_hold_overdue_campaigns', $callback);
    }

    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItDoesNotHoldWhenThresholdIsZero() {
    $this->makeTaskDueHoursAgo(25);
    $callback = '__return_zero';
    add_filter('mailpoet_overdue_campaign_threshold', $callback);
    try {
      $this->getWorkerExpectingSends(1)->process();
    } finally {
      remove_filter('mailpoet_overdue_campaign_threshold', $callback);
    }

    verify($this->scheduledTask->getPauseReason())->null();
  }

  public function testItUsesTheFilteredThreshold() {
    $this->makeTaskDueHoursAgo(2);
    $callback = function() {
      return 3600;
    };
    add_filter('mailpoet_overdue_campaign_threshold', $callback);
    try {
      $this->getWorkerExpectingSends(0)->process();
    } finally {
      remove_filter('mailpoet_overdue_campaign_threshold', $callback);
    }

    $this->assertTaskHeld($this->scheduledTask);
  }

  public function testItHoldsWholeTimeZoneCampaignWhenAnotherBatchIsOverdue() {
    $campaignId = 'campaign-1';
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setMeta($this->getTimeZoneMeta($campaignId));
    $second = $this->addTimeZoneBatch($campaignId, Carbon::now()->subHours(23));
    // The worker reaches the batch that is not yet 24 hours late first
    $this->setTaskUpdatedAt($this->scheduledTask, Carbon::now()->subMinutes(5));
    $this->setTaskUpdatedAt($this->getBatchTask($second), Carbon::now()->subMinutes(10));

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
    $this->assertTaskHeld($this->getBatchTask($second));
    // The batch that was held together with the first one is not rendered afterwards
    verify($this->sendingQueue->getNewsletterRenderedBody())->null();
  }

  public function testItHoldsFutureTimeZoneBatchesWithTheRunningOne() {
    $campaignId = 'campaign-2';
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setMeta($this->getTimeZoneMeta($campaignId));
    $future1 = $this->addTimeZoneBatch($campaignId, Carbon::now()->addHours(2), ScheduledTaskEntity::STATUS_SCHEDULED);
    $future2 = $this->addTimeZoneBatch($campaignId, Carbon::now()->addHours(5), ScheduledTaskEntity::STATUS_SCHEDULED);

    $this->getWorkerExpectingSends(0)->process();

    $this->assertTaskHeld($this->scheduledTask);
    $this->assertTaskHeld($this->getBatchTask($future1));
    $this->assertTaskHeld($this->getBatchTask($future2));

    $this->diContainer->get(TimeZoneCampaignScheduler::class)->resumeCampaign($this->sendingQueue);

    verify($this->scheduledTask->getStatus())->null();
    verify($this->scheduledTask->getPauseReason())->null();
    verify($this->getBatchTask($future1)->getStatus())->equals(ScheduledTaskEntity::STATUS_SCHEDULED);
    verify($this->getBatchTask($future1)->getPauseReason())->null();
    verify($this->getBatchTask($future2)->getStatus())->equals(ScheduledTaskEntity::STATUS_SCHEDULED);
  }

  public function testItDoesNotHoldTimeZoneCampaignThatAlreadyStarted() {
    $campaignId = 'campaign-3';
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setMeta($this->getTimeZoneMeta($campaignId));
    $this->addTimeZoneBatch($campaignId, Carbon::now()->subHours(30), ScheduledTaskEntity::STATUS_COMPLETED, 1);

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getPauseReason())->null();
    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  public function testItDoesNotHoldTimeZoneCampaignWithBatchSendingRightNow() {
    $campaignId = 'campaign-3b';
    $this->makeTaskDueHoursAgo(25);
    $this->sendingQueue->setMeta($this->getTimeZoneMeta($campaignId));
    $midSendBatch = $this->addTimeZoneBatch($campaignId, Carbon::now()->addHours(1), null, 1);
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->getBatchTask($midSendBatch), []);

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getPauseReason())->null();
    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  public function testItSendsConfirmedTimeZoneBatch() {
    $campaignId = 'campaign-4';
    $this->makeTaskDueHoursAgo(25);
    $this->scheduledTask->setOverdueSendConfirmed(true);
    $this->sendingQueue->setMeta($this->getTimeZoneMeta($campaignId));
    $this->addTimeZoneBatch($campaignId, Carbon::now()->addHours(3), ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->entityManager->flush();

    $this->getWorkerExpectingSends(1)->process();

    verify($this->scheduledTask->getStatus())->equals(ScheduledTaskEntity::STATUS_COMPLETED);
  }

  private function getWorkerExpectingSends(int $sends): SendingQueueWorker {
    return $this->getSendingQueueWorker(
      $this->construct(
        MailerTask::class,
        [$this->diContainer->get(MailerFactory::class)],
        ['send' => $sends === 0 ? Expected::never() : Expected::exactly($sends, function() {
          return $this->mailerTaskDummyResponse;
        })]
      )
    );
  }

  private function completeTaskOfUnfinishedPostNotification(\DateTimeInterface $processedAt, ?\DateTimeInterface $updatedAt = null): void {
    $parent = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION, 'Post Notification', NewsletterEntity::STATUS_ACTIVE);
    $this->newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $this->newsletter->setParent($parent);
    $this->newsletter->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->sendingQueue->setCountProcessed(2);
    $this->sendingQueue->setCountToProcess(1);
    $this->sendingQueue->setCountTotal(3);
    $this->scheduledTask->setStatus(ScheduledTaskEntity::STATUS_COMPLETED);
    $this->scheduledTask->setInProgress(true);
    $this->scheduledTask->setProcessedAt($processedAt);
    $this->entityManager->flush();
    $this->setTaskUpdatedAt($this->scheduledTask, $updatedAt ?? $processedAt);
  }

  private function makeTaskDueHoursAgo(int $hours): void {
    $this->scheduledTask->setScheduledAt(Carbon::now()->subHours($hours));
    $this->entityManager->flush();
  }

  private function assertTaskHeld(ScheduledTaskEntity $task): void {
    $this->entityManager->refresh($task);
    verify($task->getStatus())->equals(ScheduledTaskEntity::STATUS_PAUSED);
    verify($task->getPauseReason())->equals(ScheduledTaskEntity::PAUSE_REASON_OVERDUE);
    verify((bool)$task->getInProgress())->false();
  }

  private function getTimeZoneMeta(string $campaignId): array {
    return [
      TimeZoneCampaignScheduler::META_SEND_BY_TIMEZONE => true,
      TimeZoneCampaignScheduler::META_TIMEZONE_CAMPAIGN_ID => $campaignId,
    ];
  }

  private function addTimeZoneBatch(string $campaignId, \DateTimeInterface $scheduledAt, ?string $status = null, int $countProcessed = 0): SendingQueueEntity {
    $queue = $this->createQueueWithTask($this->newsletter, $status);
    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    $task->setScheduledAt($scheduledAt);
    $queue->setMeta($this->getTimeZoneMeta($campaignId));
    $queue->setCountProcessed($countProcessed);
    $this->scheduledTaskSubscribersRepository->setSubscribers($task, [$this->subscriber->getId()]);
    $this->entityManager->flush();
    return $queue;
  }

  private function getBatchTask(SendingQueueEntity $queue): ScheduledTaskEntity {
    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    return $task;
  }

  private function setTaskUpdatedAt(ScheduledTaskEntity $task, \DateTimeInterface $updatedAt): void {
    $table = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement(
      "UPDATE $table SET updated_at = :updatedAt WHERE id = :id",
      ['updatedAt' => $updatedAt->format('Y-m-d H:i:s'), 'id' => $task->getId()]
    );
    $this->entityManager->refresh($task);
  }

  private function createQueueWithTask(NewsletterEntity $newsletter, $status = null, $body = null): SendingQueueEntity {
    $task = new ScheduledTaskEntity();
    $task->setType(SendingQueueWorker::TASK_TYPE);
    $task->setStatus($status);
    $this->entityManager->persist($task);

    $queue = new SendingQueueEntity();
    $queue->setNewsletter($newsletter);
    $queue->setTask($task);
    if ($body) {
      $queue->setNewsletterRenderedBody($body);
    }
    $this->entityManager->persist($queue);
    $newsletter->getQueues()->add($queue);

    $this->entityManager->flush();
    $this->entityManager->refresh($queue); // I'm not sure why calling refresh() here is needed and why the tests fail without it (calling $task->getSendingQueue() returns null)
    return $queue;
  }

  private function getSendingQueueWorker($mailerMock = null, $authorizedEmailControllerMock = null, ?MssSendingIssueTracker $sendingIssueTracker = null): SendingQueueWorker {
    return new SendingQueueWorker(
      $this->sendingErrorHandler,
      $this->sendingThrottlingHandler,
      $this->statsNotificationsWorker,
      $this->loggerFactory,
      $this->cronHelper,
      $this->subscribersFinder,
      $this->segmentsRepository,
      $this->wp,
      $this->tasksLinks,
      $this->scheduledTasksRepository,
      $this->scheduledTaskSubscribersRepository,
      $mailerMock ?? $this->diContainer->get(MailerTask::class),
      $this->subscribersRepository,
      $this->sendingQueuesRepository,
      $this->entityManager,
      $this->statisticsNewslettersRepository,
      $authorizedEmailControllerMock ?? $this->authorizedEmailsController,
      $this->superSendingController,
      $sendingIssueTracker ?? $this->diContainer->get(MssSendingIssueTracker::class),
      $this->diContainer->get(TimeZoneCampaignScheduler::class),
      false,
      null,
      $this->diContainer->get(OverdueCampaignHold::class)
    );
  }

  private function enableMssTemplatedSending(): void {
    $this->settings->set(SuperSendingController::SETTING_NAME . '.enabled', '1');
  }

  private function disableMssTemplatedSending(): void {
    $this->settings->set(SuperSendingController::SETTING_NAME . '.enabled', '');
  }

  private function createListWithSubscriber(): array {
    $segmentFactory = new SegmentFactory();
    $segmentName = 'List ' . Security::generateRandomString();
    $segment = $segmentFactory->withName($segmentName)->create();

    $subscriberFactory = new SubscriberFactory();
    $subscriberEmail = Security::generateRandomString() . '@domain.com';
    $subscriberFirstName = 'John';
    $subscriberLastName = 'Doe';
    $subscriber = $subscriberFactory->withSegments([$segment])
      ->withEmail($subscriberEmail)
      ->withFirstName($subscriberFirstName)
      ->withLastName($subscriberLastName)
      ->create();
    return [$segment, $subscriber];
  }
}
