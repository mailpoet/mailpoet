<?php declare(strict_types = 1);

namespace MailPoet\EmailEditor\Integrations\MailPoet;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\Settings_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Engine\User_Theme;
use MailPoet\Analytics\Analytics;
use MailPoet\API\JSON\AjaxErrorMessages;
use MailPoet\Config\AccessControl;
use MailPoet\Config\Env;
use MailPoet\Config\Installer;
use MailPoet\Config\ServicesChecker;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailEditor as EditorInitController;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailPresets\EmailPresetPostType;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Features\FeaturesController;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController as MailPoetSettings;
use MailPoet\Settings\UserFlagsController;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Util\CdnAssetUrl;
use MailPoet\Util\FreeDomains;
use MailPoet\Util\License\Features\CapabilitiesManager;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\WP\Functions as WPFunctions;

class EditorPageRenderer {
  private WPFunctions $wp;

  private Settings_Controller $settingsController;

  private Theme_Controller $themeController;

  private User_Theme $userTheme;

  private DependencyNotice $dependencyNotice;

  private CdnAssetUrl $cdnAssetUrl;

  private ServicesChecker $servicesChecker;

  private SubscribersFeature $subscribersFeature;

  private MailPoetSettings $mailpoetSettings;

  private NewslettersRepository $newslettersRepository;

  private UserFlagsController $userFlagsController;

  private Analytics $analytics;

  private Bridge $bridge;

  private AuthorizedEmailsController $authorizedEmailsController;

  private AuthorizedSenderDomainController $senderDomainController;

  private FeaturesController $featuresController;

  private CapabilitiesManager $capabilitiesManager;

  private TrackingConsentController $trackingConsentController;

  private AjaxErrorMessages $ajaxErrorMessages;

  private EmailPresetPostType $emailPresetPostType;

  public function __construct(
    WPFunctions $wp,
    CdnAssetUrl $cdnAssetUrl,
    ServicesChecker $servicesChecker,
    SubscribersFeature $subscribersFeature,
    DependencyNotice $dependencyNotice,
    MailPoetSettings $mailpoetSettings,
    NewslettersRepository $newslettersRepository,
    UserFlagsController $userFlagsController,
    Analytics $analytics,
    Bridge $bridge,
    AuthorizedEmailsController $authorizedEmailsController,
    AuthorizedSenderDomainController $senderDomainController,
    FeaturesController $featuresController,
    CapabilitiesManager $capabilitiesManager,
    TrackingConsentController $trackingConsentController,
    AjaxErrorMessages $ajaxErrorMessages,
    EmailPresetPostType $emailPresetPostType
  ) {
    $this->wp = $wp;
    $this->settingsController = Email_Editor_Container::container()->get(Settings_Controller::class);
    $this->cdnAssetUrl = $cdnAssetUrl;
    $this->servicesChecker = $servicesChecker;
    $this->subscribersFeature = $subscribersFeature;
    $this->themeController = Email_Editor_Container::container()->get(Theme_Controller::class);
    $this->userTheme = Email_Editor_Container::container()->get(User_Theme::class);
    $this->dependencyNotice = $dependencyNotice;
    $this->mailpoetSettings = $mailpoetSettings;
    $this->newslettersRepository = $newslettersRepository;
    $this->userFlagsController = $userFlagsController;
    $this->analytics = $analytics;
    $this->bridge = $bridge;
    $this->authorizedEmailsController = $authorizedEmailsController;
    $this->senderDomainController = $senderDomainController;
    $this->featuresController = $featuresController;
    $this->capabilitiesManager = $capabilitiesManager;
    $this->trackingConsentController = $trackingConsentController;
    $this->ajaxErrorMessages = $ajaxErrorMessages;
    $this->emailPresetPostType = $emailPresetPostType;
  }

