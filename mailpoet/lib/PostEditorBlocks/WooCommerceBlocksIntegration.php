<?php declare(strict_types = 1);

namespace MailPoet\PostEditorBlocks;

use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\StoreApi\StoreApi;
use MailPoet\Config\Env;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Segments\WooCommerce as WooSegment;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\SubscriberTimeZoneRecorder;
use MailPoet\Subscribers\TrackingConsentCapture;
use MailPoet\WooCommerce\Helper as WooHelper;
use MailPoet\WooCommerce\Subscription as WooCommerceSubscription;
use MailPoet\WP\Functions as WPFunctions;

class WooCommerceBlocksIntegration {
  /** @var SettingsController */
  private $settings;

  /** @var WPFunctions */
  private $wp;

  /** @var WooCommerceSubscription */
  private $woocommerceSubscription;

  /** @var WooSegment */
  private $wooSegment;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var WooHelper  */
  private $wooHelper;

  /** @var TrackingConsentCapture */
  private $trackingConsentCapture;

  /** @var SubscriberTimeZoneRecorder */
  private $subscriberTimeZoneRecorder;

  public function __construct(
    WPFunctions $wp,
    SettingsController $settings,
    WooCommerceSubscription $woocommerceSubscription,
    WooSegment $wooSegment,
    SubscribersRepository $subscribersRepository,
    WooHelper $wooHelper,
    TrackingConsentCapture $trackingConsentCapture,
    SubscriberTimeZoneRecorder $subscriberTimeZoneRecorder
  ) {
    $this->wp = $wp;
    $this->settings = $settings;
    $this->woocommerceSubscription = $woocommerceSubscription;
    $this->wooSegment = $wooSegment;
    $this->subscribersRepository = $subscribersRepository;
    $this->wooHelper = $wooHelper;
    $this->trackingConsentCapture = $trackingConsentCapture;
    $this->subscriberTimeZoneRecorder = $subscriberTimeZoneRecorder;
  }

  public function init() {
    $this->wp->addAction(
      'woocommerce_blocks_checkout_block_registration',
      [$this, 'registerCheckoutFrontendBlocks'],
      15 // Run after AutomateWoo hooks
    );
    $addDataAttributesToBlockHook = '__experimental_woocommerce_blocks_checkout_update_order_from_request';
    $hooksVersionMatrix = [
      '7.2.0' => 'woocommerce_store_api_checkout_update_order_from_request',
      '6.3.0' => 'woocommerce_blocks_checkout_update_order_from_request',
    ];
    foreach ($hooksVersionMatrix as $version => $hook) {
      if (!$this->wooHelper->isWooCommerceBlocksActive($version)) {
        continue;
      }

      $addDataAttributesToBlockHook = $hook;
      break;
    }
    $this->wp->addAction(
      $addDataAttributesToBlockHook,
      [$this, 'processCheckoutBlockOptin'],
      5, // Run before AutomateWoo hooks
      2
    );
    $this->wp->addFilter(
      '__experimental_woocommerce_blocks_add_data_attributes_to_block',
      [$this, 'addDataAttributesToBlock']
    );
    $block = $this->wp->registerBlockTypeFromMetadata(Env::$assetsPath . '/dist/js/marketing-optin-block');
    // We need to force the script to load in the footer. register_block_type always adds the script to the header.
    if ($block instanceof \WP_Block_Type && isset($block->editor_script) && $block->editor_script) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $wpScripts = $this->wp->getWpScripts();
      $wpScripts->add_data($block->editor_script, 'group', 1); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }

