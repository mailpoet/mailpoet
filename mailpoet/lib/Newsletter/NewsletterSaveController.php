<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Newsletter;

use MailPoet\API\JSON\Error as APIError;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Newsletter as NewsletterQueueTask;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailEditor;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\WpPostEntity;
use MailPoet\InvalidStateException;
use MailPoet\Newsletter\Options\NewsletterOptionFieldsRepository;
use MailPoet\Newsletter\Options\NewsletterOptionsRepository;
use MailPoet\Newsletter\Scheduler\PostNotificationScheduler;
use MailPoet\Newsletter\Scheduler\Scheduler;
use MailPoet\Newsletter\Segment\NewsletterSegmentRepository;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sending\TimeZoneCampaignScheduler;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\NewsletterTemplates\NewsletterTemplatesRepository;
use MailPoet\NotFoundException;
use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Settings\SettingsController;
use MailPoet\UnexpectedValueException;
use MailPoet\Util\Security;
use MailPoet\WP\Emoji;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\ORM\EntityManager;

class NewsletterSaveController {
  /** @var AuthorizedEmailsController */
  private $authorizedEmailsController;

  /** @var Emoji */
  private $emoji;

  /** @var EntityManager */
  private $entityManager;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var NewsletterOptionsRepository */
  private $newsletterOptionsRepository;

  /** @var NewsletterOptionFieldsRepository */
  private $newsletterOptionFieldsRepository;

  /** @var NewsletterSegmentRepository */
  private $newsletterSegmentRepository;

  /** @var NewsletterTemplatesRepository */
  private $newsletterTemplatesRepository;

  /** @var PostNotificationScheduler */
  private $postNotificationScheduler;

  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;

  /** @var SettingsController */
  private $settings;

  /** @var Security */
  private $security;

  /** @var WPFunctions */
  private $wp;

  /** @var ApiDataSanitizer */
  private $dataSanitizer;

  /** @var Scheduler */
  private $scheduler;

  /*** @var NewsletterCoupon */
  private $newsletterCoupon;

  /** @var TimeZoneCampaignScheduler */
  private $timeZoneCampaignScheduler;

  /** @var ShareVisibility */
  private $shareVisibility;

  public function __construct(
    AuthorizedEmailsController $authorizedEmailsController,
    Emoji $emoji,
    EntityManager $entityManager,
    NewslettersRepository $newslettersRepository,
    NewsletterOptionsRepository $newsletterOptionsRepository,
    NewsletterOptionFieldsRepository $newsletterOptionFieldsRepository,
    NewsletterSegmentRepository $newsletterSegmentRepository,
    NewsletterTemplatesRepository $newsletterTemplatesRepository,
    PostNotificationScheduler $postNotificationScheduler,
    ScheduledTasksRepository $scheduledTasksRepository,
    SettingsController $settings,
    Security $security,
    WPFunctions $wp,
    ApiDataSanitizer $dataSanitizer,
    Scheduler $scheduler,
    NewsletterCoupon $newsletterCoupon,
    TimeZoneCampaignScheduler $timeZoneCampaignScheduler,
    ShareVisibility $shareVisibility
  ) {
    $this->authorizedEmailsController = $authorizedEmailsController;
    $this->emoji = $emoji;
    $this->entityManager = $entityManager;
    $this->newslettersRepository = $newslettersRepository;
    $this->newsletterOptionsRepository = $newsletterOptionsRepository;
    $this->newsletterOptionFieldsRepository = $newsletterOptionFieldsRepository;
    $this->newsletterSegmentRepository = $newsletterSegmentRepository;
    $this->newsletterTemplatesRepository = $newsletterTemplatesRepository;
    $this->postNotificationScheduler = $postNotificationScheduler;
    $this->scheduledTasksRepository = $scheduledTasksRepository;
    $this->settings = $settings;
    $this->security = $security;
    $this->wp = $wp;
    $this->dataSanitizer = $dataSanitizer;
    $this->scheduler = $scheduler;
    $this->newsletterCoupon = $newsletterCoupon;
    $this->timeZoneCampaignScheduler = $timeZoneCampaignScheduler;
    $this->shareVisibility = $shareVisibility;
  }

