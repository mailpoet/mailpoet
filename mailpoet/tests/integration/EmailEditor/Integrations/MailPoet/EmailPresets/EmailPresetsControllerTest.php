<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use MailPoet\EmailEditor\Integrations\MailPoet\Coupons\CouponBlock;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailEditor;
use MailPoet\Entities\FeatureFlagEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Features\FeatureFlagsRepository;
use MailPoet\Features\FeaturesController;
use MailPoet\Test\DataFactories\Newsletter;

class EmailPresetsControllerTest extends \MailPoetTest {
  private EmailPresetsController $controller;

  private int $userId;

  public function _before() {
    parent::_before();
    $this->diContainer->get(FeatureFlagsRepository::class)->createOrUpdate([
      'name' => FeaturesController::FEATURE_EMAIL_PRESETS,
      'value' => true,
    ]);
    $this->diContainer->get(FeaturesController::class)->resetCache();
    // The plugin booted with the flag off, so register the preset post type now.
    $this->diContainer->get(EmailEditor::class)->initialize();
    Email_Editor_Container::container()->get(Email_Editor::class)->initialize();

    $this->controller = $this->diContainer->get(EmailPresetsController::class);
    $this->userId = (int)$this->tester->createWordPressUser('email-presets-' . uniqid() . '@localhost.test', 'administrator');
    wp_set_current_user($this->userId);
  }

