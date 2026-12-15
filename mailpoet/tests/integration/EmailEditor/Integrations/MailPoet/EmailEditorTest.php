<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use MailPoet\Config\AccessControl;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets\EmailPresetPostType;
use MailPoet\Entities\FeatureFlagEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Features\FeatureFlagsRepository;
use MailPoet\Features\FeaturesController;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\WP\Functions as WPFunctions;

class EmailEditorTest extends \MailPoetTest {
  /** @var EmailEditor */
  private $emailEditor;

  /** @var int[] */
  private $wpPostIds = [];

  public function _before() {
    $this->emailEditor = $this->diContainer->get(EmailEditor::class);
  }

  public function testItRegistersMailPoetEmailPostType() {
    $this->emailEditor->initialize();
    Email_Editor_Container::container()->get(Email_Editor::class)->initialize();
    $postTypes = get_post_types();
    $this->assertArrayHasKey('mailpoet_email', $postTypes);
  }

  public function testItRegistersThePresetPostTypeOnlyWhenTheFeatureIsEnabled() {
    $postTypes = array_column($this->emailEditor->addEmailPostType([]), 'name');
    verify($postTypes)->equals([EmailEditor::MAILPOET_EMAIL_POST_TYPE]);

    $this->setEmailPresetsFlag(true);
    $definitions = array_column($this->emailEditor->addEmailPostType([]), null, 'name');
    verify(array_keys($definitions))->equals([EmailEditor::MAILPOET_EMAIL_POST_TYPE, EmailPresetPostType::NAME]);
    verify($definitions[EmailPresetPostType::NAME]['args']['capabilities'])->equals($definitions[EmailEditor::MAILPOET_EMAIL_POST_TYPE]['args']['capabilities']);
  }

  public function testItRegistersTheSaveAsPresetActionOnlyWhenTheFeatureIsEnabled() {
    $callback = [$this->emailEditor, 'registerEntityActions'];
    $this->emailEditor->initialize();
    verify(has_action('wp_entity_actions_api_init', $callback))->false();

    $this->setEmailPresetsFlag(true);
    $this->emailEditor->initialize();
    verify(has_action('wp_entity_actions_api_init', $callback))->equals(10);
  }

  public function testItRegistersSaveAsPresetForEmailsWithTheEditorsActionsModule() {
    $wp = $this->createMock(WPFunctions::class);
    $registered = [];
    $wp->expects($this->once())->method('wpRegisterEntityActions')->willReturnCallback(
      function (...$args) use (&$registered): array {
        $registered = $args;
        return [];
      }
    );
    $this->getServiceWithOverrides(EmailEditor::class, ['wp' => $wp])->registerEntityActions();

    [$origin, $kind, $name, $actions, $scriptModule] = $registered;
    verify([$origin, $kind, $name])->equals(['mailpoet', 'postType', EmailEditor::MAILPOET_EMAIL_POST_TYPE]);
    // The id must match saveAsPresetAction.id in save-as-preset-action.tsx.
    verify(array_column($actions, 'id'))->equals(['mailpoet-save-as-preset']);
    verify($scriptModule)->equals(Email_Editor::ENTITY_ACTIONS_SCRIPT_MODULE_ID);
  }

  public function testItOpensTheEditorForPresetsOnlyWhenTheFeatureIsEnabled() {
    $renderer = $this->createMock(EditorPageRenderer::class);
    $emailEditor = $this->getServiceWithOverrides(EmailEditor::class, ['editorPageRenderer' => $renderer]);
    $this->setCurrentScreen('post');
    $preset = new \WP_Post((object)['post_type' => EmailPresetPostType::NAME]);
    $renderer->expects($this->once())->method('render');

    $this->assertFalse($emailEditor->replaceEditor(false, $preset));
    $this->setEmailPresetsFlag(true);
    $this->assertTrue($emailEditor->replaceEditor(false, $preset));
  }