  public function decodeAndSanitizeBody(string $body): ?array {
    $newslettersTableName = $this->newslettersRepository->getTableName();
    $decodedBody = json_decode($this->emoji->encodeForUTF8Column($newslettersTableName, 'body', $body), true);
    return is_array($decodedBody) ? $this->dataSanitizer->sanitizeBody($decodedBody) : null;
  }

  public function save(array $data = []): NewsletterEntity {
    if (!empty($data['template_id'])) {
      $template = $this->newsletterTemplatesRepository->findOneById($data['template_id']);
      if ($template) {
        $data['body'] = json_encode($template->getBody());
      }
    }

    if (!empty($data['body'])) {
      $data['body'] = $this->decodeAndSanitizeBody($data['body']) ?? [];
    }

    $isNewNewsletter = !isset($data['id']);
    $newsletter = $isNewNewsletter ? $this->createNewsletter($data) : $this->getNewsletter($data);
    $data = $this->sanitizeAutomationEmailData($data, $newsletter);
    $oldSenderAddress = $newsletter->getSenderAddress();

    $this->updateNewsletter($newsletter, $data);
    $this->newslettersRepository->flush();
    if (!empty($data['segments'])) {
      $this->updateSegments($newsletter, $data['segments']);
    }
    if (!empty($data['options'])) {
      $this->updateOptions($newsletter, $data['options']);
    }
    // Picked lists replace "all subscribers"; new block editor campaigns without lists default to it.
    if ($newsletter->getType() === NewsletterEntity::TYPE_STANDARD) {
      if (!empty($data['segments'])) {
        if ($newsletter->isSentToAllSubscribers()) {
          $this->updateOptions($newsletter, [NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS => '0']);
        }
      } elseif ($isNewNewsletter && $this->isNewEditor($data)) {
        $this->updateOptions($newsletter, [NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS => '1']);
      }
    }

    // save default sender if needed
    if (!$this->settings->get('sender') && !empty($data['sender_address']) && !empty($data['sender_name'])) {
      $this->settings->set('sender', [
        'address' => $data['sender_address'],
        'name' => $data['sender_name'],
      ]);
    }

    $this->rescheduleIfNeeded($newsletter);
    $this->updateQueue($newsletter, $data['options'] ?? []);
    $this->authorizedEmailsController->onNewsletterSenderAddressUpdate($newsletter, $oldSenderAddress);
    if ($this->isNewEditor($data)) {
      $this->ensureWpPost($newsletter);
    }
    $this->updateEditedTemplate($newsletter);
    return $newsletter;
  }

  /**
   * Autosave in template mode also saves the template, so no changes are lost.
   */
  private function updateEditedTemplate(NewsletterEntity $newsletter): void {
    if ($newsletter->getType() !== NewsletterEntity::TYPE_TEMPLATE) {
      return;
    }
    $template = $this->newsletterTemplatesRepository->findOneBy(['newsletter' => $newsletter, 'readonly' => false]);
    if (!$template) {
      return;
    }
    $body = $newsletter->getBody();
    $template->setBody(is_array($body) ? $this->newsletterCoupon->cleanupBodySensitiveData($body) : $body);
    $name = trim($newsletter->getSubject());
    if ($name !== '') {
      $template->setName($name);
    }
    $this->newsletterTemplatesRepository->flush();
  }

  public function updateShareVisibility(NewsletterEntity $newsletter, string $visibility): NewsletterEntity {
    $this->updateOptions($newsletter, [
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY => $visibility,
    ]);
    return $newsletter;
  }

  private function isNewEditor(array $data): bool {
    if (!isset($data['new_editor'])) {
      return false;
    }

    $value = $data['new_editor'];

    if (is_bool($value)) return $value;
    if (is_int($value)) return $value === 1;
    if (is_string($value)) {
      $norm = strtolower(trim($value));
      if (in_array($norm, ['1', 'true', 'yes', 'on'], true)) return true;
      if (in_array($norm, ['0', 'false', 'no', 'off', ''], true)) return false;
    }
    return (bool)$value;
  }

  private function sanitizeAutomationEmailData(array $data, NewsletterEntity $newsletter): array {
    if ($newsletter->getType() !== NewsletterEntity::TYPE_AUTOMATION) {
      return $data;
    }
    $data['segments'] = [];
    return $data;
  }

