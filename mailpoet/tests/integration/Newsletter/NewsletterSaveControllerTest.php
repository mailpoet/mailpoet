<?php declare(strict_types = 1);

namespace MailPoet\Newsletter;

use Codeception\Util\Fixtures;
use MailPoet\API\JSON\Error as APIError;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\WpPostEntity;
use MailPoet\Newsletter\Scheduler\PostNotificationScheduler;
use MailPoet\Newsletter\Scheduler\Scheduler;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Newsletter\Sending\TimeZoneCampaignScheduler;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\NewsletterOption;
use MailPoet\Test\DataFactories\NewsletterOptionField;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\StoredObject;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class NewsletterSaveControllerTest extends \MailPoetTest {
  /** @var NewsletterSaveController */
  private $saveController;

  /** @var Scheduler */
  private $scheduler;

  public function _before() {
    parent::_before();
    $this->saveController = $this->diContainer->get(NewsletterSaveController::class);
    $this->scheduler = $this->diContainer->get(Scheduler::class);
  }

  public function testItCanSaveANewsletter() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'type' => 'Updated type',
      'subject' => 'Updated subject',
      'preheader' => 'Updated preheader',
      'body' => '{"value": "Updated body"}',
      'sender_name' => 'Updated sender name',
      'sender_address' => 'Updated sender address',
      'reply_to_name' => 'Updated reply-to name',
      'reply_to_address' => 'Updated reply-to address',
      'ga_campaign' => 'Updated GA campaign',
    ];

    $newsletter = $this->saveController->save($newsletterData);
    verify($newsletter->getType())->equals('Updated type');
    verify($newsletter->getSubject())->equals('Updated subject');
    verify($newsletter->getPreheader())->equals('Updated preheader');
    verify($newsletter->getBody())->equals(['value' => 'Updated body']);
    verify($newsletter->getSenderName())->equals('Updated sender name');
    verify($newsletter->getSenderAddress())->equals('Updated sender address');
    verify($newsletter->getReplyToName())->equals('Updated reply-to name');
    verify($newsletter->getReplyToAddress())->equals('Updated reply-to address');
    verify($newsletter->getGaCampaign())->equals('Updated GA campaign');
  }

  public function testItSavesGaCampaignAsPlainText() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletter = $this->saveController->save([
      'id' => $newsletter->getId(),
      'ga_campaign' => '<b>Spring</b> sale 50%cashback',
    ]);
    verify($newsletter->getGaCampaign())->equals('Spring sale 50%cashback');
  }

  public function testItCanSaveANewsletterWithEmojis() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'type' => 'Updated type',
      'subject' => 'Subject',
      'body' => '{"value": "Updated 🙈body"}',
      'sender_name' => 'Updated sender name',
      'sender_address' => 'Updated sender address',
    ];

    $newsletter = $this->saveController->save($newsletterData);
    verify($newsletter->getBody())->equals(['value' => 'Updated 🙈body']);
  }

  public function testItStripsDisallowedMarkupFromTextBlocks() {
    $body = '{"content":{"blocks":[{"type":"text","text":"<p>Hello</p><script>alert(1)</script>"}]}}';

    $result = $this->saveController->decodeAndSanitizeBody($body);

    $this->assertIsArray($result);
    verify($result['content']['blocks'][0]['text'])->stringContainsString('<p>Hello</p>');
    verify($result['content']['blocks'][0]['text'])->stringNotContainsString('<script');
  }

  public function testItReturnsNullForUndecodableBody() {
    verify($this->saveController->decodeAndSanitizeBody('not json'))->null();
  }

  public function testItDoesNotRerenderPostNotificationsUponUpdate() {
    $this->createPostNotificationOptions();
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION);
    $this->createQueueWithTask($newsletter);

    $newsletterData = [
      'id' => $newsletter->getId(),
      'subject' => 'My Updated Newsletter',
      'body' => Fixtures::get('newsletter_body_template'),
    ];

    $newsletter = $this->saveController->save($newsletterData);
    $updatedQueue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $updatedQueue); // PHPStan
    verify($updatedQueue->getNewsletterRenderedSubject())->null();
    verify($updatedQueue->getNewsletterRenderedBody())->null();
  }

  public function testItCanRerenderQueueUponSave() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $this->createQueueWithTask($newsletter);

    $newsletterData = [
      'id' => $newsletter->getId(),
      'subject' => 'My Updated Newsletter',
      'body' => Fixtures::get('newsletter_body_template'),
    ];

    $this->saveController->save($newsletterData);
    $updatedQueue = $newsletter->getLatestQueue();
    $this->assertInstanceOf(SendingQueueEntity::class, $updatedQueue); // PHPStan
    verify($updatedQueue->getNewsletterRenderedSubject())->same('My Updated Newsletter');
    verify($updatedQueue->getNewsletterRenderedBody())->arrayHasKey('html');
    verify($updatedQueue->getNewsletterRenderedBody())->arrayHasKey('text');
  }

  public function testItCanUpdatePostNotificationScheduleUponSave() {
    $this->createPostNotificationOptions();
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'type' => NewsletterEntity::TYPE_NOTIFICATION,
      'subject' => 'Newsletter',
      'options' => [
        'intervalType' => PostNotificationScheduler::INTERVAL_WEEKLY,
        'timeOfDay' => '50400',
        'weekDay' => '1',
        'monthDay' => '0',
        'nthWeekDay' => '1',
        'schedule' => '0 14 * * 1',
      ],
    ];
    $newsletter = $this->saveController->save($newsletterData);
    $scheduleOption = $newsletter->getOptions()->filter(function (?NewsletterOptionEntity $newsletterOption = null) {
      if ($newsletterOption === null) return false; // PHPStan
      $optionField = $newsletterOption->getOptionField();
      return $optionField && $optionField->getName() === 'schedule';
    })->first();

    $this->assertInstanceOf(NewsletterOptionEntity::class, $scheduleOption); // PHPStan
    verify($scheduleOption->getValue())->equals('0 14 * * 1');

    // schedule should be recalculated when options change
    $newsletterData['options']['intervalType'] = PostNotificationScheduler::INTERVAL_IMMEDIATELY;
    $savedNewsletter = $this->saveController->save($newsletterData);

    $scheduleOption = $savedNewsletter->getOptions()->filter(function (?NewsletterOptionEntity $newsletterOption = null) {
      if ($newsletterOption === null) return false; // PHPStan
      $optionField = $newsletterOption->getOptionField();
      return $optionField && $optionField->getName() === 'schedule';
    })->first();

    $this->assertInstanceOf(NewsletterOptionEntity::class, $scheduleOption); // PHPStan
    verify($scheduleOption->getValue())->equals('* * * * *');
  }

  public function testItCanUpdateArchiveVisibilityOptionUponSave(): void {
    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'type' => NewsletterEntity::TYPE_STANDARD,
      'subject' => 'Newsletter',
      'options' => [
        NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '1',
      ],
    ];

    $savedNewsletter = $this->saveController->save($newsletterData);
    verify($savedNewsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('1');

    $newsletterData['options'][NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE] = '0';
    $savedNewsletter = $this->saveController->save($newsletterData);
    verify($savedNewsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('0');
  }

  public function testItCanReschedulePreviouslyScheduledSendingQueueJobs() {
    $this->createPostNotificationOptions();

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_NOTIFICATION);

    $currentTime = Carbon::now();
    $queue1 = $this->createQueueWithTask($newsletter);
    $task1 = $queue1->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task1); // PHPStan
    $task1->setScheduledAt($currentTime);

    $queue2 = $this->createQueueWithTask($newsletter);
    $task2 = $queue2->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task2); // PHPStan
    $task2->setStatus(null);

    $this->entityManager->flush();

    $newsletterData = [
      'id' => $newsletter->getId(),
      'type' => NewsletterEntity::TYPE_NOTIFICATION,
      'subject' => 'Newsletter',
      'options' => [
        // weekly on Monday @ 7am
        'intervalType' => PostNotificationScheduler::INTERVAL_WEEKLY,
        'timeOfDay' => '25200',
        'weekDay' => '1',
        'monthDay' => '0',
        'nthWeekDay' => '1',
        'schedule' => '0 7 * * 1',
      ],
    ];

    $newsletter = $this->saveController->save($newsletterData);
    $scheduleOption = $newsletter->getOptions()->filter(function (?NewsletterOptionEntity $newsletterOption = null) {
      if ($newsletterOption === null) return false; // PHPStan
      $optionField = $newsletterOption->getOptionField();
      return $optionField && $optionField->getName() === 'schedule';
    })->first();
    verify($task1->getScheduledAt())->notEquals($currentTime);
    $this->assertInstanceOf(NewsletterOptionEntity::class, $scheduleOption); // PHPStan

    verify($task1->getScheduledAt())->equals($this->scheduler->getNextRunDate($scheduleOption->getValue()));
    verify($task2->getScheduledAt())->null();
  }

  public function testItCanModifySegmentsOfExistingNewsletter() {
    $segment = new SegmentEntity('Segment 1', SegmentEntity::TYPE_DEFAULT, 'Segment 1 description');
    $this->entityManager->persist($segment);
    $this->entityManager->flush();
    $fakeSegmentId = 1;

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'subject' => 'My Updated Newsletter',
      'segments' => [
        ['id' => $segment->getId()],
        $fakeSegmentId,
      ],
    ];

    $newsletter = $this->saveController->save($newsletterData);
    verify(count($newsletter->getNewsletterSegments()))->equals(1);
    $newsletterSegment = $newsletter->getNewsletterSegments()->first();
    $this->assertInstanceOf(NewsletterSegmentEntity::class, $newsletterSegment); // PHPStan
    $segment = $newsletterSegment->getSegment();
    $this->assertInstanceOf(SegmentEntity::class, $segment); // PHPStan
    verify($segment->getName())->equals('Segment 1');
  }

  public function testItDoesNotSaveSegmentsForAutomationEmails() {
    $segment = new SegmentEntity('Segment 1', SegmentEntity::TYPE_DEFAULT, 'Segment 1 description');
    $this->entityManager->persist($segment);
    $this->entityManager->flush();
    $fakeSegmentId = 1;

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION);
    $newsletterData = [
      'id' => $newsletter->getId(),
      'segments' => [
        ['id' => $segment->getId()],
        $fakeSegmentId,
      ],
    ];

    $newsletter = $this->saveController->save($newsletterData);
    verify(count($newsletter->getNewsletterSegments()))->equals(0);
  }

  public function testItDeletesSendingQueueAndSetsNewsletterStatusToDraftWhenItIsUnscheduled() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SCHEDULED);

    $queue = $this->createQueueWithTask($newsletter);
    $queue->setNewsletterRenderedBody([
      'html' => 'html',
      'text' => 'text',
    ]);
    $task = $queue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task); // PHPStan
    $task->setScheduledAt(Carbon::now());
    $this->entityManager->flush();
    $queueId = $queue->getId();

    $newsletterData = [
      'id' => $newsletter->getId(),
      'options' => [
        'isScheduled' => false,
      ],
    ];

    $newsletter = $this->saveController->save($newsletterData);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_DRAFT);
    verify($newsletter->getLatestQueue())->null();
    verify($this->diContainer->get(SendingQueuesRepository::class)->findOneById($queueId))->null();
  }

  public function testItSavesDefaultSenderIfNeeded() {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('sender', null);

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $data = [
      'id' => $newsletter->getId(),
      'subject' => 'My New Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'sender_name' => 'Test sender',
      'sender_address' => 'test@example.com',
    ];

    $this->saveController->save($data);
    verify($settings->get('sender.name'))->same('Test sender');
    verify($settings->get('sender.address'))->same('test@example.com');
  }

  public function testItDoesntSaveDefaultSenderWhenEmptyValues() {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('sender', null);

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $data = [
      'id' => $newsletter->getId(),
      'subject' => 'My New Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'sender_name' => '',
      'sender_address' => null,
    ];

    $this->saveController->save($data);
    verify($settings->get('sender'))->null();
  }

  public function testItDoesntOverrideDefaultSender() {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('sender', [
      'name' => 'Test sender',
      'address' => 'test@example.com',
    ]);

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $data = [
      'id' => $newsletter->getId(),
      'subject' => 'My New Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'sender_name' => 'Another test sender',
      'sender_address' => 'another.test@example.com',
    ];

    $this->saveController->save($data);
    verify($settings->get('sender.name'))->same('Test sender');
    verify($settings->get('sender.address'))->same('test@example.com');
  }

  public function testItSanitizesShareVisibilityOptionWhenSaving() {
    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);

    $newsletter = $this->saveController->save([
      'id' => $newsletter->getId(),
      'options' => ['shareVisibility' => 'totally-not-valid'],
    ]);

    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY))
      ->equals(ShareVisibility::VISIBILITY_DEFAULT);
  }

  public function testItUpdatesShareVisibilityWithoutRerenderingQueue() {
    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENT);
    $queue = $this->createQueueWithTask($newsletter);
    $renderedBody = [
      'html' => '<p>Already sent</p>',
      'text' => 'Already sent',
    ];
    $queue->setNewsletterRenderedSubject('Already sent subject');
    $queue->setNewsletterRenderedBody($renderedBody);
    $this->entityManager->flush();

    $this->saveController->updateShareVisibility($newsletter, ShareVisibility::VISIBILITY_PUBLIC);

    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY))
      ->equals(ShareVisibility::VISIBILITY_PUBLIC);
    verify($queue->getNewsletterRenderedSubject())->equals('Already sent subject');
    verify($queue->getNewsletterRenderedBody())->equals($renderedBody);
  }

  public function testItDuplicatesNewsletter() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENT);
    $duplicate = $this->saveController->duplicate($newsletter);
    verify($duplicate->getSubject())->equals('Copy of ' . $newsletter->getSubject());
    verify($duplicate->getHash())->isString();
    verify($duplicate->getHash())->notEmpty();
    verify($duplicate->getHash())->notEquals($newsletter->getHash());
    verify($duplicate->getBody())->equals($newsletter->getBody());
    verify($duplicate->getStatus())->equals(NewsletterEntity::STATUS_DRAFT);
  }

  public function testItDoesNotDuplicateArchiveExclusionOption(): void {
    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENT);
    $this->saveController->save([
      'id' => $newsletter->getId(),
      'type' => NewsletterEntity::TYPE_STANDARD,
      'subject' => $newsletter->getSubject(),
      'options' => [
        NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE => '1',
      ],
    ]);

    $duplicate = $this->saveController->duplicate($newsletter);

    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('1');
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->null();
  }

  public function testItDoesNotDuplicateScheduleOptions(): void {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SCHEDULED);
    (new NewsletterOption())->createMultipleOptions($newsletter, [
      NewsletterOptionFieldEntity::NAME_IS_SCHEDULED => '1',
      NewsletterOptionFieldEntity::NAME_SCHEDULED_AT => '2030-01-01 10:00:00',
      NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE => TimeZoneCampaignScheduler::SCHEDULE_MODE_SUBSCRIBER_TIMEZONE,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_DATE => '2030-01-01',
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_TIME => '10:00',
    ]);

    $duplicate = $this->saveController->duplicate($newsletter);

    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE))
      ->equals(TimeZoneCampaignScheduler::SCHEDULE_MODE_SUBSCRIBER_TIMEZONE);
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_IS_SCHEDULED))->null();
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_AT))->null();
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE))->null();
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_DATE))->null();
    verify($duplicate->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_TIME))->null();
  }

  /**
   * @dataProvider campaignNameProvider
   */
  public function testItKeepsCampaignNameInStepWithSubject(string $name, string $newSubject, string $expectedName) {
    $newsletter = $this->createNewsletterWithPost($name);

    $newsletter = $this->saveController->save(['id' => $newsletter->getId(), 'subject' => $newSubject]);

    verify($newsletter->getCampaignName())->equals($expectedName);
  }

  public function campaignNameProvider(): array {
    return [
      'name matches the old subject' => ['My Standard Newsletter', 'Winter sale', 'Winter sale'],
      'name is the default' => ['New Email', 'Winter sale', 'Winter sale'],
      'name is empty' => ['', 'Winter sale', 'Winter sale'],
      'name was picked by the user' => ['October promo', 'Winter sale', 'October promo'],
      'subject is cleared' => ['My Standard Newsletter', '', 'New Email'],
      'subject has a backslash' => ['New Email', 'Winter \\ sale', 'Winter \\ sale'],
    ];
  }

  public function testItFollowsSubjectWhenStoredNameIsEntityEncoded() {
    $newsletter = $this->createNewsletterWithPost('Sale &amp; more');
    $newsletter->setSubject('Sale & more');
    $this->entityManager->flush();

    $newsletter = $this->saveController->save(['id' => $newsletter->getId(), 'subject' => 'Winter sale']);

    verify($newsletter->getCampaignName())->equals('Winter sale');
  }

  public function testItFollowsSubjectWhenStoredNameHasEncodedEmoji() {
    $newsletter = $this->createNewsletterWithPost('Sunny &#x2600;');
    $newsletter->setSubject('Sunny ☀');
    $this->entityManager->flush();

    $newsletter = $this->saveController->save(['id' => $newsletter->getId(), 'subject' => 'Winter sale']);

    verify($newsletter->getCampaignName())->equals('Winter sale');
  }

  public function testItFollowsSubjectWhenNameAndSubjectHaveTheSameEntityText() {
    $newsletter = $this->createNewsletterWithPost('Fish &amp; Chips');
    $newsletter->setSubject('Fish &amp; Chips');
    $this->entityManager->flush();

    $newsletter = $this->saveController->save(['id' => $newsletter->getId(), 'subject' => 'Winter sale']);

    verify($newsletter->getCampaignName())->equals('Winter sale');
  }

  public function testItLeavesCampaignNameAloneWhenSubjectDoesNotChange() {
    $newsletter = $this->createNewsletterWithPost('New Email');

    $newsletter = $this->saveController->save(['id' => $newsletter->getId(), 'subject' => 'My Standard Newsletter']);

    verify($newsletter->getCampaignName())->equals('New Email');
  }

  public function testItDuplicatesNewsletterWithAssociatedPost() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_SENT);
    $wp = $this->diContainer->get(WPFunctions::class);
    $postId = $wp->wpInsertPost(['post_content' => 'newsletter content', 'post_title' => 'Newsletter Title']);
    $wp->updatePostMeta($postId, 'some_meta', ['some_meta' => 'value']);
    $newsletter->setWpPost($this->entityManager->getReference(WpPostEntity::class, $postId));
    $this->entityManager->flush();
    $duplicate = $this->saveController->duplicate($newsletter);
    verify($duplicate->getWpPostId())->notEquals($postId);
    $post = $wp->getPost($duplicate->getWpPostId());
    $postMeta = $wp->getPostMeta((int)$duplicate->getWpPostId(), 'some_meta', true);
    verify($duplicate->getCampaignName())->equals('Copy of Newsletter Title');
    verify($post->post_content)->equals('newsletter content'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($post->post_author)->equals($wp->getCurrentUserId()); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($post->post_status)->equals('draft'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($postMeta)->equals(['some_meta' => 'value']);
  }

  public function testItKeepsBackslashesWhenDuplicatingAPost() {
    $wp = $this->diContainer->get(WPFunctions::class);
    $title = 'C:\temp news';
    $content = '<!-- wp:heading {"content":"\u003cstrong\u003eHi\u003c/strong\u003e"} --><h2>C:\temp</h2><!-- /wp:heading -->';
    $textMeta = 'C:\temp';
    $arrayMeta = ['path' => 'C:\temp', 'nested' => ['quote' => 'It\\\'s "here"']];
    $newsletter = $this->createNewsletterWithPost($wp->wpSlash($title));
    $postId = (int)$newsletter->getWpPostId();
    $wp->wpUpdatePost(['ID' => $postId, 'post_content' => $wp->wpSlash($content)]);
    $wp->updatePostMeta($postId, 'text_meta', $wp->wpSlash($textMeta));
    $wp->updatePostMeta($postId, 'array_meta', $wp->wpSlash($arrayMeta));

    $duplicate = $this->saveController->duplicate($newsletter);

    $duplicateId = (int)$duplicate->getWpPostId();
    $post = $wp->getPost($duplicateId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    verify($post->post_title)->same('Copy of ' . $title); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($post->post_content)->same($content); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($wp->getPostMeta($duplicateId, 'text_meta', true))->same($textMeta);
    verify($wp->getPostMeta($duplicateId, 'array_meta', true))->same($arrayMeta);
  }

  public function testItDuplicatesPostMetaAsStored() {
    global $wpdb;
    $newsletter = $this->createNewsletterWithPost('Newsletter Title');
    $storedMeta = serialize(['item' => new StoredObject()]);
    $wpdb->insert($wpdb->postmeta, [
      'post_id' => $newsletter->getWpPostId(),
      'meta_key' => 'some_meta',
      'meta_value' => $storedMeta,
    ]);
    StoredObject::$restoredCount = 0;

    $duplicate = $this->saveController->duplicate($newsletter);

    verify(StoredObject::$restoredCount)->same(0);
    $duplicateMeta = $this->diContainer->get(WPFunctions::class)->getPostMeta((int)$duplicate->getWpPostId());
    verify($duplicateMeta['some_meta'])->same([$storedMeta]);
  }

  /**
   * @dataProvider repeatedPostMetaValues
   */
  public function testItDuplicatesLastPostMetaValue(string $firstValue, string $lastValue) {
    global $wpdb;
    $newsletter = $this->createNewsletterWithPost('Newsletter Title');
    foreach ([$firstValue, $lastValue] as $value) {
      $wpdb->insert($wpdb->postmeta, [
        'post_id' => $newsletter->getWpPostId(),
        'meta_key' => 'some_meta',
        'meta_value' => $value,
      ]);
    }
    StoredObject::$restoredCount = 0;

    $duplicate = $this->saveController->duplicate($newsletter);

    verify(StoredObject::$restoredCount)->same(0);
    $duplicateMeta = $this->diContainer->get(WPFunctions::class)->getPostMeta((int)$duplicate->getWpPostId());
    verify($duplicateMeta['some_meta'])->same([$lastValue]);
  }

  public function repeatedPostMetaValues(): array {
    $stored = serialize(['item' => new StoredObject()]);
    return [
      'text last' => [$stored, 'last value'],
      'stored value last' => ['first value', $stored],
      'two stored values' => [$stored, serialize(['other' => new StoredObject()])],
    ];
  }

  public function testItReplacesPostMetaAddedToTheDuplicate() {
    global $wpdb;
    $newsletter = $this->createNewsletterWithPost('Newsletter Title');
    $storedMeta = serialize(['item' => new StoredObject()]);
    $wpdb->insert($wpdb->postmeta, [
      'post_id' => $newsletter->getWpPostId(),
      'meta_key' => 'some_meta',
      'meta_value' => $storedMeta,
    ]);
    $addMeta = function ($postId) {
      add_post_meta($postId, 'some_meta', 'initial value');
    };
    add_action('wp_insert_post', $addMeta);
    add_filter('delete_post_metadata', '__return_false');

    $duplicate = $this->saveController->duplicate($newsletter);

    remove_action('wp_insert_post', $addMeta);
    remove_filter('delete_post_metadata', '__return_false');
    $duplicateMeta = $this->diContainer->get(WPFunctions::class)->getPostMeta((int)$duplicate->getWpPostId());
    verify($duplicateMeta['some_meta'])->same([$storedMeta]);
  }

  public function testItSkipsPostMetaWithoutValues() {
    $newsletter = $this->createNewsletterWithPost('Newsletter Title');
    $postId = $newsletter->getWpPostId();
    $filter = function ($value, $objectId, $metaKey) use ($postId) {
      return (int)$objectId === $postId && $metaKey === '' ? ['empty_meta' => [], 'text_meta' => 'text', 'some_meta' => ['value']] : $value;
    };
    add_filter('get_post_metadata', $filter, 10, 3);

    $duplicate = $this->saveController->duplicate($newsletter);

    remove_filter('get_post_metadata', $filter, 10);
    $duplicateMeta = $this->diContainer->get(WPFunctions::class)->getPostMeta((int)$duplicate->getWpPostId());
    verify($duplicateMeta)->arrayHasKey('some_meta');
    verify($duplicateMeta)->arrayHasNotKey('empty_meta');
    verify($duplicateMeta)->arrayHasNotKey('text_meta');
  }

  public function testItDuplicatesAutomationNewsletterWithPrivatePostStatus() {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::STATUS_ACTIVE);
    $wp = $this->diContainer->get(WPFunctions::class);
    $postId = $wp->wpInsertPost(['post_content' => 'automation email content', 'post_title' => 'Automation Email', 'post_status' => 'private']);
    $newsletter->setWpPost($this->entityManager->getReference(WpPostEntity::class, $postId));
    $this->entityManager->flush();
    $duplicate = $this->saveController->duplicate($newsletter);
    verify($duplicate->getWpPostId())->notEquals($postId);
    $post = $wp->getPost($duplicate->getWpPostId());
    verify($duplicate->getCampaignName())->equals('Copy of Automation Email');
    verify($post->post_content)->equals('automation email content'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($post->post_status)->equals('private'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItCreatesNewNewsletter() {
    $data = [
      'subject' => 'My First Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
    ];

    $newsletter = $this->saveController->save($data);
    verify($newsletter->getSubject())->equals($data['subject']);
    verify($newsletter->getType())->equals($data['type']);
    verify($newsletter->getHash())->notNull();
    verify($newsletter->getId())->notNull();
    verify($newsletter->isSentToAllSubscribers())->false();
  }

  public function testItCreatesNewNewsletterForBlockEditor() {
    $wp = $this->diContainer->get(WPFunctions::class);
    $data = [
      'subject' => 'My First Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'new_editor' => true,
    ];

    $newsletter = $this->saveController->save($data);
    verify($newsletter->getSubject())->equals($data['subject']);
    verify($newsletter->getType())->equals($data['type']);
    verify($newsletter->getHash())->notNull();
    verify($newsletter->getId())->notNull();
    verify($newsletter->getWpPostId())->notNull();
    $postEntity = $newsletter->getWpPost();
    $this->assertInstanceOf(WpPostEntity::class, $postEntity);
    verify($postEntity->getPostTitle())->equals('New Email');
    $wpPost = $postEntity->getWpPostInstance();
    $this->assertInstanceOf(\WP_Post::class, $wpPost);
    $this->assertEmpty($wpPost->post_content); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($wpPost->post_author)->equals($wp->getCurrentUserId()); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($wpPost->post_status)->equals('draft'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($newsletter->isSentToAllSubscribers())->true();
  }

  public function testItCreatesBlockEditorCampaignWithListsForThoseLists(): void {
    $segment = (new SegmentFactory())->create();

    $newsletter = $this->saveController->save([
      'subject' => 'Block editor campaign',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'new_editor' => true,
      'segments' => [['id' => $segment->getId()]],
    ]);

    verify($newsletter->isSentToAllSubscribers())->false();
    verify($newsletter->getSegmentIds())->equals([$segment->getId()]);
  }

  public function testSavingListsStopsSendingToAllSubscribers(): void {
    $newsletter = $this->saveController->save([
      'subject' => 'Block editor campaign',
      'type' => NewsletterEntity::TYPE_STANDARD,
      'new_editor' => true,
    ]);
    $segment = (new SegmentFactory())->create();

    $newsletter = $this->saveController->save([
      'id' => $newsletter->getId(),
      'segments' => [['id' => $segment->getId()]],
      'options' => [NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS => '1'],
    ]);

    verify($newsletter->isSentToAllSubscribers())->false();
    verify($newsletter->getSegmentIds())->equals([$segment->getId()]);
  }

  public function testItCreatesAutomationNewsletterForBlockEditorWithPrivateStatus() {
    $wp = $this->diContainer->get(WPFunctions::class);
    $data = [
      'subject' => 'My Automation Email',
      'type' => NewsletterEntity::TYPE_AUTOMATION,
      'new_editor' => true,
    ];

    $newsletter = $this->saveController->save($data);
    verify($newsletter->getSubject())->equals($data['subject']);
    verify($newsletter->getType())->equals($data['type']);
    verify($newsletter->getHash())->notNull();
    verify($newsletter->getId())->notNull();
    verify($newsletter->getWpPostId())->notNull();
    $postEntity = $newsletter->getWpPost();
    $this->assertInstanceOf(WpPostEntity::class, $postEntity);
    $wpPost = $postEntity->getWpPostInstance();
    $this->assertInstanceOf(\WP_Post::class, $wpPost);
    verify($wpPost->post_author)->equals($wp->getCurrentUserId()); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($wpPost->post_status)->equals('private'); // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItCreatesNewsletterWithDefaultSender() {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('sender', [
      'name' => 'Sender',
      'address' => 'sender@test.com',
    ]);
    $settings->set('reply_to', [
      'name' => 'Reply',
      'address' => 'reply@test.com',
    ]);

    $data = [
      'subject' => 'My First Newsletter',
      'type' => NewsletterEntity::TYPE_STANDARD,
    ];
    $newsletter = $this->saveController->save($data);
    verify($newsletter->getSenderName())->same('Sender');
    verify($newsletter->getSenderAddress())->same('sender@test.com');
    verify($newsletter->getReplyToName())->same('Reply');
    verify($newsletter->getReplyToAddress())->same('reply@test.com');
  }

  public function testItResetCorruptedState(): void {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_CORRUPT);
    $data = ['subject' => 'My First Newsletter', 'id' => $newsletter->getId()];
    $newsletter = $this->saveController->save($data);
    verify($newsletter->getStatus())->equals(NewsletterEntity::STATUS_SENDING);

    $activableNewsletter = $this->createNewsletter(NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::STATUS_CORRUPT);
    $data = ['subject' => 'My Automation Newsletter', 'id' => $activableNewsletter->getId()];
    $activableNewsletter = $this->saveController->save($data);
    verify($activableNewsletter->getStatus())->equals(NewsletterEntity::STATUS_ACTIVE);
  }

  public function testItThrowsUserFacingErrorWhenNewsletterDoesNotExist(): void {
    try {
      $this->saveController->save(['id' => 987654321]);
      $this->fail('NotFoundException was not thrown');
    } catch (\MailPoet\NotFoundException $e) {
      verify($e->getErrors())->arrayHasKey(APIError::NOT_FOUND);
      verify($e->getErrors()[APIError::NOT_FOUND])->equals('This email does not exist.');
    }
  }

  private function createNewsletterWithPost(string $title): NewsletterEntity {
    $newsletter = $this->createNewsletter(NewsletterEntity::TYPE_STANDARD);
    $wp = $this->diContainer->get(WPFunctions::class);
    $postId = $wp->wpInsertPost(['post_content' => 'content', 'post_title' => $title, 'post_status' => 'draft']);
    $newsletter->setWpPost($this->entityManager->getReference(WpPostEntity::class, $postId));
    $this->entityManager->flush();
    return $newsletter;
  }

  private function createNewsletter(string $type, string $status = NewsletterEntity::STATUS_DRAFT): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setType($type);
    $newsletter->setSubject('My Standard Newsletter');
    $body = (array)\json_decode(Fixtures::get('newsletter_body_template'), true);
    $newsletter->setBody($body);
    $newsletter->setStatus($status);
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    return $newsletter;
  }

  private function createQueueWithTask(NewsletterEntity $newsletter): SendingQueueEntity {
    $task = new ScheduledTaskEntity();
    $task->setType(SendingQueue::TASK_TYPE);
    $task->setStatus(ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->entityManager->persist($task);

    $queue = new SendingQueueEntity();
    $queue->setNewsletter($newsletter);
    $queue->setTask($task);
    $this->entityManager->persist($queue);

    $newsletter->getQueues()->add($queue);
    $task->setSendingQueue($queue);
    $this->entityManager->flush();
    return $queue;
  }

  private function createPostNotificationOptions() {
    $newsletterOptions = [
      'intervalType',
      'timeOfDay',
      'weekDay',
      'monthDay',
      'nthWeekDay',
      'schedule',
    ];

    foreach ($newsletterOptions as $optionName) {
      (new NewsletterOptionField())->findOrCreate($optionName, NewsletterEntity::TYPE_NOTIFICATION);
    }
    $this->entityManager->flush();
  }
}
