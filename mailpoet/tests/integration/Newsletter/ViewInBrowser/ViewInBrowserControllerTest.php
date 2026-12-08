<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\ViewInBrowser;

use Codeception\Stub\Expected;
use MailPoet\Config\AccessControl;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue;
use MailPoet\EmailEditor\Integrations\MailPoet\DependencyNotice;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Sending\ScheduledTaskSubscribersRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Newsletter\Sharing\ShareMetadataBuilder;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\Newsletter\Url;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\LinkTokens;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\Newsletter;
use MailPoet\Test\DataFactories\NewsletterOption;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\SendingQueue as SendingQueueFactory;
use MailPoet\Util\Security;
use MailPoet\WP\Functions as WPFunctions;

class ViewInBrowserControllerTest extends \MailPoetTest {
  /** @var ViewInBrowserController */
  private $viewInBrowserController;

  /** @var LinkTokens */
  private $linkTokens;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var mixed[] */
  private $browserPreviewData;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var Url */
  private $newsletterUrl;

  /** @var ScheduledTaskSubscribersRepository */
  private $scheduledTaskSubscribersRepository;

  /** @var ScheduledTaskEntity */
  private $scheduledTask;

  /** @var SendingQueueEntity */
  private $sendingQueue;

  public function _before() {
    // instantiate class
    $this->viewInBrowserController = $this->diContainer->get(ViewInBrowserController::class);
    $this->linkTokens = $this->diContainer->get(LinkTokens::class);
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->sendingQueuesRepository = $this->diContainer->get(SendingQueuesRepository::class);
    $this->newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    $this->scheduledTaskSubscribersRepository = $this->diContainer->get(ScheduledTaskSubscribersRepository::class);
    $this->newsletterUrl = $this->diContainer->get(Url::class);

    // create newsletter
    $newsletterFactory = new Newsletter();
    $newsletter = $newsletterFactory->create();
    $newsletter->setHash(Security::generateHash());

    // create subscriber
    $subscriber = new SubscriberEntity();
    $subscriber->setEmail('test@example.com');
    $subscriber->setFirstName('First');
    $subscriber->setLastName('Last');
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
    $this->subscriber = $subscriber;

    $this->scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    $this->sendingQueue = (new SendingQueueFactory())->create($this->scheduledTask, $newsletter);
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, [$subscriber->getId()]);
    $this->scheduledTaskSubscribersRepository->updateProcessedSubscribers($this->scheduledTask, [(int)$subscriber->getId()]);

