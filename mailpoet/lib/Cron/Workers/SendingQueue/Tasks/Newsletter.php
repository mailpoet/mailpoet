<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Cron\Workers\SendingQueue\Tasks;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Links as LinksTask;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Posts as PostsTask;
use MailPoet\Cron\Workers\SendingQueue\Tasks\Shortcodes as ShortcodesTask;
use MailPoet\Cron\Workers\StatsNotifications\NewsletterLinkRepository;
use MailPoet\DI\ContainerWrapper;
use MailPoet\EmailEditor\Integrations\MailPoet\Coupons\CouponBlockDetector;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\OrderReviewUrl;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationContextBuilder;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationTagLinkResolver;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Mailer\MailerLog;
use MailPoet\Newsletter\Links\Links as NewsletterLinks;
use MailPoet\Newsletter\NewsletterDeleteController;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Renderer\EscapeHelper;
use MailPoet\Newsletter\Renderer\PostProcess\OpenTracking;
use MailPoet\Newsletter\Renderer\Renderer;
use MailPoet\Newsletter\Sending\NewsletterReplayMetadata;
use MailPoet\Newsletter\Sending\Placeholders\PlaceholderCollector;
use MailPoet\Newsletter\Sending\Placeholders\TemplatePersonalizer;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Newsletter\Shortcodes\Categories\Link as LinkShortcodeCategory;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\NewsletterProcessingException;
use MailPoet\RuntimeException;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Statistics\GATracking;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Util\Helpers;
use MailPoet\Util\pQuery\pQuery;
use MailPoet\WP\Emoji;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class Newsletter {
  private const AUTOMATION_EMAIL_PERSONALIZE_HTML_AFTER_FILTER = 'mailpoet_automation_email_personalize_html_after';
  private const AUTOMATION_EMAIL_PERSONALIZE_TEXT_AFTER_FILTER = 'mailpoet_automation_email_personalize_text_after';
  private const DEPRECATED_AUTOMATION_PERSONALIZATION_FILTERS_VERSION = '5.40.0';

  public $trackingEnabled;
  public $trackingImageInserted;

  /** @var WPFunctions */
  private $wp;

  /** @var PostsTask */
  private $postsTask;

  /** @var GATracking */
  private $gaTracking;

  /** @var LoggerFactory */
  private $loggerFactory;

  /** @var Renderer */
  private $renderer;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var NewsletterDeleteController  */
  private $newsletterDeleteController;

  /** @var Emoji */
  private $emoji;

  /** @var LinksTask */
  private $linksTask;

  /** @var NewsletterLinks */
  private $newsletterLinks;

  /** @var SendingQueuesRepository */
  private $sendingQueuesRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;

  /** @var Personalizer */
  private $personalizer;

  private CouponBlockDetector $couponBlockDetector;
  private OrderReviewUrl $orderReviewUrl;
  private PersonalizationContextBuilder $personalizationContextBuilder;
  private PersonalizationTagLinkResolver $personalizationTagLinkResolver;
  private NewsletterLinkRepository $newsletterLinkRepository;
  private TemplatePersonalizer $templatePersonalizer;

  /** @var array<int, bool> queue id => whether the queue tracks an order review URL link */
  private array $orderReviewUrlLinkByQueue = [];

  /** @var array<int, array<string, string>> queue id => stored link URL by hash */
  private array $storedLinkUrlsByQueue = [];

  private TrackingConsentController $trackingConsentController;

  private LinkShortcodeCategory $linkShortcodeCategory;

  public function __construct(
    ?WPFunctions $wp = null,
    ?PostsTask $postsTask = null,
    ?GATracking $gaTracking = null,
    ?Emoji $emoji = null
  ) {
    $trackingConfig = ContainerWrapper::getInstance()->get(TrackingConfig::class);
    $this->trackingEnabled = $trackingConfig->isEmailTrackingEnabled();
    if ($wp === null) {
      $wp = new WPFunctions;
    }
    $this->wp = $wp;
    if ($postsTask === null) {
      $postsTask = new PostsTask;
    }
    $this->postsTask = $postsTask;
    if ($gaTracking === null) {
      $gaTracking = ContainerWrapper::getInstance()->get(GATracking::class);
    }
    $this->gaTracking = $gaTracking;
    $this->loggerFactory = LoggerFactory::getInstance();
    if ($emoji === null) {
      $emoji = new Emoji();
    }
    $this->emoji = $emoji;
    $this->renderer = ContainerWrapper::getInstance()->get(Renderer::class);
    $this->newslettersRepository = ContainerWrapper::getInstance()->get(NewslettersRepository::class);
    $this->newsletterDeleteController = ContainerWrapper::getInstance()->get(NewsletterDeleteController::class);
    $this->linksTask = ContainerWrapper::getInstance()->get(LinksTask::class);
    $this->newsletterLinks = ContainerWrapper::getInstance()->get(NewsletterLinks::class);
    $this->sendingQueuesRepository = ContainerWrapper::getInstance()->get(SendingQueuesRepository::class);
    $this->segmentsRepository = ContainerWrapper::getInstance()->get(SegmentsRepository::class);
    $this->scheduledTasksRepository = ContainerWrapper::getInstance()->get(ScheduledTasksRepository::class);
    $this->personalizer = Email_Editor_Container::container()->get(Personalizer::class);
    $this->personalizationContextBuilder = ContainerWrapper::getInstance()->get(PersonalizationContextBuilder::class);
    $this->personalizationTagLinkResolver = ContainerWrapper::getInstance()->get(PersonalizationTagLinkResolver::class);
    $this->newsletterLinkRepository = ContainerWrapper::getInstance()->get(NewsletterLinkRepository::class);
    $this->templatePersonalizer = ContainerWrapper::getInstance()->get(TemplatePersonalizer::class);
    $this->couponBlockDetector = ContainerWrapper::getInstance()->get(CouponBlockDetector::class);
    $this->orderReviewUrl = ContainerWrapper::getInstance()->get(OrderReviewUrl::class);
    $this->trackingConsentController = ContainerWrapper::getInstance()->get(TrackingConsentController::class);
    $this->linkShortcodeCategory = ContainerWrapper::getInstance()->get(LinkShortcodeCategory::class);
  }

  /**
   * Put real destinations back for a recipient we may not track.
   *
   * Restoring the saved link turns a plain URL back into itself, but a link shortcode back
   * into raw `[link:...]` text: the shortcode pass deliberately leaves those alone while site
   * tracking is on, because the click redirect is normally what resolves them. Since these
   * recipients get no redirect, they are resolved here with the same call the redirect would
   * have made. A restored URL may also carry a non-link shortcode of its own, such as
   * `http://example.com/?email=[subscriber:email]`, or a personalization tag embedded the same way.
   * The click redirect resolves both; for these recipients both are resolved here (STOMAIL-8340),
   * by resolveUntrackedUrl(), the same way as on the templated path. Links of block emails whose
   * URL is a personalization tag token are resolved with the resolver the redirect uses. A token
   * link or shortcode that cannot be resolved becomes empty rather than shipping as literal text;
   * an embedded tag that cannot be resolved stays literal.
   *
   * @param array<string, mixed>|null $personalizationContext
   */
  private function untrackLinks(
    string $content,
    NewsletterEntity $newsletter,
    SubscriberEntity $subscriber,
    SendingQueueEntity $queue,
    ?array $personalizationContext,
    string $divider
  ): string {
    [$subject, $html, $text] = Helpers::splitObject($content, $divider);
    $parts = [
      PlaceholderCollector::PART_SUBJECT => $subject,
      PlaceholderCollector::PART_HTML => $html,
      PlaceholderCollector::PART_TEXT => $text,
    ];
    $urlsByHash = $this->getStoredLinkUrlsByHash($queue);
    foreach ($parts as $part => $partContent) {
      // Only the restored URLs are resolved: the rest of the part went through the shortcode pass
      // while every link was still a hashed tag. true = convert every hashed link, not only the
      // shortcode ones.
      $parts[$part] = $this->newsletterLinks->convertHashedLinksToShortcodesAndUrls(
        $partContent,
        $queue->getId(),
        true,
        function (string $url) use ($part, $content, $newsletter, $subscriber, $queue, $personalizationContext): string {
          return $this->resolveUntrackedUrl($url, $part, $content, $newsletter, $subscriber, $queue, $personalizationContext);
        },
        $urlsByHash
      );
    }
    return Helpers::joinObject(array_values($parts), $divider);
  }

  /**
   * The destination a recipient we may not track gets for one stored link; see untrackLinks().
   *
   * A personalization tag embedded in a stored URL (https://example.com/?ref=[acme/url]) is resolved
   * here too. On the rendered path the Personalizer does that while it runs over the restored
   * content, writing HTML hrefs through esc_url(); on the templated path the URL leaves as a
   * substitution value, so it has to be complete and, in the HTML part, escaped the same way.
   *
   * @param string $part The PlaceholderCollector::PART_* constant the URL is for
   * @param string $shortcodeLookupSource Content that shortcodes such as [newsletter:post_title] look their value up in
   * @param array<string, mixed>|null $personalizationContext
   */
  private function resolveUntrackedUrl(
    string $url,
    string $part,
    string $shortcodeLookupSource,
    NewsletterEntity $newsletter,
    SubscriberEntity $subscriber,
    SendingQueueEntity $queue,
    ?array $personalizationContext
  ): string {
    if ($this->personalizationTagLinkResolver->isTokenUrl($url)) {
      return $this->resolveTokenUrl($url, $newsletter, $personalizationContext);
    }
    $url = $this->resolveLinkShortcodes($url, $newsletter, $subscriber, $queue);
    $url = (string)ShortcodesTask::process($url, $shortcodeLookupSource, $newsletter, $subscriber, $queue, $part !== PlaceholderCollector::PART_HTML);
    if (EscapeHelper::hasDisallowedScheme($url)) {
      return '';
    }
    if ($personalizationContext !== null) {
      $resolvedUrl = $this->personalizationTagLinkResolver->resolveEmbeddedTokens($url, $personalizationContext);
      if ($resolvedUrl !== $url && $part === PlaceholderCollector::PART_HTML) {
        return $this->wp->escUrl($resolvedUrl);
      }
      $url = $resolvedUrl;
    }
    // The URL goes into an href, but the shortcode values in it are escaped only for text, as
    // the URL is processed on its own rather than inside its tag.
    return $part === PlaceholderCollector::PART_HTML ? Shortcodes::encodeForAttribute($url) : $url;
  }

  /**
   * @param array<string, mixed>|null $personalizationContext
   */
  private function resolveTokenUrl(string $url, NewsletterEntity $newsletter, ?array $personalizationContext): string {
    if ($personalizationContext === null || !$this->personalizationTagLinkResolver->isTokenUrl($url)) {
      return $url;
    }
    $resolvedUrl = $this->personalizationTagLinkResolver->resolveWithContext($url, $personalizationContext);
    // An unresolvable token would otherwise ship as literal text.
    if ($resolvedUrl === null) {
      return '';
    }
    // Restored ordinary links carry the GA params baked in at send time; match them.
    return $this->gaTracking->addParamsToUrl($resolvedUrl, $newsletter);
  }

  /**
   * Resolves link shortcodes with the call the click redirect makes. The whole shortcode is
   * passed, arguments included ([link:action | name:value]), because processShortcodeAction()
   * parses the brackets itself. The (?!\/\/) guard, the /i flag and stopping at a line break
   * mirror the extractor in Shortcodes::extract(), so [link://example.com] stays a URL and
   * [LINK:...] is still resolved.
   */
  private function resolveLinkShortcodes(string $content, NewsletterEntity $newsletter, SubscriberEntity $subscriber, SendingQueueEntity $queue): string {
    return (string)preg_replace_callback(
      '/\[link:(?!\/\/)(?<action>[^\]\n]+)\]/i',
      function (array $matches) use ($newsletter, $subscriber, $queue): string {
        return $this->linkShortcodeCategory->processShortcodeAction($matches[0], $newsletter, $subscriber, $queue) ?? '';
      },
      $content
    );
  }

  public function getNewsletterFromQueue(ScheduledTaskEntity $task): ?NewsletterEntity {
    // get existing active or sending newsletter
    $queue = $task->getSendingQueue();
    $newsletter = $queue ? $queue->getNewsletter() : null;

    $allowedStatuses = [NewsletterEntity::STATUS_ACTIVE, NewsletterEntity::STATUS_SENDING];
    if (
      $queue
      && NewsletterReplayMetadata::isLatestNewsletterReplayMeta($queue->getMeta())
      && $newsletter
      && $newsletter->getType() === NewsletterEntity::TYPE_STANDARD
    ) {
      $allowedStatuses[] = NewsletterEntity::STATUS_SENT;
    }

    if (
      is_null($newsletter)
      || $newsletter->getDeletedAt() !== null
      || !in_array($newsletter->getStatus(), $allowedStatuses, true)
    ) {
      $this->recoverFromInvalidState($task);
      return null;
    }

    // if this is a notification history, get existing active or sending parent newsletter
    if ($newsletter->getType() == NewsletterEntity::TYPE_NOTIFICATION_HISTORY) {
      $parentNewsletter = $newsletter->getParent();

      if (
        is_null($parentNewsletter)
        || $parentNewsletter->getDeletedAt() !== null
        || !in_array($parentNewsletter->getStatus(), [NewsletterEntity::STATUS_ACTIVE, NewsletterEntity::STATUS_SENDING])
      ) {
        return null;
      }
    }

    return $newsletter;
  }

  /**
   * Pre-processes the newsletter before sending.
   * - Renders the newsletter
   * - Adds tracking
   * - Extracts links
   * - Checks if the newsletter is a post notification and if it contains at least 1 ALC post.
   *   If not it deletes the notification history record and all associate entities.
   *
   * @return NewsletterEntity|false - Returns false only if the newsletter is a post notification history and was deleted.
   *
   */
  public function preProcessNewsletter(NewsletterEntity $newsletter, ScheduledTaskEntity $task) {
    // return the newsletter if it was previously rendered
    $queue = $task->getSendingQueue();
    if (!$queue) {
      throw new RuntimeException('Can‘t pre-process newsletter without queue.');
    }
    if ($queue->getNewsletterRenderedBody() !== null) {
      return $newsletter;
    }
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_NEWSLETTERS)->info(
      'Preparing the email for sending (pre-processing newsletter).',
      ['newsletter_id' => $newsletter->getId(), 'task_id' => $task->getId()]
    );

    $campaignId = null;
    // Posts created while the email renders get a higher ID, so the next email treats them as new
    $newestSitePostId = $newsletter->getType() === NewsletterEntity::TYPE_NOTIFICATION_HISTORY
      ? $this->postsTask->getNewestSitePostId()
      : null;
    $this->preflightCouponBlockGeneration($newsletter, $queue);

    // if tracking is enabled, do additional processing
    if ($this->trackingEnabled) {
      // hook to the newsletter post-processing filter and add tracking image
      $this->trackingImageInserted = OpenTracking::addTrackingImage();
      // render newsletter
      $renderedNewsletter = $this->renderNewsletterOrStop($newsletter, $queue);
      $renderedNewsletter = $this->wp->applyFilters(
        'mailpoet_sending_newsletter_render_after_pre_process',
        $renderedNewsletter,
        $newsletter
      );
      if (is_array($renderedNewsletter)) {
        $campaignId = $this->calculateCampaignId($newsletter, $renderedNewsletter);
      }
      $renderedNewsletter = $this->gaTracking->applyGATracking($renderedNewsletter, $newsletter);
      // hash and save all links
      $renderedNewsletter = $this->linksTask->process($renderedNewsletter, $newsletter, $queue);
    } else {
      // render newsletter
      $renderedNewsletter = $this->renderNewsletterOrStop($newsletter, $queue);
      $renderedNewsletter = $this->wp->applyFilters(
        'mailpoet_sending_newsletter_render_after_pre_process',
        $renderedNewsletter,
        $newsletter
      );
      if (is_array($renderedNewsletter)) {
        $campaignId = $this->calculateCampaignId($newsletter, $renderedNewsletter);
      }
      $renderedNewsletter = $this->gaTracking->applyGATracking($renderedNewsletter, $newsletter);
    }

    // check if this is a post notification and if it contains at least 1 ALC post
    if (
      $newsletter->getType() === NewsletterEntity::TYPE_NOTIFICATION_HISTORY &&
      $this->postsTask->getAlcPostsCount($renderedNewsletter, $newsletter) === 0
    ) {
      // delete notification history record since it will never be sent
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_POST_NOTIFICATIONS)->info(
        'The post notification has no posts, so MailPoet deletes it (no posts in post notification, deleting it).',
        ['newsletter_id' => $newsletter->getId(), 'task_id' => $task->getId()]
      );
      $this->newsletterDeleteController->bulkDelete([(int)$newsletter->getId()]);
      return false;
    }
    // extract and save newsletter posts
    $this->postsTask->extractAndSave($renderedNewsletter, $newsletter, $newestSitePostId);

    if ($campaignId !== null) {
      $this->sendingQueuesRepository->saveCampaignId($queue, $campaignId);
    }

    $filterSegmentId = $newsletter->getFilterSegmentId();
    if ($filterSegmentId) {
      $filterSegment = $this->segmentsRepository->findOneById($filterSegmentId);
      if ($filterSegment instanceof SegmentEntity && $filterSegment->getType() === SegmentEntity::TYPE_DYNAMIC) {
        $this->sendingQueuesRepository->saveFilterSegmentMeta($queue, $filterSegment);
      }
    }

    // update queue with the rendered and pre-processed newsletter
    $queue->setNewsletterRenderedSubject(
      ShortcodesTask::process(
        $newsletter->getSubject(),
        $renderedNewsletter['html'],
        $newsletter,
        null,
        $queue,
        $isPlainText = true
      )
    );

    // if the rendered subject is empty, use a default subject,
    // having no subject in a newsletter is considered spammy
    if (empty(trim((string)$queue->getNewsletterRenderedSubject()))) {
      $queue->setNewsletterRenderedSubject(__('No subject', 'mailpoet'));
    }
    $renderedNewsletter = $this->emoji->encodeEmojisInBody($renderedNewsletter);
    $queue->setNewsletterRenderedBody($renderedNewsletter);

    try {
      $this->sendingQueuesRepository->flush();
    } catch (\Throwable $e) {
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_SENDING)->error(
        'MailPoet could not save the newsletter it is sending: ' . $e->getMessage(),
        ['queue_id' => $queue->getId()]
      );
      $this->stopNewsletterPreProcessing(sprintf('QUEUE-%d-SAVE', $queue->getId()));
    }
    return $newsletter;
  }

  private function preflightCouponBlockGeneration(NewsletterEntity $newsletter, SendingQueueEntity $queue): void {
    $wpPostEntity = $newsletter->getWpPost();
    $wpPost = $wpPostEntity ? $wpPostEntity->getWpPostInstance() : null;
    if (!$wpPost instanceof \WP_Post) {
      return;
    }

    // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if (!$this->couponBlockDetector->hasCreateNewCouponBlock($wpPost->post_content)) {
      return;
    }

    $isAutomationSingleRecipient = $this->isAutomationType($newsletter) && $this->getTaskSubscriberCount($queue) === 1;
    // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $hasRecipientRestriction = $this->couponBlockDetector->hasRecipientRestrictedCreateNewCouponBlock($wpPost->post_content);
    if ($isAutomationSingleRecipient || ($newsletter->getType() === NewsletterEntity::TYPE_STANDARD && !$hasRecipientRestriction)) {
      return;
    }

    $message = $hasRecipientRestriction
      ? __('Recipient-restricted generated coupons are only supported in automation emails sent to one subscriber at a time. Disable recipient restriction, remove the generated coupon block, or use an existing coupon before sending this email.', 'mailpoet')
      : __('Auto-generated coupon codes are only supported in regular newsletters and automation emails sent to one subscriber at a time. Remove the generated coupon block or use an existing coupon before sending this email.', 'mailpoet');
    $this->failCouponBlockSend($newsletter, $queue, $message);
    throw NewsletterProcessingException::create()->withMessage($message);
  }

  private function renderNewsletterOrStop(NewsletterEntity $newsletter, SendingQueueEntity $queue): array {
    try {
      return $this->renderer->render($newsletter, $queue);
    } catch (NewsletterProcessingException $e) {
      $this->failCouponBlockSend($newsletter, $queue, $e->getMessage());
      throw NewsletterProcessingException::create($e)->withMessage($e->getMessage());
    }
  }

  private function failCouponBlockSend(
    NewsletterEntity $newsletter,
    SendingQueueEntity $queue,
    string $message
  ): void {
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_COUPONS)->error(
      $message,
      [
        'newsletter_id' => $newsletter->getId(),
        'queue_id' => $queue->getId(),
      ]
    );
    if (!NewsletterReplayMetadata::isLatestNewsletterReplayMeta($queue->getMeta())) {
      $this->newslettersRepository->setAsCorrupt($newsletter);
    }
    $this->sendingQueuesRepository->pause($queue);
  }

  private function isAutomationType(NewsletterEntity $newsletter): bool {
    return in_array($newsletter->getType(), [
      NewsletterEntity::TYPE_AUTOMATION,
      NewsletterEntity::TYPE_AUTOMATION_NOTIFICATION,
      NewsletterEntity::TYPE_AUTOMATION_TRANSACTIONAL,
    ], true);
  }

  private function getTaskSubscriberCount(SendingQueueEntity $queue): int {
    $task = $queue->getTask();
    $subscribers = $task ? $task->getSubscribers() : null;
    return $subscribers ? count($subscribers) : 0;
  }

  /**
   * Whether this subscriber's email gets the open pixel and tracked links. The sent statistics
   * row stores the same answer.
   */
  public function isSentWithTracking(SubscriberEntity $subscriber): bool {
    return $this->trackingEnabled && $this->trackingConsentController->isTrackingAllowed($subscriber);
  }

  /**
   * Shortcodes and links will be replaced in the subject, html and text body
   * to speed the processing, join content into a continuous string.
   */
  public function prepareNewsletterForSending(NewsletterEntity $newsletter, SubscriberEntity $subscriber, SendingQueueEntity $queue): array {
    $renderedNewsletter = $queue->getNewsletterRenderedBody();
    $renderedNewsletter = $this->emoji->decodeEmojisInBody($renderedNewsletter);
    // The subject and the text body are plain text, so their shortcodes are replaced on their own
    $subject = ShortcodesTask::process(
      (string)$queue->getNewsletterRenderedSubject(),
      $renderedNewsletter['html'],
      $newsletter,
      $subscriber,
      $queue,
      $isPlainText = true
    );
    $html = ShortcodesTask::process($renderedNewsletter['html'], null, $newsletter, $subscriber, $queue);
    $text = ShortcodesTask::process(
      $renderedNewsletter['text'],
      $renderedNewsletter['html'],
      $newsletter,
      $subscriber,
      $queue,
      $isPlainText = true
    );
    $divider = Helpers::createDivider();
    $preparedNewsletter = Helpers::joinObject([$subject, $html, $text], $divider);
    $context = $newsletter->getWpPostId() !== null
      ? $this->personalizationContextBuilder->build($newsletter, $subscriber, $queue)
      : null;
    if ($this->isSentWithTracking($subscriber)) {
      $preparedNewsletter = $this->newsletterLinks->replaceSubscriberData(
        $subscriber->getId(),
        $queue->getId(),
        $preparedNewsletter
      );
    } elseif ($this->trackingEnabled) {
      // CNIL/Garante: withdrawal must stop the reading operation itself, not
      // merely the recording of it. A tracked link still tells our server the
      // recipient clicked, so these recipients get the plain destination
      // instead of a redirect through us.
      $preparedNewsletter = $this->untrackLinks($preparedNewsletter, $newsletter, $subscriber, $queue, $context, $divider);
      $preparedNewsletter = OpenTracking::removeTrackingImage($preparedNewsletter);
    }
    [$subject, $html, $text] = Helpers::splitObject($preparedNewsletter, $divider);
    if ($context !== null) {
      $this->guardOrderReviewUrlPersonalization($newsletter, $queue, [$subject, $html, $text], $context);

      $this->personalizer->set_context($context);
      $subject = $this->personalizer->personalize_content($subject, Personalizer::RENDERING_CONTEXT_TEXT);
      $html = $this->personalizer->personalize_content($html, Personalizer::RENDERING_CONTEXT_HTML);
      $text = $this->personalizer->personalize_content($text, Personalizer::RENDERING_CONTEXT_TEXT);
      // Empties markdown link targets that are still a whole token after the Personalizer, e.g. a tag
      // that gave no value, so the recipient never sees a raw tag.
      $text = $this->personalizationTagLinkResolver->resolveMarkdownLinks($text, $context);
      $html = $this->applyDeprecatedAutomationPersonalizationFilter(self::AUTOMATION_EMAIL_PERSONALIZE_HTML_AFTER_FILTER, $html, $context);
      $text = $this->applyDeprecatedAutomationPersonalizationFilter(self::AUTOMATION_EMAIL_PERSONALIZE_TEXT_AFTER_FILTER, $text, $context);
    }
    return [
      'id' => $newsletter->getId(),
      'subject' => $subject,
      'body' => [
        'html' => $html,
        'text' => $text,
      ],
    ];
  }

  public function hasDeprecatedAutomationPersonalizationFilters(): bool {
    return $this->hasAutomationPersonalizationFilter(self::AUTOMATION_EMAIL_PERSONALIZE_HTML_AFTER_FILTER)
      || $this->hasAutomationPersonalizationFilter(self::AUTOMATION_EMAIL_PERSONALIZE_TEXT_AFTER_FILTER);
  }

  /**
   * The same email as prepareNewsletterForSending() produces, but with every per-recipient value
   * replaced by a placeholder and returned separately, so a batch can share one template.
   *
   * @return array{newsletter: array{id: int|null, subject: string, body: array{html: string, text: string}}, substitutions: array{subject: array<string, string>, html: array<string, string>, text: array<string, string>}}
   */
  public function prepareNewsletterForTemplatedSending(
    NewsletterEntity $newsletter,
    SubscriberEntity $subscriber,
    SendingQueueEntity $queue,
    ?string $placeholderNamespace = null
  ): array {
    $collector = new PlaceholderCollector($placeholderNamespace);
    $renderedNewsletter = $this->emoji->decodeEmojisInBody($queue->getNewsletterRenderedBody());
    $parts = [
      PlaceholderCollector::PART_SUBJECT => $queue->getNewsletterRenderedSubject() ?? '',
      PlaceholderCollector::PART_HTML => $renderedNewsletter['html'],
      PlaceholderCollector::PART_TEXT => $renderedNewsletter['text'],
    ];
    // Some shortcodes, e.g. [newsletter:post_title], look their value up in the whole email. Each
    // part is processed on its own, but with the whole email as the lookup source, as in
    // prepareNewsletterForSending().
    $shortcodeLookupSource = Helpers::joinObject(array_values($parts));
    foreach ($parts as $part => $partContent) {
      $parts[$part] = (string)ShortcodesTask::processWithPlaceholders($partContent, $shortcodeLookupSource, $newsletter, $subscriber, $queue, $collector, $part);
    }

    $context = $newsletter->getWpPostId() !== null
      ? $this->personalizationContextBuilder->build($newsletter, $subscriber, $queue)
      : null;
    if ($this->isSentWithTracking($subscriber)) {
      foreach ($parts as $part => $content) {
        $parts[$part] = $this->newsletterLinks->replaceSubscriberDataWithPlaceholders($subscriber->getId(), $queue->getId(), $content, $collector, $part);
      }
    } elseif ($this->trackingEnabled) {
      // Same rule as in prepareNewsletterForSending(): withdrawn consent stops the reading operation itself.
      $resolveUntrackedUrl = function (string $url, string $part) use ($shortcodeLookupSource, $newsletter, $subscriber, $queue, $context): string {
        return $this->resolveUntrackedUrl($url, $part, $shortcodeLookupSource, $newsletter, $subscriber, $queue, $context);
      };
      $parts = $this->newsletterLinks->replaceHashedLinksWithUntrackedPlaceholders($this->getStoredLinkUrlsByHash($queue), $parts, $collector, $resolveUntrackedUrl);
    }

    if ($context !== null) {
      $this->guardOrderReviewUrlPersonalization($newsletter, $queue, array_values($parts), $context);
      foreach ($parts as $part => $content) {
        $parts[$part] = $this->templatePersonalizer->personalize($content, $context, $collector, $part);
      }
      // Empties markdown link targets that are still a whole token after the Personalizer, e.g. an
      // unregistered tag, so the recipient never sees a raw tag.
      $parts[PlaceholderCollector::PART_TEXT] = $this->personalizationTagLinkResolver->resolveMarkdownLinks(
        $parts[PlaceholderCollector::PART_TEXT],
        $context,
        function (string $url, string $token) use ($collector): string {
          return $collector->addTextUrl($url, $token);
        }
      );
    }

    return [
      'newsletter' => [
        'id' => $newsletter->getId(),
        'subject' => $parts[PlaceholderCollector::PART_SUBJECT],
        'body' => [
          'html' => $parts[PlaceholderCollector::PART_HTML],
          'text' => $parts[PlaceholderCollector::PART_TEXT],
        ],
      ],
      'substitutions' => $collector->getValues(),
    ];
  }

  /**
   * @param array<string, mixed> $context
   */
  private function applyDeprecatedAutomationPersonalizationFilter(string $hookName, string $content, array $context): string {
    if (!$this->hasAutomationPersonalizationFilter($hookName)) {
      return $content;
    }

    $this->wp->deprecatedHook(
      $hookName,
      self::DEPRECATED_AUTOMATION_PERSONALIZATION_FILTERS_VERSION,
      '',
      'This filter is deprecated and will be removed in a future MailPoet release. '
        . 'Migrate custom personalization to email editor personalization tags. '
        . 'Use mailpoet_automation_email_personalization_context if you need to extend the personalization context.'
    );

    $filtered = $this->wp->applyFilters($hookName, $content, $context);
    return is_string($filtered) ? $filtered : $content;
  }

  private function hasAutomationPersonalizationFilter(string $hookName): bool {
    return $this->wp->hasFilter($hookName) !== false;
  }

  /**
   * @param array<int|string, mixed> $contentParts
   * @param array<string, mixed> $context
   */
  private function guardOrderReviewUrlPersonalization(
    NewsletterEntity $newsletter,
    SendingQueueEntity $queue,
    array $contentParts,
    array $context
  ): void {
    // The email uses no order review link when neither the content carries the token
    // nor the queue tracks it as a stored link (for tracked recipients the content
    // holds only a hash and the token lives in newsletter_links).
    if (!$this->contentContainsOrderReviewUrlToken($contentParts) && !$this->queueTracksOrderReviewUrlLink($queue)) {
      return;
    }

    if ($this->orderReviewUrl->getUrl($context) !== '') {
      return;
    }

    $message = __('Cannot send the email because WooCommerce cannot generate an order review link for this order.', 'mailpoet');
    $this->failOrderReviewUrlSend($newsletter, $queue, $message);
    throw NewsletterProcessingException::create()->withMessage($message);
  }

  /** @param mixed $content */
  private function contentContainsOrderReviewUrlToken($content): bool {
    if (is_array($content)) {
      foreach ($content as $contentPart) {
        if ($this->contentContainsOrderReviewUrlToken($contentPart)) {
          return true;
        }
      }
      return false;
    }

    if (!is_string($content)) {
      return false;
    }

    $normalizedContent = rawurldecode(str_replace('\\/', '/', $content));
    return strpos($normalizedContent, '[woocommerce/order-review-url]') !== false;
  }

  /**
   * A queue's links do not change while it is sending, so they are loaded once per queue
   * instead of once per recipient.
   *
   * @return array<string, string>
   */
  private function getStoredLinkUrlsByHash(SendingQueueEntity $queue): array {
    $queueId = (int)$queue->getId();
    if (!isset($this->storedLinkUrlsByQueue[$queueId])) {
      $this->storedLinkUrlsByQueue[$queueId] = $this->newsletterLinks->getUrlsByHash($queueId);
    }
    return $this->storedLinkUrlsByQueue[$queueId];
  }

  private function queueTracksOrderReviewUrlLink(SendingQueueEntity $queue): bool {
    $queueId = (int)$queue->getId();
    if (!isset($this->orderReviewUrlLinkByQueue[$queueId])) {
      $this->orderReviewUrlLinkByQueue[$queueId] = $this->newsletterLinkRepository->findOneBy([
        'queue' => $queueId,
        'url' => '[woocommerce/order-review-url]',
      ]) !== null;
    }
    return $this->orderReviewUrlLinkByQueue[$queueId];
  }

  private function failOrderReviewUrlSend(
    NewsletterEntity $newsletter,
    SendingQueueEntity $queue,
    string $message
  ): void {
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_NEWSLETTERS)->error(
      $message,
      [
        'newsletter_id' => $newsletter->getId(),
        'queue_id' => $queue->getId(),
      ]
    );
    $this->sendingQueuesRepository->pause($queue);
  }

  public function markNewsletterAsSent(NewsletterEntity $newsletter, ?\DateTimeInterface $sentAt = null) {
    // if it's a standard or notification history newsletter, update its status
    if (
      $newsletter->getType() === NewsletterEntity::TYPE_STANDARD ||
       $newsletter->getType() === NewsletterEntity::TYPE_NOTIFICATION_HISTORY
    ) {
      $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
      $newsletter->setSentAt($sentAt ?? Carbon::now()->millisecond(0));
      $this->newslettersRepository->persist($newsletter);
      $this->newslettersRepository->flush();
    }
  }

  public function stopNewsletterPreProcessing($errorCode = null) {
    MailerLog::processError(
      'queue_save',
      __('There was an error processing your newsletter during sending. If possible, please contact us and report this issue.', 'mailpoet'),
      $errorCode
    );
  }

  /**
   * @param NewsletterEntity $newsletter
   * @param array $renderedNewsletters - The pre-processed renderered newsletters, before link tracking has been added or shortcodes have been processed.
   *
   * @return string
   */
  public function calculateCampaignId(NewsletterEntity $newsletter, array $renderedNewsletters): string {
    $relevantContent = [
      $newsletter->getId(),
      $newsletter->getSubject(),
    ];

    if (isset($renderedNewsletters['text'])) {
      $relevantContent[] = $renderedNewsletters['text'];
    }

    // The text version of emails contains just the alt text of images, which could be the same for multiple images. In order to ensure
    // campaign IDs change when images change, we should consider all image URLs.
    if (isset($renderedNewsletters['html'])) {
      $html = pQuery::parseStr($renderedNewsletters['html']);
      foreach ($html->query('img') as $imageNode) {
        $src = $imageNode->getAttribute('src');
        if (is_string($src)) {
          $relevantContent[] = $src;
        }
      }
    }
    return substr(md5(implode('|', $relevantContent)), 0, 16);
  }

  /**
   * This method recovers the scheduled task and newsletter from a state when sending cannot proceed.
   */
  private function recoverFromInvalidState(ScheduledTaskEntity $task): void {
    // When newsletter does not exist, we need to remove the scheduled task and sending queue.
    $queue = $task->getSendingQueue();
    $newsletter = $queue ? $queue->getNewsletter() : null;
    if (!$newsletter) {
      $this->scheduledTasksRepository->remove($task);
      if ($queue) {
        $this->sendingQueuesRepository->remove($queue);
      }
      $this->sendingQueuesRepository->flush();
      return;
    }

    // Only deleted newsletter or newsletter with unexpected state should pass here.
    // Because this state cannot proceed with sending, we need to pause the scheduled task.
    $task->setStatus(ScheduledTaskEntity::STATUS_PAUSED);
    $this->scheduledTasksRepository->flush();
  }
}
