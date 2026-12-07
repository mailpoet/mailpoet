<?php declare(strict_types = 1);

namespace MailPoet\Config;

use MailPoet\WP\Functions as WPFunctions;
use MailPoet\WPCOM\DotcomHelperFunctions;

class PremiumInstallState {
  public const BLOCKER_NO_PERMISSION = 'no_permission';
  public const BLOCKER_HOST_BLOCKED = 'host_blocked';

  private WPFunctions $wp;

  private DotcomHelperFunctions $dotcomHelperFunctions;

  private ?string $freeVersion;

  public function __construct(
    WPFunctions $wp,
    DotcomHelperFunctions $dotcomHelperFunctions,
    ?string $freeVersion = null
  ) {
    $this->wp = $wp;
    $this->dotcomHelperFunctions = $dotcomHelperFunctions;
    $this->freeVersion = $freeVersion;
  }

  public function isDotcom(): bool {
    return $this->dotcomHelperFunctions->isDotcom();
  }

  public function getInstallBlocker(): ?string {
    if ($this->isDotcom()) {
      return null;
    }
    $premiumVersion = $this->getInstalledPremiumVersion();
    if ($premiumVersion === null || $this->isVersionOutOfDate($premiumVersion)) {
      // Same context core uses for install_plugins, and checked first because file mods off also denies that capability.
      if (!$this->wp->wpIsFileModAllowed('capability_update_core')) {
        return self::BLOCKER_HOST_BLOCKED;
      }
      if (!$this->wp->currentUserCan('install_plugins')) {
        return self::BLOCKER_NO_PERMISSION;
      }
    }
    if (
      $premiumVersion !== null
      && !$this->wp->isPluginActive(Installer::PREMIUM_PLUGIN_PATH)
      && !$this->wp->currentUserCan('activate_plugins')
    ) {
      return self::BLOCKER_NO_PERMISSION;
    }
    return null;
  }

  public function getInstalledPremiumVersion(): ?string {
    $plugins = $this->wp->getPlugins('/' . Installer::PREMIUM_PLUGIN_SLUG);
    $version = $plugins[basename(Installer::PREMIUM_PLUGIN_PATH)]['Version'] ?? null;
    return is_string($version) && $version !== '' ? $version : null;
  }

  public function isPremiumOutOfDate(): bool {
    $premiumVersion = $this->getInstalledPremiumVersion();
    return $premiumVersion !== null && $this->isVersionOutOfDate($premiumVersion);
  }

  private function isVersionOutOfDate(string $premiumVersion): bool {
    $freeVersion = $this->freeVersion ?? MAILPOET_VERSION;
    return version_compare($this->majorMinor($premiumVersion), $this->majorMinor($freeVersion), '<');
  }

  private function majorMinor(string $version): string {
    return implode('.', array_slice(explode('.', $version), 0, 2));
  }
}