    // build browser preview data
    $this->browserPreviewData = [
      'queue_id' => $this->sendingQueue->getId(),
      'subscriber_id' => $subscriber->getId(),
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => $this->linkTokens->getToken($subscriber),
      'preview' => false,
    ];
  }

  public function testItThrowsWhenDataIsMissing() {
    // newsletter ID is required
    $data = $this->browserPreviewData;
    unset($data['newsletter_id']);
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Missing 'newsletter_id'");

    // newsletter hash is required
    $data = $this->browserPreviewData;
    unset($data['newsletter_hash']);
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Missing 'newsletter_hash'");

    // subscriber token is required if subscriber is provided
    $data = $this->browserPreviewData;
    unset($data['subscriber_token']);
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Missing 'subscriber_token'");
  }

  public function testItThrowsWhenDataIsInvalid() {
    // newsletter ID is invalid
    $data = $this->browserPreviewData;
    $data['newsletter_id'] = 99;
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Invalid 'newsletter_id'");

    // newsletter hash is invalid
    $data = $this->browserPreviewData;
    $data['newsletter_hash'] = 'invalid-hash';
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Invalid 'newsletter_hash'");

    // subscriber token is invalid
    $data = $this->browserPreviewData;
    $data['subscriber_token'] = 'invalid-token';
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Invalid 'subscriber_token'");
  }

  public function testItThrowsWhenSubscriberIsNotOnProcessedList() {
    $data = $this->browserPreviewData;
    $this->scheduledTaskSubscribersRepository->setSubscribers($this->scheduledTask, []);
    $this->scheduledTaskSubscribersRepository->updateProcessedSubscribers($this->scheduledTask, []);
    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, 'Subscriber did not receive the newsletter yet');
  }

  public function testItThrowsWhenQueueDoesNotBelongToNewsletter() {
    // A second newsletter with its own sending queue (a different campaign).
    $otherNewsletter = (new Newsletter())->create();
    $otherNewsletter->setHash(Security::generateHash());
    $otherTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    $otherQueue = (new SendingQueueFactory())->create($otherTask, $otherNewsletter);
    $this->entityManager->flush();

    // Data carries the first newsletter's id+hash but points queue_id at the
    // other campaign's queue; preview=true would otherwise skip the recipient guard.
    $data = $this->browserPreviewData;
    $data['queue_id'] = $otherQueue->getId();
    $data['preview'] = true;

    $this->expectViewThrowsExceptionWithMessage($this->viewInBrowserController, $data, "Invalid 'queue_id'");
  }

  public function testItAllowsQueueBelongingToNotificationHistoryNewsletter() {
    // Post-notification newsletters use a parent/child relationship; the sent
    // "history" child owns its own queue. Its view-in-browser link must still work.
    $parent = (new Newsletter())->create();
    $history = (new Newsletter())->withPostNotificationHistoryType()->withParent($parent)->create();
    $history->setHash(Security::generateHash());
    $historyTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    $historyQueue = (new SendingQueueFactory())->create($historyTask, $history);
    $this->entityManager->flush();

    $data = [
      'queue_id' => $historyQueue->getId(),
      'subscriber_id' => 0,
      'newsletter_id' => $history->getId(),
      'newsletter_hash' => $history->getHash(),
      'subscriber_token' => 0,
      'preview' => true,
    ];

    $passedQueue = $this->getQueuePassedToRenderer($data);
    $this->assertInstanceOf(SendingQueueEntity::class, $passedQueue);
    verify($passedQueue->getId())->equals($historyQueue->getId());
  }

  public function testItIgnoresPerRecipientQueueForAnonymousPreview() {
    [$newsletter, $queue] = $this->createAutomationQueueForSubscriber($this->createSubscriber('recipient@example.com'));

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => 0,
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => 0,
      'preview' => true,
    ];

    verify($this->getQueuePassedToRenderer($data))->null();
  }

  public function testItIgnoresPerRecipientQueueForAnonymousView() {
    [$newsletter, $queue] = $this->createAutomationQueueForSubscriber($this->createSubscriber('recipient@example.com'));

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => 0,
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => 0,
      'preview' => false,
    ];

    verify($this->getQueuePassedToRenderer($data))->null();
  }

  public function testItIgnoresPerRecipientQueueForAnotherSubscriber() {
    [$newsletter, $queue] = $this->createAutomationQueueForSubscriber($this->createSubscriber('recipient@example.com'));

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => $this->subscriber->getId(),
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => $this->linkTokens->getToken($this->subscriber),
      'preview' => true,
    ];

    verify($this->getQueuePassedToRenderer($data))->null();
  }

  public function testItUsesPerRecipientQueueForItsRecipient() {
    $recipient = $this->createSubscriber('recipient@example.com');
    [$newsletter, $queue] = $this->createAutomationQueueForSubscriber($recipient);

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => $recipient->getId(),
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => $this->linkTokens->getToken($recipient),
      'preview' => false,
    ];

    $passedQueue = $this->getQueuePassedToRenderer($data);
    $this->assertInstanceOf(SendingQueueEntity::class, $passedQueue);
    verify($passedQueue->getId())->equals($queue->getId());
  }

  public function testItUsesPerRecipientQueueForUserWhoCanManageEmails() {
    [$newsletter, $queue] = $this->createAutomationQueueForSubscriber($this->createSubscriber('recipient@example.com'));

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => 0,
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => 0,
      'preview' => true,
    ];

    $passedQueue = $this->getQueuePassedToRenderer($data, true);
    $this->assertInstanceOf(SendingQueueEntity::class, $passedQueue);
    verify($passedQueue->getId())->equals($queue->getId());
  }

  public function testItUsesStandardNewsletterQueueForAnonymousPreview() {
    $data = $this->browserPreviewData;
    $data['subscriber_id'] = 0;
    $data['subscriber_token'] = 0;
    $data['preview'] = true;

    $passedQueue = $this->getQueuePassedToRenderer($data);
    $this->assertInstanceOf(SendingQueueEntity::class, $passedQueue);
    verify($passedQueue->getId())->equals($this->sendingQueue->getId());
  }

  public function testItUsesReEngagementQueueForAnonymousView() {
    $newsletter = (new Newsletter())->withReengagementType()->create();
    $newsletter->setHash(Security::generateHash());
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    $queue = (new SendingQueueFactory())->create($task, $newsletter);
    $this->entityManager->flush();

    $data = [
      'queue_id' => $queue->getId(),
      'subscriber_id' => 0,
      'newsletter_id' => $newsletter->getId(),
      'newsletter_hash' => $newsletter->getHash(),
      'subscriber_token' => 0,
      'preview' => false,
    ];

    $passedQueue = $this->getQueuePassedToRenderer($data);
    $this->assertInstanceOf(SendingQueueEntity::class, $passedQueue);
    verify($passedQueue->getId())->equals($queue->getId());
  }

  public function testUsesEmptySubscriberWhenNotLoggedIn() {

    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function (bool $isPreview, NewsletterEntity $newsletter, ?SubscriberEntity $subscriber = null, ?SendingQueueEntity $queue = null) {
        $this->assertNotNull($subscriber); // PHPStan
        verify($subscriber)->notNull();
        verify($subscriber->getId())->equals(0);
      }),
    ]);

    $viewInBrowserController = $this->createController($viewInBrowserRenderer);

    $data = $this->browserPreviewData;
    unset($data['subscriber_id']);
    $viewInBrowserController->view($data);
  }

  public function testItSetsSubscriberToLoggedInWPUserWhenPreviewIsEnabled() {
    $subscriberId = $this->subscriber->getId();
    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function (bool $isPreview, NewsletterEntity $newsletter, ?SubscriberEntity $subscriber = null, ?SendingQueueEntity $queue = null) use ($subscriberId) {
        $this->assertNotNull($subscriber); // PHPStan
        verify($subscriber)->notNull();
        verify($subscriber->getId())->equals($subscriberId);
      }),
    ]);

    $viewInBrowserController = $this->createController($viewInBrowserRenderer);

    $data = $this->browserPreviewData;
    unset($data['subscriber_id']);
    $data['preview'] = true;

    $this->subscriber->setWpUserId(1);
    $this->subscribersRepository->flush();
    wp_set_current_user(1);
    $viewInBrowserController->view($data);
  }

  public function testItGetsQueueByQueueId() {
    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function (bool $isPreview, NewsletterEntity $newsletter, ?SubscriberEntity $subscriber = null, ?SendingQueueEntity $queue = null) {
        $this->assertNotNull($queue); // PHPStan
        verify($queue)->notNull();
        verify($queue->getId())->equals($this->sendingQueue->getId());
      }),
    ]);

    $viewInBrowserController = $this->createController($viewInBrowserRenderer);

    $data = $this->browserPreviewData;
    $data['queueId'] = $this->sendingQueue->getId();
    $viewInBrowserController->view($data);
  }

  public function testItGetsQueueByNewsletter() {
    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function (bool $isPreview, NewsletterEntity $newsletter, ?SubscriberEntity $subscriber = null, ?SendingQueueEntity $queue = null) {
        $this->assertNotNull($queue); // PHPStan
        verify($queue)->notNull();
        verify($queue->getId())->equals($this->sendingQueue->getId());
      }),
    ]);

    $viewInBrowserController = $this->createController($viewInBrowserRenderer);

    $data = $this->browserPreviewData;
    $data['queueId'] = null;
    $viewInBrowserController->view($data);
  }

  public function testItAddsShareToolbarForRecipientViewsAndScrubsTokenisedUrl(): void {
    $newsletter = $this->newslettersRepository->findOneById($this->browserPreviewData['newsletter_id']);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
    $this->entityManager->flush();

    $result = $this->viewInBrowserController->view($this->browserPreviewData);
    $publicUrl = $this->newsletterUrl->getPublicShareUrl($newsletter);

    verify($result)->stringContainsString('data-mailpoet-share-host');
    verify($result)->stringContainsString('class="mailpoet-share-toolbar"');
    verify($result)->stringContainsString($publicUrl);
    // address-bar scrub: replaceState attribute set to the public URL so the subscriber token
    // never ends up shared via copy-from-address-bar or browser share menu.
    verify($result)->stringContainsString('data-mailpoet-share-replace-state="' . $publicUrl . '"');
  }

  public function testItDoesNotAddShareToolbarForPrivateRecipientViews(): void {
    $newsletter = $this->newslettersRepository->findOneById($this->browserPreviewData['newsletter_id']);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
    (new NewsletterOption())->create(
      $newsletter,
      NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY,
      ShareVisibility::VISIBILITY_PRIVATE
    );
    $this->entityManager->flush();

    $result = $this->viewInBrowserController->view($this->browserPreviewData);

    verify($result)->stringNotContainsString('data-mailpoet-share-host');
    verify($result)->stringNotContainsString('data-mailpoet-share-replace-state');
  }

  /**
   * @dataProvider limitedAccessProvider
   */
  public function testItLimitsPrivateAndTrashedSentEmailsToRecipientsAndManagers(string $status, string $visibility, bool $trashed, string $viewer, bool $allowed): void {
    $newsletter = $this->newslettersRepository->findOneById($this->browserPreviewData['newsletter_id']);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $newsletter->setStatus($status);
    if ($trashed) {
      $newsletter->setDeletedAt(new \DateTimeImmutable());
    }
    (new NewsletterOption())->create($newsletter, NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY, $visibility);
    $this->entityManager->flush();
    if ($visibility === ShareVisibility::VISIBILITY_DEFAULT) {
      $this->diContainer->get(SettingsController::class)->set(ShareVisibility::SETTING_DEFAULT_VISIBILITY, ShareVisibility::VISIBILITY_PRIVATE);
    }

    $data = $this->browserPreviewData;
    if ($viewer !== 'recipient') {
      // the link the archive and admin previews use: no subscriber, preview mode
      $data['subscriber_id'] = false;
      $data['subscriber_token'] = false;
      $data['preview'] = true;
    }
    $wp = $this->make(WPFunctions::class, [
      'currentUserCan' => function ($capability) use ($viewer) {
        return $capability === AccessControl::PERMISSION_MANAGE_EMAILS && $viewer === 'manager';
      },
    ]);
    wp_set_current_user(0);
    $controller = $this->createController($this->make(ViewInBrowserRenderer::class, ['render' => 'rendered']), $wp);

    if ($allowed) {
      verify($controller->view($data))->same('rendered');
    } else {
      $this->expectViewThrowsExceptionWithMessage($controller, $data, 'Email is only available to its recipients');
    }
  }

  public static function limitedAccessProvider(): array {
    return [
      'private sent email, anonymous' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_PRIVATE, false, 'anonymous', false],
      'private sent email, recipient' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_PRIVATE, false, 'recipient', true],
      'private sent email, manager' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_PRIVATE, false, 'manager', true],
      'sent email private by site default, anonymous' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_DEFAULT, false, 'anonymous', false],
      'private email stopped mid-send, anonymous' => [NewsletterEntity::STATUS_CORRUPT, ShareVisibility::VISIBILITY_PRIVATE, false, 'anonymous', false],
      'trashed public sent email, anonymous' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_PUBLIC, true, 'anonymous', false],
      'public sent email, anonymous' => [NewsletterEntity::STATUS_SENT, ShareVisibility::VISIBILITY_PUBLIC, false, 'anonymous', true],
      'private draft, anonymous' => [NewsletterEntity::STATUS_DRAFT, ShareVisibility::VISIBILITY_PRIVATE, false, 'anonymous', true],
    ];
  }

  public function testItLetsRecipientOfEarlierQueueViewPrivateEmailWithoutQueueId(): void {
    $newsletter = $this->newslettersRepository->findOneById($this->browserPreviewData['newsletter_id']);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
    (new NewsletterOption())->create($newsletter, NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY, ShareVisibility::VISIBILITY_PRIVATE);
    // a later queue, for example a replay, that this subscriber is not part of
    $laterTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    (new SendingQueueFactory())->create($laterTask, $newsletter);
    $this->entityManager->flush();
    $this->entityManager->refresh($newsletter);

    $data = $this->browserPreviewData;
    unset($data['queue_id']);
    $wp = $this->make(WPFunctions::class, ['currentUserCan' => false]);
    $controller = $this->createController($this->make(ViewInBrowserRenderer::class, ['render' => 'rendered']), $wp);

    verify($controller->view($data))->same('rendered');
  }

  public function testItCanHideEmbedBackground() {
    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function () {
        return '<!doctype html><html><head><title>Newsletter</title></head><body style="background:#f6f7f7;padding:32px;">Newsletter</body></html>';
      }),
    ]);

    $viewInBrowserController = $this->createController($viewInBrowserRenderer);

    $data = $this->browserPreviewData;
    $data['preview'] = true;
    $data['embed_hide_background'] = true;

    $html = $viewInBrowserController->view($data);

    $this->assertStringContainsString('id="mailpoet-newsletter-embed-background"', $html);
    $this->assertStringContainsString('background:transparent!important', $html);
    $this->assertStringContainsString('</style></head>', $html);
  }

  public function _after() {
    parent::_after();
    // reset WP user role
    $wpUser = wp_get_current_user();
    $wpUser->add_role('administrator');
  }

  private function expectViewThrowsExceptionWithMessage(ViewInBrowserController $viewInBrowserController, array $data, string $message) {
    try {
      $viewInBrowserController->view($data);
      $this->fail("Expected 'InvalidArgumentException' with message '$message' was not thrown");
    } catch (\InvalidArgumentException $e) {
      verify($e->getMessage())->same($message);
    }
  }

  private function createSubscriber(string $email): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setEmail($email);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
    return $subscriber;
  }

  /**
   * @return array{0: NewsletterEntity, 1: SendingQueueEntity}
   */
  private function createAutomationQueueForSubscriber(SubscriberEntity $subscriber): array {
    $newsletter = (new Newsletter())->withAutomationType()->create();
    $newsletter->setHash(Security::generateHash());
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, null);
    $queue = (new SendingQueueFactory())->create($task, $newsletter);
    $this->scheduledTaskSubscribersRepository->setSubscribers($task, [$subscriber->getId()]);
    $this->scheduledTaskSubscribersRepository->updateProcessedSubscribers($task, [(int)$subscriber->getId()]);
    $this->entityManager->flush();
    return [$newsletter, $queue];
  }

  private function getQueuePassedToRenderer(array $data, bool $canManageEmails = false): ?SendingQueueEntity {
    $passedQueue = null;
    $wp = $this->make(WPFunctions::class, [
      'currentUserCan' => function ($capability) use ($canManageEmails) {
        return $capability === AccessControl::PERMISSION_MANAGE_EMAILS && $canManageEmails;
      },
    ]);
    $viewInBrowserRenderer = $this->make(ViewInBrowserRenderer::class, [
      'render' => Expected::once(function (bool $isPreview, NewsletterEntity $newsletter, ?SubscriberEntity $subscriber = null, ?SendingQueueEntity $queue = null) use (&$passedQueue) {
        $passedQueue = $queue;
        return 'rendered';
      }),
    ]);
    $this->createController($viewInBrowserRenderer, $wp)->view($data);
    return $passedQueue;
  }

  private function createController($viewInBrowserRenderer, ?WPFunctions $wp = null): ViewInBrowserController {
    return new ViewInBrowserController(
      $this->linkTokens,
      $this->newsletterUrl,
      $this->newslettersRepository,
      $viewInBrowserRenderer,
      $this->sendingQueuesRepository,
      $this->diContainer->get(DependencyNotice::class),
      $this->subscribersRepository,
      $this->diContainer->get(ShareVisibility::class),
      $this->diContainer->get(ShareMetadataBuilder::class),
      $wp ?? $this->diContainer->get(WPFunctions::class)
    );
  }
}
