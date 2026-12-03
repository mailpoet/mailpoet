<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\PostEditorBlocks;

use MailPoet\Entities\FormEntity;
use MailPoet\Form\FormsRepository;
use MailPoet\Form\Widget;
use MailPoet\WP\Functions as WPFunctions;

class SubscriptionFormBlock {
  /** @var WPFunctions */
  private $wp;

  /** @var FormsRepository */
  private $formsRepository;

  public function __construct(
    WPFunctions $wp,
    FormsRepository $formsRepository
  ) {
    $this->wp = $wp;
    $this->formsRepository = $formsRepository;
  }

  public function init() {
    $this->wp->registerBlockType('mailpoet/subscription-form-block-render', [
      'attributes' => [
        'formId' => [
          'type' => 'number',
          'default' => null,
        ],
      ],
      'render_callback' => [$this, 'renderForm'],
    ]);
  }

  public function initAdmin() {
    $this->wp->registerBlockType('mailpoet/subscription-form-block', [
      'style' => 'mailpoetblock-form-block-css',
      'editor_script' => 'mailpoet/subscription-form-block',
    ]);
  }

  public function addEditorData(string $scriptHandle): void {
    $data = [
      'mailpoet_forms' => $this->getFormsForCurrentUser(),
      'mailpoet_form_edit_url' => $this->wp->adminUrl('admin.php?page=mailpoet-form-editor-template-selection'),
      'locale' => [
        'selectForm' => __('Select a MailPoet form', 'mailpoet'),
        'createForm' => __('Create a new form', 'mailpoet'),
        'subscriptionForm' => __('MailPoet Subscription Form', 'mailpoet'),
        'inactive' => __('inactive', 'mailpoet'),
      ],
    ];
    $script = '';
    foreach ($data as $name => $value) {
      $script .= sprintf("window.%s = %s;\n", $name, $this->wp->wpJsonEncode($value, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES));
    }
    $this->wp->wpAddInlineScript($scriptHandle, $script, 'before');
  }

  public function initFrontend() {
    $this->wp->registerBlockType('mailpoet/subscription-form-block', [
      'render_callback' => [$this, 'renderForm'],
    ]);
  }

  public function renderForm(array $attributes = []): string {
    if (!$attributes || !isset($attributes['formId'])) {
      return '';
    }
    $basicForm = new Widget();
    return $basicForm->widget([
      'form' => (int)$attributes['formId'],
      'form_type' => 'html',
    ]);
  }

  private function getFormsForCurrentUser(): array {
    // The email editor fires enqueue_block_editor_assets on any wp-admin URL with
    // ?post=<email ID>&action=edit, whatever the user's role.
    $canOpenBlockEditor = $this->wp->currentUserCan('edit_posts')
      || $this->wp->currentUserCan('edit_pages')
      || $this->wp->currentUserCan('edit_theme_options'); // Site editor
    if (!$canOpenBlockEditor) {
      return [];
    }
    return array_map(
      function(FormEntity $form): array {
        return [
          'id' => $form->getId(),
          'name' => $form->getName(),
          'status' => $form->getStatus(),
        ];
      },
      $this->formsRepository->findAllNotDeleted()
    );
  }
}
