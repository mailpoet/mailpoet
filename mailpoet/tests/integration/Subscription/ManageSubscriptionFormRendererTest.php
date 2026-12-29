<?php declare(strict_types = 1);

namespace MailPoet\Subscription;

use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Test\DataFactories\CustomField as CustomFieldFactory;
use MailPoet\WP\Functions as WPFunctions;

class ManageSubscriptionFormRendererTest extends \MailPoetTest {
  /** @var ManageSubscriptionFormRenderer */
  private $formRenderer;

  /** @var SubscriberEntity */
  private $subscriber;

  /** @var SegmentEntity */
  private $segment;

  public function _before() {
    $this->segment = $this->getSegment();
    $this->subscriber = $this->getSubscriber($this->segment);
    $this->formRenderer = $this->diContainer->get(ManageSubscriptionFormRenderer::class);
    $this->diContainer->get(SettingsController::class)->set(
      'subscription.manage_subscription_page_style',
      SettingsController::MANAGE_SUBSCRIPTION_PAGE_STYLE_MODERN
    );
    parent::_before();
  }

  public function testItHidesTheTrackingConsentCheckboxByDefault() {
    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringNotContainsString(ManageSubscriptionFormRenderer::getTrackingConsentCopy());
    verify($form)->stringNotContainsString('tracking_consent');
  }

  public function testItShowsTheTrackingConsentCheckboxWhenAskingNewSubscribers() {
    $this->setSubscriberChoice(TrackingConsentController::CHOICE_ASK_NEW);

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString(ManageSubscriptionFormRenderer::getTrackingConsentCopy());
  }

  public function testItShowsTheTrackingConsentCheckboxWhenAskingEveryone() {
    $this->setSubscriberChoice(TrackingConsentController::CHOICE_ASK_ALL);

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString(ManageSubscriptionFormRenderer::getTrackingConsentCopy());
  }

  private function setSubscriberChoice(string $choice): void {
    $this->diContainer->get(SettingsController::class)->set(
      TrackingConsentController::SETTING_SUBSCRIBER_CHOICE,
      $choice
    );
  }

  public function testItGeneratesForm() {
    $form = $this->formRenderer->renderForm($this->subscriber);
    verify($form)->stringMatchesRegExp('/<form class="mailpoet-manage-subscription mailpoet-manage-subscription--modern" method="post" action="[a-z0-9:\/\._]+wp-admin\/admin-post.php" novalidate>/');
    verify($form)->stringContainsString('<input type="hidden" name="data[email]" value="subscriber@test.com" />');
    verify($form)->stringMatchesRegExp('/<input type="text" autocomplete="given-name" class="mailpoet_text" name="data\[[a-zA-Z0-9=_]+\]" title="First name" value="Fname" data-automation-id="form_first_name" data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}" data-parsley-names="\[&quot;Please specify a valid name.&quot;,&quot;Addresses in names are not permitted, please add your name instead\.&quot;\]"\/>/');
    verify($form)->stringMatchesRegExp('/<input type="text" autocomplete="family-name" class="mailpoet_text" name="data\[[a-zA-Z0-9=_]+\]" title="Last name" value="Lname" data-automation-id="form_last_name" data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}" data-parsley-names="\[&quot;Please specify a valid name.&quot;,&quot;Addresses in names are not permitted, please add your name instead\.&quot;\]"\/>/');
    verify($form)->stringContainsString('data-automation-id="manage_subscription_lists"');
    verify($form)->stringContainsString('mailpoet-manage-subscription-list-fields');
    verify($form)->stringContainsString('data-automation-id="manage_subscription_list_' . $this->segment->getId() . '"');
    verify($form)->stringContainsString('name="data[segment_choices][' . $this->segment->getId() . ']" value="subscribed" checked="checked" data-automation-id="manage_subscription_list_' . $this->segment->getId() . '_yes"');
    verify($form)->stringContainsString('name="data[segment_choices][' . $this->segment->getId() . ']" value="unsubscribed" data-automation-id="manage_subscription_list_' . $this->segment->getId() . '_no"');
    verify($form)->stringContainsString('Public description for subscribers');
    verify($form)->stringContainsString('Email subscription status');
    verify($form)->stringContainsString('<label for="mailpoet_manage_subscription_status" class="mailpoet_select_label" >Email subscription status&nbsp;<span class="mailpoet_required" aria-hidden="true">*</span></label>');
    verify($form)->stringContainsString('<p class="mailpoet_field_description" id="mailpoet_manage_subscription_status_description">This controls whether you receive emails overall. Your list choices below control which public lists you receive.</p>');
    verify($form)->stringContainsString('id="mailpoet_manage_subscription_status"');
    verify($form)->stringContainsString('aria-describedby="mailpoet_manage_subscription_status_description"');
    verify($form)->stringMatchesRegExp('/<input type="text" autocomplete="on" class="mailpoet_text" name="data\[[a-zA-Z0-9=_]+\]" title="custom field 1" value="some value"  data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}"\/>/');
    verify($form)->stringMatchesRegExp('/<input type="text" autocomplete="on" class="mailpoet_text" name="data\[[a-zA-Z0-9=_]+\]" title="custom field 2" value="another value"  data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}"\/>/');

    verify($form)->stringContainsString('Need to change your email address? Unsubscribe using the form below, then simply sign up again.');
  }

