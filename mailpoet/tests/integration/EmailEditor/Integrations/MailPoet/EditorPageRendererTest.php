<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet;

use Codeception\Stub;
use MailPoet\Analytics\Analytics;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\WP\Functions as WPFunctions;

class EditorPageRendererTest extends \MailPoetTest {
  /** @var array */
  private $originalGet = [];

  /** @var int|null */
  private $wpPostId = null;

  public function _before() {
    parent::_before();
    $this->originalGet = $_GET;
    // MailPoetTest::restoreGlobals() leaves this as [] after earlier tests, and core's script loader calls a method on it.
    $GLOBALS['wp_rest_server'] = null;
  }

  public function _after() {
    $_GET = $this->originalGet;
    if ($this->wpPostId !== null) {
      wp_delete_post($this->wpPostId, true);
    }
    parent::_after();
  }

  public function testItPrintsTheMailPoetVersionWithAnalyticsOff(): void {
    $scripts = $this->renderUntilTheInlineScriptData();

    verify($scripts['email_editor_integration'])->stringContainsString(
      'var mailpoet_version=' . wp_json_encode(MAILPOET_VERSION) . ';'
    );
  }

  public function testItLocksTheEmailForTheCurrentUser(): void {
    $this->renderUntilTheInlineScriptData();

    verify(get_post_meta((int)$this->wpPostId, '_edit_lock', true))->stringEndsWith(':1');
  }

  /**
   * @return array<string, string>
   */
  private function renderUntilTheInlineScriptData(): array {
    require_once ABSPATH . 'wp-admin/includes/admin.php';
    wp_set_current_user(1);
    $wpPostId = wp_insert_post([
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => 'draft',
      'post_content' => '',
    ]);
    $this->assertIsInt($wpPostId);
    $this->wpPostId = $wpPostId;
    (new NewsletterFactory())->withWpPostId($wpPostId)->create();
    $_GET['post'] = (string)$wpPostId;

    $scripts = [];
    $wp = Stub::make(WPFunctions::class, [
      'wpAddInlineScript' => function ($handle, $data) use (&$scripts) {
        $scripts[$handle] = $data;
        // The rest of render() prints the admin header, which a test can't do.
        throw new \LogicException('stop rendering');
      },
    ]);
    $renderer = $this->getServiceWithOverrides(EditorPageRenderer::class, [
      'wp' => $wp,
      'analytics' => $this->make(Analytics::class, ['isEnabled' => false]),
    ]);

    try {
      $renderer->render();
    } catch (\LogicException $e) {
      verify($e->getMessage())->same('stop rendering');
    }
    return $scripts;
  }
}
