<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Personalizer;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\Renderer;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailEditor;
use MailPoet\EmailEditor\Integrations\MailPoet\Patterns\PatternsController;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTagManager;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationTagLinkResolver;
use MailPoet\EmailEditor\Integrations\MailPoet\Templates\TemplatesController;
use MailPoet\InvalidStateException;
use MailPoet\Mailer\MailerFactory;
use MailPoet\Mailer\MetaInfo;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Preview\SendPreviewController;
use MailPoet\Newsletter\Preview\SendPreviewException;
use MailPoet\WP\Functions as WPFunctions;

class EmailPresetsController {
  const GROUP_ALL = 'all';
  const GROUP_TRASH = 'trash';
  const SOURCE_BUILT_IN = 'mailpoet';
  const SOURCE_SAVED = 'saved';
  private const META_ROBOTS = '<meta name="robots" content="noindex, nofollow" />';

  private WPFunctions $wp;

  private TemplatesController $templatesController;

  private NewslettersRepository $newslettersRepository;

  private MailerFactory $mailerFactory;

  private MetaInfo $mailerMetaInfo;

  private PersonalizationTagLinkResolver $linkResolver;

  private PersonalizationTagManager $personalizationTagManager;

  private SendPreviewController $sendPreviewController;

  private PatternsController $patternsController;

  public function __construct(
    WPFunctions $wp,
    TemplatesController $templatesController,
    NewslettersRepository $newslettersRepository,
    MailerFactory $mailerFactory,
    MetaInfo $mailerMetaInfo,
    PersonalizationTagLinkResolver $linkResolver,
    PersonalizationTagManager $personalizationTagManager,
    SendPreviewController $sendPreviewController,
    PatternsController $patternsController
  ) {
    $this->wp = $wp;
    $this->templatesController = $templatesController;
    $this->newslettersRepository = $newslettersRepository;
    $this->mailerFactory = $mailerFactory;
    $this->mailerMetaInfo = $mailerMetaInfo;
    $this->linkResolver = $linkResolver;
    $this->personalizationTagManager = $personalizationTagManager;
    $this->sendPreviewController = $sendPreviewController;
    $this->patternsController = $patternsController;
  }

