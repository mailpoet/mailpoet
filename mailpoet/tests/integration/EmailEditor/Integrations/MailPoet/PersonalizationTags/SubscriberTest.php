<?php declare(strict_types = 1);

namespace MailPoet\Test\EmailEditor\Integrations\MailPoet\PersonalizationTags;

use MailPoet\Config\Populator;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\Subscriber;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\MailPoetPageResolver;
use MailPoet\Settings\Pages;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\CustomField as CustomFieldFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\WP\Functions as WPFunctions;

class SubscriberTest extends \MailPoetTest {
  private Subscriber $subscriber;
  private WPFunctions $wp;

  public function _before() {
    parent::_before();
    $this->subscriber = $this->diContainer->get(Subscriber::class);
    $this->wp = $this->diContainer->get(WPFunctions::class);
  }

  public function testItReturnsDisplayNameForWordPressUser(): void {
    wp_create_user('mailpoet_display_name_user', 'pass', 'wp-user@example.com');
    $wpUser = get_user_by('login', 'mailpoet_display_name_user');
    $this->assertInstanceOf(\WP_User::class, $wpUser);

    $subscriber = (new SubscriberFactory())
      ->withEmail('subscriber-with-wp-user@example.com')
      ->withWpUserId((int)$wpUser->ID)
      ->create();

    $result = $this->subscriber->getDisplayName(
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'member']
    );

    $this->assertSame($wpUser->display_name, $result); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItReturnsDefaultDisplayNameWhenSubscriberIsNotWordPressUser(): void {
    $subscriber = (new SubscriberFactory())->create();

    $result = $this->subscriber->getDisplayName(
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'member']
    );

