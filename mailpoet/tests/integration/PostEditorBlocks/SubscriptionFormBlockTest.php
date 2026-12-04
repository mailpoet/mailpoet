<?php declare(strict_types = 1);

namespace MailPoet\PostEditorBlocks;

use MailPoet\Config\Renderer;
use MailPoet\Entities\FormEntity;
use MailPoet\Form\FormsRepository;
use MailPoet\Test\DataFactories\Form as FormFactory;
use MailPoet\WP\Functions as WPFunctions;

class SubscriptionFormBlockTest extends \MailPoetTest {
  private const SCRIPT_HANDLE = 'mailpoet-block-form-block-js';

  /** @var SubscriptionFormBlock */
  private $block;

  public function _before() {
    parent::_before();
    $this->block = new SubscriptionFormBlock(
      $this->diContainer->get(WPFunctions::class),
      $this->diContainer->get(FormsRepository::class)
    );
    wp_deregister_script(self::SCRIPT_HANDLE);
  }

  public function _after() {
    wp_set_current_user(0);
    wp_dequeue_script(self::SCRIPT_HANDLE);
    wp_deregister_script(self::SCRIPT_HANDLE);
    wp_dequeue_style('mailpoetblock-form-block-css');
    wp_deregister_style('mailpoetblock-form-block-css');
    parent::_after();
  }

  public function testItDoesNotPrintFormDataOnAdminHead(): void {
    (new FormFactory())->withName('Hidden form')->withStatus(FormEntity::STATUS_DISABLED)->create();
    $this->logInAs('administrator');
    unregister_block_type('mailpoet/subscription-form-block');
    remove_all_actions('admin_head');
    $this->block->initAdmin();

    ob_start();
    try {
      do_action('admin_head');
    } finally {
      $output = (string)ob_get_clean();
      unregister_block_type('mailpoet/subscription-form-block');
      $this->block->initFrontend();
    }

    $this->assertStringNotContainsString('Hidden form', $output);
  }

  public function testItSendsAuthorsOnlyTheFieldsTheBlockNeeds(): void {
    $name = '</script><script>alert(1)</script>"\'';
    $form = (new FormFactory())->withName($name)->withStatus(FormEntity::STATUS_DISABLED)->create();
    $this->logInAs('author');

    $script = $this->enqueueAndGetInlineScript();

    $this->assertSame(
      [['id' => $form->getId(), 'name' => $name, 'status' => 'disabled']],
      $this->decodeForms($script)
    );
    $this->assertStringNotContainsString('<', $script);
  }

  /**
   * @dataProvider dataForEditorCapabilities
   */
  public function testItSendsFormsToUsersWhoCanOnlyOpenOneEditor(string $capability): void {
    $form = (new FormFactory())->withName('Newsletter form')->create();
    $this->logInAs('subscriber');
    wp_get_current_user()->add_cap($capability);

    $this->assertSame(
      [['id' => $form->getId(), 'name' => 'Newsletter form', 'status' => 'enabled']],
      $this->decodeForms($this->enqueueAndGetInlineScript())
    );
  }

  public static function dataForEditorCapabilities(): array {
    return [
      'page editor' => ['edit_pages'],
      'site editor' => ['edit_theme_options'],
    ];
  }

  public function testItSendsNoFormsToUsersWhoCannotOpenAnEditor(): void {
    (new FormFactory())->create();
    $this->logInAs('subscriber');

    $script = $this->enqueueAndGetInlineScript();

    $this->assertSame([], $this->decodeForms($script));
    $this->assertStringContainsString('"subscriptionForm":"MailPoet Subscription Form"', $script);
  }

  private function enqueueAndGetInlineScript(): string {
    $postEditorBlock = new PostEditorBlock(
      $this->diContainer->get(Renderer::class),
      $this->diContainer->get(WPFunctions::class),
      $this->block,
      $this->diContainer->get(NewsletterBlock::class),
      $this->diContainer->get(ManageSubscriptionBlock::class)
    );
    $postEditorBlock->enqueueAssets();
    return wp_scripts()->get_inline_script_data(self::SCRIPT_HANDLE, 'before');
  }

  /**
   * @return mixed
   */
  private function decodeForms(string $script) {
    $prefix = 'window.mailpoet_forms = ';
    foreach (explode("\n", $script) as $line) {
      if (strpos($line, $prefix) === 0) {
        return json_decode(rtrim(substr($line, strlen($prefix)), ';'), true);
      }
    }
    $this->fail('The inline script does not set window.mailpoet_forms.');
  }

  private function logInAs(string $role): void {
    wp_set_current_user($this->tester->createWordPressUser("form-block-$role@example.com", $role));
  }
}
