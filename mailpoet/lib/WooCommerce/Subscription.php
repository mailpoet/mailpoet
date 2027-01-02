<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\WooCommerce;

use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Form\AssetsController;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\WooCommerce as WooCommerceSegment;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ConfirmationEmailMailer;
use MailPoet\Subscribers\ConfirmationEmailResolver;
use MailPoet\Subscribers\Source;
use MailPoet\Subscribers\SubscriberActions;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\SubscriberTimeZoneRecorder;
use MailPoet\Subscribers\TrackingConsentCapture;
use MailPoet\Util\Helpers;
use MailPoet\Util\Request;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class Subscription {
  const CHECKOUT_OPTIN_INPUT_NAME = 'mailpoet_woocommerce_checkout_optin';
  const CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME = 'mailpoet_woocommerce_checkout_optin_present';
  const CHECKOUT_TRACKING_CONSENT_INPUT_NAME = 'mailpoet_woocommerce_checkout_tracking_consent';
  const OPTIN_ENABLED_SETTING_NAME = 'woocommerce.optin_on_checkout.enabled';
  const OPTIN_SEGMENTS_SETTING_NAME = 'woocommerce.optin_on_checkout.segments';
  const OPTIN_MESSAGE_SETTING_NAME = 'woocommerce.optin_on_checkout.message';
  const OPTIN_POSITION_SETTING_NAME = 'woocommerce.optin_on_checkout.position';

  private $allowedHtml = [
    'input' => [
      'type' => true,
      'name' => true,
      'id' => true,
      'class' => true,
      'value' => true,
      'checked' => true,
    ],
    'span' => [
      'class' => true,
    ],
    'label' => [
      'class' => true,
      'data-automation-id' => true,
      'for' => true,
    ],
    'p' => [
      'class' => true,
      'id' => true,
      'data-priority' => true,
    ],
  ];

  /** @var SettingsController */
  private $settings;

  /** @var WPFunctions */
  private $wp;

  /** @var Helper */
  private $wcHelper;

  /** @var ConfirmationEmailMailer */
  private $confirmationEmailMailer;

  /** @var array<string, true> Emails whose WooCommerce Customers list waits for a confirmation MailPoet sent in this request */
  private $customersListAwaitsConfirmation = [];

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentRepository;

  /** @var TrackingConsentCapture */
  private $trackingConsentCapture;

  /** @var WooCommerceSegment */
  private $woocommerceSegment;

  /** @var SubscriberActions */
  private $subscriberActions;

  /** @var ConfirmationEmailResolver */
  private $confirmationEmailResolver;

  /** @var AssetsController */
  private $assetsController;

  /** @var SubscriberTimeZoneRecorder */
  private $subscriberTimeZoneRecorder;

  /** @var Request */
  private $request;

  public function __construct(
    SettingsController $settings,
    ConfirmationEmailMailer $confirmationEmailMailer,
    WPFunctions $wp,
    Helper $wcHelper,
    SubscribersRepository $subscribersRepository,
    SegmentsRepository $segmentsRepository,
    SubscriberSegmentRepository $subscriberSegmentRepository,
    TrackingConsentCapture $trackingConsentCapture,
    WooCommerceSegment $woocommerceSegment,
    SubscriberActions $subscriberActions,
    ConfirmationEmailResolver $confirmationEmailResolver,
    AssetsController $assetsController,
    SubscriberTimeZoneRecorder $subscriberTimeZoneRecorder,
    Request $request
  ) {
    $this->settings = $settings;
    $this->wp = $wp;
    $this->wcHelper = $wcHelper;
    $this->confirmationEmailMailer = $confirmationEmailMailer;
    $this->subscribersRepository = $subscribersRepository;
    $this->segmentsRepository = $segmentsRepository;
    $this->subscriberSegmentRepository = $subscriberSegmentRepository;
    $this->trackingConsentCapture = $trackingConsentCapture;
    $this->woocommerceSegment = $woocommerceSegment;
    $this->subscriberActions = $subscriberActions;
    $this->confirmationEmailResolver = $confirmationEmailResolver;
    $this->assetsController = $assetsController;
    $this->subscriberTimeZoneRecorder = $subscriberTimeZoneRecorder;
    $this->request = $request;
  }

  public function extendWooCommerceCheckoutForm() {
    $inputName = self::CHECKOUT_OPTIN_INPUT_NAME;
    $checked = false;
    if (!empty($_POST[self::CHECKOUT_OPTIN_INPUT_NAME])) {
      $checked = true;
    }
    $labelString = $this->settings->get(self::OPTIN_MESSAGE_SETTING_NAME);
    $defaultTemplate = wp_kses(
      $this->getSubscriptionField($inputName, $checked, $labelString),
      $this->allowedHtml
    );
    $filtered = $this->wp->applyFilters(
      'mailpoet_woocommerce_checkout_optin_template',
      $defaultTemplate,
      $inputName,
      $checked,
      $labelString
    );
    $template = is_string($filtered) ? $filtered : $defaultTemplate;
    // The template has been sanitized above and can be considered safe.
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    echo $template;
    if ($template) {
      $field = $this->getSubscriptionPresenceCheckField();
      echo wp_kses($field, $this->allowedHtml);
      // A second, independent control. Consent to open and click tracking can
      // never be bundled with the marketing opt-in above it.
      echo wp_kses($this->getTrackingConsentField(), $this->allowedHtml);
    }
  }

  /**
   * Prints a hidden field that a script fills with the customer's browser time zone.
   */
  public function renderTimeZoneField(): void {
    if (!$this->settings->isSettingEnabled('collect_subscriber_timezones.enabled')) {
      return;
    }
    echo '<input type="hidden" name="mailpoet_subscriber_timezone" value="" />';
    $this->assetsController->setupTimeZoneCollection();
  }

  /**
   * Whether checkout actually put the consent question to the customer.
   *
   * The checkbox is rendered by extendWooCommerceCheckoutForm, which is only
   * hooked when the checkout opt-in is switched on, while the code that reads
   * the answer runs on every order. On a store that asks for consent but leaves
   * the opt-in off, no box is drawn, so there is no answer to record and an
   * empty POST field means "not asked" rather than "declined".
   *
   * Settings are necessary but not sufficient: the opt-in block can also be
   * emptied through the mailpoet_woocommerce_checkout_optin_template filter,
   * which takes the consent box with it. Callers that can see whether the block
   * reached the customer pass that in.
   */
  private function wasTrackingConsentOffered(?bool $consentFieldRendered = null): bool {
    if (!$this->trackingConsentCapture->isCaptureEnabled()) {
      return false;
    }
    if (!(bool)$this->settings->get(self::OPTIN_ENABLED_SETTING_NAME, false)) {
      return false;
    }
    // Callers that can tell whether the field really reached the customer say so.
    // Null means they cannot, so the settings are the best answer available.
    return $consentFieldRendered ?? true;
  }

  /**
   * The tracking-consent checkbox, shown only on sites that chose to ask. It is
   * never pre-ticked: a pre-ticked consent box is not valid consent (CJEU
   * Planet49).
   */
  private function getTrackingConsentField(): string {
    if (!$this->trackingConsentCapture->isCaptureEnabled()) {
      return '';
    }
    $inputName = self::CHECKOUT_TRACKING_CONSENT_INPUT_NAME;
    $copy = $this->trackingConsentCapture->getCopy(
      SubscriberEntity::TRACKING_CONSENT_METHOD_WOOCOMMERCE_CHECKOUT
    );

    return '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" data-automation-id="woo-commerce-tracking-consent">
      <input id="' . $this->wp->escAttr($inputName) . '" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" type="checkbox" name="' . $this->wp->escAttr($inputName) . '" value="1" />
      <span>' . $this->wp->escHtml($copy) . '</span>
    </label>';
  }

  private function getSubscriptionField($inputName, $checked, $labelString) {
    $checked = checked($checked, true, false);

    return '<label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox" data-automation-id="woo-commerce-subscription-opt-in">
      <input id="mailpoet_woocommerce_checkout_optin" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" ' . $checked . ' type="checkbox" name="' . $this->wp->escAttr($inputName) . '" value="1" />
      <span>' . $this->wp->escHtml($labelString) . '</span>
    </label>';
  }

  private function getSubscriptionPresenceCheckField() {
    $field = $this->wcHelper->woocommerceFormField(
      self::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME,
      [
        'type' => 'hidden',
        'return' => true,
      ],
      1
    );
    if ($field) {
      return $field;
    }
    // Workaround for older WooCommerce versions (below 4.6.0) that don't support hidden fields
    // We can remove it after we drop support of older WooCommerce
    $field = $this->wcHelper->woocommerceFormField(
      self::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME,
      [
        'type' => 'text',
        'return' => true,
      ],
      1
    );
    return str_replace('type="text"', 'type="hidden"', $field);
  }

  public function subscribeOnOrderPay($orderId) {
    $wcOrder = $this->wcHelper->wcGetOrder($orderId);
    if (!$wcOrder instanceof \WC_Order) {
      return null;
    }

    $data['billing_email'] = $wcOrder->get_billing_email();
    $this->subscribeOnCheckout($orderId, $data);
  }

  public function subscribeOnCheckout($orderId, $data) {
    if (empty($data['billing_email'])) {
      // no email in posted order data
      $this->triggerAutomateWooOptin();
      return null;
    }

    $subscriber = $this->subscribersRepository->findOneBy(
      ['email' => $data['billing_email'], 'isWoocommerceUser' => 1]
    );

    if (!$subscriber) {
      // no subscriber: WooCommerce sync didn't work
      $this->triggerAutomateWooOptin();
      return null;
    }

    $checkoutOptin = $this->isCheckoutOptinEnabled() && !empty($_POST[self::CHECKOUT_OPTIN_INPUT_NAME]);
    $trackingConsent = !empty($_POST[self::CHECKOUT_TRACKING_CONSENT_INPUT_NAME]);
    // Classic checkout has no pre-sync lookup of its own: the guest sync runs on
    // this same hook three priorities earlier, so by now a brand new guest's row
    // is already there. Ask the sync what it actually inserted.
    $isNewSubscriber = $this->woocommerceSegment->wasNewlyCreatedByGuestSync($data['billing_email']);
    // The consent box is printed inside the opt-in block, next to this hidden
    // field, so its absence means the block did not render and no question was
    // put to the customer. A site can empty the block through the
    // mailpoet_woocommerce_checkout_optin_template filter with both settings
    // still on, which the settings alone cannot tell us.
    $consentFieldRendered = !empty($_POST[self::CHECKOUT_OPTIN_PRESENCE_CHECK_INPUT_NAME]);

    $subscribed = $this->handleSubscriberOptin($subscriber, $checkoutOptin, $trackingConsent, $isNewSubscriber, $consentFieldRendered);
    if ($this->shouldPassOptinToAutomateWoo($subscriber, $this->wcHelper->wcGetOrder($orderId))) {
      $this->triggerAutomateWooOptin();
    }

    $this->subscriberTimeZoneRecorder->record(
      $subscriber,
      $this->request->getStringParam(SubscriberEntity::TIME_ZONE_FIELD_NAME),
      SubscriberEntity::TIME_ZONE_SOURCE_WOOCOMMERCE_CHECKOUT
    );

    return $subscribed;
  }

  /**
   * Subscribe a subscriber.
   *
   * @param SubscriberEntity $subscriber Subscriber object
   * @param bool $shouldSubscribe Whether the subscriber should be subscribed
   * @param bool $trackingConsent Whether the separate tracking-consent box was ticked
   */
  public function handleSubscriberOptin(SubscriberEntity $subscriber, bool $shouldSubscribe, bool $trackingConsent = false, bool $isNewSubscriber = false, ?bool $consentFieldRendered = null): bool {
    // Recorded before the opt-in branch, and independently of it: consenting to
    // tracking and subscribing are two separate decisions, so a customer who
    // declines the newsletter can still allow tracking and vice versa.
    $this->applyTrackingConsent($subscriber, $trackingConsent, $isNewSubscriber, $consentFieldRendered);

    // Forget an earlier opt-in handled in the same process
    unset($this->customersListAwaitsConfirmation[$subscriber->getEmail()]);

    $wcSegment = $this->segmentsRepository->getWooCommerceSegment();

    $segmentIds = (array)$this->settings->get(self::OPTIN_SEGMENTS_SETTING_NAME, []);
    $moreSegmentsToSubscribe = [];
    if (!empty($segmentIds)) {
      $moreSegmentsToSubscribe = $this->segmentsRepository->findByIds($segmentIds);
    }
    $signupConfirmation = $this->settings->get('signup_confirmation');

    if ($shouldSubscribe) {
      $subscriber->setSource(Source::WOOCOMMERCE_CHECKOUT);
      $segments = array_merge([$wcSegment], $moreSegmentsToSubscribe);
      $segmentIdsToConfirm = [];

      if (
        $subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED
        && (bool)$signupConfirmation['enabled']
      ) {
        // Opt-in lists the subscriber isn't in yet are added only after confirmation.
        // The WooCommerce Customers list waits only if the subscriber left it, the customer sync adds other customers.
        $segmentsToHold = $this->hasLeftSegment($subscriber, $wcSegment) ? $segments : $moreSegmentsToSubscribe;
        $segmentIdsToConfirm = $this->subscriberActions->holdSegmentsForConfirmation(
          $subscriber,
          array_map(function (SegmentEntity $segment): int {
            return (int)$segment->getId();
          }, $segmentsToHold)
        );
      }

      if (
        ($subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED)
        || ((bool)$signupConfirmation['enabled'] === false)
      ) {
        $this->subscribe($subscriber);
      } else {
        $this->requireSubscriptionConfirmation($subscriber);
      }

      $segmentsToConfirm = array_filter($segments, function (SegmentEntity $segment) use ($segmentIdsToConfirm): bool {
        return in_array((int)$segment->getId(), $segmentIdsToConfirm, true);
      });
      $this->subscriberSegmentRepository->subscribeToSegments(
        $subscriber,
        array_filter($segments, function (SegmentEntity $segment) use ($segmentIdsToConfirm): bool {
          return !in_array((int)$segment->getId(), $segmentIdsToConfirm, true);
        })
      );

      if ($segmentsToConfirm) {
        // Use the confirmation email and page of the lists waiting for confirmation
        [$confirmationEmailId, $confirmationPageId] = $this->confirmationEmailResolver->resolveFromSegments($segmentsToConfirm);
        $sent = $this->sendConfirmationEmail($subscriber, $confirmationEmailId, $confirmationPageId);
        if ($sent && in_array((int)$wcSegment->getId(), $segmentIdsToConfirm, true)) {
          $this->customersListAwaitsConfirmation[$subscriber->getEmail()] = true;
        }
      }

      return true;
    } else {
      return false;
    }
  }

  /**
   * Checkout always acts on a subscriber row that already exists (the
   * WooCommerce customer sync creates it), so an unticked box leaves an earlier
   * choice alone rather than revoking it. Persisted here because this path
   * writes the entity itself instead of going through SubscriberSaveController.
   */
  private function applyTrackingConsent(SubscriberEntity $subscriber, bool $granted, bool $isNewSubscriber = false, ?bool $consentFieldRendered = null): void {
    if (!$this->wasTrackingConsentOffered($consentFieldRendered)) {
      return;
    }
    $method = SubscriberEntity::TRACKING_CONSENT_METHOD_WOOCOMMERCE_CHECKOUT;
    $before = $subscriber->getTrackingConsent();

    $this->trackingConsentCapture->applyToSubscriber(
      $subscriber,
      $granted,
      $method,
      $this->trackingConsentCapture->getCopy($method),
      $isNewSubscriber
    );

    if ($subscriber->getTrackingConsent() !== $before) {
      $this->subscribersRepository->persist($subscriber);
      $this->subscribersRepository->flush();
    }
  }

  public function hideAutomateWooOptinCheckbox(): void {
    if (!$this->wp->isPluginActive('automatewoo/automatewoo.php')) {
      return;
    }
    // Hide AutomateWoo checkout opt-in so we won't end up with two opt-ins
    $this->wp->removeAction(
      'woocommerce_checkout_after_terms_and_conditions',
      ['AutomateWoo\Frontend', 'output_checkout_optin_checkbox']
    );
  }

  /**
   * AutomateWoo emails its own confirmation for a checkout opt-in. When MailPoet has just
   * sent a confirmation email that covers the WooCommerce Customers list, that email stands
   * for both, and AutomateWooHooks opts the AutomateWoo customer in once it is confirmed.
   *
   * AutomateWoo opts in the account that placed the order, MailPoet the billing email. When
   * they differ, MailPoet's confirmation says nothing about the account.
   *
   * @param \WC_Order|mixed $order
   */
  public function shouldPassOptinToAutomateWoo(SubscriberEntity $subscriber, $order): bool {
    if (!isset($this->customersListAwaitsConfirmation[$subscriber->getEmail()])) {
      return true;
    }
    $user = $order instanceof \WC_Order && $order->get_user_id() ? $this->wp->getUserdata($order->get_user_id()) : null;
    return $user instanceof \WP_User && strtolower($user->user_email) !== strtolower($subscriber->getEmail()); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  private function triggerAutomateWooOptin(): void {
    if (
      !$this->isCheckoutOptinEnabled()
      || !$this->wp->isPluginActive('automatewoo/automatewoo.php')
      || empty($_POST[self::CHECKOUT_OPTIN_INPUT_NAME])
    ) {
      return;
    }
    // Emulate checkout opt-in triggering for AutomateWoo
    $_POST['automatewoo_optin'] = 'On';
  }

  /**
   * The checkbox is only shown when the setting is on, so its value counts only then.
   */
  private function isCheckoutOptinEnabled(): bool {
    return (bool)$this->settings->get(self::OPTIN_ENABLED_SETTING_NAME, false);
  }

  private function hasLeftSegment(SubscriberEntity $subscriber, SegmentEntity $segment): bool {
    $subscriberSegment = $this->subscriberSegmentRepository->findOneBy(['subscriber' => $subscriber, 'segment' => $segment]);
    return $subscriberSegment && $subscriberSegment->getStatus() !== SubscriberEntity::STATUS_SUBSCRIBED;
  }

  private function subscribe(SubscriberEntity $subscriber) {
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    if (empty($subscriber->getConfirmedIp()) && empty($subscriber->getConfirmedAt())) {
      $subscriber->setConfirmedIp(Helpers::getIP());
      $subscriber->setConfirmedAt(new Carbon());
    }

    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
  }

  private function requireSubscriptionConfirmation(SubscriberEntity $subscriber) {
    $subscriber->setStatus(SubscriberEntity::STATUS_UNCONFIRMED);
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();
    if ($this->sendConfirmationEmail($subscriber)) {
      // Confirming the subscription confirms all its lists, the WooCommerce Customers list too
      $this->customersListAwaitsConfirmation[$subscriber->getEmail()] = true;
    }
  }

  private function sendConfirmationEmail(SubscriberEntity $subscriber, ?int $confirmationEmailId = null, ?int $confirmationPageId = null): bool {
    try {
      return $this->confirmationEmailMailer->sendConfirmationEmailOnce($subscriber, $confirmationEmailId, $confirmationPageId, true);
    } catch (\Exception $e) {
      // ignore errors
      return false;
    }
  }
}
