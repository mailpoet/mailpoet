<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\PostEditorBlocks;

use MailPoet\Config\Env;
use MailPoet\Config\Renderer;
use MailPoet\WP\Functions as WPFunctions;

class PostEditorBlock {
  /** @var Renderer */
  private $renderer;

  /** @var WPFunctions */
  private $wp;

  /** @var SubscriptionFormBlock */
  private $subscriptionFormBlock;

  /** @var NewsletterBlock */
  private $newsletterBlock;

  /** @var ManageSubscriptionBlock */
  private $manageSubscriptionBlock;

  public function __construct(
    Renderer $renderer,
    WPFunctions $wp,
    SubscriptionFormBlock $subscriptionFormBlock,
    NewsletterBlock $newsletterBlock,
    ManageSubscriptionBlock $manageSubscriptionBlock
  ) {
    $this->renderer = $renderer;
    $this->wp = $wp;
    $this->subscriptionFormBlock = $subscriptionFormBlock;
    $this->newsletterBlock = $newsletterBlock;
    $this->manageSubscriptionBlock = $manageSubscriptionBlock;
  }

  public function init() {
    $this->subscriptionFormBlock->init();
    $this->newsletterBlock->init();
    $this->manageSubscriptionBlock->init();

    if ($this->wp->isAdmin()) {
      $this->initAdmin();
    } else {
      $this->initFrontend();
    }
  }

  private function initAdmin() {
    $this->wp->addAction('enqueue_block_editor_assets', [$this, 'enqueueAssets']);
    $this->subscriptionFormBlock->initAdmin();
    $this->newsletterBlock->initAdmin();
    $this->manageSubscriptionBlock->initAdmin();
  }

  public function enqueueAssets() {
    $this->wp->wpEnqueueScript(
      'mailpoet-block-form-block-js',
      Env::$assetsUrl . '/dist/js/' . $this->renderer->getJsAsset('post_editor_block.js'),
      [
        'react-jsx-runtime',
        'wp-api-fetch',
        'wp-blocks',
        'wp-components',
        'wp-element',
        'wp-i18n',
        'wp-server-side-render',
        'wp-block-editor',
        'wp-url',
      ],
      Env::$version,
      true
    );
    $this->subscriptionFormBlock->addEditorData('mailpoet-block-form-block-js');

    $this->wp->wpEnqueueStyle(
      'mailpoetblock-form-block-css',
      Env::$assetsUrl . '/dist/css/' . $this->renderer->getCssAsset('mailpoet-post-editor-block.css'),
      ['wp-edit-blocks'],
      Env::$version
    );
  }

  private function initFrontend() {
    $this->subscriptionFormBlock->initFrontend();
    $this->newsletterBlock->initFrontend();
    $this->manageSubscriptionBlock->initFrontend();
  }
}
