<?php declare(strict_types = 1);

namespace MailPoet\Test\Cron\Workers\SendingQueue\Tasks;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Html2Text;
use Codeception\Stub;
use Codeception\Stub\Expected;
use Codeception\Util\Fixtures;
use Helper\WordPressHooks as WPHooksHelper;
use MailPoet\Cron\Workers\SendingQueue\SendingQueue;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Newsletter as NewsletterTask;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Posts as PostsTask;
use MailPoet\Cron\Workers\StatsNotifications\NewsletterLinkRepository;
use MailPoet\DI\ContainerWrapper;
use MailPoet\Entities\LogEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterLinkEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterPostEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Mailer\MailerLog;
use MailPoet\Newsletter\Links\Links;
use MailPoet\Newsletter\NewsletterPostsRepository;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Renderer\Blocks\Coupon;
use MailPoet\Newsletter\Renderer\PostProcess\OpenTracking;
use MailPoet\Newsletter\Sending\Placeholders\PlaceholderCollector;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\NewsletterProcessingException;
use MailPoet\Router\Router;
use MailPoet\RuntimeException;
use MailPoet\Test\DataFactories\DynamicSegment;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\ScheduledTask as ScheduledTaskFactory;
use MailPoet\Test\DataFactories\SendingQueue as SendingQueueFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\Util\Helpers;
use MailPoet\WooCommerce\Helper;
use MailPoet\WP\Emoji;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class NewsletterTest extends \MailPoetTest {
  /** @var NewsletterTask */
  private $newsletterTask;

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var NewsletterEntity */
  private $newsletter;

  /** @var NewsletterEntity */
  private $parentNewsletter;

  /** @var LoggerFactory */
  private $loggerFactory;

  /** @var NewsletterLinkRepository */
  private $newsletterLinkRepository;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;

  /** @var ScheduledTaskEntity */
  private $scheduledTaskEntity;

  /** @var SendingQueueEntity */
  private $sendingQueueEntity;

  public function _before() {
    parent::_before();
    $this->newsletterTask = new NewsletterTask();
    $this->subscriber = (new SubscriberFactory())->create();
    $this->newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(json_decode(Fixtures::get('newsletter_body_template'), true))
      ->create();

    $this->parentNewsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject('parent newsletter')
      ->create();

    $this->scheduledTaskEntity = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $this->sendingQueueEntity = (new SendingQueueFactory())->create($this->scheduledTaskEntity, $this->newsletter);

    $this->loggerFactory = LoggerFactory::getInstance();
    $this->newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    $this->newsletterLinkRepository = $this->diContainer->get(NewsletterLinkRepository::class);
    $this->sendingQueuesRepository = $this->diContainer->get(SendingQueuesRepository::class);
    $this->scheduledTasksRepository = $this->diContainer->get(ScheduledTasksRepository::class);
  }

  public function testItConstructs() {
    verify($this->newsletterTask->trackingEnabled)->true();
  }

  public function testItDoesNotGetNewsletterWhenStatusIsNotActiveOrSending() {
    // draft or any other status return false
    $newsletterEntity = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $newsletterEntity->setStatus(NewsletterEntity::STATUS_DRAFT);
    $this->newslettersRepository->persist($newsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->null();

    // active or sending statuses return newsletter
    $newsletterEntity->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->newslettersRepository->persist($newsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->instanceOf(NewsletterEntity::class);

    $newsletterEntity->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->newslettersRepository->persist($newsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->instanceOf(NewsletterEntity::class);
  }

  public function testItDoesNotGetDeletedNewsletter() {
    $this->newsletter->setDeletedAt(new Carbon());
    $this->newslettersRepository->persist($this->newsletter);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->null();
  }

  public function testItDoesNotGetNewsletterWhenParentNewsletterStatusIsNotActiveOrSending() {
    // draft or any other status return false
    $parentNewsletterEntity = $this->newslettersRepository->findOneById($this->parentNewsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $parentNewsletterEntity);
    $parentNewsletterEntity->setStatus(NewsletterEntity::STATUS_DRAFT);
    $this->newslettersRepository->persist($parentNewsletterEntity);
    $this->newslettersRepository->flush();
    $newsletterEntity = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $newsletterEntity->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $newsletterEntity->setParent($parentNewsletterEntity);
    $this->newslettersRepository->persist($newsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->null();

    // active or sending statuses return newsletter
    $parentNewsletterEntity->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->newslettersRepository->persist($parentNewsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->instanceOf(NewsletterEntity::class);

    $parentNewsletterEntity->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->newslettersRepository->persist($parentNewsletterEntity);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->instanceOf(NewsletterEntity::class);
  }

  public function testItDoesNotGetDeletedNewsletterWhenParentNewsletterIsDeleted() {
    $this->parentNewsletter->setDeletedAt(new Carbon());
    $this->newslettersRepository->persist($this->parentNewsletter);
    $this->newslettersRepository->flush();
    $newsletter = $this->newsletter;
    $newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $newsletter->setParent($this->parentNewsletter);
    $this->newslettersRepository->persist($newsletter);
    $this->newslettersRepository->flush();
    verify($this->newsletterTask->getNewsletterFromQueue($this->scheduledTaskEntity))->null();
  }

  public function testItReturnsNewsletterObjectWhenRenderedNewsletterBodyExistsInTheQueue() {
    $this->sendingQueueEntity->setNewsletterRenderedBody(['html' => 'test', 'text' => 'test']);
    $this->entityManager->persist($this->sendingQueueEntity);
    $this->entityManager->flush();
    $result = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    verify($result instanceof NewsletterEntity)->true();
  }

  public function testItHashesLinksAndInsertsTrackingImageWhenTrackingIsEnabled() {
    $wp = Stub::make(new WPFunctions, [
      'applyFilters' => asCallable([WPHooksHelper::class, 'applyFilters']),
    ]);
    verify($this->sendingQueueEntity->getNewsletterRenderedBody())->null();
    $newsletterTask = new NewsletterTask($wp);
    $newsletterTask->trackingEnabled = true;
    $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $link = $this->newsletterLinkRepository->findOneBy(['newsletter' => $this->newsletter->getId()]);
    $this->assertInstanceOf(NewsletterLinkEntity::class, $link);
    $renderedNewsletter = $this->sendingQueueEntity->getNewsletterRenderedBody();
    $this->assertIsArray($renderedNewsletter);
    verify($renderedNewsletter['html'])
      ->stringContainsString('[mailpoet_click_data]-' . $link->getHash());
    verify($renderedNewsletter['html'])
      ->stringContainsString('[mailpoet_open_data]');

    $hookName = 'mailpoet_sending_newsletter_render_after_pre_process';
    verify(WPHooksHelper::isFilterApplied($hookName))->true();
    verify(WPHooksHelper::getFilterApplied($hookName)[0])->isArray();
    verify(WPHooksHelper::getFilterApplied($hookName)[1] instanceof NewsletterEntity)->true();
  }

  public function testItDoesNotHashLinksAndInsertTrackingCodeWhenTrackingIsDisabled() {
    $wp = Stub::make(new WPFunctions, [
      'applyFilters' => asCallable([WPHooksHelper::class, 'applyFilters']),
    ]);
    verify($this->sendingQueueEntity->getNewsletterRenderedBody())->null();
    $newsletterTask = new NewsletterTask($wp);
    $newsletterTask->trackingEnabled = false;
    $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $link = $this->newsletterLinkRepository->findOneBy(['newsletter' => $this->newsletter->getId()]);
    verify($link)->null();
    $renderedNewsletter = $this->sendingQueueEntity->getNewsletterRenderedBody();
    $this->assertIsArray($renderedNewsletter);
    verify($renderedNewsletter['html'])
      ->stringNotContainsString('[mailpoet_click_data]');
    verify($renderedNewsletter['html'])
      ->stringNotContainsString('[mailpoet_open_data]');

    $hookName = 'mailpoet_sending_newsletter_render_after_pre_process';
    verify(WPHooksHelper::isFilterApplied($hookName))->true();
    verify(WPHooksHelper::getFilterApplied($hookName)[0])->isArray();
    verify(WPHooksHelper::getFilterApplied($hookName)[1] instanceof NewsletterEntity)->true();
  }

  public function testItReturnsFalseAndDeletesNewsletterWhenPostNotificationContainsNoPosts() {
    $this->newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $this->newsletter->setParent($this->newsletter);
    // replace post id data tag with something else
    $body = $this->newsletter->getBody();
    $body['content'] = json_decode(str_replace('data-post-id', 'id', $this->newsletter->getContent()), true);
    $this->newsletter->setBody($body);
    $this->newslettersRepository->persist($this->newsletter);
    $this->newslettersRepository->flush();
    // returned result is false
    $result = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    verify($result)->false();
    // newsletter is deleted.
    $this->entityManager->clear(); // needed while part of the code uses Paris models and part uses Doctrine
    $newsletter = $this->newslettersRepository->findOneById($this->newsletter->getId());
    verify($newsletter)->null();
  }

  public function testItSavesNewsletterPosts() {
    $newsletterPostRepository = ContainerWrapper::getInstance()->get(NewsletterPostsRepository::class);
    $this->newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $this->newsletter->setParent($this->newsletter);
    $this->newslettersRepository->persist($this->newsletter);
    $this->newslettersRepository->flush();
    $postsTask = $this->make(PostsTask::class, [
      'getAlcPostsCount' => 1,
      'loggerFactory' => $this->loggerFactory,
      'newsletterPostRepository' => $newsletterPostRepository,
    ]);
    $wp = new WPFunctions;
    $newsletterTask = new NewsletterTask($wp, $postsTask);
    // A post created while the email renders must count as new for the next email
    $postCreatedDuringRender = 0;
    $createPost = function ($renderedNewsletter) use ($wp, &$postCreatedDuringRender) {
      $postCreatedDuringRender = (int)$wp->wpInsertPost(['post_title' => 'During render', 'post_status' => 'publish']);
      return $renderedNewsletter;
    };
    $wp->addFilter('mailpoet_sending_newsletter_render_after_pre_process', $createPost);
    try {
      $result = $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    } finally {
      $wp->removeFilter('mailpoet_sending_newsletter_render_after_pre_process', $createPost);
    }
    $newsletterPost = $newsletterPostRepository->findOneBy(['newsletter' => $this->newsletter->getId()]);
    verify($newsletterPost)->instanceOf(NewsletterPostEntity::class);
    verify($result)->notEquals(false);
    $this->assertInstanceOf(NewsletterPostEntity::class, $newsletterPost);
    verify($newsletterPost->getPostId())->equals('10');
    $newestPostIdAtSend = $newsletterPostRepository->getNewestPostIdAtLastSend((int)$this->newsletter->getId());
    $this->assertIsInt($newestPostIdAtSend);
    $this->assertLessThan($postCreatedDuringRender, $newestPostIdAtSend);
  }

  public function testItUpdatesStatusAndSetsSentAtDateOnlyForStandardAndPostNotificationNewsletters() {
    $newsletter = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);

    $this->scheduledTaskEntity->setProcessedAt(new Carbon());
    $this->scheduledTasksRepository->persist($this->scheduledTaskEntity);
    $this->scheduledTasksRepository->flush();

    // newsletter type is 'standard'
    $newsletter->setType(NewsletterEntity::TYPE_STANDARD);
    $newsletter->setStatus('not_sent');
    $this->newslettersRepository->persist($newsletter);
    $this->newslettersRepository->flush();
    $this->newsletterTask->markNewsletterAsSent($newsletter);
    $updatedNewsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $updatedNewsletter);
    verify($updatedNewsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
    $sentAt = $updatedNewsletter->getSentAt();
    $this->assertInstanceOf(\DateTime::class, $sentAt);
    verify($sentAt)->equalsWithDelta($this->scheduledTaskEntity->getProcessedAt(), 1);

    // newsletter type is 'notification history'
    $newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY);
    $newsletter->setStatus('not_sent');
    $this->newslettersRepository->persist($newsletter);
    $this->newslettersRepository->flush();
    $this->newsletterTask->markNewsletterAsSent($newsletter);
    $updatedNewsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $updatedNewsletter);
    verify($updatedNewsletter->getStatus())->equals(NewsletterEntity::STATUS_SENT);
    $sentAt = $updatedNewsletter->getSentAt();
    $this->assertInstanceOf(\DateTime::class, $sentAt);
    verify($sentAt)->equalsWithDelta($this->scheduledTaskEntity->getProcessedAt(), 1);

    // all other newsletter types
    $newsletter->setType(NewsletterEntity::TYPE_WELCOME);
    $newsletter->setStatus('not_sent');
    $this->newslettersRepository->persist($newsletter);
    $this->newslettersRepository->flush();
    $this->newsletterTask->markNewsletterAsSent($newsletter);
    $updatedNewsletter = $this->newslettersRepository->findOneById($newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $updatedNewsletter);
    verify($updatedNewsletter->getStatus())->notEquals(NewsletterEntity::STATUS_SENT);
  }

  public function testItDoesNotRenderSubscriberShortcodeInSubjectWhenPreprocessingNewsletter() {
    $this->newsletter->setSubject('Newsletter for [subscriber:firstname] [date:dordinal]');
    $this->newslettersRepository->persist($this->newsletter);
    $newsletter = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $this->newsletter = $newsletter;

    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $this->newsletter]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $wp = new WPFunctions();
    verify($sendingQueue->getNewsletterRenderedSubject())
      ->stringContainsString(date_i18n('jS', $wp->currentTime('timestamp', true)));
  }

  public function testItKeepsSiteTitleInSubjectUnencodedInsideAngleBracketsWhenPreprocessingNewsletter() {
    $this->tester->setBlogname("O'Brien's shop");
    $this->newsletter->setSubject('Deal <<New from [site:title]>>');
    $this->newslettersRepository->persist($this->newsletter);
    $newsletter = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);

    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $newsletter]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    verify($sendingQueue->getNewsletterRenderedSubject())->equals("Deal <<New from O'Brien's shop>>");
  }

  public function testItUsesADefaultSubjectIfRenderedSubjectIsEmptyWhenPreprocessingNewsletter() {
    $this->newsletter->setSubject('  [custom_shortcode:should_render_empty]  ');
    $this->newslettersRepository->persist($this->newsletter);
    $newsletter = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $this->newsletter = $newsletter;

    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $this->newsletter]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    verify($sendingQueue->getNewsletterRenderedSubject())
      ->equals('No subject');
  }

  public function testItUsesRenderedNewsletterBodyAndSubjectFromQueueObjectWhenPreparingNewsletterForSending() {
    $newsletterEntity = $this->newslettersRepository->findOneById($this->newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);

    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => 'queue HTML body',
      'text' => 'queue TEXT body',
    ]);
    $this->sendingQueueEntity->setNewsletterRenderedSubject('queue subject');
    $this->entityManager->persist($this->sendingQueueEntity);

    $emoji = $this->make(
      Emoji::class,
      ['decodeEmojisInBody' => Expected::once(function ($params) {
        return $params;
      })]
    );
    $newsletterTask = new NewsletterTask(null, null, null, $emoji);
    $result = $newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    verify($result['subject'])->equals('queue subject');
    verify($result['body']['html'])->equals('queue HTML body');
    verify($result['body']['text'])->equals('queue TEXT body');
  }

  public function testItRendersShortcodesAndReplacesSubscriberDataInLinks() {
    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    verify($result['subject'])->stringContainsString($this->subscriber->getFirstName());
    verify($result['body']['html'])
      ->stringContainsString(Router::NAME . '&endpoint=track&action=click&data=');
    verify($result['body']['text'])
      ->stringContainsString(Router::NAME . '&endpoint=track&action=click&data=');
  }

  public function testItPreprocessesNewsletterWithQuotesInGaCampaign() {
    $this->newsletter->setGaCampaign('a"b\'c');
    $styles = ['block' => ['backgroundColor' => 'transparent']];
    $this->newsletter->setBody([
      'content' => ['type' => 'container', 'orientation' => 'vertical', 'styles' => $styles, 'blocks' => [
        ['type' => 'container', 'orientation' => 'horizontal', 'styles' => $styles, 'blocks' => [
          ['type' => 'container', 'orientation' => 'vertical', 'styles' => $styles, 'blocks' => [
            ['type' => 'text', 'text' => '<p><a href="' . home_url('/page/') . '">Internal link</a></p>'],
          ]],
        ]],
      ]],
      'globalStyles' => [],
    ]);
    $this->newslettersRepository->persist($this->newsletter);
    $this->newslettersRepository->flush();

    $newsletter = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $newsletter]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $renderedBody = $sendingQueue->getNewsletterRenderedBody();
    $this->assertIsArray($renderedBody);
    verify($renderedBody['text'])->stringContainsString('Internal link');
  }

  public function testItKeepsSubscriberValuesInSubjectAsTheyAre() {
    $this->subscriber->setFirstName("O'Brien");
    $this->sendingQueueEntity->setNewsletterRenderedSubject("Hi [subscriber:firstname] / [subscriber:cf_999999 | default:Friend's & co]");
    $this->sendingQueueEntity->setNewsletterRenderedBody(['html' => '<p>Hi</p>', 'text' => 'Hi']);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    verify($result['subject'])->equals("Hi O'Brien / Friend's & co");
  }

  /**
   * @testWith [true, "granted"]
   *           [true, "denied"]
   *           [false, "granted"]
   */
  public function testItKeepsBracketsInSubscriberNames(bool $trackingEnabled, string $consent) {
    $this->newsletterTask->trackingEnabled = $trackingEnabled;
    $this->subscriber->setFirstName('Ann [mailpoet_click_data]-abcdef [date:y]');
    $this->subscriber->setTrackingConsent($consent);
    $this->entityManager->persist(new NewsletterLinkEntity($this->newsletter, $this->sendingQueueEntity, 'https://example.com/rye', 'abcdef'));
    $this->entityManager->flush();
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Hi [subscriber:firstname]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p>Hi [subscriber:firstname]</p><p>[date:y]</p>',
      'text' => 'Hi [subscriber:firstname], [date:y]',
    ]);
    $result = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    $name = "Ann [\u{2060}mailpoet_click_data]-abcdef [\u{2060}date:y]";
    verify($result['subject'])->same("Hi $name");
    verify($result['body']['html'])->stringStartsWith("<p>Hi $name</p>");
    verify($result['body']['text'])->stringStartsWith("Hi $name, ");
  }

  public function testItKeepsBracketsInPersonalizationTagValues() {
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink('https://example.com/rye', 'Rye');
    $sendingQueue->setNewsletterRenderedBody(['html' => '<p>Hi</p>', 'text' => 'Hi <!--[acme/name]--> [Gone]([acme/gone])']);
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    try {
      $registry->register(new Personalization_Tag('Name', 'acme/name', 'Test', function (): string {
        return '[Ann]([mailpoet/date-year])';
      }));
      $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);
    } finally {
      $registry->unregister('[acme/name]');
    }
    verify($result['body']['text'])->same('Hi [Ann]([mailpoet/date-year]) [Gone]');
  }

  public function testItKeepsSubjectAndBodyWholeForAnySubscriberName() {
    $this->newsletterTask->trackingEnabled = true;
    $this->subscriber->setFirstName(Helpers::DIVIDER);
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Hello [subscriber:firstname], fresh bread');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p>Hi [subscriber:firstname]</p><p><a href="https://example.com/rye">Rye</a></p>',
      'text' => 'Hi [subscriber:firstname] [Rye](https://example.com/rye)',
    ]);
    foreach ([SubscriberEntity::TRACKING_CONSENT_GRANTED, SubscriberEntity::TRACKING_CONSENT_DENIED] as $consent) {
      $this->subscriber->setTrackingConsent($consent);
      $this->entityManager->flush();
      $result = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
      verify($result['subject'])->equals('Hello ' . Helpers::DIVIDER . ', fresh bread');
      verify($result['body']['html'])->stringStartsWith('<p>Hi ' . Helpers::DIVIDER . '</p><p><a href="');
      verify($result['body']['html'])->stringEndsWith('">Rye</a></p>');
      verify($result['body']['text'])->stringStartsWith('Hi ' . Helpers::DIVIDER . ' [Rye](');
      verify($result['body']['text'])->stringNotContainsString('<');
    }
  }

  public function testItKeepsSubjectAndBodyWholeForAnySubscriberNameWithoutTrackingConsent() {
    $this->newsletterTask->trackingEnabled = true;
    $this->subscriber->setFirstName('[link:x');
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->entityManager->flush();
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Hello [subscriber:firstname], fresh bread');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<!--[if mso]><![endif]--><p>Hi [subscriber:firstname]</p><!--[if mso]><br><![endif]--><p><a href="https://example.com/rye">Rye</a></p>',
      'text' => 'Hi [subscriber:firstname] [Rye](https://example.com/rye)',
    ]);
    $result = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    verify($result['subject'])->equals("Hello [\u{2060}link:x, fresh bread");
    verify($result['body']['html'])->equals("<!--[if mso]><![endif]--><p>Hi [\u{2060}link:x</p><!--[if mso]><br><![endif]--><p><a href=\"https://example.com/rye\">Rye</a></p>");
    verify($result['body']['text'])->equals("Hi [\u{2060}link:x [Rye](https://example.com/rye)");
  }

  public function testItKeepsShortcodeValuesInTextBodyAsTheyAre() {
    $this->newsletter->setSubject("Don't & miss");
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Hi');
    $this->sendingQueueEntity->setNewsletterRenderedBody(['html' => '<p>[newsletter:subject]</p>', 'text' => '[newsletter:subject]']);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    verify($result['body']['html'])->equals('<p>Don&#039;t &amp; miss</p>');
    verify($result['body']['text'])->equals("Don't & miss");
  }

  public function testItLeavesLinkEmptyInTemplateWhenTheReplacedUrlIsInvalid(): void {
    foreach ([false, true] as $trackingEnabled) {
      $this->newsletterTask->trackingEnabled = $trackingEnabled;
      $html = $this->prepareTemplatedHtmlWithSubjectLink('javascript:void(0)');
      verify($html)->stringContainsString('Subject link');
      verify($html)->stringNotContainsString('href="javascript:');
    }
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->entityManager->flush();
    $html = $this->prepareTemplatedHtmlWithSubjectLink('javascript:void(0)');
    verify($html)->stringContainsString('Subject link');
    verify($html)->stringNotContainsString('href="javascript:');
  }

  public function testItLeavesLinkEmptyInTemplateWhenTheResolvedUrlIsInvalid(): void {
    $this->newsletterTask->trackingEnabled = false;
    $html = $this->prepareTemplatedHtmlWithSubjectLink('javascript', '[newsletter:subject]:void(0)');
    verify($html)->stringContainsString('Subject link');
    verify($html)->stringNotContainsString('javascript:');
  }

  public function testItKeepsShortcodeValuesInUntrackedTextLinksAsTheyAre(): void {
    $this->newsletterTask->trackingEnabled = true;
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->entityManager->flush();
    [$newsletter, $queue] = $this->createNewsletterWithSubjectLink("Don't miss", 'https://example.com/?s=[newsletter:subject]');
    $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $queue);
    verify($result['body']['text'])->stringContainsString("?s=Don't miss");
  }

  public function testItKeepsShortcodeValuesInUntrackedTextLinksAsTheyAreInTemplate(): void {
    $this->newsletterTask->trackingEnabled = true;
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->entityManager->flush();
    [$newsletter, $queue] = $this->createNewsletterWithSubjectLink("Don't miss", 'https://example.com/?s=[newsletter:subject]');
    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $queue);
    $text = strtr($templatedNewsletter['newsletter']['body']['text'], $templatedNewsletter['substitutions']['text']);
    verify($text)->stringContainsString("?s=Don't miss");
  }

  private function prepareTemplatedHtmlWithSubjectLink(string $subject, string $href = '[newsletter:subject]'): string {
    [$newsletter, $queue] = $this->createNewsletterWithSubjectLink($subject, $href);
    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $queue);
    return strtr($templatedNewsletter['newsletter']['body']['html'], $templatedNewsletter['substitutions']['html']);
  }

  /**
   * @return array{NewsletterEntity, SendingQueueEntity}
   */
  private function createNewsletterWithSubjectLink(string $subject, string $href): array {
    $newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject($subject)
      ->create();
    $styles = ['block' => ['backgroundColor' => 'transparent']];
    $newsletter->setBody([
      'content' => ['type' => 'container', 'orientation' => 'vertical', 'styles' => $styles, 'blocks' => [
        ['type' => 'container', 'orientation' => 'horizontal', 'styles' => $styles, 'blocks' => [
          ['type' => 'container', 'orientation' => 'vertical', 'styles' => $styles, 'blocks' => [
            ['type' => 'text', 'text' => '<p><a href="' . $href . '">Subject link</a></p>'],
          ]],
        ]],
      ]],
      'globalStyles' => [],
    ]);
    $this->newslettersRepository->flush();
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $queue = (new SendingQueueFactory())->create($task, $newsletter);

    $newsletter = $this->newsletterTask->preProcessNewsletter($newsletter, $task);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    return [$newsletter, $queue];
  }

  public function testItCanPrepareNewsletterTemplateWithPlaceholderMap(): void {
    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);

    $fullNewsletter = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];
    $reconstructed = [
      'id' => $template['id'],
      'subject' => strtr($template['subject'], $substitutions['subject']),
      'body' => [
        'html' => strtr($template['body']['html'], $substitutions['html']),
        'text' => strtr($template['body']['text'], $substitutions['text']),
      ],
    ];

    verify($template['subject'])->stringContainsString('{{mailpoet_mss_');
    verify($template['body']['html'])->stringContainsString('{{mailpoet_mss_');
    verify($template['body']['text'])->stringContainsString('{{mailpoet_mss_');
    $substitutionValues = implode("\n", array_merge($substitutions['subject'], $substitutions['html'], $substitutions['text']));
    verify($substitutionValues)->stringContainsString('&endpoint=track');
    verify($reconstructed)->equals($fullNewsletter);
  }

  public function testItScopesTemplatedSubstitutionsForHtmlAndTextValues(): void {
    $homepageUrl = home_url();
    $homepageLink = sprintf(
      '<a target="_blank" href="%s">%s</a>',
      esc_url($homepageUrl),
      esc_html(get_bloginfo('name'))
    );

    $this->sendingQueueEntity->setNewsletterRenderedSubject('Visit [site:homepage_link]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p>Visit [site:homepage_link]</p>',
      'text' => 'Visit [site:homepage_link]',
    ]);
    $this->sendingQueuesRepository->flush();

    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];

    $this->assertStringContainsString('<p>Visit {{mailpoet_mss_', $template['body']['html']);
    $this->assertStringContainsString('Visit {{mailpoet_mss_', $template['body']['text']);
    $this->assertSame(
      '<p>Visit ' . $homepageLink . '</p>',
      strtr($template['body']['html'], $substitutions['html'])
    );
    $this->assertSame(
      'Visit ' . @Html2Text::convert($homepageLink),
      strtr($template['body']['text'], $substitutions['text'])
    );
    $this->assertSame(
      'Visit ' . @Html2Text::convert($homepageLink),
      strtr($template['subject'], $substitutions['subject'])
    );
  }

  public function testItResolvesContentDependentShortcodesInAllTemplatedParts(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_title' => 'Templated shortcode title',
      'post_status' => 'publish',
    ]);

    // The post title shortcode resolves by scanning the content for data-post-id,
    // which exists only in the HTML part. The subject and text parts must borrow
    // the HTML as content source to match the rendered sending path.
    $this->sendingQueueEntity->setNewsletterRenderedSubject('News: [newsletter:post_title]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p data-post-id="' . $postId . '">Read [newsletter:post_title]</p>',
      'text' => 'Read [newsletter:post_title]',
    ]);
    $this->sendingQueuesRepository->flush();

    $fullNewsletter = $this->newsletterTask->prepareNewsletterForSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];
    $reconstructed = [
      'id' => $template['id'],
      'subject' => strtr($template['subject'], $substitutions['subject']),
      'body' => [
        'html' => strtr($template['body']['html'], $substitutions['html']),
        'text' => strtr($template['body']['text'], $substitutions['text']),
      ],
    ];

    verify($reconstructed)->equals($fullNewsletter);
    $this->assertSame('Read Templated shortcode title', $reconstructed['body']['text']);
  }

  public function testItEncodesShortcodeValuesInsideAttributesInTemplatedBatch(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_title' => 'Spring sale" data-extra="yes',
      'post_status' => 'publish',
    ]);

    // The same shortcode lands once inside an attribute and once as text. The rendered path
    // encodes only the attribute occurrence, so the templated path needs two placeholders.
    $this->sendingQueueEntity->setNewsletterRenderedSubject('News: [newsletter:post_title]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p data-post-id="' . $postId . '"><img alt="[newsletter:post_title]" />Read [newsletter:post_title]</p>',
      'text' => 'Read [newsletter:post_title]',
    ]);
    $this->sendingQueuesRepository->flush();

    $fullNewsletter = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];
    $this->assertCount(2, $substitutions['html']);
    $reconstructedHtml = strtr($template['body']['html'], $substitutions['html']);
    $this->assertSame($fullNewsletter['body']['html'], $reconstructedHtml);
    $this->assertStringContainsString('<img alt="Spring sale&quot; data-extra=&quot;yes" />Read Spring sale" data-extra="yes</p>', $reconstructedHtml);
    $this->assertSame($fullNewsletter['subject'], strtr($template['subject'], $substitutions['subject']));
    $this->assertSame($fullNewsletter['body']['text'], strtr($template['body']['text'], $substitutions['text']));
  }

  public function testItSendsNoUnusedHtmlSubstitutionForShortcodesOutsideBodyTextInTemplatedBatch(): void {
    // The sending service rejects a batch with a substitution that its template does not use.
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Newsletter');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<img alt="[subscriber:firstname | default:there]" />'
        . '<a href="[link:subscription_unsubscribe_url]">Unsubscribe</a>'
        . '<a href="javascript:[subscriber:lastname | default:x]">Removed</a>',
      'text' => 'Newsletter',
    ]);
    $this->sendingQueuesRepository->flush();

    $templatedNewsletter = $newsletterTask->prepareNewsletterForTemplatedSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);

    $html = $templatedNewsletter['newsletter']['body']['html'];
    $substitutions = $templatedNewsletter['substitutions']['html'];
    $this->assertCount(2, $substitutions);
    foreach (array_keys($substitutions) as $placeholder) {
      $this->assertStringContainsString($placeholder, $html);
    }
    $fullNewsletter = $newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    $this->assertSame($fullNewsletter['body']['html'], strtr($html, $substitutions));
  }

  public function testItDeduplicatesRepeatedTrackedLinksIntoSingleHtmlPlaceholder(): void {
    $this->newsletterTask->trackingEnabled = true;
    $repeatedLink = Links::DATA_TAG_CLICK . '-abcdef123456';
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Newsletter');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p><a href="' . $repeatedLink . '">Manage</a> and <a href="' . $repeatedLink . '">Manage subscription</a></p>',
      'text' => 'Manage subscription',
    ]);
    $this->sendingQueuesRepository->flush();

    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];

    // Every html substitution must exist in the html template, otherwise the MSS server rejects the batch.
    foreach (array_keys($substitutions['html']) as $placeholder) {
      $this->assertStringContainsString($placeholder, $template['body']['html']);
    }

    // The repeated link collapses to a single placeholder used for both occurrences.
    $this->assertCount(1, $substitutions['html']);
    $placeholder = (string)array_key_first($substitutions['html']);
    $this->assertSame(2, substr_count($template['body']['html'], $placeholder));
  }

  public function testItGivesNonConsentingSubscriberUntrackedLinksInTemplatedBatch(): void {
    $this->newsletterTask->trackingEnabled = true;
    $link = new NewsletterLinkEntity($this->newsletter, $this->sendingQueueEntity, 'http://example.com/visit', 'abcdef123456');
    $this->entityManager->persist($link);
    $hashedLink = Links::DATA_TAG_CLICK . '-' . $link->getHash();
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Newsletter');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<img src="' . Links::DATA_TAG_OPEN . '" alt="" /><p><a href="' . $hashedLink . '">Visit</a></p>',
      'text' => '[Visit](' . $hashedLink . ')',
    ]);
    $this->sendingQueuesRepository->flush();

    $consenting = $this->subscriber;
    $consenting->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $nonConsenting = (new SubscriberFactory())->create();
    $nonConsenting->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $this->entityManager->flush();

    $namespace = PlaceholderCollector::generateNamespace();
    $templatedForConsenting = $this->newsletterTask->prepareNewsletterForTemplatedSending($this->newsletter, $consenting, $this->sendingQueueEntity, $namespace);
    $templatedForNonConsenting = $this->newsletterTask->prepareNewsletterForTemplatedSending($this->newsletter, $nonConsenting, $this->sendingQueueEntity, $namespace);

    // Consent handling must not break the shared-template invariant.
    $this->assertSame($templatedForConsenting['newsletter'], $templatedForNonConsenting['newsletter']);

    $consentingValues = implode(' ', $templatedForConsenting['substitutions']['html']);
    $this->assertStringContainsString('action=open', $consentingValues);
    $this->assertStringContainsString('action=click', $consentingValues);

    // CNIL/Garante: no reading operation may happen for the non-consenting subscriber, so the
    // pixel is inert and the links point straight at their destination instead of through us.
    $nonConsentingValues = $templatedForNonConsenting['substitutions'];
    $this->assertStringNotContainsString('endpoint=track', implode(' ', $nonConsentingValues['html']) . implode(' ', $nonConsentingValues['text']));
    $this->assertContains(OpenTracking::UNTRACKED_PIXEL_SRC, $nonConsentingValues['html']);
    $this->assertContains('http://example.com/visit', $nonConsentingValues['html']);
    $this->assertContains('http://example.com/visit', $nonConsentingValues['text']);

    // Apart from the pixel, which the rendered path removes altogether, the recipient gets the same email.
    $rendered = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $nonConsenting, $this->sendingQueueEntity);
    $reconstructedHtml = strtr($templatedForNonConsenting['newsletter']['body']['html'], $nonConsentingValues['html']);
    $this->assertSame($rendered['body']['html'], str_replace('<img src="' . OpenTracking::UNTRACKED_PIXEL_SRC . '" alt="" />', '', $reconstructedHtml));
    $this->assertSame($rendered['body']['text'], strtr($templatedForNonConsenting['newsletter']['body']['text'], $nonConsentingValues['text']));
  }

  public function testItEncodesShortcodeValuesInUntrackedLinksForAnAttribute(): void {
    $this->newsletterTask->trackingEnabled = true;
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_DENIED);
    $postId = WPFunctions::get()->wpInsertPost(['post_title' => 'Spring "sale"', 'post_status' => 'publish']);
    $link = new NewsletterLinkEntity($this->newsletter, $this->sendingQueueEntity, 'https://example.com/?s=[newsletter:post_title]', 'abcdef123456');
    $this->entityManager->persist($link);
    $hashedLink = Links::DATA_TAG_CLICK . '-' . $link->getHash();
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Newsletter');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p data-post-id="' . $postId . '"><a href="' . $hashedLink . '">Read</a></p>',
      'text' => '[Read](' . $hashedLink . ')',
    ]);
    $this->entityManager->flush();

    $rendered = $this->newsletterTask->prepareNewsletterForSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    verify($rendered['body']['html'])->equals('<p data-post-id="' . $postId . '"><a href="https://example.com/?s=Spring &quot;sale&quot;">Read</a></p>');
    verify($rendered['body']['text'])->equals('[Read](https://example.com/?s=Spring "sale")');

    $templated = $this->newsletterTask->prepareNewsletterForTemplatedSending($this->newsletter, $this->subscriber, $this->sendingQueueEntity);
    verify(strtr($templated['newsletter']['body']['html'], $templated['substitutions']['html']))->equals($rendered['body']['html']);
    verify(strtr($templated['newsletter']['body']['text'], $templated['substitutions']['text']))->equals($rendered['body']['text']);
  }

  public function testItResolvesTagLinksForSubscriberWithoutConsentInTemplatedBatch(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $consenting = (new SubscriberFactory())->create();
    $consenting->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[mailpoet/subscription-unsubscribe-url]',
      'Unsubscribe'
    );

    $namespace = PlaceholderCollector::generateNamespace();
    $templated = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue, $namespace);
    $templatedForConsenting = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $consenting, $sendingQueue, $namespace);
    $rendered = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    $this->assertSame($templatedForConsenting['newsletter'], $templated['newsletter']);
    foreach (['html', 'text'] as $part) {
      $this->assertStringContainsString('{{mailpoet_mss_', $templated['newsletter']['body'][$part]);
      $reconstructed = strtr($templated['newsletter']['body'][$part], $templated['substitutions'][$part]);
      $this->assertSame($rendered['body'][$part], $reconstructed);
      $this->assertStringContainsString('action=confirm_unsubscribe', $reconstructed);
      $this->assertStringNotContainsString('endpoint=track', $reconstructed);
    }
  }

  public function testItResolvesTagsEmbeddedInLinksForSubscriberWithoutConsentInTemplatedBatch(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      'https://example.com/profile?email=[mailpoet/subscriber-email]',
      'Profile'
    );

    $templated = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue);
    $rendered = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    $reconstructedHtml = strtr($templated['newsletter']['body']['html'], $templated['substitutions']['html']);
    $this->assertStringContainsString('https://example.com/profile?email=' . $this->subscriber->getEmail(), $reconstructedHtml);
    $this->assertStringNotContainsString('[mailpoet/subscriber-email]', $reconstructedHtml);
    $this->assertSame($rendered['body']['html'], $reconstructedHtml);
    $reconstructedText = strtr($templated['newsletter']['body']['text'], $templated['substitutions']['text']);
    $this->assertStringNotContainsString('[mailpoet/subscriber-email]', $reconstructedText);
    $this->assertSame($rendered['body']['text'], $reconstructedText);
  }

  public function testItEscapesAnUntrackedLinkWithAReplacedTagLikeTheRenderedPathInTemplatedBatch(): void {
    $this->subscriber->setFirstName('Anna "AJ" Lee');
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      'https://example.com/profile?name=[mailpoet/subscriber-firstname]',
      'Profile'
    );

    $templated = $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue);
    $rendered = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    // The rendered path writes the resolved href through esc_url(): spaces encoded, quotes dropped.
    $reconstructedHtml = strtr($templated['newsletter']['body']['html'], $templated['substitutions']['html']);
    $this->assertStringContainsString('href="https://example.com/profile?name=Anna%20AJ%20Lee"', $reconstructedHtml);
    $this->assertSame($rendered['body']['html'], $reconstructedHtml);
    // The text part is not escaped on either path; the raw name lands in the markdown target.
    $reconstructedText = strtr($templated['newsletter']['body']['text'], $templated['substitutions']['text']);
    $this->assertSame('[Profile](https://example.com/profile?name=' . $this->subscriber->getFirstName() . ')', $reconstructedText);
    $this->assertSame($rendered['body']['text'], $reconstructedText);
  }

  public function testItKeepsTemplateIdenticalWhenATagLinkResolvesForOnlySomeSubscribersInTemplatedBatch(): void {
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink('[acme/maybe-url]', 'Go');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="[acme/maybe-url]">Go</a>',
      'text' => '[Go]([acme/maybe-url])',
    ]);
    $this->sendingQueuesRepository->flush();
    $other = (new SubscriberFactory())->create();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $registry->register(new Personalization_Tag('Maybe URL', 'acme/maybe-url', 'Test', function (array $context) use ($other): string {
      return $context['recipient_email'] === $other->getEmail() ? '' : 'https://example.com/go';
    }));

    try {
      $namespace = PlaceholderCollector::generateNamespace();
      $resolved = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue, $namespace);
      $unresolved = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $other, $sendingQueue, $namespace);
    } finally {
      $registry->unregister('[acme/maybe-url]');
    }

    $this->assertSame($resolved['newsletter'], $unresolved['newsletter']);
    $this->assertContains('https://example.com/go', $resolved['substitutions']['text']);
    $this->assertContains('', $unresolved['substitutions']['text']);
    $this->assertStringContainsString('[Go]()', strtr($unresolved['newsletter']['body']['text'], $unresolved['substitutions']['text']));
  }

  public function testItPausesSendingWhenTrackedOrderReviewUrlLinkCannotBeResolvedInTemplatedBatch(): void {
    [$newsletter, $scheduledTask, $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[woocommerce/order-review-url]',
      'Leave a review'
    );

    try {
      $this->newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue);
      $this->fail('Expected order review URL resolution to stop sending.');
    } catch (NewsletterProcessingException $exception) {
      $this->assertSame('Cannot send the email because WooCommerce cannot generate an order review link for this order.', $exception->getMessage());
    }

    $this->entityManager->refresh($scheduledTask);
    $this->assertSame(ScheduledTaskEntity::STATUS_PAUSED, $scheduledTask->getStatus());
  }

  public function testItResolvesTagLinksWhenTrackingIsDisabledInTemplatedBatch(): void {
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[mailpoet/subscription-unsubscribe-url]',
      'Unsubscribe'
    );
    // Without tracking the normalized token stays in the body instead of a hash
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="[mailpoet/subscription-unsubscribe-url]">Unsubscribe</a>',
      'text' => '[Unsubscribe]([mailpoet/subscription-unsubscribe-url])',
    ]);
    $this->sendingQueuesRepository->flush();

    $templated = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue);
    $rendered = $newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    foreach (['html', 'text'] as $part) {
      $this->assertStringContainsString('{{mailpoet_mss_', $templated['newsletter']['body'][$part]);
      $this->assertStringNotContainsString('[mailpoet/subscription-unsubscribe-url]', $templated['newsletter']['body'][$part]);
      $reconstructed = strtr($templated['newsletter']['body'][$part], $templated['substitutions'][$part]);
      $this->assertSame($rendered['body'][$part], $reconstructed);
      $this->assertStringContainsString('action=confirm_unsubscribe', $reconstructed);
    }
  }

  public function testItResolvesTagsEmbeddedInLinksInTextBodyWhenTrackingIsDisabledInTemplatedBatch(): void {
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    // Both recipients need a first name: an empty tag value stays literal on the rendered path by design
    $this->subscriber->setFirstName('Anna');
    $this->entityManager->flush();
    $other = (new SubscriberFactory())->withFirstName('Ben')->create();
    // A legacy shortcode next to the tag: it is already a placeholder when the tag is resolved
    $url = 'https://example.com/profile?e=[subscriber:email]&n=[mailpoet/subscriber-firstname]';
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink($url, 'Profile');
    // Without tracking the link stays in the body instead of a hash
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="' . $url . '">Profile</a>',
      'text' => '[Profile](' . $url . ')',
    ]);
    $this->sendingQueuesRepository->flush();

    $namespace = PlaceholderCollector::generateNamespace();
    $templated = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue, $namespace);
    $templatedForOther = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $other, $sendingQueue, $namespace);
    $rendered = $newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    $this->assertSame($templatedForOther['newsletter'], $templated['newsletter']);
    // Every text placeholder sits in the template itself: the sending service substitutes once
    foreach (array_keys($templated['substitutions']['text']) as $placeholder) {
      $this->assertStringContainsString($placeholder, $templated['newsletter']['body']['text']);
    }
    $reconstructedText = strtr($templated['newsletter']['body']['text'], $templated['substitutions']['text']);
    $this->assertSame('[Profile](https://example.com/profile?e=' . $this->subscriber->getEmail() . '&n=Anna)', $reconstructedText);
    $this->assertSame($rendered['body']['text'], $reconstructedText);
  }

  public function testItKeepsTemplateIdenticalWhenAnEmbeddedTagIsEmptyForOnlySomeSubscribersInTemplatedBatch(): void {
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    $this->subscriber->setFirstName('Anna');
    $this->entityManager->flush();
    $other = (new SubscriberFactory())->withFirstName('')->create();
    $url = 'https://example.com/profile?n=[mailpoet/subscriber-firstname]';
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink($url, 'Profile');
    // Without tracking the link stays in the body instead of a hash
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="' . $url . '">Profile</a>',
      'text' => '[Profile](' . $url . ')',
    ]);
    $this->sendingQueuesRepository->flush();

    $namespace = PlaceholderCollector::generateNamespace();
    $named = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $this->subscriber, $sendingQueue, $namespace);
    $unnamed = $newsletterTask->prepareNewsletterForTemplatedSending($newsletter, $other, $sendingQueue, $namespace);

    // The empty value travels in the substitution map, so the template is the same for both recipients
    $this->assertSame($named['newsletter'], $unnamed['newsletter']);
    $this->assertStringNotContainsString('[mailpoet/subscriber-firstname]', $named['newsletter']['body']['text']);
    $this->assertSame('[Profile](https://example.com/profile?n=Anna)', strtr($named['newsletter']['body']['text'], $named['substitutions']['text']));
    $this->assertSame('[Profile](https://example.com/profile?n=)', strtr($unnamed['newsletter']['body']['text'], $unnamed['substitutions']['text']));
    $this->assertStringContainsString('profile?n=Anna', strtr($named['newsletter']['body']['html'], $named['substitutions']['html']));
    $this->assertStringContainsString('profile?n="', strtr($unnamed['newsletter']['body']['html'], $unnamed['substitutions']['html']));
  }

  public function testItDoesNotReplaceUserAuthoredTextThatLooksLikeOldPlaceholders(): void {
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Literal {{mailpoet_mss_1}} for [subscriber:firstname]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p>Literal {{mailpoet_mss_1}} for [subscriber:firstname]</p>',
      'text' => 'Literal {{mailpoet_mss_1}} for [subscriber:firstname]',
    ]);
    $this->sendingQueuesRepository->flush();

    $templatedNewsletter = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    $template = $templatedNewsletter['newsletter'];
    $substitutions = $templatedNewsletter['substitutions'];

    $this->assertSame(
      'Literal {{mailpoet_mss_1}} for ' . $this->subscriber->getFirstName(),
      strtr($template['subject'], $substitutions['subject'])
    );
    $this->assertSame(
      '<p>Literal {{mailpoet_mss_1}} for ' . $this->subscriber->getFirstName() . '</p>',
      strtr($template['body']['html'], $substitutions['html'])
    );
    $this->assertSame(
      'Literal {{mailpoet_mss_1}} for ' . $this->subscriber->getFirstName(),
      strtr($template['body']['text'], $substitutions['text'])
    );
  }

  public function testItGeneratesIdenticalTemplateWhenTagsResolveToTheSameValueForSomeSubscribers(): void {
    $this->sendingQueueEntity->setNewsletterRenderedSubject('Hi [subscriber:firstname] [subscriber:lastname]');
    $this->sendingQueueEntity->setNewsletterRenderedBody([
      'html' => '<p>Hi [subscriber:firstname] [subscriber:lastname],</p>',
      'text' => 'Hi [subscriber:firstname] [subscriber:lastname],',
    ]);
    $this->sendingQueuesRepository->flush();

    $withFirstName = (new SubscriberFactory())->withFirstName('Rosta')->withLastName('')->create();
    $withoutName = (new SubscriberFactory())->withFirstName('')->withLastName('')->create();

    // The batch generates one template shared by every subscriber, so the same
    // namespace is passed to each subscriber's preparation (see SendingQueue).
    $namespace = PlaceholderCollector::generateNamespace();
    $templatedForFirst = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $withFirstName,
      $this->sendingQueueEntity,
      $namespace
    );
    $templatedForNone = $this->newsletterTask->prepareNewsletterForTemplatedSending(
      $this->newsletter,
      $withoutName,
      $this->sendingQueueEntity,
      $namespace
    );

    // firstname and lastname both resolve to an empty string for the second
    // subscriber, but must stay separate placeholders, otherwise the templates
    // diverge and SendingQueue throws "different templates for subscribers".
    $this->assertSame($templatedForFirst['newsletter'], $templatedForNone['newsletter']);

    preg_match_all('/\{\{mailpoet_mss_[^}]+\}\}/', $templatedForFirst['newsletter']['body']['html'], $matches);
    $this->assertCount(2, array_unique($matches[0]));

    $this->assertSame(
      '<p>Hi Rosta ,</p>',
      strtr($templatedForFirst['newsletter']['body']['html'], $templatedForFirst['substitutions']['html'])
    );
    $this->assertSame(
      '<p>Hi  ,</p>',
      strtr($templatedForNone['newsletter']['body']['html'], $templatedForNone['substitutions']['html'])
    );
  }

  public function testItAppliesDeprecatedAutomationPersonalizationFiltersForBlockEmails(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Automation email',
      'post_content' => '<!-- wp:paragraph --><p>Automation email</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $sendingQueue = (new SendingQueueFactory())->create($scheduledTask, $newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Subject');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hello</p>',
      'text' => 'Hello',
    ]);
    $this->sendingQueuesRepository->persist($sendingQueue);
    $this->sendingQueuesRepository->flush();

    $htmlFilter = function(string $html, array $context): string {
      return $html . '<p>Legacy HTML for ' . $context['recipient_email'] . '</p>';
    };
    $textFilter = function(string $text, array $context): string {
      return $text . "\nLegacy text for " . $context['recipient_email'];
    };
    $deprecatedHooks = [];
    $wp = Stub::make(new WPFunctions, [
      'deprecatedHook' => Expected::exactly(2, function($hookName, $version, $replacement, $message) use (&$deprecatedHooks) {
        $deprecatedHooks[] = [$hookName, $version, $replacement, $message];
      }),
    ]);
    $newsletterTask = new NewsletterTask($wp);

    try {
      add_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0, 2);
      add_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0, 2);

      $result = $newsletterTask->prepareNewsletterForSending(
        $newsletter,
        $this->subscriber,
        $sendingQueue
      );
    } finally {
      remove_filter('mailpoet_automation_email_personalize_html_after', $htmlFilter, 0);
      remove_filter('mailpoet_automation_email_personalize_text_after', $textFilter, 0);
    }

    $this->assertSame(
      '<p>Hello</p><p>Legacy HTML for ' . $this->subscriber->getEmail() . '</p>',
      $result['body']['html']
    );
    $this->assertSame("Hello\nLegacy text for " . $this->subscriber->getEmail(), $result['body']['text']);
    $deprecationMessage = 'This filter is deprecated and will be removed in a future MailPoet release. '
      . 'Migrate custom personalization to email editor personalization tags. '
      . 'Use mailpoet_automation_email_personalization_context if you need to extend the personalization context.';
    $this->assertSame([
      [
        'mailpoet_automation_email_personalize_html_after',
        '5.40.0',
        '',
        $deprecationMessage,
      ],
      [
        'mailpoet_automation_email_personalize_text_after',
        '5.40.0',
        '',
        $deprecationMessage,
      ],
    ], $deprecatedHooks);
  }

  public function testItDoesNotReplaceSubscriberDataInLinksWhenTrackingIsNotEnabled() {
    $newsletterTask = $this->newsletterTask;
    $newsletterTask->trackingEnabled = false;
    $newsletterEntity = $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    verify($result['body']['html'])
      ->stringNotContainsString(Router::NAME . '&endpoint=track&action=click&data=');
    verify($result['body']['text'])
      ->stringNotContainsString(Router::NAME . '&endpoint=track&action=click&data=');
  }

  public function testItRemovesOpenTrackingPixelForSubscriberWithoutConsent() {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    // The pixel must not ship: neither the placeholder data tag, a
    // stripped-to-empty-src <img>, nor a resolved open-tracking URL (which
    // is what the client would actually request on open) may remain.
    $this->assertStringNotContainsString(Links::DATA_TAG_OPEN, $result['body']['html']);
    $this->assertStringNotContainsString('<img alt="" class="" src=""', $result['body']['html']);
    $this->assertStringNotContainsString('endpoint=track&action=open', $result['body']['html']);
  }

  public function testItDoesNotRewriteClickLinksForSubscriberWithoutConsent() {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    // No tracked click URL may ship: following one tells our server they
    // clicked, whether or not we record it.
    $this->assertStringNotContainsString('endpoint=track&action=click', $result['body']['html']);
    $this->assertStringNotContainsString('endpoint=track&action=click', $result['body']['text']);
    // And no placeholder may leak into the delivered email either.
    $this->assertStringNotContainsString(Links::DATA_TAG_CLICK, $result['body']['html']);
  }

  public function testItStillDeliversWorkingLinksToSubscriberWithoutConsent() {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    // Untracking must not break the email: the real destination still ships,
    // and link shortcodes (unsubscribe, manage subscription) are still
    // resolved to real URLs rather than left as raw shortcode text.
    $this->assertStringContainsString('http://example.com', $result['body']['html']);
    $this->assertStringNotContainsString('[link:', $result['body']['html']);
    $this->assertStringNotContainsString('[link:', $result['body']['text']);
  }

  public function testItResolvesLinkShortcodesWithArgumentsForSubscriberWithoutConsent() {
    // Link shortcodes may carry an argument ([link:action | name:value]); the
    // stored link keeps the whole thing, so untracking has to resolve it rather
    // than shipping the raw shortcode as an href.
    $shortcode = '[link:mailpoet_test_custom_url | token:abc123]';
    $resolvedUrl = 'http://example.com/resolved-custom-url';
    $receivedArguments = null;
    $wp = new WPFunctions();
    $wp->addFilter(
      'mailpoet_newsletter_shortcode_link',
      function ($url, $newsletter, $subscriber, $queue, $arguments) use ($resolvedUrl, &$receivedArguments) {
        $receivedArguments = $arguments;
        return $resolvedUrl;
      },
      10,
      6
    );

    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject('Parameterised link shortcode')
      ->withBody($this->bodyWithLink('<a href="' . $shortcode . '">Custom link</a>'))
      ->create();
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $queue = (new SendingQueueFactory())->create($task, $newsletter);

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($newsletter, $task);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $queue
    );

    $wp->removeAllFilters('mailpoet_newsletter_shortcode_link');

    $this->assertStringNotContainsString('[link:', $result['body']['html']);
    $this->assertStringContainsString($resolvedUrl, $result['body']['html']);
    // The argument has to survive too. Passing only the inner text of the
    // shortcode resolves the action but silently loses the arguments, which
    // would still satisfy the two assertions above.
    $this->assertSame(['token' => 'abc123'], $receivedArguments);
  }

  /**
   * @return array<string, mixed>
   */
  private function bodyWithLink(string $html): array {
    return [
      'content' => [
        'type' => 'container',
        'orientation' => 'vertical',
        'styles' => ['block' => []],
        'blocks' => [
          [
            'type' => 'container',
            'orientation' => 'horizontal',
            'styles' => ['block' => []],
            'blocks' => [
              [
                'type' => 'container',
                'orientation' => 'vertical',
                'styles' => ['block' => []],
                'blocks' => [
                  [
                    'type' => 'text',
                    'text' => $html,
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];
  }

  public function testItResolvesUrlEmbeddedShortcodesForSubscriberWithoutConsent() {
    // A link URL may itself contain a personalisation shortcode. The tracked
    // path resolves those at click time in Clicks::processUrl(); the untracked
    // path has to do it at send time or the recipient gets a literal
    // placeholder in the address (STOMAIL-8340).
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $result = $this->prepareWithBody(
      '<a href="http://example.com/?email=[subscriber:email]">Personalised link</a>'
    );

    $this->assertStringNotContainsString('[subscriber:email]', $result['body']['html']);
    $this->assertStringContainsString(
      'http://example.com/?email=' . $this->subscriber->getEmail(),
      $result['body']['html']
    );
  }

  public function testItResolvesUppercaseLinkShortcodesForSubscriberWithoutConsent() {
    // The extractor that stores these is case-insensitive (Shortcodes::extract),
    // so an uppercased shortcode reaches the untracked path too.
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();

    $result = $this->prepareWithBody(
      '<a href="[LINK:subscription_unsubscribe_url]">Unsubscribe</a>'
    );

    $this->assertStringNotContainsString('[LINK:', $result['body']['html']);
    $this->assertStringContainsString('action=confirm_unsubscribe', $result['body']['html']);
  }

  private function prepareWithBody(string $linkHtml): array {
    $newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject('Untracking shortcodes in URLs')
      ->withBody($this->bodyWithLink($linkHtml))
      ->create();
    $task = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $queue = (new SendingQueueFactory())->create($task, $newsletter);

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($newsletter, $task);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);

    return $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $queue
    );
  }

  public function testItKeepsOpenTrackingPixelForConsentingSubscriber() {
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $this->entityManager->flush();

    $newsletterEntity = $this->newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );

    // Placeholder is gone because it was replaced with a real tracked URL.
    $this->assertStringNotContainsString(Links::DATA_TAG_OPEN, $result['body']['html']);
    $this->assertStringContainsString('endpoint=track&action=open', $result['body']['html']);
  }

  public function testItPausesSendingWhenOrderReviewUrlCannotBeResolved(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Order review email',
      'post_content' => '<!-- wp:button {"url":"[woocommerce/order-review-url]"} --><div class="wp-block-button"><a href="[woocommerce/order-review-url]">Leave a review</a></div><!-- /wp:button -->',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $sendingQueue = (new SendingQueueFactory())->create($scheduledTask, $newsletter);
    $sendingQueue->setCountTotal(1);
    $sendingQueue->setNewsletterRenderedSubject('Subject');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a data-link-href="[woocommerce/order-review-url]">Leave a review</a>',
      'text' => '[Leave a review]([woocommerce/order-review-url])',
    ]);
    $this->sendingQueuesRepository->persist($sendingQueue);
    $this->sendingQueuesRepository->flush();

    try {
      $this->newsletterTask->prepareNewsletterForSending(
        $newsletter,
        $this->subscriber,
        $sendingQueue
      );
      $this->fail('Expected order review URL resolution to stop sending.');
    } catch (NewsletterProcessingException $exception) {
      $this->assertSame('Cannot send the email because WooCommerce cannot generate an order review link for this order.', $exception->getMessage());
    }

    $this->entityManager->refresh($scheduledTask);
    $this->assertSame(ScheduledTaskEntity::STATUS_PAUSED, $scheduledTask->getStatus());
  }

  public function testItPausesSendingWhenTrackedOrderReviewUrlLinkCannotBeResolved(): void {
    [$newsletter, $scheduledTask, $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[woocommerce/order-review-url]',
      'Leave a review'
    );

    try {
      $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);
      $this->fail('Expected order review URL resolution to stop sending.');
    } catch (NewsletterProcessingException $exception) {
      $this->assertSame('Cannot send the email because WooCommerce cannot generate an order review link for this order.', $exception->getMessage());
    }

    $this->entityManager->refresh($scheduledTask);
    $this->assertSame(ScheduledTaskEntity::STATUS_PAUSED, $scheduledTask->getStatus());
  }

  public function testItKeepsTagLinksTrackedForConsentingSubscriber(): void {
    $this->subscriber->setTrackingConsent(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[mailpoet/subscription-unsubscribe-url]',
      'Unsubscribe'
    );

    $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    $this->assertStringContainsString('endpoint=track&action=click', $result['body']['html']);
    $this->assertStringContainsString('endpoint=track&action=click', $result['body']['text']);
    $this->assertStringNotContainsString('[mailpoet/subscription-unsubscribe-url]', $result['body']['html']);
  }

  public function testItResolvesTagLinksForSubscriberWithoutConsent(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[mailpoet/subscription-unsubscribe-url]',
      'Unsubscribe'
    );

    $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    foreach (['html', 'text'] as $part) {
      $this->assertStringNotContainsString('endpoint=track', $result['body'][$part]);
      $this->assertStringNotContainsString('[mailpoet/subscription-unsubscribe-url]', $result['body'][$part]);
      $this->assertStringNotContainsString(Links::DATA_TAG_CLICK, $result['body'][$part]);
      $this->assertStringContainsString('action=confirm_unsubscribe', $result['body'][$part]);
    }
  }

  public function testItStripsUnresolvableTagLinksForSubscriberWithoutConsent(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[acme/dead-url]',
      'Gone'
    );
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);

    try {
      $registry->register(new Personalization_Tag('Dead URL', 'acme/dead-url', 'Test', function (): string {
        return '';
      }));
      $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);
    } finally {
      $registry->unregister('[acme/dead-url]');
    }

    $this->assertStringContainsString('<a href="">Gone</a>', $result['body']['html']);
    $this->assertStringContainsString('[Gone]()', $result['body']['text']);
  }

  public function testItAddsGAParamsToResolvedTagLinksForSubscriberWithoutConsent(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[acme/review-url]',
      'Review'
    );
    $newsletter->setGaCampaign('SpringEmail');
    $this->entityManager->flush();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);

    try {
      $registry->register(new Personalization_Tag('Review URL', 'acme/review-url', 'Test', function (): string {
        return home_url('/review/?key=wc_order_abc');
      }));
      $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);
    } finally {
      $registry->unregister('[acme/review-url]');
    }

    // The same params GATracking bakes into ordinary internal links at send time
    $expectedUrl = home_url('/review/?key=wc_order_abc&utm_source=mailpoet&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=SpringEmail');
    $this->assertStringContainsString('href="' . $expectedUrl . '"', html_entity_decode($result['body']['html']));
    $this->assertStringContainsString('[Review](' . $expectedUrl . ')', $result['body']['text']);
  }

  public function testItResolvesTagLinksInTextBodyWhenTrackingIsDisabled(): void {
    $newsletterTask = Stub::copy($this->newsletterTask, ['trackingEnabled' => false]);
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      '[mailpoet/subscription-unsubscribe-url]',
      'Unsubscribe'
    );
    // Without tracking the normalized token stays in the body instead of a hash
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="[mailpoet/subscription-unsubscribe-url]">Unsubscribe</a>',
      'text' => '[Unsubscribe]([mailpoet/subscription-unsubscribe-url])',
    ]);
    $this->sendingQueuesRepository->flush();

    $result = $newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    foreach (['html', 'text'] as $part) {
      $this->assertStringNotContainsString('[mailpoet/subscription-unsubscribe-url]', $result['body'][$part]);
      $this->assertStringContainsString('action=confirm_unsubscribe', $result['body'][$part]);
    }
  }

  public function testItResolvesTagsEmbeddedInLinksInTextBodyForSubscriberWithoutConsent(): void {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    [$newsletter, , $sendingQueue] = $this->createBlockEmailQueueWithTrackedLink(
      'https://example.com/profile?email=[mailpoet/subscriber-email]',
      'Profile'
    );

    $result = $this->newsletterTask->prepareNewsletterForSending($newsletter, $this->subscriber, $sendingQueue);

    $this->assertSame('[Profile](https://example.com/profile?email=' . $this->subscriber->getEmail() . ')', $result['body']['text']);
    $this->assertStringContainsString('https://example.com/profile?email=' . $this->subscriber->getEmail(), $result['body']['html']);
    $this->assertStringNotContainsString('[mailpoet/subscriber-email]', $result['body']['html']);
  }

  /**
   * Block email whose rendered body already went through link tracking: the link is a hashed
   * placeholder and its URL is stored in newsletter_links.
   *
   * @return array{0: NewsletterEntity, 1: ScheduledTaskEntity, 2: SendingQueueEntity}
   */
  private function createBlockEmailQueueWithTrackedLink(string $url, string $linkText): array {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Block email',
      'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($postId);

    $newsletter = (new NewsletterFactory())
      ->withAutomationType()
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId)
      ->create();
    $scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $sendingQueue = (new SendingQueueFactory())->create($scheduledTask, $newsletter);
    $link = new NewsletterLinkEntity($newsletter, $sendingQueue, $url, 'abcdef');
    $this->entityManager->persist($link);
    $hashedLink = Links::DATA_TAG_CLICK . '-' . $link->getHash();
    $sendingQueue->setCountTotal(1);
    $sendingQueue->setNewsletterRenderedSubject('Subject');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<a href="' . $hashedLink . '">' . $linkText . '</a>',
      'text' => '[' . $linkText . '](' . $hashedLink . ')',
    ]);
    $this->sendingQueuesRepository->persist($sendingQueue);
    $this->sendingQueuesRepository->flush();

    return [$newsletter, $scheduledTask, $sendingQueue];
  }

  public function testItPersonalizesSubjectHtmlAndTextWithProperEncoding(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Personalized email',
      'post_content' => '',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $subscriber = (new SubscriberFactory())
      ->withEmail('personalized-encoding@example.com')
      ->withFirstName('Tom & <b>Jerry</b>')
      ->create();

    $newsletter = (new NewsletterFactory())
      ->withWpPostId($postId)
      ->create();
    $scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $sendingQueue = (new SendingQueueFactory())->create($scheduledTask, $newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Hello <!--[mailpoet/subscriber-firstname default="subscriber"]-->');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<p>Hi <!--[mailpoet/subscriber-firstname default="subscriber"]--></p>',
      'text' => 'Hi <!--[mailpoet/subscriber-firstname default="subscriber"]-->',
    ]);
    $this->sendingQueuesRepository->persist($sendingQueue);
    $this->sendingQueuesRepository->flush();

    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletter,
      $subscriber,
      $sendingQueue
    );

    // Subject and plain-text body are text contexts: the raw value must not be HTML-escaped.
    $this->assertSame('Hello Tom & <b>Jerry</b>', $result['subject']);
    $this->assertSame('Hi Tom & <b>Jerry</b>', $result['body']['text']);
    // The HTML body is an HTML context: text-only tag values must be escaped by the Personalizer.
    $this->assertSame('<p>Hi Tom &amp; &lt;b&gt;Jerry&lt;/b&gt;</p>', $result['body']['html']);
  }

  public function testItNeutralizesMaliciousTagValuesInHtmlOutput(): void {
    $postId = WPFunctions::get()->wpInsertPost([
      'post_type' => 'mailpoet_email',
      'post_status' => 'private',
      'post_title' => 'Malicious values email',
      'post_content' => '',
    ]);
    $this->assertIsInt($postId);
    $this->assertGreaterThan(0, $postId);

    $subscriber = (new SubscriberFactory())
      ->withEmail('malicious-encoding@example.com')
      ->withFirstName('<script>alert(1);</script>')
      ->withLastName('</title><script>alert(2);</script>')
      ->create();

    $newsletter = (new NewsletterFactory())
      ->withWpPostId($postId)
      ->create();
    $scheduledTask = (new ScheduledTaskFactory())->create(SendingQueue::TASK_TYPE, ScheduledTaskEntity::STATUS_SCHEDULED);
    $sendingQueue = (new SendingQueueFactory())->create($scheduledTask, $newsletter);
    $sendingQueue->setNewsletterRenderedSubject('Hello <!--[mailpoet/subscriber-firstname default="subscriber"]-->');
    $sendingQueue->setNewsletterRenderedBody([
      'html' => '<html><head><title>Hi <!--[mailpoet/subscriber-firstname default="subscriber"]--> <!--[mailpoet/subscriber-lastname default="subscriber"]--></title></head>'
        . '<body><p>Hi <!--[mailpoet/subscriber-firstname default="subscriber"]--> <!--[mailpoet/subscriber-lastname default="subscriber"]--></p></body></html>',
      'text' => 'Hi <!--[mailpoet/subscriber-firstname default="subscriber"]--> <!--[mailpoet/subscriber-lastname default="subscriber"]-->',
    ]);
    $this->sendingQueuesRepository->persist($sendingQueue);
    $this->sendingQueuesRepository->flush();

    $result = $this->newsletterTask->prepareNewsletterForSending(
      $newsletter,
      $subscriber,
      $sendingQueue
    );

    // Subject and plain-text body are never parsed as HTML by mail clients; values stay raw.
    $this->assertSame('Hello <script>alert(1);</script>', $result['subject']);
    $this->assertSame('Hi <script>alert(1);</script> </title><script>alert(2);</script>', $result['body']['text']);

    $html = $result['body']['html'];
    // In the HTML body the values must be fully escaped — no executable script element.
    $this->assertStringContainsString('<p>Hi &lt;script&gt;alert(1);&lt;/script&gt; &lt;/title&gt;&lt;script&gt;alert(2);&lt;/script&gt;</p>', $html);
    // The title must not be closed early by the value; a "</title><script>" sequence would
    // escape the RCDATA context and make the script element executable (e.g. in view in browser).
    $this->assertStringNotContainsString('</title><script>', $html);
    $this->assertSame(1, substr_count($html, '</title>'));
  }

  public function testItLogsErrorWhenQueueWithCannotBeSaved() {
    $sendingQueuesRepositoryStub = $this->createStub(SendingQueuesRepository::class);
    $sendingQueuesRepositoryStub->method('flush')
      ->willThrowException(new \Exception('Data too long for column newsletter_rendered_body'));

    $newsletterTask = Stub::copy(
      new NewsletterTask(),
      ['sendingQueuesRepository' => $sendingQueuesRepositoryStub]
    );

    try {
      $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
      self::fail('Sending error exception was not thrown.');
    } catch (\Exception $e) {
      $mailerLog = MailerLog::getMailerLog();

      expect(is_array($mailerLog['error']));
      if (is_array($mailerLog['error'])) {
        verify($mailerLog['error']['operation'])->equals('queue_save');
        verify($mailerLog['error']['error_message'])->equals('There was an error processing your newsletter during sending. If possible, please contact us and report this issue.');
      }
    }
    $log = $this->diContainer->get(LogRepository::class)->findOneBy(['level' => 400]);
    $this->assertInstanceOf(LogEntity::class, $log);
    verify($log->getRawMessage())->equals('MailPoet could not save the newsletter it is sending: Data too long for column newsletter_rendered_body');
  }

  public function testItJustReturnsNewsletterWhenRenderedBodyAlreadyExists() {
    // properly serialized object
    $this->sendingQueueEntity->setNewsletterRenderedBody(['html' => 'test', 'text' => 'test']);
    $this->sendingQueuesRepository->persist($this->sendingQueueEntity);
    $this->sendingQueuesRepository->flush();

    $emoji = $this->make(
      Emoji::class,
      ['encodeEmojisInBody' => Expected::never()]
    );

    $newsletterTask = new NewsletterTask(null, null, null, $emoji);
    verify($newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity))->equals($this->newsletter);
  }

  public function testItThrowsExceptionWhenNewsletterRenderedBodyIsInvalid() {
    $emoji = $this->make(
      Emoji::class,
      ['encodeEmojisInBody' => Expected::once(function ($params) {
        return 'Invalid rendered body';
      })]
    );
    $newsletterTask = new NewsletterTask(null, null, null, $emoji);
    $this->expectException(\Exception::class);
    $this->expectExceptionMessage('Sending is waiting to be retried.');
    $newsletterTask->preProcessNewsletter($this->newsletter, $this->scheduledTaskEntity);
  }

  /**
   * @group woo
   */
  public function testItGeneratesWooCommerceCouponForCouponBlock(): void {
    $newsletter = (new NewsletterFactory())
      ->loadBodyFrom('newsletterWithCoupon.json')
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->create();
    $newsletterTask = $this->newsletterTask;
    // set newsletter with coupon
    $this->sendingQueueEntity->setNewsletter($newsletter);
    $this->sendingQueuesRepository->persist($this->sendingQueueEntity);

    $newsletterEntity = $newsletterTask->preProcessNewsletter($newsletter, $this->scheduledTaskEntity);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletterEntity);
    $result = $newsletterTask->prepareNewsletterForSending(
      $newsletterEntity,
      $this->subscriber,
      $this->sendingQueueEntity
    );
    $wooCommerceHelper = $this->diContainer->get(Helper::class);
    $coupon = (string)$wooCommerceHelper->getLatestCoupon();

    verify($result['body']['html'])->stringNotContainsString(Coupon::CODE_PLACEHOLDER);
    verify($result['body']['html'])->stringContainsString($coupon);
    verify($result['body']['text'])->stringNotContainsString(Coupon::CODE_PLACEHOLDER);
    verify($result['body']['text'])->stringContainsString($coupon);
  }

  public function testCampaignIdDoesNotChangeIfContentStaysTheSame() {
    $newsletter = (new NewsletterFactory())->withSubject('Subject')->create();
    $renderedNewsletters = [
      'text' => 'text body',
    ];
    $campaignId = $this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters);
    verify($campaignId)->equals($this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters));
  }

  public function testCampaignIdChangesIfSubjectChanges() {
    $newsletter = (new NewsletterFactory())->withSubject('Subject')->create();
    $renderedNewsletters = [
      'text' => 'text body',
    ];
    $originalCampaignId = $this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters);
    $newsletter->setSubject('Subject 2');
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    verify($originalCampaignId)->notEquals($this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters));
  }

  public function testCampaignIdRevertsIfContentReverts() {
    $newsletter = (new NewsletterFactory())->withSubject('Subject')->create();
    $renderedNewsletters = [
      'text' => 'text body',
    ];
    $originalCampaignId = $this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters);
    $newsletter->setSubject('Subject 2');
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    $updatedRenderedNewsletters = [
      'text' => 'text body updated',
    ];
    verify($originalCampaignId)->notEquals($this->newsletterTask->calculateCampaignId($newsletter, $updatedRenderedNewsletters));
    $newsletter->setSubject('Subject');
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    verify($originalCampaignId)->equals($this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters));
  }

  public function testCampaignIdDependsOnNewsletterId() {
    $newsletter1 = (new NewsletterFactory())->withSubject('Subject')->create();
    $newsletter2 = (new NewsletterFactory())->withSubject('Subject')->create();
    $renderedNewsletters = [
      'text' => 'text body',
    ];
    verify($this->newsletterTask->calculateCampaignId($newsletter1, $renderedNewsletters))->notEquals($this->newsletterTask->calculateCampaignId($newsletter2, $renderedNewsletters));
  }

  public function testCampaignIdChangesIfImageChanges() {
    $newsletter = (new NewsletterFactory())->withSubject('Subject')->create();
    $renderedNewsletters = [
      'text' => '[alt text] Text',
      'html' => '<img src="http://example.com/image.jpg" alt="alt text"><p>Text</p>',
    ];
    $originalCampaignId = $this->newsletterTask->calculateCampaignId($newsletter, $renderedNewsletters);
    $renderedNewslettersDifferentImageSrc = [
      'text' => '[alt text] Text',
      'html' => '<img src="http://example.com/different-image-same-alt.jpg" alt="alt text"><p>Text</p>',
    ];
    verify($originalCampaignId)->notEquals($this->newsletterTask->calculateCampaignId($newsletter, $renderedNewslettersDifferentImageSrc));
  }

  public function testPreProcessingSavesFilterSegmentData(): void {
    $filterSegment = (new DynamicSegment())->withEngagementScoreFilter(50, 'higherThan')->create();
    $this->newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(json_decode(Fixtures::get('newsletter_body_template'), true))
      ->withOptions([NewsletterOptionFieldEntity::NAME_FILTER_SEGMENT_ID => $filterSegment->getId()])
      ->withSendingQueue()
      ->create();

    // properly serialized object
    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $this->newsletter->getId()]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    $newsletterTask = new NewsletterTask();
    $sendingQueueMeta = $sendingQueue->getMeta();
    verify($sendingQueueMeta)->null();
    verify($newsletterTask->preProcessNewsletter($this->newsletter, $scheduledTask))->equals($this->newsletter);
    $this->entityManager->refresh($sendingQueue);
    $updatedMeta = $sendingQueue->getMeta();
    verify($updatedMeta)->isArray();
    verify($updatedMeta)->arrayHasKey('filterSegment');
    $filterData = $updatedMeta['filterSegment']['filters'][0]['data'] ?? [];
    verify($filterData['value'])->equals(50);
    verify($filterData['operator'])->equals('higherThan');
    verify($filterData['connect'])->equals('and');
  }

  public function testItRecoverNewsletterFromInvalidSendingState(): void {
    // testing recovering newsletter when the welcome newsletter is draft
    $invalidNewsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_WELCOME)
      ->withStatus(NewsletterEntity::STATUS_DRAFT)
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(json_decode(Fixtures::get('newsletter_body_template'), true))
      ->withSendingQueue(['status' => null])
      ->create();

    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $invalidNewsletter->getId()]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    $this->assertNull($scheduledTask->getStatus());
    $this->assertNull($this->newsletterTask->getNewsletterFromQueue($scheduledTask));
    $this->assertSame($scheduledTask->getStatus(), ScheduledTaskEntity::STATUS_PAUSED);

    // testing recovering newsletter when the standard newsletter is deleted
    $deletedNewsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_SENDING)
      ->withDeleted()
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(json_decode(Fixtures::get('newsletter_body_template'), true))
      ->withSendingQueue(['status' => null])
      ->create();

    $sendingQueue = $this->sendingQueuesRepository->findOneBy(['newsletter' => $deletedNewsletter->getId()]);
    $this->assertInstanceOf(SendingQueueEntity::class, $sendingQueue);
    $scheduledTask = $sendingQueue->getTask();
    $this->assertInstanceOf(ScheduledTaskEntity::class, $scheduledTask);
    $this->entityManager->refresh($scheduledTask);
    $this->assertNull($scheduledTask->getStatus());
    $this->assertNull($this->newsletterTask->getNewsletterFromQueue($scheduledTask));
    $this->entityManager->refresh($scheduledTask);
    $this->assertSame($scheduledTask->getStatus(), ScheduledTaskEntity::STATUS_PAUSED);

    // testing recovering when a newsletter is deleted
    $scheduledTask = (new ScheduledTaskFactory())
      ->create(SendingQueue::TASK_TYPE, null);
    $sendingQueue = (new SendingQueueFactory())
      ->create($scheduledTask, $this->entityManager->getReference(NewsletterEntity::class, 999));

    $scheduledTaskId = $scheduledTask->getId();
    $sendingQueueId = $sendingQueue->getId();
    $this->assertNull($this->newsletterTask->getNewsletterFromQueue($scheduledTask));
    $this->entityManager->clear();
    $this->assertNull($this->scheduledTasksRepository->findOneById($scheduledTaskId));
    $this->assertNull($this->sendingQueuesRepository->findOneById($sendingQueueId));
  }

  public function testItThrowsExceptionWhenTaskHasNoQueue(): void {
    $scheduledTask = new ScheduledTaskEntity();
    $this->entityManager->persist($scheduledTask);
    $newsletter = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_SENDING)
      ->withSubject(Fixtures::get('newsletter_subject_template'))
      ->withBody(json_decode(Fixtures::get('newsletter_body_template'), true))
      ->create();
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Can‘t pre-process newsletter without queue.');
    $this->newsletterTask->preProcessNewsletter($newsletter, $scheduledTask);
  }
}