  public function duplicate(NewsletterEntity $newsletter): NewsletterEntity {
    $duplicate = clone $newsletter;

    // reset timestamps
    $createdAt = Carbon::now()->millisecond(0);
    $duplicate->setCreatedAt($createdAt);
    $duplicate->setUpdatedAt($createdAt);
    $duplicate->setDeletedAt(null);

    // translators: %s is the subject of the mail which has been copied.
    $duplicate->setSubject(sprintf(__('Copy of %s', 'mailpoet'), $newsletter->getSubject()));
    // generate new unsubscribe token
    $duplicate->setUnsubscribeToken($this->security->generateUnsubscribeTokenByEntity($duplicate));
    // reset status
    $duplicate->setStatus(NewsletterEntity::STATUS_DRAFT);
    // reset hash
    $duplicate->setHash(Security::generateHash());
    // reset sent at date
    $duplicate->setSentAt(null);

    $body = $duplicate->getBody();
    if ($body) {
      $duplicate->setBody($this->newsletterCoupon->cleanupBodySensitiveData($body));
    }
    $this->newslettersRepository->persist($duplicate);
    $this->newslettersRepository->flush();

    // duplicate wp post data
    $post = !is_null($newsletter->getWpPostId()) ? $this->wp->getPost($newsletter->getWpPostId()) : null;
    if ($post instanceof \WP_Post) {
      // Automation emails use 'private' status to prevent them from appearing in public queries
      $isAutomation = $duplicate->getType() === NewsletterEntity::TYPE_AUTOMATION;
      $postStatus = $isAutomation ? 'private' : NewsletterEntity::STATUS_DRAFT;
      $postData = [
        'post_status' => $postStatus,
        'post_author' => $this->wp->getCurrentUserId(),
        'post_content' => $post->post_content, // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        'post_type' => $post->post_type, // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        // translators: %s is the campaign name of the mail which has been copied.
        'post_title' => sprintf(__('Copy of %s', 'mailpoet'), $post->post_title), // @phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      ];

      // Set meta flag for automation emails to prevent other plugins from creating duplicate newsletters
      if ($isAutomation) {
        $postData['meta_input'] = ['_mailpoet_is_automation_email' => '1'];
      }

      // WordPress strips one level of slashes from post data and post meta when saving.
      $newPostId = $this->wp->wpInsertPost($this->wp->wpSlash($postData));
      // Post meta duplication
      $originalPostMeta = $this->wp->getPostMeta($post->ID);
      foreach ($originalPostMeta as $key => $values) {
        if (!is_array($values) || !$values) {
          continue;
        }
        // Each update replaces the previous one, so only the last value is kept.
        $value = end($values);
        // Unserialize the value if it was serialized to avoid invalid data format
        if (is_string($value) && $this->wp->isSerialized($value)) {
          $storedValue = $value;
          $value = unserialize($storedValue, ['allowed_classes' => false]);
          if ($this->containsObject($value)) {
            $this->copyStoredPostMeta((int)$newPostId, (string)$key, $storedValue);
            continue;
          }
        }
        $this->wp->updatePostMeta((int)$newPostId, (string)$key, $this->wp->wpSlash($value));
      }

      $duplicate->setWpPost($this->entityManager->getReference(WpPostEntity::class, $newPostId));
    }

    // create relationships between duplicate and segments
    foreach ($newsletter->getNewsletterSegments() as $newsletterSegment) {
      $segment = $newsletterSegment->getSegment();
      if (!$segment) {
          continue;
      }
      $duplicateSegment = new NewsletterSegmentEntity($duplicate, $segment);
      $duplicate->getNewsletterSegments()->add($duplicateSegment);
      $this->newsletterSegmentRepository->persist($duplicateSegment);
    }

    // duplicate options
    $ignoredOptions = [
      NewsletterOptionFieldEntity::NAME_IS_SCHEDULED,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_AT,
      NewsletterOptionFieldEntity::NAME_SCHEDULE_MODE,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_DATE,
      NewsletterOptionFieldEntity::NAME_SCHEDULED_LOCAL_TIME,
      NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
    ];
    foreach ($newsletter->getOptions() as $newsletterOption) {
      $optionField = $newsletterOption->getOptionField();
      if (!$optionField) {
        continue;
      }
      if (in_array($optionField->getName(), $ignoredOptions, true)) {
        continue;
      }
      $duplicateOption = new NewsletterOptionEntity($duplicate, $optionField);
      $duplicateOption->setValue($newsletterOption->getValue());
      $duplicate->getOptions()->add($duplicateOption);
      $this->newsletterOptionsRepository->persist($duplicateOption);
    }
    $this->newslettersRepository->flush();

    return $duplicate;
  }

  /**
   * @param mixed $value
   */
  private function containsObject($value): bool {
    $values = [$value];
    $found = false;
    array_walk_recursive($values, function ($item) use (&$found) {
      $found = $found || is_object($item);
    });
    return $found;
  }

  /**
   * update_post_meta() can't save objects that were not restored, so the stored value is copied as it is.
   */
  private function copyStoredPostMeta(int $postId, string $key, string $storedValue): void {
    global $wpdb;
    if (!$postId) {
      return;
    }
    $row = ['post_id' => $postId, 'meta_key' => $key];
    $existingRows = (int)$wpdb->get_var($wpdb->prepare(
      "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
      $postId,
      $key
    ));
    if ($existingRows) {
      $wpdb->update($wpdb->postmeta, ['meta_value' => $storedValue], $row);
    } else {
      $wpdb->insert($wpdb->postmeta, $row + ['meta_value' => $storedValue]);
    }
    $this->wp->wpCacheDelete($postId, 'post_meta');
  }

  private function getNewsletter(array $data): NewsletterEntity {
    if (!isset($data['id'])) {
      throw new UnexpectedValueException('Missing newsletter ID in data');
    }

    $newsletter = $this->newslettersRepository->findOneById((int)$data['id']);
    if (!$newsletter) {
      throw (new NotFoundException('Newsletter not found'))
        ->withError(APIError::NOT_FOUND, __('This email does not exist.', 'mailpoet'));
    }
    return $newsletter;
  }

  private function createNewsletter(array $data): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setUnsubscribeToken($this->security->generateUnsubscribeTokenByEntity($newsletter));
    $newsletter->setHash(Security::generateHash());
    // set default sender based on settings
    if (empty($data['sender'])) {
      $sender = $this->settings->get('sender', []);
      $data['sender_name'] = $sender['name'] ?? '';
      $data['sender_address'] = $sender['address'] ?? '';
    }

    // set default reply_to based on settings
    if (empty($data['reply_to'])) {
      $replyTo = $this->settings->get('reply_to', []);
      $data['reply_to_name'] = $replyTo['name'] ?? '';
      $data['reply_to_address'] = $replyTo['address'] ?? '';
    }

    $this->updateNewsletter($newsletter, $data);
    $this->newslettersRepository->persist($newsletter);
    return $newsletter;
  }