    $this->extendRestApi();
  }

  /**
   * Load blocks in frontend with Checkout.
   */
  public function registerCheckoutFrontendBlocks($integration_registry) {
    $integration_registry->register(new MarketingOptinBlock(
      [
      'defaultText' => $this->wp->wpKsesPost((string)$this->settings->get('woocommerce.optin_on_checkout.message', '')),
      'optinEnabled' => $this->settings->get('woocommerce.optin_on_checkout.enabled', false),
      'trackingConsentEnabled' => $this->trackingConsentCapture->isCaptureEnabled(),
      'trackingConsentText' => $this->trackingConsentCapture->getCopy(
        SubscriberEntity::TRACKING_CONSENT_METHOD_WOOCOMMERCE_CHECKOUT
      ),
      'collectTimeZone' => $this->settings->isSettingEnabled('collect_subscriber_timezones.enabled'),
      ],
      $this->wp
    ));

    $this->unregisterAutomateWooCheckoutBlock($integration_registry);
  }

  public function unregisterAutomateWooCheckoutBlock($integration_registry) {
    if (!$this->settings->get('woocommerce.optin_on_checkout.enabled', false)) {
      return;
    }

    $blockName = 'automatewoo';

    $isAutomateWooRegistered = $integration_registry->is_registered($blockName);
    if ($isAutomateWooRegistered) {
      $integration_registry->unregister($blockName);
    }
  }

  public function addDataAttributesToBlock(array $blocks) {
    $blocks[] = 'mailpoet/marketing-optin-block';
    return $blocks;
  }

  public function extendRestApi() {
    $isOptinEnabled = $this->isOptinEnabled();
    $properties = [];
    if ($isOptinEnabled) {
      $properties['optin'] = [
        'description' => __('Subscribe to marketing opt-in.', 'mailpoet'),
        'type' => ['boolean', 'null'],
      ];
      // Deliberately a second field rather than part of 'optin': consent
      // to open and click tracking may never be bundled with the
      // marketing opt-in.
      $properties['tracking_consent'] = [
        'description' => __('Allow tracking of email opens and link clicks.', 'mailpoet'),
        'type' => ['boolean', 'null'],
      ];
    }
    if ($this->settings->isSettingEnabled('collect_subscriber_timezones.enabled')) {
      $properties['time_zone'] = [
        'description' => __('Time zone of the customer’s browser.', 'mailpoet'),
        'type' => ['string', 'null'],
      ];
    }
    if (!$properties) {
      return;
    }

    $extend = StoreApi::container()->get(ExtendSchema::class);
    $extend->register_endpoint_data(
      [
        'endpoint' => CheckoutSchema::IDENTIFIER,
        'namespace' => 'mailpoet',
        'schema_callback' => function () use ($properties) {
          return $properties;
        },
      ]
    );

    if ($isOptinEnabled) {
      $this->unregisterAutomateWooCheckoutApiEndpoint();
    }
  }

  private function isOptinEnabled(): bool {
    return (bool)$this->settings->get(WooCommerceSubscription::OPTIN_ENABLED_SETTING_NAME, false);
  }

  public function unregisterAutomateWooCheckoutApiEndpoint() {
    $extend = StoreApi::container()->get(ExtendSchema::class);
    $extend->register_endpoint_data(
      [
        'endpoint' => CheckoutSchema::IDENTIFIER,
        'namespace' => 'automatewoo',
        'schema_callback' => null,
      ]
    );
  }

  public function processCheckoutBlockOptin(\WC_Order $order, $request) {
    $checkoutOptin = $this->isOptinEnabled() && !empty($request['extensions']['mailpoet']['optin']);
    // The block sends this key as soon as it shows the consent box, ticked or not,
    // so a request without it comes from a checkout that never asked.
    $consentFieldRendered = isset($request['extensions']['mailpoet']['tracking_consent']);
    $trackingConsent = $consentFieldRendered && (bool)$request['extensions']['mailpoet']['tracking_consent'];

    if (!$order->get_billing_email()) {
      if ($checkoutOptin) {
        $this->passOptinToAutomateWoo($request);
      }
      return;
    }

    // Fetch existing woo subscriber and in case there is not any sync as guest
    $email = $order->get_billing_email();
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email, 'isWoocommerceUser' => true]);
    // Deliberately unfiltered by isWoocommerceUser: a subscriber who signed up through a
    // form and is now checking out as a guest already exists, and the sync only flips
    // their flag rather than creating a row. Treating them as new would let an unticked
    // box overwrite consent they gave earlier, which STOMAIL-8305 forbids.
    $isNewSubscriber = $this->subscribersRepository->findOneBy(['email' => $email]) === null;
    if (!$subscriber instanceof SubscriberEntity) {
      $this->wooSegment->synchronizeGuestCustomer($order->get_id());
      $subscriber = $this->subscribersRepository->findOneBy(['email' => $email, 'isWoocommerceUser' => true]);
    }

    // Subscriber not found and guest sync failed
    if (!$subscriber instanceof SubscriberEntity) {
      if ($checkoutOptin) {
        $this->passOptinToAutomateWoo($request);
      }
      return null;
    }

    $this->woocommerceSubscription->handleSubscriberOptin($subscriber, $checkoutOptin, $trackingConsent, $isNewSubscriber, $consentFieldRendered);
    if ($checkoutOptin && $this->woocommerceSubscription->shouldPassOptinToAutomateWoo($subscriber, $order)) {
      $this->passOptinToAutomateWoo($request);
    }
    $this->subscriberTimeZoneRecorder->record(
      $subscriber,
      $request['extensions']['mailpoet']['time_zone'] ?? null,
      SubscriberEntity::TIME_ZONE_SOURCE_WOOCOMMERCE_CHECKOUT
    );
  }

  /**
   * Emulate checkout opt-in triggering for AutomateWoo. It runs on the same hook later.
   */
  private function passOptinToAutomateWoo($request): void {
    // Multi-dimensional array inside an ArrayAccess object
    // cannot be modified directly, so an intermediate variable is used
    $requestExtensions = $request['extensions'];
    $requestExtensions['automatewoo']['optin'] = 'On';
    $request['extensions'] = $requestExtensions;
  }
}