    $this->assertSame('member', $result);
  }

  public function testItReturnsDefaultDisplayNameWhenSubscriberIsMissing(): void {
    $result = $this->subscriber->getDisplayName(
      ['recipient_email' => 'missing@example.com'],
      ['default' => 'member']
    );

    $this->assertSame('member', $result);
  }

  public function testItReturnsSubscribersCount(): void {
    (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)->create();

    $expectedCount = $this->diContainer->get(SubscribersRepository::class)->countBy([
      'status' => SubscriberEntity::STATUS_SUBSCRIBED,
      'deletedAt' => null,
    ]);

    $result = $this->subscriber->getCount([]);

    $this->assertSame((string)$expectedCount, $result);
  }

  public function testItReturnsCustomFieldValue(): void {
    $subscriber = (new SubscriberFactory())->create();
    $customField = (new CustomFieldFactory())
      ->withType(CustomFieldEntity::TYPE_TEXT)
      ->withSubscriber($subscriber->getId(), 'Custom value')
      ->create();

    $result = $this->subscriber->getCustomField(
      (int)$customField->getId(),
      ['recipient_email' => $subscriber->getEmail()]
    );

    $this->assertSame('Custom value', $result);
  }

  public function testItKeepsTagsInSubscriberValuesAsText(): void {
    $wpUserId = wp_insert_user(['user_login' => 'mailpoet_tag_display', 'user_pass' => 'pass', 'user_email' => 'tag-display@example.com', 'display_name' => '[link:four]']);
    $this->assertIsInt($wpUserId);
    $subscriber = (new SubscriberFactory())
      ->withFirstName('[link:one]')
      ->withLastName('[mailpoet/two]')
      ->withWpUserId($wpUserId)
      ->create();
    $customField = (new CustomFieldFactory())
      ->withType(CustomFieldEntity::TYPE_TEXT)
      ->withSubscriber($subscriber->getId(), '[link:three]')
      ->create();
    $context = ['recipient_email' => $subscriber->getEmail()];

    $this->assertSame("[\u{2060}link:one]", $this->subscriber->getFirstName($context));
    $this->assertSame("[\u{2060}mailpoet/two]", $this->subscriber->getLastName($context));
    $this->assertSame("[\u{2060}link:three]", $this->subscriber->getCustomField((int)$customField->getId(), $context));
    $this->assertSame("[\u{2060}link:four]", $this->subscriber->getDisplayName($context));
  }

  public function testItReturnsDefaultWhenCustomFieldValueIsEmpty(): void {
    $subscriber = (new SubscriberFactory())->create();
    $customField = (new CustomFieldFactory())
      ->withType(CustomFieldEntity::TYPE_TEXT)
      ->create();

    $result = $this->subscriber->getCustomField(
      (int)$customField->getId(),
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'fallback']
    );

    $this->assertSame('fallback', $result);
  }

  public function testItFormatsDateCustomFieldValue(): void {
    $subscriber = (new SubscriberFactory())->create();
    $customField = (new CustomFieldFactory())
      ->withType(CustomFieldEntity::TYPE_DATE)
      ->withSubscriber($subscriber->getId(), '2010-04-20 00:00:00')
      ->create();

    $result = $this->subscriber->getCustomField(
      (int)$customField->getId(),
      ['recipient_email' => $subscriber->getEmail()],
      ['format' => 'F j']
    );

    $expected = $this->wp->dateI18n('F j', (int)strtotime('2010-04-20 00:00:00'));
    $this->assertSame($expected, $result);
  }

  public function testItReturnsRawFirstNameSpecialCharacters(): void {
    $subscriber = (new SubscriberFactory())
      ->withEmail('encode-first@example.com')
      ->withFirstName('<script>alert(1)</script>')
      ->create();

    $result = $this->subscriber->getFirstName(
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'member']
    );

    // The tag is registered as text-only; HTML escaping is applied by the Personalizer.
    $this->assertSame('<script>alert(1)</script>', $result);
  }

  public function testItReturnsRawLastNameSpecialCharacters(): void {
    $subscriber = (new SubscriberFactory())
      ->withEmail('encode-last@example.com')
      ->withLastName('"><b>x</b>')
      ->create();

    $result = $this->subscriber->getLastName(
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'member']
    );

    $this->assertSame('"><b>x</b>', $result);
  }

  public function testItReturnsRawEmailSpecialCharacters(): void {
    $result = $this->subscriber->getEmail(
      ['recipient_email' => '"><b>@example.com'],
      []
    );

    $this->assertSame('"><b>@example.com', $result);
  }

  public function testItDecodesEntityEncodedDisplayName(): void {
    wp_create_user('mailpoet_encode_display', 'pass', 'encode-display@example.com');
    $wpUser = get_user_by('login', 'mailpoet_encode_display');
    $this->assertInstanceOf(\WP_User::class, $wpUser);
    wp_update_user(['ID' => $wpUser->ID, 'display_name' => 'Boss & Co']);
    $storedUser = get_userdata($wpUser->ID);
    $this->assertInstanceOf(\WP_User::class, $storedUser);
    $this->assertSame('Boss &amp; Co', $storedUser->display_name); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    $subscriber = (new SubscriberFactory())
      ->withEmail('sub-encode-display@example.com')
      ->withWpUserId((int)$wpUser->ID)
      ->create();

    $result = $this->subscriber->getDisplayName(
      ['recipient_email' => $subscriber->getEmail()],
      ['default' => 'member']
    );

    $this->assertSame('Boss & Co', $result);
  }

  public function testItReturnsRawDefaultFallbackValue(): void {
    $result = $this->subscriber->getFirstName(
      ['recipient_email' => 'no-such-subscriber@example.com'],
      ['default' => 'Tom & Jerry']
    );

    $this->assertSame('Tom & Jerry', $result);
  }

  public function testItReturnsActivationLinkWhenNoMailPoetPageExists(): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $resolver = $this->diContainer->get(MailPoetPageResolver::class);
    $statuses = ['publish', 'draft', 'pending', 'private', 'future', 'trash'];
    $query = ['post_type' => 'mailpoet_page', 'post_status' => $statuses, 'numberposts' => -1];
    $snapshot = [];
    foreach (get_posts($query) as $page) {
      $snapshot[(int)$page->ID] = ['status' => $page->post_status, 'name' => $page->post_name]; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
    try {
      foreach (array_keys($snapshot) as $id) {
        wp_delete_post($id, true);
      }
      $settings->set('subscription.pages.confirmation', 999999);
      $resolver->resetCache();
      $subscriber = (new SubscriberFactory())->create();

      $result = $this->subscriber->getActivationLink(['recipient_email' => $subscriber->getEmail()]);

      $this->assertStringStartsWith(home_url('/'), $result);
      $this->assertStringContainsString('action=confirm', $result);
    } finally {
      foreach (get_posts($query) as $page) {
        wp_delete_post((int)$page->ID, true);
      }
      foreach ($snapshot as $data) {
        Pages::createMailPoetPage((string)preg_replace('/__trashed$/', '', $data['name']));
      }
      $this->diContainer->get(Populator::class)->up();
      $settings->resetCache();
      $resolver->resetCache();
    }
  }
}