  private function updateNewsletter(NewsletterEntity $newsletter, array $data) {
    if (array_key_exists('type', $data)) {
      $newsletter->setType($data['type']);
    }

    if (array_key_exists('subject', $data)) {
      $this->updateCampaignNameForSubject($newsletter, (string)$data['subject']);
      $newsletter->setSubject($data['subject']);
    }

    if (array_key_exists('preheader', $data)) {
      $newsletter->setPreheader($data['preheader']);
    }

    if (array_key_exists('body', $data)) {
      $body = is_string($data['body']) ? json_decode($data['body'], true) : $data['body'];
      $newsletter->setBody(is_array($body) ? $body : null);
    }

    if (array_key_exists('ga_campaign', $data)) {
      $newsletter->setGaCampaign($this->wp->wpStripAllTags((string)$data['ga_campaign'], true));
    }

    if (array_key_exists('sender_name', $data)) {
      $newsletter->setSenderName($data['sender_name'] ?? '');
    }

    if (array_key_exists('sender_address', $data)) {
      $newsletter->setSenderAddress($data['sender_address'] ?? '');
    }

    if (array_key_exists('reply_to_name', $data)) {
      $newsletter->setReplyToName($data['reply_to_name'] ?? '');
    }

    if (array_key_exists('reply_to_address', $data)) {
      $newsletter->setReplyToAddress($data['reply_to_address'] ?? '');
    }

    if ($newsletter->getStatus() === NewsletterEntity::STATUS_CORRUPT) {
      $newsletter->setStatus($newsletter->canBeSetActive() ? NewsletterEntity::STATUS_ACTIVE : NewsletterEntity::STATUS_SENDING);
    }
  }