  public function render() {
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- is_numeric guard plus int cast is the sanitization
    $rawPostId = $_GET['post'] ?? null;
    $postId = is_numeric($rawPostId) ? intval($rawPostId) : 0;
    $post = $this->wp->getPost($postId);
    if (!$post instanceof \WP_Post) {
      return;
    }
    $currentPostType = $post->post_type; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $isEmailPreset = $this->emailPresetPostType->isPreset($post);
    // A preset has no newsletter row; an email must have one.
    $newsletter = null;
    if (!$isEmailPreset) {
      $newsletter = $currentPostType === EditorInitController::MAILPOET_EMAIL_POST_TYPE
        ? $this->newslettersRepository->findOneBy(['wpPost' => $postId])
        : null;
      if (!$newsletter instanceof NewsletterEntity) {
        return;
      }
    }
    $dependenciesMissing = $this->dependencyNotice->checkDependenciesAndEventuallyShowNotice();
    // Core takes the post lock on load only for its own editor, and replace_editor returns
    // before that, so take it here. Otherwise there is none until the first heartbeat.
    $postLock = $dependenciesMissing ? ['isLocked' => false] : $this->lockPost($post);

    // load analytics (mixpanel) library
    if ($this->analytics->isEnabled()) {
      add_filter('admin_footer', [$this, 'loadAnalyticsModule'], 24);
    }

    // load mailpoet email editor JS integrations
    $editorIntegrationAssetsParams = require Env::$assetsPath . '/dist/js/email_editor_integration/email_editor_integration.asset.php';
    $this->wp->wpEnqueueScript(
      'email_editor_integration',
      Env::$assetsUrl . '/dist/js/email_editor_integration/email_editor_integration.js',
      $editorIntegrationAssetsParams['dependencies'],
      $editorIntegrationAssetsParams['version'],
      true
    );
    $this->wp->wpSetScriptTranslations('email_editor_integration', 'mailpoet');
    $this->wp->wpEnqueueStyle(
      'email_editor_integration',
      Env::$assetsUrl . '/dist/js/email_editor_integration/email_editor_integration.css',
      ['wp-components'],
      $editorIntegrationAssetsParams['version']
    );

    $styleParams = require Env::$assetsPath . '/dist/js/email-editor/style/style.asset.php';
    $this->wp->wpEnqueueStyle(
      'mailpoet_email_editor',
      Env::$assetsUrl . '/dist/js/email-editor/style/style.css',
      [],
      $styleParams['version']
    );

    // The email editor needs to load block categories to avoid warning and missing category names.
    // See: https://github.com/WordPress/WordPress/blob/753817d462955eb4e40a89034b7b7c375a1e43f3/wp-admin/edit-form-blocks.php#L116-L120.
    wp_add_inline_script(
      'wp-blocks',
      sprintf('wp.blocks.setCategories( %s );', wp_json_encode(get_block_categories($post), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES)),
      'after'
    );

    // Preload server-registered block schemas to avoid warning about missing block titles.
    // See: https://github.com/WordPress/WordPress/blob/753817d462955eb4e40a89034b7b7c375a1e43f3/wp-admin/edit-form-blocks.php#L144C1-L148C3.
    wp_add_inline_script(
      'wp-blocks',
      sprintf('wp.blocks.unstable__bootstrapServerSideBlockDefinitions( %s );', wp_json_encode(get_block_editor_server_block_settings(), JSON_HEX_TAG | JSON_UNESCAPED_SLASHES))
    );

    $editorSettings = $this->settingsController->get_settings();
    $editorSettings['displaySendEmailButton'] = true;
    // What core's edit-form-blocks.php passes, so the editor shows who has the email open.
    // The lock itself goes separately: core's editor would release it on beforeunload, even
    // when the person then stays on the page, so release-post-lock.ts releases it instead.
    $activePostLock = $postLock['activePostLock'] ?? '';
    unset($postLock['activePostLock']);
    $editorSettings['postLock'] = $postLock;
    $editorSettings['postLockUtils'] = [
      'nonce' => $this->wp->wpCreateNonce('lock-post_' . $post->ID),
      'unlockNonce' => $this->wp->wpCreateNonce('update-post_' . $post->ID),
      'ajaxUrl' => $this->wp->adminUrl('admin-ajax.php'),
    ];

    $currentUserEmail = $this->wp->wpGetCurrentUser()->user_email;

    $isAutomationNewsletter = $newsletter && ($newsletter->isAutomation() || $newsletter->isAutomationTransactional());
    $automationId = $newsletter ? $newsletter->getOptionValue('automationId') : null;

    $listingUrl = 'page=mailpoet-newsletters';
    $sendUrl = $newsletter ? 'page=mailpoet-newsletters#/send/' . $newsletter->getId() : $listingUrl;
    $backUrl = 'page=mailpoet-newsletters';

    if ($isAutomationNewsletter) {
      $listingUrl = 'page=mailpoet-automation';
      $sendUrl = 'page=mailpoet-automation-editor&id=' . $automationId;
      $backUrl = $sendUrl;
    }

    $this->wp->wpLocalizeScript(
      'email_editor_integration',
      'WooCommerceEmailEditor',
      [
        'current_post_type' => $currentPostType,
        'current_post_id' => $post->ID,
        'active_post_lock' => $activePostLock,
        'current_wp_user_email' => $currentUserEmail,
        'editor_settings' => $editorSettings,
        'editor_theme' => $this->themeController->get_base_theme()->get_raw_data(),
        'user_theme_post_id' => $this->userTheme->get_user_theme_post()->ID,
        'urls' => [
          'listings' => admin_url('admin.php?' . $listingUrl),
          'send' => admin_url('admin.php?' . $sendUrl),
          'back' => admin_url('admin.php?' . $backUrl),
        ],
      ]
    );

    $installedAtDiff = (new \DateTime((string)$this->mailpoetSettings->get('installed_at')))->diff(new \DateTime());
    // Survey should be displayed only if there are 2 and more emails and the user hasn't seen it yet
    $displaySurvey = ($this->newslettersRepository->getCountOfEmailsWithWPPost() > 1) && !$this->userFlagsController->get(UserFlagsController::EMAIL_EDITOR_SURVEY);

    // Renders additional script data that some components require e.g. PremiumModal. This is done here instead of using
    // PageRenderer since that introduces other dependencies we want to avoid. Used by getUpgradeInfo.
    // some of these values are used by the powered by mailpoet block: mailpoet/assets/js/src/mailpoet-custom-email-editor-blocks/powered-by-mailpoet/
    $installer = new Installer(Installer::PREMIUM_PLUGIN_SLUG);
    $inline_script_data = [
      'mailpoet_premium_plugin_installed' => Installer::isPluginInstalled(Installer::PREMIUM_PLUGIN_SLUG),
      'mailpoet_premium_active' => $this->servicesChecker->isPremiumPluginActive(),
      'mailpoet_premium_plugin_activation_url' => $installer->generatePluginActivationUrl(Installer::PREMIUM_PLUGIN_PATH),
      'mailpoet_has_valid_api_key' => $this->subscribersFeature->hasValidApiKey(),
      'mailpoet_has_valid_premium_key' => $this->subscribersFeature->hasValidPremiumKey(),
      'mailpoet_has_premium_support' => $this->subscribersFeature->hasPremiumSupport(),
      'mailpoet_mta_method' => $this->mailpoetSettings->get('mta.method'),
      'mailpoet_mss_active' => $this->bridge->isMailpoetSendingServiceEnabled(),
      'mailpoet_authorized_emails' => [],
      'mailpoet_verified_sender_domains' => [],
      'mailpoet_partially_verified_sender_domains' => [],
      'mailpoet_all_sender_domains' => [],
      'mailpoet_sender_restrictions' => [],
      'mailpoet_free_domains' => FreeDomains::FREE_DOMAINS,
      'mailpoet_plugin_partial_key' => $this->servicesChecker->generatePartialApiKey(),
      'mailpoet_subscribers_count' => $this->subscribersFeature->getSubscribersCount(),
      'mailpoet_subscribers_limit' => $this->subscribersFeature->getSubscribersLimit(),
      'mailpoet_subscribers_limit_reached' => $this->subscribersFeature->check(),
      // settings needed for Satismeter tracking
      'mailpoet_3rd_party_libs_enabled' => $this->mailpoetSettings->get('3rd_party_libs.enabled') === '1',
      'mailpoet_display_nps_email_editor' => $displaySurvey,
      'mailpoet_display_nps_poll' => true,
      'mailpoet_current_wp_user' => $this->wp->wpGetCurrentUser()->to_array(),
      'mailpoet_current_wp_user_firstname' => $this->wp->wpGetCurrentUser()->user_firstname,
      'mailpoet_cdn_url' => $this->cdnAssetUrl->generateCdnUrl(""),
      'mailpoet_site_url' => $this->wp->siteUrl(),
      'mailpoet_review_request_illustration_url' => $this->cdnAssetUrl->generateCdnUrl('review-request/review-request-illustration.20190815-1427.svg'),
      'mailpoet_installed_days_ago' => (int)$installedAtDiff->format('%a'),
      'mailpoet_segments_api' => [
        'root' => rtrim($this->wp->escUrlRaw($this->wp->restUrl()), '/'),
        'nonce' => $this->wp->wpCreateNonce('wp_rest'),
      ],
      'mailpoet_is_automation_newsletter' => $isAutomationNewsletter,
      // Only a site that asks EVERY subscriber for consent needs an opt-out
      // link in its emails, so only then does content validation ask for one.
      'mailpoet_tracking_consent_ask_all' => $this->trackingConsentController->getSubscriberChoice() === TrackingConsentController::CHOICE_ASK_ALL,
      'mailpoet_automation_id' => $automationId,
      'mailpoet_feature_flags' => $this->featuresController->getAllFlags(),
      'mailpoet_capabilities' => $this->capabilitiesManager->getCapabilities(),
      'mailpoet_i18n' => $this->ajaxErrorMessages->getTranslations(),
      'mailpoet_ai_text_generation_available' => $this->wp->currentUserCan(AccessControl::PERMISSION_MANAGE_EMAILS)
        && function_exists('wp_ai_client_prompt')
        && wp_ai_client_prompt('test')->is_supported_for_text_generation(),
    ];
    if ($this->bridge->isMailpoetSendingServiceEnabled()) {
      $inline_script_data['mailpoet_authorized_emails'] = $this->authorizedEmailsController->getAuthorizedEmailAddresses();
      $inline_script_data['mailpoet_verified_sender_domains'] = $this->senderDomainController->getFullyVerifiedSenderDomains(true);
      $inline_script_data['mailpoet_partially_verified_sender_domains'] = $this->senderDomainController->getPartiallyVerifiedSenderDomains(true);
      $inline_script_data['mailpoet_all_sender_domains'] = $this->senderDomainController->getAllSenderDomains();
      $inline_script_data['mailpoet_sender_restrictions'] = [
        'lowerLimit' => AuthorizedSenderDomainController::LOWER_LIMIT,
        'isAuthorizedDomainRequiredForNewCampaigns' => $this->senderDomainController->isAuthorizedDomainRequiredForNewCampaigns(),
        'campaignTypes' => NewsletterEntity::CAMPAIGN_TYPES,
        'skipAuthorization' => $this->senderDomainController->shouldSkipAuthorization(),
      ];
    }
    $emailRegexScript = <<<'JS'
var mailpoet_email_regex = /(?=^[+a-zA-Z0-9_.!#$%&'*\/=?^`{|}~-]+@([a-zA-Z0-9-]+\.)+[a-zA-Z0-9]{2,63}$)(?=^(([^<>()\[\]\\.,;:\s@"]+(\.[^<>()\[\]\\.,;:\s@"]+)*)|(".+"))@((\[[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}])|(([a-zA-Z\-0-9]+\.)+[a-zA-Z]{2,})))/;
JS;
    $inlineScript = implode('', array_map(function ($key) use ($inline_script_data) {
      return sprintf("var %s=%s;", $key, wp_json_encode($inline_script_data[$key], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES));
    }, array_keys($inline_script_data)));
    $inlineScript = $emailRegexScript . $inlineScript;
    $scriptHandles = [
      'email_editor_integration',
      'mailpoet-powered-by-mailpoet-block',
    ];
    foreach ($scriptHandles as $scriptHandle) {
      $this->wp->wpAddInlineScript($scriptHandle, $inlineScript, 'before');
    }

    // Load CSS from Post Editor
    $this->wp->wpEnqueueStyle('wp-edit-post');
    // Load CSS for the format library - used for example in popover
    $this->wp->wpEnqueueStyle('wp-format-library');

    // Enqueue media library scripts
    $this->wp->wpEnqueueMedia();

    $this->preloadRestApiData($post, $newsletter);

    require_once ABSPATH . 'wp-admin/admin-header.php';
    echo '<div id="mailpoet-email-editor" class="block-editor block-editor__container hide-if-no-js"></div>';
  }

  private function preloadRestApiData(\WP_Post $post, ?NewsletterEntity $newsletter): void {
    $userThemePostId = $this->userTheme->get_user_theme_post()->ID;
    $templateSlug = get_post_meta($post->ID, '_wp_page_template', true);
    $postType = $post->post_type; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $routes = [
      '/wp/v2/' . $postType . '/' . intval($post->ID) . '?context=edit',
      '/wp/v2/types/' . $postType . '?context=edit',
      '/wp/v2/global-styles/' . intval($userThemePostId) . '?context=edit', // Global email styles
      '/wp/v2/block-patterns/patterns',
      '/wp/v2/templates?context=edit',
      '/wp/v2/block-patterns/categories',
      '/wp/v2/settings',
      '/wp/v2/types?context=view',
      '/wp/v2/taxonomies?context=view',
    ];

    if (is_string($templateSlug) && $templateSlug !== '') {
      $routes[] = '/wp/v2/templates/lookup?slug=' . $templateSlug;
    } elseif ($newsletter) {
      // Keep the query in sync with the woocommerce_email_editor_recent_emails_query filter
      // in assets/js/src/mailpoet-email-editor-integration/index.ts. If the two differ,
      // the editor asks for a different path and the preloaded data is not used.
      $routes[] = '/wp/v2/mailpoet_email?context=edit&per_page=30&status=publish,sent,draft';
    }

    // Preload personalization tags for automation emails
    // Note: The registry is already extended in render() before preloading.
    // We include post_id to match the WooCommerce Email Editor's request URL.
    if ($newsletter && ($newsletter->isAutomation() || $newsletter->isAutomationTransactional())) {
      $routes[] = '/woocommerce-email-editor/v1/personalization_tags?context=view&per_page=-1&post_id=' . intval($post->ID);
    }

    // Preload the data for the specified routes
    $preloadData = array_reduce(
      $routes,
      'rest_preload_api_request',
      []
    );

    // Add inline script to set up preloading middleware
    wp_add_inline_script(
      'wp-blocks',
      sprintf(
        'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );',
        wp_json_encode($preloadData, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES)
      )
    );
  }

  /**
   * Takes the lock, or says who has it, the way core's edit-form-blocks.php does.
   *
   * @return array{isLocked: bool, activePostLock?: string, user?: array{name: string, avatar?: string}|null}
   */
  private function lockPost(\WP_Post $post): array {
    $userId = $this->wp->wpCheckPostLock($post->ID);
    if (!$userId) {
      $lock = $this->wp->wpSetPostLock($post->ID);
      return ['isLocked' => false, 'activePostLock' => $lock ? implode(':', $lock) : ''];
    }
    /** This filter is documented in wp-admin/includes/post.php */
    if (!$this->wp->applyFilters('show_post_locked_dialog', true, $post, $userId)) {
      return ['isLocked' => false, 'user' => null];
    }
    $user = $this->wp->getUserdata($userId);
    $details = ['name' => $user instanceof \WP_User ? $user->display_name : __('Someone', 'mailpoet')]; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if ($this->wp->getOption('show_avatars')) {
      $details['avatar'] = (string)$this->wp->getAvatarUrl($userId, ['size' => 128]);
    }
    return ['isLocked' => true, 'user' => $details];
  }

  public function loadAnalyticsModule() {  // phpcs:ignore -- MissingReturnStatement not required
    $publicId = $this->analytics->getPublicId();
    $isPublicIdNew = $this->analytics->isPublicIdNew();
    // this is required here because of `analytics-event.js` and order of script load and use in `mailpoet-email-editor-integration/index.ts`
    $libs3rdPartyEnabled = $this->mailpoetSettings->get('3rd_party_libs.enabled') === '1';

    // we need to set this values because they are used in the analytics.html file
    ?>
      <script type="text/javascript"> <?php // phpcs:ignore ?>
        window.mailpoet_analytics_enabled = true;
        window.mailpoet_analytics_public_id = '<?php echo esc_js($publicId); ?>';
        window.mailpoet_analytics_new_public_id = <?php echo wp_json_encode($isPublicIdNew, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES); ?>;
        window.mailpoet_3rd_party_libs_enabled = <?php echo wp_json_encode($libs3rdPartyEnabled, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES); ?>;
        window.mailpoet_version = '<?php echo esc_js(MAILPOET_VERSION); ?>';
        window.mailpoet_premium_version = '<?php echo esc_js((defined('MAILPOET_PREMIUM_VERSION')) ? MAILPOET_PREMIUM_VERSION : ''); ?>';
      </script>
    <?php

    include_once Env::$viewsPath . '/analytics.html';
  }
}
