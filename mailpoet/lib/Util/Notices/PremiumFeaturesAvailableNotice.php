<?php declare(strict_types = 1);

namespace MailPoet\Util\Notices;

use MailPoet\Config\Installer;
use MailPoet\Config\Menu;
use MailPoet\Config\PremiumInstallState;
use MailPoet\Config\ServicesChecker;
use MailPoet\Util\Helpers;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\WP\Functions as WPFunctions;
use MailPoet\WP\Notice;

class PremiumFeaturesAvailableNotice {

  /** @var SubscribersFeature */
  private $subscribersFeature;

  /** @var ServicesChecker */
  private $servicesChecker;

  /** @var Installer */
  private $premiumInstaller;

  /** @var WPFunctions */
  private $wp;

  /** @var bool */
  private $isPremiumPluginInstalled;

  /** @var PremiumInstallState */
  private $premiumInstallState;

  const DISMISS_NOTICE_TIMEOUT_SECONDS = 2592000; // 30 days
  const OPTION_NAME = 'dismissed-premium-features-available-notice';

  public function __construct(
    SubscribersFeature $subscribersFeature,
    ServicesChecker $servicesChecker,
    WPFunctions $wp,
    PremiumInstallState $premiumInstallState,
    ?bool $isPremiumPluginInstalled = null
  ) {
    $this->premiumInstallState = $premiumInstallState;
    $this->subscribersFeature = $subscribersFeature;
    $this->servicesChecker = $servicesChecker;
    $this->premiumInstaller = new Installer(Installer::PREMIUM_PLUGIN_PATH);
    $this->wp = $wp;
    $this->isPremiumPluginInstalled = $isPremiumPluginInstalled ?? Installer::isPluginInstalled(Installer::PREMIUM_PLUGIN_SLUG);
  }

  public function init($shouldDisplay): ?Notice {
    if (
      $shouldDisplay
      && !$this->wp->getTransient(self::OPTION_NAME)
      && $this->subscribersFeature->hasValidPremiumKey()
      && !$this->subscribersFeature->check()
      && (
        !$this->isPremiumPluginInstalled
        || !$this->servicesChecker->isPremiumPluginActive()
        || $this->needsPremiumUpdate()
      )
    ) {
      return $this->display();
    }

    return null;
  }

  public function display(): Notice {
    $extraClasses = 'mailpoet-dismissible-notice is-dismissible';
    $isOutOfDate = $this->needsPremiumUpdate();
    $blocker = $this->premiumInstallState->getInstallBlocker();

    if ($this->isPremiumPluginInstalled && !$isOutOfDate && $blocker !== PremiumInstallState::BLOCKER_NO_PERMISSION) {
      // The activate label reuses a translation from premium_messages.tsx
      $noticeString = __('Your current MailPoet plan includes advanced features, but they require the MailPoet Premium plugin to be installed and activated.', 'mailpoet');
      $noticeString .= ' [link]' . __('Activate MailPoet Premium plugin', 'mailpoet') . '[/link]';
      $link = $this->premiumInstaller->generatePluginActivationUrl(Installer::PREMIUM_PLUGIN_PATH);
      $noticeString = Helpers::replaceLinkTags($noticeString, $link, []);
      return Notice::displaySuccess($noticeString, $extraClasses, self::OPTION_NAME);
    }

    [$text, $buttonLabel] = $this->getModalNoticeCopy($blocker, $isOutOfDate);
    $message = sprintf('<p>%s</p><p>%s</p>', esc_html($text), $this->renderAction($buttonLabel));
    return Notice::displaySuccess($message, $extraClasses, self::OPTION_NAME, false);
  }

  private function needsPremiumUpdate(): bool {
    // The platform updates a managed Premium, so the notice never asks for an update.
    return !$this->premiumInstallState->isPremiumManagedByPlatform() && $this->premiumInstallState->isPremiumOutOfDate();
  }

  private function renderAction(string $label): string {
    // The form editor pages don't load the admin bundle that opens the modal.
    if (!Menu::isOnMailPoetAdminPage([Menu::FORM_EDITOR_PAGE_SLUG])) {
      return sprintf(
        '<a class="button" href="%s">%s</a>',
        esc_url($this->wp->adminUrl(Installer::PREMIUM_KEY_ACTIVATION_PATH)),
        esc_html($label)
      );
    }
    return sprintf(
      '<button type="button" class="button mailpoet-premium-notice-open-modal">%s</button>',
      esc_html($label)
    );
  }

  public function disable(): void {
    WPFunctions::get()->setTransient(self::OPTION_NAME, true, self::DISMISS_NOTICE_TIMEOUT_SECONDS);
  }

  /**
   * @return array{string, string} Notice text and button label.
   */
  private function getModalNoticeCopy(?string $blocker, bool $isOutOfDate): array {
    if ($blocker === PremiumInstallState::BLOCKER_NO_PERMISSION && $isOutOfDate) {
      return [
        __('MailPoet Premium needs an update, but your WordPress account can’t install plugins. Ask a site administrator to update it.', 'mailpoet'),
        __('Ask your site admin', 'mailpoet'),
      ];
    }
    if ($blocker === PremiumInstallState::BLOCKER_HOST_BLOCKED && $isOutOfDate) {
      return [
        __('MailPoet Premium needs an update, but plugin uploads are turned off on this site. Your developer or host needs to update it for you.', 'mailpoet'),
        __('Ask your developer or host', 'mailpoet'),
      ];
    }
    if ($blocker === PremiumInstallState::BLOCKER_NO_PERMISSION && $this->isPremiumPluginInstalled) {
      return [
        __('MailPoet Premium is installed, but your WordPress account can’t activate plugins. Ask a site administrator to activate it.', 'mailpoet'),
        __('Ask your site admin', 'mailpoet'),
      ];
    }
    if ($blocker === PremiumInstallState::BLOCKER_NO_PERMISSION) {
      return [
        __('Your plan includes MailPoet Premium, but your WordPress account can’t install plugins. Ask a site administrator to install and activate it.', 'mailpoet'),
        __('Ask your site admin', 'mailpoet'),
      ];
    }
    if ($blocker === PremiumInstallState::BLOCKER_HOST_BLOCKED) {
      return [
        __('Your plan includes MailPoet Premium, but plugin uploads are turned off on this site. Your developer or host needs to add it for you.', 'mailpoet'),
        __('Ask your developer or host', 'mailpoet'),
      ];
    }
    if ($isOutOfDate) {
      return [
        __('MailPoet Premium needs an update to work with this version of MailPoet.', 'mailpoet'),
        __('Update MailPoet Premium', 'mailpoet'),
      ];
    }
    return [
      __('Your plan includes MailPoet Premium, but it isn’t installed yet.', 'mailpoet'),
      __('Install MailPoet Premium', 'mailpoet'),
    ];
  }
}
