<?php declare(strict_types = 1);

namespace MailPoet\Test\Mailer;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Mailer\MetaInfo;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

class MetaInfoTest extends \MailPoetTest {
  /** @var MetaInfo */
  private $meta;

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var NewsletterFactory */
  private $newsletterFactory;

  public function _before() {
    parent::_before();
    $this->meta = new MetaInfo;
    $this->subscriber = (new SubscriberFactory())
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSource('form')
      ->create();
    $this->newsletterFactory = new NewsletterFactory();
  }

  public function testItGetsMetaInfoForSendingTest() {
    verify($this->meta->getSendingTestMetaInfo())->equals([
      'email_type' => 'sending_test',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'administrator',
    ]);
  }

  public function testItGetsMetaInfoForPreview() {
    verify($this->meta->getPreviewMetaInfo())->equals([
      'email_type' => 'preview',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'administrator',
    ]);
  }

  public function testItGetsMetaInfoForStatsNotifications() {
    verify($this->meta->getStatsNotificationMetaInfo())->equals([
      'email_type' => 'email_stats_notification',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'administrator',
    ]);
  }

  public function testItGetsMetaInfoForWordPressTransactionalEmails() {
    verify($this->meta->getWordPressTransactionalMetaInfo())->equals([
      'email_type' => 'transactional',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'unknown',
      'subscriber_source_plugin' => 'unknown',
    ]);

    $subscriber = $this->make(SubscriberEntity::class, [
      'getStatus' => 'subscribed',
      'getSource' => 'form',
    ]);
    verify($this->meta->getWordPressTransactionalMetaInfo($subscriber))->equals([
      'email_type' => 'transactional',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'unknown',
    ]);
  }

  public function testItGetsSourcePluginAndUrlForWordPressTransactionalEmails() {
    verify($this->meta->getWordPressTransactionalMetaInfo(null, 'woocommerce', 'https://example.com/checkout/'))->equals([
      'email_type' => 'transactional',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'unknown',
      'subscriber_source_plugin' => 'woocommerce',
      'subscriber_source_url' => 'https://example.com/checkout/',
    ]);
  }

  public function testItUsesResolvedSourceForWordPressTransactionalEmails() {
    $subscriber = $this->make(SubscriberEntity::class, [
      'getStatus' => 'subscribed',
      'getSource' => 'form',
      'getSourceUrl' => 'https://example.com/signup/',
    ]);
    verify($this->meta->getWordPressTransactionalMetaInfo($subscriber, 'woocommerce', 'https://example.com/checkout/'))->equals([
      'email_type' => 'transactional',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'woocommerce',
      'subscriber_source_url' => 'https://example.com/checkout/',
    ]);
  }

  public function testItNeverUsesSignupSourceForWordPressTransactionalEmails() {
    $subscriber = $this->make(SubscriberEntity::class, [
      'getStatus' => 'subscribed',
      'getSource' => 'api',
      'getSourcePlugin' => 'some-form-plugin',
      'getSourceUrl' => 'https://example.com/signup/',
    ]);
    $expected = [
      'email_type' => 'transactional',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'api',
      'subscriber_source_plugin' => 'unknown',
    ];
    verify($this->meta->getWordPressTransactionalMetaInfo($subscriber, 'unknown'))->equals($expected);
    verify($this->meta->getWordPressTransactionalMetaInfo($subscriber))->equals($expected);
    // The subscriber source "form" would otherwise map to mailpoet
    verify($this->meta->getWordPressTransactionalMetaInfo($this->subscriber, 'unknown')['subscriber_source_plugin'])->equals('unknown');
  }