  public function testItGeneratesClassicFormWhenStyleIsClassic(): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('subscription.manage_subscription_page_style', SettingsController::MANAGE_SUBSCRIPTION_PAGE_STYLE_CLASSIC);

    $form = $this->formRenderer->renderForm($this->subscriber, ManageSubscriptionFormRenderer::FORM_STATE_SUCCESS);

    verify($form)->stringMatchesRegExp('/<form class="mailpoet-manage-subscription" method="post" action="[a-z0-9:\/\._]+wp-admin\/admin-post.php" novalidate>/');
    verify($form)->stringNotContainsString('mailpoet-manage-subscription--modern');
    verify($form)->stringMatchesRegExp('/<input type="checkbox" class="mailpoet_checkbox" id="mailpoet_segment_[a-zA-Z0-9]+" name="data\[[a-zA-Z0-9=_]+\]\[\]" value="' . $this->segment->getId() . '" checked="checked" data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}" \/> Test segment/');
    verify($form)->stringContainsString('mailpoet-manage-subscription-list-fields');
    verify($form)->stringNotContainsString('data[segment_choices][' . $this->segment->getId() . ']');
    verify($form)->stringNotContainsString('Public description for subscribers');
    verify($form)->stringContainsString('<label class="mailpoet_select_label" >Status&nbsp;<span class="mailpoet_required" aria-hidden="true">*</span></label>');
    verify($form)->stringNotContainsString('This controls whether you receive emails overall.');
    verify($form)->stringContainsString('Your preferences have been saved.');
  }

  public function testItAddsGlobalUnsubscribedClassWhenSubscriberIsUnsubscribed(): void {
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString('mailpoet-manage-subscription--global-unsubscribed');
    verify($form)->stringContainsString('mailpoet-manage-subscription-list-fields');
  }

  public function testItDoesNotAddGlobalUnsubscribedClassToClassicForm(): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('subscription.manage_subscription_page_style', SettingsController::MANAGE_SUBSCRIPTION_PAGE_STYLE_CLASSIC);
    $this->subscriber->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringMatchesRegExp('/<form class="mailpoet-manage-subscription" method="post" action="[a-z0-9:\/\._]+wp-admin\/admin-post.php" novalidate>/');
    verify($form)->stringNotContainsString('mailpoet-manage-subscription--global-unsubscribed');
    verify($form)->stringContainsString('mailpoet-manage-subscription-list-fields');
  }

  public function testItAppliesFieldsFilter() {
    $wp = $this->diContainer->get(WPFunctions::class);
    $wp->addFilter('mailpoet_manage_subscription_page_form_fields', function($fields) {
        $fields[] = [
          'type' => 'text',
          'name' => 'Additional info',
          'id' => 'additional_info',
          'params' => [
            'label' => 'Additional info',
          ],
        ];
        return $fields;
    });
    $form = $this->formRenderer->renderForm($this->subscriber);
    verify($form)->stringMatchesRegExp('/<input type="text" autocomplete="on" class="mailpoet_text" name="data\[[a-zA-Z0-9=_]+\]" title="Additional info" value=""  data-parsley-errors-container=".mailpoet_error_[a-zA-Z0-9]{5}"\/>/');
  }

  public function testItRendersErrorState(): void {
    $form = $this->formRenderer->renderForm($this->subscriber, ManageSubscriptionFormRenderer::FORM_STATE_ERROR);

    verify($form)->stringContainsString('class="mailpoet-submit-error" role="alert" aria-live="assertive" tabindex="-1"');
    verify($form)->stringContainsString('We could not save your subscription settings. Please review the form and try again.');
    verify($form)->stringNotContainsString('Your subscription settings have been saved.');
  }

  /**
   * @dataProvider unusableUrls
   * @param mixed $url
   */
  public function testItShowsTheLoginMessageWithoutALinkWhenTheUrlIsUnusable($url): void {
    $this->subscriber->setIsWoocommerceUser(true);
    $this->filterUrl('login_url', $url);

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($this->getEditEmailInfo($form))->same('Log in to your account to update your email.');
  }

  /**
   * @dataProvider unusableUrls
   * @param mixed $url
   */
  public function testItShowsTheProfileMessageWithoutALinkWhenTheUrlIsUnusable($url): void {
    $this->logInAsSubscriber();
    $this->filterUrl('edit_profile_url', $url);

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($this->getEditEmailInfo($form))->same('Edit your profile to update your email.');
  }

  public static function unusableUrls(): array {
    return [
      'not a string' => [false],
      'empty string' => [''],
    ];
  }

  public function testItLinksToTheFilteredLoginUrl(): void {
    $this->subscriber->setIsWoocommerceUser(true);
    $this->filterUrl('login_url', 'https://example.com/custom-login');

    $form = $this->formRenderer->renderForm($this->subscriber);

    $this->assertSameHtml('<a href="https://example.com/custom-login" target="_blank">Log in to your account</a> to update your email.', $this->getEditEmailInfo($form));
  }

  public function testItLinksToTheFilteredProfileUrl(): void {
    $this->logInAsSubscriber();
    $this->filterUrl('edit_profile_url', 'https://example.com/custom-profile');

    $form = $this->formRenderer->renderForm($this->subscriber);

    $this->assertSameHtml('<a href="https://example.com/custom-profile" target="_blank">Edit your profile</a> to update your email.', $this->getEditEmailInfo($form));
  }

  /** @param mixed $url */
  private function filterUrl(string $hook, $url): void {
    $this->diContainer->get(WPFunctions::class)->addFilter($hook, function() use ($url) {
      return $url;
    });
  }

  private function logInAsSubscriber(): void {
    $this->subscriber->setIsWoocommerceUser(true);
    wp_set_current_user($this->tester->createWordPressUser('subscriber@test.com', 'subscriber'));
  }

  private function getEditEmailInfo(string $form): string {
    $parts = explode('<span class="mailpoet-change-email-info">', $form);
    verify($parts)->arrayCount(2);
    return trim(explode('</span>', $parts[1])[0]);
  }

  public function testItEscapesManageSubscriptionListNamesAndPublicDescriptions(): void {
    $this->segment->setName('List <strong>name</strong>');
    $this->segment->setPublicDescription('Public <script>alert(1)</script> description');
    $this->entityManager->flush();

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString('List &lt;strong&gt;name&lt;/strong&gt;');
    verify($form)->stringContainsString('Public &lt;script&gt;alert(1)&lt;/script&gt; description');
    verify($form)->stringNotContainsString('List <strong>name</strong>');
    verify($form)->stringNotContainsString('Public <script>alert(1)</script> description');
  }

  public function testItOmitsListsSectionWhenThereAreNoVisibleLists(): void {
    $this->segment->setDisplayInManageSubscriptionPage(false);
    $this->entityManager->flush();

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringNotContainsString('data-automation-id="manage_subscription_lists"');
    verify($form)->stringContainsString('There are no individual list preferences to manage for this email address.');
    verify($form)->stringContainsString('data-automation-id="subscribe-submit-button"');

    $statusDescriptionPosition = strpos($form, 'This controls whether you receive emails overall.');
    $noListsPosition = strpos($form, 'There are no individual list preferences to manage for this email address.');
    $customFieldPosition = strpos($form, 'title="custom field 1"');
    $this->assertNotFalse($statusDescriptionPosition);
    $this->assertNotFalse($noListsPosition);
    $this->assertNotFalse($customFieldPosition);
    $this->assertGreaterThan($statusDescriptionPosition, $noListsPosition);
    $this->assertGreaterThan($noListsPosition, $customFieldPosition);
  }

  public function testItPrintsTheRedirectUrlAsPlainText(): void {
    $_SERVER['REQUEST_URI'] = '/news[1]/?mailpoet_page=subscriptions';

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString('/news&#91;1&#93;/?mailpoet_page=subscriptions');
  }

  public function testItPrintsTheSubscriberNameAsPlainText(): void {
    $this->subscriber->setFirstName('Jane [Doe]');
    $this->entityManager->flush();

    $form = $this->formRenderer->renderForm($this->subscriber);

    verify($form)->stringContainsString('value="Jane &#91;Doe&#93;"');
  }

  public function testItPrintsTheSubscriberEmailAsPlainText(): void {
    $this->subscriber->setEmail('jane&co[doe]@example.com');
    $this->entityManager->flush();

    foreach ([SettingsController::MANAGE_SUBSCRIPTION_PAGE_STYLE_MODERN, SettingsController::MANAGE_SUBSCRIPTION_PAGE_STYLE_CLASSIC] as $style) {
      $this->diContainer->get(SettingsController::class)->set('subscription.manage_subscription_page_style', $style);

      $form = $this->formRenderer->renderForm($this->subscriber);

      verify($form)->stringContainsString('name="data[email]" value="jane&amp;co&#91;doe&#93;@example.com"');
      verify($form)->stringContainsString('<strong>jane&amp;co&#91;doe&#93;@example.com</strong>');
    }
  }

  private function getSegment(): SegmentEntity {
    $segment = new SegmentEntity('Test segment', SegmentEntity::TYPE_DEFAULT, 'Description');
    $segment->setPublicDescription('Public description for subscribers');
    $segment->setDisplayInManageSubscriptionPage(true);
    $this->entityManager->persist($segment);
    $this->entityManager->flush();
    return $segment;
  }

  private function getSubscriber(?SegmentEntity $segment = null): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setFirstName('Fname');
    $subscriber->setLastName('Lname');
    $subscriber->setEmail('subscriber@test.com');

    if ($segment) {
      $subscriberSegment = new SubscriberSegmentEntity($segment, $subscriber, SubscriberEntity::STATUS_SUBSCRIBED);
      $this->entityManager->persist($subscriberSegment);
      $subscriber->getSubscriberSegments()->add($subscriberSegment);
    }

    $this->entityManager->persist($subscriber);
    $this->entityManager->flush();

    (new CustomFieldFactory())->withName('custom field 1')->withSubscriber($subscriber->getId(), 'some value')->create();
    (new CustomFieldFactory())->withName('custom field 2')->withSubscriber($subscriber->getId(), 'another value')->create();

    return $subscriber;
  }
}