  public function testItRendersEditorOnlyOnceWhenReplaceEditorFilterIsReentered() {
    $renderer = $this->createMock(EditorPageRenderer::class);
    $emailEditor = $this->getServiceWithOverrides(EmailEditor::class, ['editorPageRenderer' => $renderer]);
    $this->setCurrentScreen('post');
    $post = new \WP_Post((object)['post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE]);

    // Simulates WP_Screen::get() firing the filter again while render() is printing the admin header
    $nestedResult = null;
    $renderer->expects($this->once())->method('render')->willReturnCallback(
      function () use (&$nestedResult, $emailEditor, $post) {
        $nestedResult = $emailEditor->replaceEditor(false, $post);
      }
    );

    $this->assertTrue($emailEditor->replaceEditor(false, $post));
    $this->assertTrue($nestedResult);
  }

  public function testSavingOnlyEmailContentMarksNewsletterAsUpdated() {
    $this->emailEditor->initialize();
    Email_Editor_Container::container()->get(Email_Editor::class)->initialize();
    wp_set_current_user(1);
    $wpPostId = wp_insert_post([
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => 'draft',
      'post_content' => '<!-- wp:paragraph --><p>Old content</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($wpPostId);
    $this->wpPostIds[] = $wpPostId;
    $newsletter = (new NewsletterFactory())->withWpPostId($wpPostId)->create();
    $oldUpdatedAt = new \DateTimeImmutable('2020-01-01 00:00:00');
    $this->setUpdatedAtForEntity($newsletter, $oldUpdatedAt);

    $request = new \WP_REST_Request('PUT', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE . '/' . $wpPostId);
    $request->set_body_params(['content' => '<!-- wp:paragraph --><p>New content</p><!-- /wp:paragraph -->']);
    $response = $this->getRestServer()->dispatch($request);
    $this->assertSame(200, $response->get_status());

    $this->entityManager->clear();
    $newsletter = $this->entityManager->find(NewsletterEntity::class, $newsletter->getId());
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    $updatedAt = $newsletter->getUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $updatedAt);
    $this->assertGreaterThan($oldUpdatedAt->getTimestamp(), $updatedAt->getTimestamp());
  }

  public function testUsersWithoutTheManageEmailsPermissionCannotChangeEmails() {
    $this->initializeEmailEditor();
    $wpPostId = $this->createEmail();
    wp_set_current_user($this->createUserWithoutManageEmailsPermission());

    $this->assertFalse(current_user_can('edit_post', $wpPostId));
    $request = new \WP_REST_Request('PUT', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE . '/' . $wpPostId);
    $request->set_body_params(['content' => '<!-- wp:paragraph --><p>New content</p><!-- /wp:paragraph -->']);
    $response = $this->getRestServer()->dispatch($request);

    $this->assertSame(403, $response->get_status());
    $post = get_post($wpPostId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    $this->assertStringContainsString('Old content', $post->post_content); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testUsersWithoutTheManageEmailsPermissionCannotCreateEmails() {
    $this->initializeEmailEditor();
    wp_set_current_user($this->createUserWithoutManageEmailsPermission());

    $title = 'New email ' . uniqid();
    $request = new \WP_REST_Request('POST', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE);
    $request->set_body_params(['title' => $title, 'status' => 'draft']);
    $response = $this->getRestServer()->dispatch($request);

    $this->assertSame(403, $response->get_status());
    $this->assertSame([], get_posts(['post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE, 'post_status' => 'any', 'title' => $title]));
  }

  public function testUsersWithoutTheManageEmailsPermissionCannotReadTheirOwnEmails() {
    $this->initializeEmailEditor();
    $authorId = $this->createUserWithRole('author');
    $wpPostId = $this->createEmail($authorId);
    wp_set_current_user($authorId);

    $this->assertFalse(current_user_can('read_post', $wpPostId));
    $request = new \WP_REST_Request('GET', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE . '/' . $wpPostId);
    $response = $this->getRestServer()->dispatch($request);

    $this->assertSame(403, $response->get_status());
  }

  public function testUsersWithoutTheManageEmailsPermissionCannotDeleteEmails() {
    $this->initializeEmailEditor();
    $wpPostId = $this->createEmail();
    wp_set_current_user($this->createUserWithoutManageEmailsPermission());

    $this->assertFalse(current_user_can('delete_post', $wpPostId));
    $request = new \WP_REST_Request('DELETE', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE . '/' . $wpPostId);
    $response = $this->getRestServer()->dispatch($request);

    $this->assertSame(403, $response->get_status());
    $this->assertSame('draft', get_post_status($wpPostId));
  }

  public function testUsersWithTheManageEmailsPermissionCanChangeEmails() {
    $this->initializeEmailEditor();
    $wpPostId = $this->createEmail();
    $editorId = $this->createUserWithRole('editor');
    (new \WP_User($editorId))->add_cap(AccessControl::PERMISSION_MANAGE_EMAILS);
    wp_set_current_user($editorId);

    $request = new \WP_REST_Request('PUT', '/wp/v2/' . EmailEditor::MAILPOET_EMAIL_POST_TYPE . '/' . $wpPostId);
    $request->set_body_params(['content' => '<!-- wp:paragraph --><p>New content</p><!-- /wp:paragraph -->']);
    $response = $this->getRestServer()->dispatch($request);

    $this->assertSame(200, $response->get_status());
    $post = get_post($wpPostId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    $this->assertStringContainsString('New content', $post->post_content); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  private function initializeEmailEditor(): void {
    $this->emailEditor->initialize();
    Email_Editor_Container::container()->get(Email_Editor::class)->initialize();
  }

  private function createEmail(int $authorId = 1): int {
    $wpPostId = wp_insert_post([
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => 'draft',
      'post_author' => $authorId,
      'post_content' => '<!-- wp:paragraph --><p>Old content</p><!-- /wp:paragraph -->',
    ]);
    $this->assertIsInt($wpPostId);
    $this->wpPostIds[] = $wpPostId;
    (new NewsletterFactory())->withWpPostId($wpPostId)->create();
    return $wpPostId;
  }

  private function createUserWithoutManageEmailsPermission(): int {
    $userId = $this->createUserWithRole('editor');
    (new \WP_User($userId))->add_cap(AccessControl::PERMISSION_MANAGE_EMAILS, false);
    return $userId;
  }

  private function createUserWithRole(string $role): int {
    $suffix = uniqid();
    return (int)$this->tester->createWordPressUser("email-editor-{$role}-{$suffix}@localhost.test", $role);
  }

  private function getRestServer(): \WP_REST_Server {
    global $wp_rest_server;
    $wp_rest_server = new \WP_REST_Server();
    do_action('rest_api_init', $wp_rest_server);
    return $wp_rest_server;
  }

  private function setEmailPresetsFlag(bool $value): void {
    $this->diContainer->get(FeatureFlagsRepository::class)->createOrUpdate([
      'name' => FeaturesController::FEATURE_EMAIL_PRESETS,
      'value' => $value,
    ]);
    $this->diContainer->get(FeaturesController::class)->resetCache();
  }

  private function setCurrentScreen(string $hookName): void {
    if (!function_exists('set_current_screen')) {
      require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
      require_once ABSPATH . 'wp-admin/includes/screen.php';
    }
    set_current_screen($hookName);
  }

  public function _after() {
    parent::_after();
    if (function_exists('set_current_screen')) {
      set_current_screen('front');
    }
    remove_filter('woocommerce_email_editor_post_types', [$this->emailEditor, 'addEmailPostType']);
    remove_action('wp_entity_actions_api_init', [$this->emailEditor, 'registerEntityActions']);
    $this->truncateEntity(NewsletterEntity::class);
    $this->truncateEntity(FeatureFlagEntity::class);
    $this->diContainer->get(FeaturesController::class)->resetCache();
    global $wp_rest_server;
    $wp_rest_server = null;
    foreach ($this->wpPostIds as $wpPostId) {
      wp_delete_post($wpPostId, true);
    }
  }
}