  private function updateSegments(NewsletterEntity $newsletter, array $segments) {
    $newsletterSegments = [];
    foreach ($segments as $segmentData) {
      if (!is_array($segmentData) || !isset($segmentData['id']) || !is_numeric($segmentData['id'])) {
        continue;
      }

      $segment = $this->entityManager->getReference(SegmentEntity::class, (int)$segmentData['id']);
      if (!$segment) {
        continue;
      }

      $newsletterSegment = $this->newsletterSegmentRepository->findOneBy([
        'newsletter' => $newsletter,
        'segment' => $segment,
      ]);

      if (!$newsletterSegment) {
        $newsletterSegment = new NewsletterSegmentEntity($newsletter, $segment);
        $this->entityManager->persist($newsletterSegment);
      }

      if (!$newsletter->getNewsletterSegments()->contains($newsletterSegment)) {
        $newsletter->getNewsletterSegments()->add($newsletterSegment);
      }
      $newsletterSegments[] = $newsletterSegment;
    }

    // on Doctrine < 2.6, when using orphan removal, we need to remove items manually instead of replacing the
    // whole collection (see https://github.com/doctrine/orm/commit/1587aac4ff6b0753ddd5f8b8d4558b6b40096057)
    foreach ($newsletter->getNewsletterSegments() as $newsletterSegment) {
      if (!in_array($newsletterSegment, $newsletterSegments, true)) {
        $newsletter->getNewsletterSegments()->removeElement($newsletterSegment); // triggers orphan removal
      }
    }

    $this->entityManager->flush();
  }

  private function updateOptions(NewsletterEntity $newsletter, array $options) {
    $optionFields = $this->newsletterOptionFieldsRepository->findBy(['newsletterType' => $newsletter->getType()]);
    foreach ($optionFields as $optionField) {
      $name = $optionField->getName();
      if (!isset($options[$name])) {
        continue;
      }

      $option = $this->newsletterOptionsRepository->findOneBy([
        'newsletter' => $newsletter,
        'optionField' => $optionField,
      ]);

      if (!$option) {
        $option = new NewsletterOptionEntity($newsletter, $optionField);
        $this->newsletterOptionsRepository->persist($option);
      }
      $value = $options[$name];
      if ($name === NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY) {
        $value = $this->shareVisibility->sanitize((string)$value);
      }
      $option->setValue($value);

      if (!$newsletter->getOptions()->contains($option)) {
        $newsletter->getOptions()->add($option);
      }
    }

    $this->entityManager->flush();
  }

  private function rescheduleIfNeeded(NewsletterEntity $newsletter) {
    if ($newsletter->getType() !== NewsletterEntity::TYPE_NOTIFICATION) {
      return;
    }

    // generate the new schedule from options and get the new "next run" date
    $schedule = $this->postNotificationScheduler->processPostNotificationSchedule($newsletter);
    $nextRunDateString = $this->scheduler->getNextRunDate($schedule);
    $nextRunDate = $nextRunDateString ? Carbon::createFromFormat('Y-m-d H:i:s', $nextRunDateString) : null;
    if ($nextRunDate === false) {
      throw InvalidStateException::create()->withMessage('Invalid next run date generated');
    }

    // find previously scheduled jobs and reschedule them
    $scheduledTasks = $this->scheduledTasksRepository->findByNewsletterAndStatus($newsletter, ScheduledTaskEntity::STATUS_SCHEDULED);
    foreach ($scheduledTasks as $scheduledTask) {
      $scheduledTask->setScheduledAt($nextRunDate);
    }
    $this->entityManager->flush();

    // 'processPostNotificationSchedule' modifies newsletter options by old model - let's reload them
    foreach ($newsletter->getOptions() as $newsletterOption) {
      $this->entityManager->refresh($newsletterOption);
    }
  }