  public function testItCreatesABlankPrivatePresetWithTheDefaultTemplate(): void {
    $preset = $this->getPost($this->controller->create('Weekly digest'));

    verify($preset->post_type)->equals(EmailPresetPostType::NAME); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($preset->post_status)->equals(EmailPresetPostType::STATUS); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($preset->post_title)->equals('Weekly digest'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($preset->post_content)->equals(''); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify((int)$preset->post_author)->equals($this->userId); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify(get_post_meta($preset->ID, '_wp_page_template', true))->equals('newsletter');
  }

  public function testItCopiesContentTemplateSubjectAndPreheaderFromABlockEmail(): void {
    $emailId = $this->createBlockEmail('<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->', 'custom-template');
    (new Newsletter())->withSubject('Big sale')->withPreheader('Only today')->withWpPostId($emailId)->create();

    $presetId = $this->controller->create('Copy', $this->getPost($emailId));

    verify($this->getPost($presetId)->post_content)->stringContainsString('<p>Hello</p>'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify(get_post_meta($presetId, '_wp_page_template', true))->equals('custom-template');
    verify(get_post_meta($presetId, EmailPresetPostType::META_SUBJECT, true))->equals('Big sale');
    verify(get_post_meta($presetId, EmailPresetPostType::META_PREHEADER, true))->equals('Only today');
  }

  public function testItKeepsPersonalizationTagsInSubjectAndPreheader(): void {
    $emailId = $this->createBlockEmail('');
    (new Newsletter())
      ->withSubject('Hi <!--[user/firstname default="there"]-->, <b>sale</b>')
      ->withPreheader('For <!--[user/email]--> only<script>alert(1)</script>')
      ->withWpPostId($emailId)
      ->create();

    $presetId = $this->controller->create('Copy', $this->getPost($emailId));

    verify(get_post_meta($presetId, EmailPresetPostType::META_SUBJECT, true))->equals('Hi <!--[user/firstname default="there"]-->, sale');
    verify(get_post_meta($presetId, EmailPresetPostType::META_PREHEADER, true))->equals('For <!--[user/email]--> only');
  }

  public function testItKeepsEscapedCharactersWhenCopyingAnEmail(): void {
    if (is_multisite()) {
      // Without unfiltered_html, kses also encodes "&" in block attributes.
      grant_super_admin($this->userId);
      kses_init();
    }
    $content = '<!-- wp:paragraph {"metadata":{"name":"Tom \\u0026 Jerry"}} --><p>Hi</p><!-- /wp:paragraph -->';
    $emailId = $this->createBlockEmail($content);
    (new Newsletter())->withSubject('Tom \\ Jerry')->withWpPostId($emailId)->create();

    $presetId = $this->controller->create('Tom \\ Jerry', $this->getPost($emailId));

    $preset = $this->getPost($presetId);
    verify($preset->post_content)->equals($content); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($preset->post_title)->equals('Tom \\ Jerry'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify(get_post_meta($presetId, EmailPresetPostType::META_SUBJECT, true))->equals('Tom \\ Jerry');

    $this->controller->rename($preset, 'A \\ B');
    verify($this->getPost($presetId)->post_title)->equals('A \\ B'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItUsesTheDefaultTemplateWhenTheSourceTemplateIsUnknown(): void {
    $emailId = $this->createBlockEmail('', 'default');

    $presetId = $this->controller->create('Copy', $this->getPost($emailId));

    verify(get_post_meta($presetId, '_wp_page_template', true))->equals('newsletter');
  }

  public function testItDuplicatesAPresetWithItsSettings(): void {
    $presetId = $this->controller->create('Original');
    wp_update_post(['ID' => $presetId, 'post_content' => '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->']);
    update_post_meta($presetId, EmailPresetPostType::META_DESCRIPTION, 'Monday send');
    update_post_meta($presetId, EmailPresetPostType::META_SUBJECT, 'Hello');

    $copy = $this->getPost($this->controller->duplicate($this->getPost($presetId)));

    verify($copy->post_title)->equals('Copy of Original'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($copy->post_content)->stringContainsString('<p>Body</p>'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify(get_post_meta($copy->ID, EmailPresetPostType::META_DESCRIPTION, true))->equals('Monday send');
    verify(get_post_meta($copy->ID, EmailPresetPostType::META_SUBJECT, true))->equals('Hello');
  }

  public function testItRenamesAPreset(): void {
    $presetId = $this->controller->create('Old name');

    $this->controller->rename($this->getPost($presetId), 'New name');

    verify($this->getPost($presetId)->post_title)->equals('New name'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItRestoresATrashedPresetAsPrivate(): void {
    $presetId = $this->controller->create('Restore me');

    verify($this->controller->trash($this->getPost($presetId)))->true();
    verify(get_post_status($presetId))->equals('trash');
    verify($this->controller->getPreset($presetId))->null();

    verify($this->controller->restore($this->getPost($presetId)))->true();
    verify(get_post_status($presetId))->equals(EmailPresetPostType::STATUS);
  }

  public function testItDeletesAPresetPermanently(): void {
    $presetId = $this->controller->create('Delete me');

    verify($this->controller->delete($this->getPost($presetId)))->true();

    verify(get_post($presetId))->null();
  }

  public function testItListsPresetsWithSearchSortingAndGroups(): void {
    $alpha = $this->controller->create('Alpha digest');
    wp_update_post(['ID' => $alpha, 'post_content' => '<!-- wp:paragraph --><p>Our promo</p><!-- /wp:paragraph -->']);
    $beta = $this->controller->create('Beta promo');
    $trashed = $this->controller->create('Gone');
    $this->controller->trash($this->getPost($trashed));

    $all = $this->controller->list(['source' => EmailPresetsController::SOURCE_SAVED, 'orderby' => 'title', 'order' => 'asc']);
    verify(array_column($all['items'], 'ID'))->equals([$alpha, $beta]);
    verify($all['count'])->equals(2);
    verify($all['groups']['trash'])->equals(1);

    $search = $this->controller->list(['source' => EmailPresetsController::SOURCE_SAVED, 'search' => 'promo']);
    verify(array_column($search['items'], 'ID'))->equals([$beta]);

    $trash = $this->controller->list(['group' => 'trash']);
    verify(array_column($trash['items'], 'ID'))->equals([$trashed]);
  }

  public function testItListsBuiltInPresetsAfterSavedOnes(): void {
    $this->keepBuiltInPresets(['newsletter-content', 'welcome-email-content']);
    $saved = $this->controller->create('Zeta');

    $firstPage = $this->controller->list(['per_page' => 2, 'page' => 1]);
    verify($this->getTitles($firstPage['items']))->equals(['Zeta', 'Newsletter']);
    verify($firstPage['items'][0])->equals($this->getPost($saved));
    verify($firstPage['items'][1])->equals([
      'name' => 'newsletter-content',
      'title' => 'Newsletter',
      'description' => '',
      'categories' => ['Newsletter'],
    ]);
    verify($firstPage['count'])->equals(3);
    verify($firstPage['groups'])->equals(['all' => 3, 'trash' => 0]);

    $secondPage = $this->controller->list(['per_page' => 2, 'page' => 2]);
    verify($this->getTitles($secondPage['items']))->equals(['Welcome Email']);
  }

  public function testItFiltersAndSortsBuiltInPresets(): void {
    $this->keepBuiltInPresets(['newsletter-content', 'welcome-email-content']);
    $this->controller->create('Welcome back');
    $trashed = $this->controller->create('Gone');
    $this->controller->trash($this->getPost($trashed));

    $builtIn = $this->controller->list(['source' => EmailPresetsController::SOURCE_BUILT_IN, 'orderby' => 'title', 'order' => 'desc']);
    verify($this->getTitles($builtIn['items']))->equals(['Welcome Email', 'Newsletter']);
    verify($builtIn['count'])->equals(2);

    $saved = $this->controller->list(['source' => EmailPresetsController::SOURCE_SAVED]);
    verify($this->getTitles($saved['items']))->equals(['Welcome back']);

    $search = $this->controller->list(['search' => 'welcome']);
    verify($this->getTitles($search['items']))->equals(['Welcome back', 'Welcome Email']);

    $trash = $this->controller->list(['group' => 'trash']);
    verify($this->getTitles($trash['items']))->equals(['Gone']);

    // The Trash holds only saved presets, so a source filter left on must not hide them.
    $trashWithBuiltInFilter = $this->controller->list(['group' => 'trash', 'source' => EmailPresetsController::SOURCE_BUILT_IN]);
    verify($this->getTitles($trashWithBuiltInFilter['items']))->equals(['Gone']);
  }

  public function testItSortsSavedAndBuiltInPresetsByNameTogether(): void {
    $this->keepBuiltInPresets(['newsletter-content', 'welcome-email-content']);
    $this->controller->create('Zeta');
    $this->controller->create('Alpha');

    $firstPage = $this->controller->list(['orderby' => 'title', 'order' => 'asc', 'per_page' => 2, 'page' => 1]);
    verify($this->getTitles($firstPage['items']))->equals(['Alpha', 'Newsletter']);
    verify($firstPage['count'])->equals(4);

    $secondPage = $this->controller->list(['orderby' => 'title', 'order' => 'asc', 'per_page' => 2, 'page' => 2]);
    verify($this->getTitles($secondPage['items']))->equals(['Welcome Email', 'Zeta']);

    $descending = $this->controller->list(['orderby' => 'title', 'order' => 'desc', 'per_page' => 3]);
    verify($this->getTitles($descending['items']))->equals(['Zeta', 'Welcome Email', 'Newsletter']);
  }

  public function testItSortsAccentedNamesLikeTheDatabase(): void {
    $this->keepBuiltInPresets(['newsletter-content']);
    $this->controller->create('Zeta');
    $this->controller->create('Écho');

    $sorted = $this->controller->list(['orderby' => 'title', 'order' => 'asc']);
    verify($this->getTitles($sorted['items']))->equals(['Écho', 'Newsletter', 'Zeta']);
  }

  public function testItSortsNamesInOtherAlphabetsWithoutCase(): void {
    $this->keepBuiltInPresets(['newsletter-content']);
    add_filter('mailpoet_email_editor_integration_register_pattern', function ($patternData) {
      if (is_array($patternData) && is_array($patternData['properties']) && $patternData['name'] === 'mailpoet/newsletter-content') {
        $patternData['properties']['title'] = 'Бета';
      }
      return $patternData;
    });
    $this->controller->create('альфа');

    $sorted = $this->controller->list(['orderby' => 'title', 'order' => 'asc']);
    verify($this->getTitles($sorted['items']))->equals(['альфа', 'Бета']);
  }

  public function testItListsBuiltInPresetsThatFiltersOfferForPresets(): void {
    // A filter can keep only the patterns offered in the preset editor.
    add_filter('mailpoet_email_editor_integration_register_pattern', function ($patternData) {
      return in_array(EmailPresetPostType::NAME, $patternData['properties']['postTypes'] ?? [], true) ? $patternData : null;
    });

    verify($this->controller->getBuiltInPreset('newsletter-content'))->notNull();
  }

  public function testItDuplicatesABuiltInPresetAsASavedPreset(): void {
    $builtIn = $this->controller->getBuiltInPreset('welcome-email-content');
    $this->assertIsArray($builtIn);

    $copy = $this->getPost($this->controller->duplicateBuiltIn($builtIn));

    verify($copy->post_type)->equals(EmailPresetPostType::NAME); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($copy->post_status)->equals(EmailPresetPostType::STATUS); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($copy->post_title)->equals('Copy of Welcome Email'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($copy->post_content)->stringContainsString('<!--[mailpoet/site-title]-->'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify(get_post_meta($copy->ID, '_wp_page_template', true))->equals('newsletter');
  }

  /**
   * @group woo
   */
  public function testItCopiesTheEmailContentOfABuiltInPresetNotItsPreview(): void {
    $builtIn = $this->controller->getBuiltInPreset('abandoned-cart-content');
    $this->assertIsArray($builtIn);

    $copy = $this->getPost($this->controller->duplicateBuiltIn($builtIn));

    verify($copy->post_content)->stringContainsString('woocommerce/product-collection/cart-contents'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItRendersABuiltInPresetForTheCurrentUserLikeASavedOne(): void {
    add_filter('mailpoet_email_editor_integration_register_pattern', function ($patternData) {
      if ($patternData['name'] === 'mailpoet/welcome-email-content') {
        $patternData['properties']['content'] = '<!-- wp:paragraph --><p>Hi <!--[mailpoet/subscriber-email]--></p><!-- /wp:paragraph -->';
      }
      return $patternData;
    });
    $builtIn = $this->controller->getBuiltInPreset('welcome-email-content');
    $this->assertIsArray($builtIn);

    $rendered = $this->controller->renderBuiltIn($builtIn);
    $this->assertIsArray($rendered);

    $userEmail = (new \WP_User($this->userId))->user_email; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($rendered['subject'])->equals('Welcome Email');
    verify($rendered['html'])->stringContainsString('Hi ' . $userEmail);
    verify($this->controller->renderBuiltIn(['name' => 'unknown-pattern', 'title' => 'Unknown']))->null();
  }

  public function testItOnlyAcceptsBlockEmailsAndPresetsAsSources(): void {
    $postId = $this->tester->createPost(['post_type' => 'post', 'post_title' => 'Blog post'])->ID;
    $emailId = $this->createBlockEmail('');
    $presetId = $this->controller->create('Preset');

    verify($this->controller->getSource($postId))->null();
    verify($this->controller->getSource($emailId))->instanceOf(\WP_Post::class);
    verify($this->controller->getSource($presetId))->instanceOf(\WP_Post::class);
  }

  public function testItRendersThePresetForTheCurrentUser(): void {
    $presetId = $this->controller->create('Preview me');
    wp_update_post(['ID' => $presetId, 'post_content' => '<!-- wp:paragraph --><p>Hi <!--[mailpoet/subscriber-email]--></p><!-- /wp:paragraph -->']);
    update_post_meta($presetId, EmailPresetPostType::META_SUBJECT, 'Preview subject');

    $rendered = $this->controller->render($this->getPost($presetId));

    $userEmail = (new \WP_User($this->userId))->user_email; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($rendered['subject'])->equals('Preview subject');
    verify($rendered['html'])->stringContainsString('Hi ' . $userEmail);
    verify($rendered['text'])->stringContainsString('Hi ' . $userEmail);
  }

  public function testItRendersTheCouponPlaceholder(): void {
    $presetId = $this->controller->create('Coupon');
    $content = '<!-- wp:woocommerce/coupon-code {"source":"createNew"} --><div class="wp-block-woocommerce-coupon-code"><strong>' . CouponBlock::SAFE_PLACEHOLDER . '</strong></div><!-- /wp:woocommerce/coupon-code -->';
    wp_update_post(['ID' => $presetId, 'post_content' => wp_slash($content)]);
    $couponIdsBefore = $this->getCouponIds();

    $rendered = $this->controller->render($this->getPost($presetId));

    verify($rendered['html'])->stringContainsString(CouponBlock::SAFE_PLACEHOLDER);
    verify($this->getCouponIds())->equals($couponIdsBefore);
  }

  public function testItKeepsSubjectTagsInThePlainText(): void {
    $presetId = $this->controller->create('Subject tags');
    wp_update_post(['ID' => $presetId, 'post_content' => '<!-- wp:paragraph --><p>Order <!--[mailpoet/test-subject-tag]--></p><!-- /wp:paragraph -->']);
    $registerTag = function (Personalization_Tags_Registry $registry): Personalization_Tags_Registry {
      $registry->register(new Personalization_Tag('Test', 'mailpoet/test-subject-tag', 'Test', function (): string {
        return 'sample value';
      }));
      return $registry;
    };
    add_filter('mailpoet_automation_email_extend_personalization_tags', $registerTag);
    try {
      $rendered = $this->controller->render($this->getPost($presetId));
    } finally {
      remove_filter('mailpoet_automation_email_extend_personalization_tags', $registerTag);
    }

    verify($rendered['html'])->stringContainsString('Order sample value');
    verify($rendered['text'])->stringContainsString('Order sample value');
  }

  public function testItUsesAPreviewUrlThatDoesNotNeedRewriteRules(): void {
    $presetId = $this->controller->create('Preview URL');

    verify((string)get_permalink($presetId))->stringContainsString('?' . EmailPresetPostType::NAME . '=');
  }

  public function testItOffersTheTagsOfAllSubjectsForAPreset(): void {
    $presetId = $this->controller->create('Preset');
    $subjects = null;
    $captureSubjects = function ($registry, array $availableSubjects) use (&$subjects) {
      $subjects = $availableSubjects;
      return $registry;
    };
    add_filter('mailpoet_automation_email_extend_personalization_tags', $captureSubjects, 10, 2);
    try {
      do_action('woocommerce_email_editor_personalization_tags_for_post', $presetId);
    } finally {
      remove_filter('mailpoet_automation_email_extend_personalization_tags', $captureSubjects, 10);
    }

    verify($subjects)->arrayContains('woocommerce:order');
    verify($subjects)->arrayContains('woocommerce:customer');
  }

  public function testItRendersThePresetWithSampleData(): void {
    $presetId = $this->controller->create('Sample data');
    $sampleContext = null;
    $captureContext = function (array $context) use (&$sampleContext): array {
      $sampleContext = $context;
      return $context;
    };
    add_filter('mailpoet_automation_email_preview_sample_data', $captureContext);
    try {
      $this->controller->render($this->getPost($presetId));
    } finally {
      remove_filter('mailpoet_automation_email_preview_sample_data', $captureContext);
    }

    verify($sampleContext)->isArray();
    // The sample order and customer need WooCommerce, which the base CI job doesn't install.
    if (class_exists(\WC_Order::class)) {
      verify($sampleContext)->arrayHasKey('order');
      verify($sampleContext)->arrayHasKey('customer');
    }
  }

  private function getCouponIds(): array {
    return get_posts(['post_type' => 'shop_coupon', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']);
  }

  /**
   * @param string[] $names
   */
  private function keepBuiltInPresets(array $names): void {
    add_filter('mailpoet_email_editor_integration_register_pattern', function ($patternData) use ($names) {
      return in_array($patternData['name'], array_map(function (string $name): string {
        return 'mailpoet/' . $name;
      }, $names), true) ? $patternData : null;
    });
  }

  /**
   * @param array<\WP_Post|array{title: string}> $items
   * @return string[]
   */
  private function getTitles(array $items): array {
    return array_map(function ($item): string {
      return $item instanceof \WP_Post ? $item->post_title : $item['title']; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }, $items);
  }

  private function getPost(int $postId): \WP_Post {
    $post = get_post($postId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    return $post;
  }

  private function createBlockEmail(string $content, string $templateSlug = ''): int {
    $post = $this->tester->createPost([
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => 'draft',
      'post_author' => $this->userId,
      'post_title' => 'Email',
      'post_content' => wp_slash($content),
    ]);
    if ($templateSlug !== '') {
      update_post_meta($post->ID, '_wp_page_template', $templateSlug);
    }
    return $post->ID;
  }

  public function _after() {
    parent::_after();
    wp_set_current_user(0);
    $this->truncateEntity(NewsletterEntity::class);
    $this->truncateEntity(FeatureFlagEntity::class);
    // Not wp_delete_post(): WooCommerce HPOS blocks it when the ID matches a leftover order.
    global $wpdb;
    $presetIds = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", EmailPresetPostType::NAME));
    $wpdb->query($wpdb->prepare("DELETE pm FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s", EmailPresetPostType::NAME));
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE post_type = %s", EmailPresetPostType::NAME));
    foreach ($presetIds as $presetId) {
      clean_post_cache((int)$presetId);
    }
    remove_filter('woocommerce_email_editor_post_types', [$this->diContainer->get(EmailEditor::class), 'addEmailPostType']);
    unregister_post_type(EmailPresetPostType::NAME);
    $this->diContainer->get(FeaturesController::class)->resetCache();
  }
}
