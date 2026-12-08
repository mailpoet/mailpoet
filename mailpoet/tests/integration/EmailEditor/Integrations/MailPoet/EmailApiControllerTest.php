<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet;

use MailPoet\AccessDeniedException;
use MailPoet\API\JSON\Response as APIResponse;
use MailPoet\Config\AccessControl;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Sending\TimeZoneCampaignScheduler;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\Newsletter\Url as NewsletterUrl;
use MailPoet\NotFoundException;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\NewsletterOption;
use MailPoet\Test\DataFactories\NewsletterOptionField;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\UnexpectedValueException;

class EmailApiControllerTest extends \MailPoetTest {
  /** @var EmailApiController */
  private $emailApiController;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var SettingsController */
  private $settings;

  /** @var string|false */
  private $originalTimezone = false;

  public function _before() {
    $this->emailApiController = $this->diContainer->get(EmailApiController::class);
    $this->newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    $this->settings = $this->diContainer->get(SettingsController::class);
    // False when the site has no such option, which is different from having
    // one that is empty, and has to be put back the way it was found.
    $timezone = get_option('timezone_string');
    $this->originalTimezone = is_string($timezone) ? $timezone : false;
    wp_set_current_user(1);
  }

  public function testItGetsEmailDataFromNewsletterEntity(): void {
    $wpPostId = 6;
    $newsletter = (new NewsletterFactory())
      ->withSubject('New subject')
      ->withPreheader('New preheader')
      ->withWpPostId($wpPostId)
      ->create();

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['subject'])->equals('New subject');
    verify($emailData['preheader'])->equals('New preheader');
    verify($emailData['type'])->equals(NewsletterEntity::TYPE_STANDARD);
    verify($emailData['id'])->equals($newsletter->getId());
  }

  public function testItUsesNewsletterSenderAndReplyToWhenAddressesAreSet(): void {
    $wpPostId = 20;
    (new NewsletterFactory())
      ->withSenderName('Jane Doe')
      ->withSenderAddress('jane@example.com')
      ->withReplyToName('Reply Jane')
      ->withReplyToAddress('reply-jane@example.com')
      ->withWpPostId($wpPostId)
      ->create();

    $this->settings->set('sender', ['name' => 'Default Name', 'address' => 'default@example.com']);
    $this->settings->set('reply_to', ['name' => 'Default Reply', 'address' => 'default-reply@example.com']);

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['sender_name'])->equals('Jane Doe');
    verify($emailData['sender_address'])->equals('jane@example.com');
    verify($emailData['reply_to_name'])->equals('Reply Jane');
    verify($emailData['reply_to_address'])->equals('reply-jane@example.com');
  }

  public function testItKeepsEmptyNewsletterSenderAndReplyToValues(): void {
    $wpPostId = 21;
    (new NewsletterFactory())
      ->withSenderName('')
      ->withSenderAddress('')
      ->withReplyToName('')
      ->withReplyToAddress('')
      ->withWpPostId($wpPostId)
      ->create();

    $this->settings->set('sender', ['name' => 'Default Name', 'address' => 'default@example.com']);
    $this->settings->set('reply_to', ['name' => 'Default Reply', 'address' => 'default-reply@example.com']);

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['sender_name'])->equals('');
    verify($emailData['sender_address'])->equals('');
    verify($emailData['reply_to_name'])->equals('');
    verify($emailData['reply_to_address'])->equals('');
  }

  public function testItKeepsNewsletterSenderAndReplyToNamesEmptyWhenOnlyAddressesAreSet(): void {
    $wpPostId = 22;
    (new NewsletterFactory())
      ->withSenderName('')
      ->withSenderAddress('jane@example.com')
      ->withReplyToName('')
      ->withReplyToAddress('reply-jane@example.com')
      ->withWpPostId($wpPostId)
      ->create();

    $this->settings->set('sender', ['name' => 'Default Name', 'address' => 'default@example.com']);
    $this->settings->set('reply_to', ['name' => 'Default Reply', 'address' => 'default-reply@example.com']);

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['sender_name'])->equals('');
    verify($emailData['sender_address'])->equals('jane@example.com');
    verify($emailData['reply_to_name'])->equals('');
    verify($emailData['reply_to_address'])->equals('reply-jane@example.com');
  }

  public function testItGetsSharingEmailData(): void {
    $wpPostId = 15;
    $newsletter = (new NewsletterFactory())
      ->withSubject('Shared email')
      ->withWpPostId($wpPostId)
      ->withSentStatus()
      ->withOptions([
        NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => ShareVisibility::VISIBILITY_PUBLIC,
      ])
      ->create();

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);

    $newsletterUrl = $this->diContainer->get(NewsletterUrl::class);
    verify($emailData['share_url'])->equals($newsletterUrl->getPublicShareUrl($newsletter));
    verify($emailData['share_visibility'])->equals(ShareVisibility::VISIBILITY_PUBLIC);
    verify($emailData['effective_share_visibility'])->equals(ShareVisibility::VISIBILITY_PUBLIC);
    verify($emailData['can_share'])->true();
  }

  public function testItGetsShowInArchiveFromNewsletterOption(): void {
    $wpPostId = 15;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['show_in_archive'])->true();

    (new NewsletterOption())->create(
      $newsletter,
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      '1'
    );

    $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
    verify($emailData['show_in_archive'])->false();
  }

  public function testItSaveEmailDataToNewsletterEntity(): void {
    $wpPostId = 5;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'New subject',
      'preheader' => 'New preheader',
      'sender_name' => 'New sender',
      'sender_address' => 'sender@example.com',
      'reply_to_name' => 'New reply',
      'reply_to_address' => 'reply@example.com',
      'theme' => ['styles' => ['spacing' => ['padding' => ['bottom' => '10px', 'left' => '10px', 'right' => '10px', 'top' => '10px']]]],
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getSubject())->equals('New subject');
    verify($newsletter->getPreheader())->equals('New preheader');
    verify($newsletter->getSenderName())->equals('New sender');
    verify($newsletter->getSenderAddress())->equals('sender@example.com');
    verify($newsletter->getReplyToName())->equals('New reply');
    verify($newsletter->getReplyToAddress())->equals('reply@example.com');
  }

  public function testItSavesUtmCampaignAsPlainText(): void {
    $wpPostId = 6;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Subject',
      'preheader' => '',
      'utm_campaign' => '<b>Spring</b> sale 50%cashback',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getGaCampaign())->equals('Spring sale 50%cashback');
  }

  public function testItRejectsSavingEmailDataWithoutTheManageEmailsPermission(): void {
    $wpPostId = 25;
    $newsletter = (new NewsletterFactory())
      ->withSubject('Old subject')
      ->withWpPostId($wpPostId)
      ->create();
    wp_set_current_user($this->createUserWithoutManageEmailsPermission());

    try {
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'New subject',
        'preheader' => 'New preheader',
      ], new \WP_Post((object)['ID' => $wpPostId]));
      $this->fail('Access denied exception should have been thrown.');
    } catch (AccessDeniedException $exception) {
      verify($exception->getHttpStatusCode())->equals(APIResponse::STATUS_FORBIDDEN);
    }

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getSubject())->equals('Old subject');
  }

  public function testItMarksNewsletterAsUpdatedWhenItsEmailPostIsSaved(): void {
    $wpPostId = 24;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();
    $oldUpdatedAt = new \DateTimeImmutable('2020-01-01 00:00:00');
    $this->setUpdatedAtForEntity($newsletter, $oldUpdatedAt);

    $this->emailApiController->markNewsletterAsUpdated(new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $updatedAt = $newsletter->getUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $updatedAt);
    verify($updatedAt->getTimestamp())->greaterThan($oldUpdatedAt->getTimestamp());
  }

  public function testItIgnoresSavedEmailPostWithoutNewsletter(): void {
    $this->emailApiController->markNewsletterAsUpdated(new \WP_Post((object)['ID' => 999999]));
    verify($this->newslettersRepository->findOneBy(['wpPost' => 999999]))->null();
  }

  public function testItAllowsSavingEmptySenderName(): void {
    $wpPostId = 23;
    $newsletter = (new NewsletterFactory())
      ->withSenderName('Existing sender')
      ->withSenderAddress('existing@example.com')
      ->withWpPostId($wpPostId)
      ->create();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test subject',
      'preheader' => 'Test preheader',
      'sender_name' => '',
      'sender_address' => 'sender@example.com',
      'reply_to_name' => '',
      'reply_to_address' => '',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getSenderName())->equals('');
    verify($newsletter->getSenderAddress())->equals('sender@example.com');
    verify($newsletter->getReplyToName())->equals('');
    verify($newsletter->getReplyToAddress())->equals('');
  }

  public function testItAllowsSavingInvalidSenderAndReplyToAddresses(): void {
    $wpPostId = 24;
    $newsletter = (new NewsletterFactory())
      ->withSenderName('Existing sender')
      ->withSenderAddress('existing@example.com')
      ->withReplyToName('Existing reply')
      ->withReplyToAddress('reply@example.com')
      ->withWpPostId($wpPostId)
      ->create();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test subject',
      'preheader' => 'Test preheader',
      'sender_name' => 'Sender',
      'sender_address' => 'not an email address',
      'reply_to_name' => 'Reply',
      'reply_to_address' => 'also not an email address',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getSenderAddress())->equals('not an email address');
    verify($newsletter->getReplyToAddress())->equals('also not an email address');
  }

  public function testItThrowsErrorWhenNewsletterDoesNotExist(): void {
    try {
      $this->emailApiController->saveEmailData([
        'id' => 999,
        'subject' => 'New subject',
        'preheader' => 'New preheader',
      ], new \WP_Post((object)['ID' => 5]));

      $this->fail('Incorrect state exception should have been thrown.');
    } catch (NotFoundException $exception) {
      verify($exception->getHttpStatusCode())->equals(APIResponse::STATUS_NOT_FOUND);
      verify($exception->getMessage())->stringContainsString('Newsletter was not found');
    }
  }

  public function testItThrowsErrorWhenNewsletterWpPostIdDoesNotMatchWpPostId(): void {
    $newsletter = (new NewsletterFactory())
      ->withWpPostId(1)
      ->create();

    try {
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'New subject',
        'preheader' => 'New preheader',
      ], new \WP_Post((object)['ID' => 2]));

      $this->fail('Incorrect state exception should have been thrown.');
    } catch (UnexpectedValueException $exception) {
      verify($exception->getHttpStatusCode())->equals(APIResponse::STATUS_BAD_REQUEST);
      verify($exception->getMessage())->stringContainsString('Newsletter ID does not match the post ID');
    }
  }

  public function testItUpdatesScheduledAtAndSetsIsScheduledTo1(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 7;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      $scheduledAt = '2024-12-25 14:30:00';
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'Test Subject',
        'preheader' => 'Test Preheader',
        'scheduled_at' => $scheduledAt,
      ], new \WP_Post((object)['ID' => $wpPostId]));

      $this->entityManager->clear();
      $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
      $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
      // Toronto is EST (UTC-5) in December, so 14:30 local is stored as 19:30 UTC.
      verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_AT))->equals('2024-12-25 19:30:00');
      verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_IS_SCHEDULED))->equals('1');
    });
  }

  public function testItSavesSubscriberTimeZoneScheduleForANewEmail(): void {
    $wpPostId = 8;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();
    $optionNames = [
      NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
      NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
      NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_DATE,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_TIME,
    ];
    foreach ($optionNames as $optionName) {
      (new NewsletterOptionField())->findOrCreate($optionName, NewsletterEntity::TYPE_STANDARD);
    }
    $this->entityManager->flush();

    // The block editor sends scheduled_at and schedule_mode together, and both set isScheduled.
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'scheduled_at' => null,
      'schedule_mode' => TimeZoneCampaignScheduler::SCHEDULE_MODE_SUBSCRIBER_TIMEZONE,
      'scheduled_local_date' => '2030-11-30',
      'scheduled_local_time' => '08:00:00',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_IS_SCHEDULED))->equals('1');
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE))->equals(TimeZoneCampaignScheduler::SCHEDULE_MODE_SUBSCRIBER_TIMEZONE);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_DATE))->equals('2030-11-30');
  }

  public function testItUpdatesScheduledAtFromTFormUsingDstOffset(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 71;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      // Summer date: Toronto is EDT (UTC-4), a different offset than December's EST.
      $scheduledAt = '2024-07-20T10:00:00';
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'Test Subject',
        'preheader' => 'Test Preheader',
        'scheduled_at' => $scheduledAt,
      ], new \WP_Post((object)['ID' => $wpPostId]));

      $this->entityManager->clear();
      $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
      $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
      verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_AT))->equals('2024-07-20 14:00:00');
    });
  }

  public function testItUpdatesScheduledAtHonouringExplicitOffset(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 72;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      // An explicit offset in the value must be honoured instead of the site timezone.
      $scheduledAt = '2024-12-25T14:30:00+00:00';
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'Test Subject',
        'preheader' => 'Test Preheader',
        'scheduled_at' => $scheduledAt,
      ], new \WP_Post((object)['ID' => $wpPostId]));

      $this->entityManager->clear();
      $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
      $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
      verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_AT))->equals('2024-12-25 14:30:00');
    });
  }

  public function testItRejectsADateThatDoesNotExist(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 74;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      // PHP rolls 30 February over to 1 March instead of refusing it, which
      // would schedule the email on a day nobody picked.
      $this->expectException(UnexpectedValueException::class);
      $this->expectExceptionMessage('Invalid scheduled_at format. Expected a valid datetime string.');
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'Test Subject',
        'preheader' => 'Test Preheader',
        'scheduled_at' => '2024-02-30T10:00:00',
      ], new \WP_Post((object)['ID' => $wpPostId]));
    });
  }

  public function testItReturnsScheduledAtConvertedToSiteLocalOnBothSidesOfDst(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 73;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      (new NewsletterOption())->createMultipleOptions($newsletter, [
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT => '2024-12-25 19:30:00',
      ]);

      $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
      verify($emailData['scheduled_at'])->equals('2024-12-25T14:30:00');

      (new NewsletterOption())->createMultipleOptions($newsletter, [
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT => '2024-07-20 14:00:00',
      ]);

      $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
      verify($emailData['scheduled_at'])->equals('2024-07-20T10:00:00');
    });
  }

  public function testItReturnsUnparseableStoredScheduledAtRawInsteadOfThrowing(): void {
    $this->withTimezone('America/Toronto', function () {
      $wpPostId = 74;
      $newsletter = (new NewsletterFactory())
        ->withWpPostId($wpPostId)
        ->create();

      (new NewsletterOptionField())->findOrCreate(
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
        NewsletterEntity::TYPE_STANDARD
      );
      $this->entityManager->flush();

      (new NewsletterOption())->createMultipleOptions($newsletter, [
        NewsletterOptionFieldEntity::NAME_SCHEDULED_AT => 'not-a-real-date',
      ]);

      $emailData = $this->emailApiController->getEmailData(['id' => $wpPostId]);
      verify($emailData['scheduled_at'])->equals('not-a-real-date');
    });
  }

  private function withTimezone(string $timezone, callable $callback): void {
    $previousTimezone = get_option('timezone_string');
    update_option('timezone_string', $timezone);
    try {
      $callback();
    } finally {
      if (is_string($previousTimezone)) {
        update_option('timezone_string', $previousTimezone);
      } else {
        delete_option('timezone_string');
      }
    }
  }

  public function testItUpdatesShareVisibility(): void {
    $wpPostId = 16;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'share_visibility' => ShareVisibility::VISIBILITY_PRIVATE,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY))->equals(ShareVisibility::VISIBILITY_PRIVATE);
  }

  public function testItNormalizesInvalidShareVisibility(): void {
    $wpPostId = 17;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'share_visibility' => 'unexpected',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY))->equals(ShareVisibility::VISIBILITY_DEFAULT);
  }

  public function testItUpdatesScheduledAtToNullAndSetsIsScheduledTo0(): void {
    $wpPostId = 8;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
      NewsletterEntity::TYPE_STANDARD
    );
    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    // First set a scheduled time.
    $scheduledAt = '2024-12-25 14:30:00';
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'scheduled_at' => $scheduledAt,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    // Then clear it by setting to null.
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'scheduled_at' => null,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_SCHEDULED_AT))->null();
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_IS_SCHEDULED))->equals('0');
  }

  public function testItSavesShowInArchiveOption(): void {
    $wpPostId = 16;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'show_in_archive' => false,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('1');

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'show_in_archive' => true,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('0');
  }

  public function testItDoesNotChangeShowInArchiveWhenFieldIsMissing(): void {
    $wpPostId = 17;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();
    (new NewsletterOption())->create(
      $newsletter,
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      '1'
    );

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->equals('1');
  }

  public function testItRejectsNonBooleanShowInArchiveValue(): void {
    $wpPostId = 18;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $this->expectException(UnexpectedValueException::class);
    $this->expectExceptionMessage('Invalid show_in_archive value. Expected a boolean.');

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'show_in_archive' => 'false',
    ], new \WP_Post((object)['ID' => $wpPostId]));
  }

  public function testItDoesNotSaveShowInArchiveForNonStandardNewsletters(): void {
    $wpPostId = 19;
    $newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION)
      ->withWpPostId($wpPostId)
      ->create();

    (new NewsletterOptionField())->findOrCreate(
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      NewsletterEntity::TYPE_STANDARD
    );
    $this->entityManager->flush();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'show_in_archive' => false,
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getOptionValue(NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE))->null();
  }

  public function testEmailDataSchemaIncludesShowInArchiveBoolean(): void {
    $schema = $this->emailApiController->getEmailDataSchema();

    verify($schema['properties']['show_in_archive']['type'])->equals('boolean');
  }

  public function testEmailDataSchemaIncludesSenderAndReplyToFields(): void {
    $schema = $this->emailApiController->getEmailDataSchema();

    verify($schema['properties']['sender_name']['type'])->equals('string');
    verify($schema['properties']['sender_address']['type'])->equals('string');
    verify($schema['properties']['reply_to_name']['type'])->equals('string');
    verify($schema['properties']['reply_to_address']['type'])->equals('string');
  }

  public function testItSavesSendToAllSubscribersAndClearsSegments(): void {
    $wpPostId = 17;
    $segment = (new SegmentFactory())->create();
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->withSegments([$segment])
      ->create();
    $save = function(bool $sendToAll) use ($newsletter, $segment, $wpPostId): array {
      $this->emailApiController->saveEmailData([
        'id' => $newsletter->getId(),
        'subject' => 'Test Subject',
        'preheader' => 'Test Preheader',
        'send_to_all_subscribers' => $sendToAll,
        'segment_ids' => [$segment->getId()],
      ], new \WP_Post((object)['ID' => $wpPostId]));
      $this->entityManager->clear();
      return $this->emailApiController->getEmailData(['id' => $wpPostId]);
    };

    $emailData = $save(true);
    verify($emailData['send_to_all_subscribers'])->true();
    verify($emailData['segment_ids'])->equals([]);

    $emailData = $save(false);
    verify($emailData['send_to_all_subscribers'])->false();
    verify($emailData['segment_ids'])->equals([$segment->getId()]);
  }

  public function testItUpdatesSegmentIds(): void {
    $wpPostId = 11;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();

    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'segment_ids' => [$segment1->getId(), $segment2->getId()],
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $segmentIds = $newsletter->getSegmentIds();
    verify($segmentIds)->arrayCount(2);
    $this->assertContains($segment1->getId(), $segmentIds);
    $this->assertContains($segment2->getId(), $segmentIds);
  }

  public function testItRemovesSegmentsNotInNewList(): void {
    $wpPostId = 12;
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $segment3 = (new SegmentFactory())->create();

    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->withSegments([$segment1, $segment2])
      ->create();

    // Update to only include segment3, removing segment1 and segment2.
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'segment_ids' => [$segment3->getId()],
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $segmentIds = $newsletter->getSegmentIds();
    verify($segmentIds)->arrayCount(1);
    $this->assertContains($segment3->getId(), $segmentIds);
    $this->assertNotContains($segment1->getId(), $segmentIds);
    $this->assertNotContains($segment2->getId(), $segmentIds);
  }

  public function testItNormalizesSegmentIdsToIntegers(): void {
    $wpPostId = 13;
    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->create();

    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();

    // Pass segment IDs as strings to test normalization.
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'segment_ids' => [(string)$segment1->getId(), (string)$segment2->getId()],
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $segmentIds = $newsletter->getSegmentIds();
    verify($segmentIds)->arrayCount(2);
    $this->assertContains($segment1->getId(), $segmentIds);
    $this->assertContains($segment2->getId(), $segmentIds);

    foreach ($segmentIds as $segmentId) {
      verify($segmentId)->isInt();
    }
  }

  public function testItHandlesEmptySegmentIdsArray(): void {
    $wpPostId = 14;
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();

    $newsletter = (new NewsletterFactory())
      ->withWpPostId($wpPostId)
      ->withSegments([$segment1, $segment2])
      ->create();

    // Clear all segments by passing empty array.
    $this->emailApiController->saveEmailData([
      'id' => $newsletter->getId(),
      'subject' => 'Test Subject',
      'preheader' => 'Test Preheader',
      'segment_ids' => [],
    ], new \WP_Post((object)['ID' => $wpPostId]));

    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $segmentIds = $newsletter->getSegmentIds();
    verify($segmentIds)->arrayCount(0);
  }

  private function createUserWithoutManageEmailsPermission(): int {
    $userId = (int)$this->tester->createWordPressUser('email-api-editor-' . uniqid() . '@localhost.test', 'editor');
    (new \WP_User($userId))->add_cap(AccessControl::PERMISSION_MANAGE_EMAILS, false);
    return $userId;
  }

  public function _after() {
    parent::_after();
    $this->truncateEntity(NewsletterEntity::class);
    if ($this->originalTimezone === false) {
      delete_option('timezone_string');
      return;
    }

    update_option('timezone_string', $this->originalTimezone);
  }
}