  public function testItGetsMetaInfoForConfirmationEmails() {
    $subscriber = (new SubscriberFactory())
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withSource('form')
      ->withEmail('test@metainfo.com')
      ->create();

    verify($this->meta->getConfirmationMetaInfo($subscriber))->equals([
      'email_type' => 'confirmation',
      'subscriber_status' => 'unconfirmed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForNewSubscriberNotifications() {
    verify($this->meta->getNewSubscriberNotificationMetaInfo())->equals([
      'email_type' => 'new_subscriber_notification',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'administrator',
    ]);
  }

  public function testItGetsMetaInfoForSubscriberLimitNotifications() {
    verify($this->meta->getSubscriberLimitNotificationMetaInfo())->equals([
      'email_type' => 'subscriber_limit_notification',
      'subscriber_status' => 'unknown',
      'subscriber_source' => 'administrator',
    ]);
  }

  public function testItGetsMetaInfoForStandardNewsletter() {
    $subscriber = (new SubscriberFactory())
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSource('form')
      ->create();
    $newsletter = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->create();

    verify($this->meta->getNewsletterMetaInfo($newsletter, $subscriber))->equals([
      'email_type' => 'newsletter',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForWelcomeEmail() {
    $newsletter = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_WELCOME)
      ->create();
    verify($this->meta->getNewsletterMetaInfo($newsletter, $this->subscriber))->equals([
      'email_type' => 'welcome',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForPostNotification() {
    $newsletter1 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_NOTIFICATION)
      ->create();
    $newsletter2 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->create();

    verify($this->meta->getNewsletterMetaInfo($newsletter1, $this->subscriber))->equals([
      'email_type' => 'post_notification',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
    verify($this->meta->getNewsletterMetaInfo($newsletter2, $this->subscriber))->equals([
      'email_type' => 'post_notification',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForAutomaticEmails() {
    $newsletter1 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_AUTOMATIC)
      ->withAutomaticTypeWooCommerceFirstPurchase()
      ->create();
    $newsletter2 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_AUTOMATIC)
      ->withAutomaticTypeWooCommerceProductInCategoryPurchased()
      ->create();

    verify($this->meta->getNewsletterMetaInfo($newsletter1, $this->subscriber))->equals([
      'email_type' => 'automatic_woocommerce_woocommerce_first_purchase',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
    verify($this->meta->getNewsletterMetaInfo($newsletter2, $this->subscriber))->equals([
      'email_type' => 'automatic_woocommerce_woocommerce_product_purchased_in_category',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForReEngagement() {
    $newsletter1 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_RE_ENGAGEMENT)
      ->create();
    $newsletter2 = $this->newsletterFactory
      ->withType(NewsletterEntity::TYPE_RE_ENGAGEMENT)
      ->create();
    verify($this->meta->getNewsletterMetaInfo($newsletter1, $this->subscriber))->equals([
      'email_type' => 're_engagement',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
    verify($this->meta->getNewsletterMetaInfo($newsletter2, $this->subscriber))->equals([
      'email_type' => 're_engagement',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItGetsMetaInfoForRandomType() {
    $newsletter1 = $this->newsletterFactory
      ->withType('random')
      ->create();

    verify($this->meta->getNewsletterMetaInfo($newsletter1, $this->subscriber))->equals([
      'email_type' => 'random',
      'subscriber_status' => 'subscribed',
      'subscriber_source' => 'form',
      'subscriber_source_plugin' => 'mailpoet',
    ]);
  }

  public function testItAddsSourcePluginForApiSubscribers() {
    $subscriber = (new SubscriberFactory())
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withSource('api')
      ->withEmail('api@metainfo.com')
      ->create();
    verify($this->meta->getConfirmationMetaInfo($subscriber))->arrayHasNotKey('subscriber_source_plugin');

    $subscriber->setSourcePlugin('some-form-plugin');
    verify($this->meta->getConfirmationMetaInfo($subscriber))->equals([
      'email_type' => 'confirmation',
      'subscriber_status' => 'unconfirmed',
      'subscriber_source' => 'api',
      'subscriber_source_plugin' => 'some-form-plugin',
    ]);
  }

  public function testItUsesMailPoetAsPluginForFormSource() {
    verify($this->meta->getConfirmationMetaInfo($this->subscriber)['subscriber_source_plugin'])->equals('mailpoet');
  }

  public function testItUsesWooCommerceAsPluginForWooCommerceSources() {
    foreach (['woocommerce_user', 'woocommerce_checkout'] as $source) {
      $subscriber = (new SubscriberFactory())->withSource($source)->withEmail("$source@metainfo.com")->create();
      verify($this->meta->getConfirmationMetaInfo($subscriber)['subscriber_source_plugin'])->equals('woocommerce');
    }
  }

  public function testItIgnoresStoredPluginWhenSourceIsNotApi() {
    $this->subscriber->setSourcePlugin('some-form-plugin');
    verify($this->meta->getConfirmationMetaInfo($this->subscriber)['subscriber_source_plugin'])->equals('mailpoet');

    $subscriber = (new SubscriberFactory())->withSource('imported')->withEmail('imported@metainfo.com')->create();
    $subscriber->setSourcePlugin('some-form-plugin');
    verify($this->meta->getConfirmationMetaInfo($subscriber))->arrayHasNotKey('subscriber_source_plugin');
  }

  public function testItAddsSourceUrlForAllSources() {
    $this->subscriber->setSourceUrl('https://example.com/signup/');
    verify($this->meta->getConfirmationMetaInfo($this->subscriber)['subscriber_source_url'])->equals('https://example.com/signup/');
    verify($this->meta->getWordPressTransactionalMetaInfo($this->subscriber))->arrayHasNotKey('subscriber_source_url');

    $subscriber = (new SubscriberFactory())->withSource('imported')->withEmail('url@metainfo.com')->create();
    $subscriber->setSourceUrl('https://example.com/import/');
    verify($this->meta->getConfirmationMetaInfo($subscriber)['subscriber_source_url'])->equals('https://example.com/import/');
  }

  public function testItOmitsSourceUrlWhenMissing() {
    verify($this->meta->getConfirmationMetaInfo($this->subscriber))->arrayHasNotKey('subscriber_source_url');
  }
}