  public function getPreset(int $postId, bool $includeTrashed = false): ?\WP_Post {
    $post = $this->wp->getPost($postId);
    if (!$post instanceof \WP_Post || $post->post_type !== EmailPresetPostType::NAME) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return null;
    }
    if (!$includeTrashed && $post->post_status === 'trash') { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return null;
    }
    return $post;
  }

  /**
   * A block email or a preset that can be saved as a new preset.
   */
  public function getSource(int $postId): ?\WP_Post {
    $post = $this->wp->getPost($postId);
    if (!$post instanceof \WP_Post || $post->post_status === 'trash') { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return null;
    }
    if (!in_array($post->post_type, EmailEditor::EDITOR_POST_TYPES, true)) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return null;
    }
    return $post;
  }

  /**
   * Creates a blank preset, or a copy of a block email or another preset.
   */
  public function create(string $title, ?\WP_Post $source = null): int {
    $meta = $source ? $this->getSourceMeta($source) : [];
    $meta['_wp_page_template'] = $source ? $this->getTemplateSlug($source) : $this->templatesController->getDefaultTemplateSlug();
    return $this->insert($title, $source ? $source->post_content : '', $meta); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  /**
   * @return array{name: string, title: string, description: string, categories: string[]}|null
   */
  public function getBuiltInPreset(string $name): ?array {
    foreach ($this->patternsController->getBuiltInPresets() as $preset) {
      if ($preset['name'] === $name) {
        return $preset;
      }
    }
    return null;
  }

  /**
   * Built-in presets are read-only, so users customize a copy. The copy gets the content
   * emails get from the pattern, not its preview with placeholder products.
   *
   * @param array{name: string, title: string} $preset
   */
  public function duplicateBuiltIn(array $preset): int {
    $content = $this->patternsController->getPatternContent($preset['name']);
    if ($content === null) {
      throw InvalidStateException::create()->withMessage('Could not find the built-in email preset: ' . $preset['name']);
    }
    return $this->insert($this->getCopyTitle($preset['title']), $content, ['_wp_page_template' => $this->templatesController->getDefaultTemplateSlug()]);
  }

  public function duplicate(\WP_Post $preset): int {
    return $this->create($this->getCopyTitle($preset->post_title), $preset); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function rename(\WP_Post $preset, string $title): void {
    $result = $this->wp->wpUpdatePost($this->wp->wpSlash(['ID' => $preset->ID, 'post_title' => $title]), true);
    if ($result instanceof \WP_Error) {
      throw InvalidStateException::create()->withMessage('Could not rename the email preset: ' . $result->get_error_message());
    }
  }

  public function trash(\WP_Post $preset): bool {
    return (bool)$this->wp->wpTrashPost($preset->ID);
  }

  public function restore(\WP_Post $preset): bool {
    // WordPress restores trashed posts as drafts, but presets are always private.
    $keepStatus = function ($newStatus, $postId) use ($preset) {
      return (int)$postId === $preset->ID ? EmailPresetPostType::STATUS : $newStatus;
    };
    $this->wp->addFilter('wp_untrash_post_status', $keepStatus, 10, 2);
    try {
      return (bool)$this->wp->wpUntrashPost($preset->ID);
    } finally {
      $this->wp->removeFilter('wp_untrash_post_status', $keepStatus);
    }
  }

  public function delete(\WP_Post $preset): bool {
    return (bool)$this->wp->wpDeletePost($preset->ID, true);
  }

  /**
   * Built-in presets have no date, so they come after saved ones unless sorted by name.
   *
   * @param array{group?: string, source?: string, search?: string, orderby?: string, order?: string, page?: int, per_page?: int} $args
   * @return array{items: array<\WP_Post|array{name: string, title: string, description: string, categories: string[]}>, count: int, groups: array<string, int>}
   */
  public function list(array $args): array {
    $isTrash = ($args['group'] ?? self::GROUP_ALL) === self::GROUP_TRASH;
    // The Trash holds only saved presets, so a source filter doesn't apply there.
    $source = $isTrash ? '' : ($args['source'] ?? '');
    $search = $args['search'] ?? '';
    $isAscending = strtolower($args['order'] ?? '') === 'asc';
    $isByTitle = ($args['orderby'] ?? '') === 'title';
    $perPage = max(1, $args['per_page'] ?? 20);
    $offset = (max(1, $args['page'] ?? 1) - 1) * $perPage;

    $saved = [];
    $savedCount = 0;
    if ($source !== self::SOURCE_BUILT_IN) {
      // The saved presets before the page are loaded too, to know how many built-in ones go before it.
      $query = $this->wp->wpQuery([
        'post_type' => EmailPresetPostType::NAME,
        'post_status' => $isTrash ? 'trash' : EmailPresetPostType::STATUS,
        's' => $search,
        // The content is block markup, so searching it matches every preset.
        'search_columns' => ['post_title'],
        'orderby' => $isByTitle ? 'title' : 'modified',
        'order' => $isAscending ? 'ASC' : 'DESC',
        'posts_per_page' => $offset + $perPage,
        'ignore_sticky_posts' => true,
      ]);
      $saved = array_values(array_filter($query->posts ?: [], function ($post): bool {
        return $post instanceof \WP_Post;
      }));
      $savedCount = (int)$query->found_posts; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }

    $allBuiltIn = $this->patternsController->getBuiltInPresets();
    $builtIn = [];
    if (!$isTrash && $source !== self::SOURCE_SAVED) {
      $builtIn = array_values(array_filter($allBuiltIn, function (array $preset) use ($search): bool {
        return $search === '' || mb_stripos($preset['title'], $search) !== false;
      }));
    }

    $items = array_merge($saved, $builtIn);
    if ($isByTitle) {
      $items = $this->mergeByTitle($saved, $builtIn, $isAscending);
    }

    $counts = $this->wp->wpCountPosts(EmailPresetPostType::NAME, 'readable');
    return [
      'items' => array_slice($items, $offset, $perPage),
      'count' => $savedCount + count($builtIn),
      'groups' => [
        self::GROUP_ALL => (int)($counts->{EmailPresetPostType::STATUS} ?? 0) + count($allBuiltIn),
        self::GROUP_TRASH => (int)($counts->trash ?? 0),
      ],
    ];
  }

  /**
   * Renders the preset with the current WordPress user as the recipient.
   *
   * @return array{subject: string, html: string, text: string}
   */
  public function render(\WP_Post $preset): array {
    $subject = (string)$this->wp->getPostMeta($preset->ID, EmailPresetPostType::META_SUBJECT, true);
    if ($subject === '') {
      $subject = $preset->post_title; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
    $preheader = (string)$this->wp->getPostMeta($preset->ID, EmailPresetPostType::META_PREHEADER, true);
    return $this->renderEmail($subject, function (Renderer $renderer, string $language) use ($preset, $subject, $preheader): array {
      return $renderer->render($preset, $subject, $preheader, $language, self::META_ROBOTS);
    });
  }

  /**
   * Renders the pattern's preview content, the same way as a saved preset.
   *
   * @param array{name: string, title: string} $preset
   * @return array{subject: string, html: string, text: string}|null
   */
  public function renderBuiltIn(array $preset): ?array {
    $content = $this->patternsController->getPatternPreviewContent($preset['name']);
    if ($content === null) {
      return null;
    }
    $templateSlug = $this->templatesController->getDefaultTemplateSlug();
    return $this->renderEmail($preset['title'], function (Renderer $renderer, string $language) use ($content, $templateSlug, $preset): array {
      return $renderer->render_from_content($content, $templateSlug, $preset['title'], '', $language, self::META_ROBOTS);
    });
  }

  public function sendPreview(\WP_Post $preset, string $emailAddress): void {
    $rendered = $this->render($preset);
    $result = $this->mailerFactory->getDefaultMailer()->send(
      [
        'subject' => $rendered['subject'],
        'body' => ['html' => $rendered['html'], 'text' => $rendered['text']],
      ],
      $emailAddress,
      [
        'unsubscribe_url' => $this->wp->homeUrl(),
        'meta' => $this->mailerMetaInfo->getPreviewMetaInfo(),
      ]
    );
    if ($result['response'] === false) {
      throw new SendPreviewException(sprintf(
        // translators: %s contains the actual error message.
        __('The email could not be sent: %s', 'mailpoet'),
        $result['error']->getMessage()
      ));
    }
  }

  public function getEditUrl(int $postId): string {
    return $this->wp->adminUrl('post.php?post=' . $postId . '&action=edit');
  }

  /**
   * @param callable(Renderer, string): array $render Returns Renderer::render()'s result.
   * @return array{subject: string, html: string, text: string}
   */
  private function renderEmail(string $subject, callable $render): array {
    // Without the MailPoet context, the coupon block renders nothing instead of its placeholder.
    $contextFilter = function (array $context): array {
      return array_merge($context, [
        'integration' => 'mailpoet',
        'is_real_send' => false,
        'is_preview' => true,
      ]);
    };
    $this->wp->addFilter('woocommerce_email_editor_rendering_email_context', $contextFilter);
    try {
      $rendered = $render(Email_Editor_Container::container()->get(Renderer::class), (string)$this->wp->getBloginfo('language'));
    } finally {
      $this->wp->removeFilter('woocommerce_email_editor_rendering_email_context', $contextFilter);
    }

    $context = $this->sendPreviewController->addSampleDataToContext([
      'recipient_email' => $this->wp->wpGetCurrentUser()->user_email, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      'is_preview' => true,
    ]);
    $this->personalizationTagManager->extendPersonalizationTagsByAllSubjects();
    $personalizer = Email_Editor_Container::container()->get(Personalizer::class);
    $personalizer->set_context($context);
    $text = $personalizer->personalize_content((string)$rendered['text'], Personalizer::RENDERING_CONTEXT_TEXT);

    return [
      'subject' => $personalizer->personalize_content($subject, Personalizer::RENDERING_CONTEXT_TEXT),
      'html' => $personalizer->personalize_content((string)$rendered['html'], Personalizer::RENDERING_CONTEXT_HTML),
      'text' => $this->linkResolver->resolveMarkdownLinks($text, $context),
    ];
  }

  /**
   * Places the built-in presets, already sorted by name, between the saved ones from the database.
   *
   * @param \WP_Post[] $saved
   * @param array<array{name: string, title: string, description: string, categories: string[]}> $builtIn
   * @return array<\WP_Post|array{name: string, title: string, description: string, categories: string[]}>
   */
  private function mergeByTitle(array $saved, array $builtIn, bool $isAscending): array {
    $direction = $isAscending ? 1 : -1;
    // Close to how MySQL sorts the saved presets: É sorts like E, and case is ignored in any alphabet.
    $compare = function (string $a, string $b) use ($direction): int {
      return $direction * strcmp(mb_strtolower($this->wp->removeAccents($a), 'UTF-8'), mb_strtolower($this->wp->removeAccents($b), 'UTF-8'));
    };
    usort($builtIn, function (array $a, array $b) use ($compare): int {
      return $compare($a['title'], $b['title']);
    });
    $items = [];
    while ($saved && $builtIn) {
      $isSavedFirst = $compare($saved[0]->post_title, $builtIn[0]['title']) <= 0; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $items[] = $isSavedFirst ? array_shift($saved) : array_shift($builtIn);
    }
    return array_merge($items, $saved, $builtIn);
  }

  private function getCopyTitle(string $title): string {
    // translators: %s is the name of the preset that was copied.
    return sprintf(__('Copy of %s', 'mailpoet'), $title);
  }

  /**
   * @param array<string, string> $meta
   */
  private function insert(string $title, string $content, array $meta): int {
    // WordPress unslashes post data on save, which would break escaped block attributes.
    $postId = $this->wp->wpInsertPost($this->wp->wpSlash([
      'post_type' => EmailPresetPostType::NAME,
      'post_status' => EmailPresetPostType::STATUS,
      'post_author' => $this->wp->getCurrentUserId(),
      'post_title' => $title,
      'post_content' => $content,
      'meta_input' => $meta,
    ]), true);
    if ($postId instanceof \WP_Error) {
      throw InvalidStateException::create()->withMessage('Could not create the email preset: ' . $postId->get_error_message());
    }
    return (int)$postId;
  }

  /**
   * @return array<string, string>
   */
  private function getSourceMeta(\WP_Post $source): array {
    if ($source->post_type === EmailPresetPostType::NAME) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $meta = [];
      foreach (EmailPresetPostType::META_KEYS as $metaKey) {
        $meta[$metaKey] = (string)$this->wp->getPostMeta($source->ID, $metaKey, true);
      }
      return $meta;
    }
    $newsletter = $this->newslettersRepository->findOneBy(['wpPost' => $source->ID]);
    if (!$newsletter) {
      return [];
    }
    return [
      EmailPresetPostType::META_SUBJECT => $newsletter->getSubject(),
      EmailPresetPostType::META_PREHEADER => $newsletter->getPreheader(),
    ];
  }

  /**
   * WordPress stores 'default' for a template slug it does not know.
   */
  private function getTemplateSlug(\WP_Post $post): string {
    $slug = $this->wp->getPostMeta($post->ID, '_wp_page_template', true);
    if (!is_string($slug) || $slug === '' || $slug === 'default') {
      return $this->templatesController->getDefaultTemplateSlug();
    }
    return $slug;
  }
}