  private function updateQueue(NewsletterEntity $newsletter, array $options) {
    if ($newsletter->getType() !== NewsletterEntity::TYPE_STANDARD) {
      return;
    }

    $queue = $newsletter->getLatestQueue();
    if (!$queue) {
      return;
    }

    // if newsletter was previously scheduled and is now unscheduled, set its status to DRAFT and delete associated queue record
    if ($newsletter->getStatus() === NewsletterEntity::STATUS_SCHEDULED && isset($options['isScheduled']) && empty($options['isScheduled'])) {
      if ($this->timeZoneCampaignScheduler->isTimeZoneQueue($queue)) {
        $this->timeZoneCampaignScheduler->deleteScheduledCampaignQueues($newsletter);
        $newsletter->setStatus(NewsletterEntity::STATUS_DRAFT);
        $this->entityManager->flush();
        return;
      }
      $this->entityManager->remove($queue);
      $newsletter->setStatus(NewsletterEntity::STATUS_DRAFT);
    } else {
      if ($this->timeZoneCampaignScheduler->isTimeZoneQueue($queue)) {
        if (!$this->timeZoneCampaignScheduler->canReplaceScheduledCampaign($newsletter)) {
          throw new InvalidStateException(__('This email can no longer be edited because one or more time zone batches have already started.', 'mailpoet'));
        }
        foreach ($this->timeZoneCampaignScheduler->getCampaignQueues($queue) as $campaignQueue) {
          $campaignQueue->setNewsletterRenderedSubject(null);
          $campaignQueue->setNewsletterRenderedBody(null);
          $this->entityManager->persist($campaignQueue);
        }
        $this->entityManager->flush();
        return;
      }
      $queue->setNewsletterRenderedSubject(null);
      $queue->setNewsletterRenderedBody(null);
      $this->entityManager->persist($queue);

      $newsletterQueueTask = new NewsletterQueueTask();
      $task = $queue->getTask();

      if (!$task instanceof ScheduledTaskEntity) {
        throw new InvalidStateException('Newsletter queue has no associated scheduled task');
      }

      $newsletterQueueTask->preProcessNewsletter($newsletter, $task);
    }
    $this->entityManager->flush();
  }

  /**
   * The name follows the subject until the user picks one, as it does in the email editor.
   */
  private function updateCampaignNameForSubject(NewsletterEntity $newsletter, string $newSubject): void {
    $post = $newsletter->getWpPost();
    $previousSubject = $newsletter->getSubject();
    if (!$post || $newSubject === $previousSubject) {
      return;
    }
    // WordPress can store titles entity-encoded: markup for users without unfiltered_html, emoji on utf8 tables.
    $title = $post->getPostTitle();
    $names = [$title, html_entity_decode($title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401)];
    if ($title !== '' && !in_array($this->getDefaultEmailName(), $names, true) && !in_array($previousSubject, $names, true)) {
      return;
    }
    $this->wp->wpUpdatePost([
      'ID' => $post->getId(),
      'post_title' => addslashes($newSubject !== '' ? $newSubject : $this->getDefaultEmailName()),
    ]);
    $this->entityManager->refresh($post);
  }

  private function getDefaultEmailName(): string {
    return __('New Email', 'mailpoet');
  }

  private function ensureWpPost(NewsletterEntity $newsletter): void {
    if ($newsletter->getWpPostId()) {
      return;
    }

    // Automation emails use 'private' status to prevent them from appearing in public queries
    $isAutomation = $newsletter->getType() === NewsletterEntity::TYPE_AUTOMATION;
    $postStatus = $isAutomation ? 'private' : 'draft';

    $postData = [
      'post_content' => '',
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => $postStatus,
      'post_author' => $this->wp->getCurrentUserId(),
      'post_title' => $this->getDefaultEmailName(),
    ];

    // Set meta flag for automation emails to prevent other plugins from creating duplicate newsletters
    if ($isAutomation) {
      $postData['meta_input'] = ['_mailpoet_is_automation_email' => '1'];
    }

    $newPostId = $this->wp->wpInsertPost($postData);
    $newsletter->setWpPost($this->entityManager->getReference(WpPostEntity::class, $newPostId));
    $this->entityManager->flush();
  }
}
