<?php declare(strict_types = 1);

namespace MailPoet\Config;

use MailPoet\WP\Functions as WPFunctions;
use MailPoet\WPCOM\DotcomHelperFunctions;

class PremiumInstallStateTest extends \MailPoetUnitTest {
  public function testBlockerIsNullOnDotcom(): void {
    $state = $this->createState(['isDotcom' => true, 'fileMods' => false, 'canInstall' => false]);

    verify($state->getInstallBlocker())->null();
  }

  public function testBlockerIsHostBlockedWhenFileModsOffEvenWithoutCapability(): void {
    $state = $this->createState(['fileMods' => false, 'canInstall' => false]);

    verify($state->getInstallBlocker())->same('host_blocked');
  }

  public function testBlockerIsNoPermissionWithoutCapability(): void {
    $state = $this->createState(['fileMods' => true, 'canInstall' => false]);

    verify($state->getInstallBlocker())->same('no_permission');
  }

  public function testBlockerIsNullWhenUserCanInstall(): void {
    $state = $this->createState(['fileMods' => true, 'canInstall' => true]);

    verify($state->getInstallBlocker())->null();
  }

  public function testBlockerIsNoPermissionWhenInstalledPremiumCannotBeActivated(): void {
    $state = $this->createState(['premiumVersion' => '5.47.0', 'active' => false, 'canActivate' => false]);

    verify($state->getInstallBlocker())->same('no_permission');
  }

  public function testBlockerIsNullForInstalledPremiumWhenUserCanActivateButNotInstall(): void {
    $state = $this->createState(['premiumVersion' => '5.47.0', 'active' => false, 'canInstall' => false, 'fileMods' => false]);

    verify($state->getInstallBlocker())->null();
  }

  public function testBlockerIsNullForActivePremiumWhenUserCannotActivate(): void {
    $state = $this->createState(['premiumVersion' => '5.47.0', 'active' => true, 'canActivate' => false]);

    verify($state->getInstallBlocker())->null();
  }

  public function testBlockerUsesTheInstallCheckWhenInstalledPremiumIsOutOfDate(): void {
    $state = $this->createState(['premiumVersion' => '5.38.0', 'active' => true, 'canInstall' => false]);

    verify($state->getInstallBlocker())->same('no_permission');
  }

  public function testBlockerIsNullOnDotcomWhenUserCannotActivate(): void {
    $state = $this->createState(['isDotcom' => true, 'premiumVersion' => '5.47.0', 'active' => false, 'canActivate' => false]);

    verify($state->getInstallBlocker())->null();
  }

  public function testItReadsInstalledPremiumVersionFromThePluginHeader(): void {
    $state = $this->createState(['premiumVersion' => '5.47.0']);

    verify($state->getInstalledPremiumVersion())->same('5.47.0');
  }

  public function testInstalledVersionIsNullWhenPremiumIsNotInstalled(): void {
    $state = $this->createState([]);

    verify($state->getInstalledPremiumVersion())->null();
  }

  /**
   * @dataProvider outOfDateProvider
   */
  public function testOutOfDateComparesMajorAndMinorOnly(?string $premiumVersion, string $freeVersion, bool $expected): void {
    $state = $this->createState(['premiumVersion' => $premiumVersion], $freeVersion);

    verify($state->isPremiumOutOfDate())->same($expected);
  }

  public function outOfDateProvider(): array {
    return [
      'older minor' => ['5.38.0', '5.47.0', true],
      'same minor, older patch' => ['5.47.0', '5.47.3', false],
      'ahead of free' => ['5.48.0', '5.47.0', false],
      'older major' => ['4.99.0', '5.0.0', true],
      'not installed' => [null, '5.47.0', false],
    ];
  }

  private function createState(array $setup, string $freeVersion = '5.47.0'): PremiumInstallState {
    $wp = $this->makeEmpty(WPFunctions::class, [
      'wpIsFileModAllowed' => function (string $context) use ($setup): bool {
        return $context === 'capability_update_core' ? ($setup['fileMods'] ?? true) : true;
      },
      'currentUserCan' => function (string $capability) use ($setup): bool {
        if ($capability === 'install_plugins') {
          return $setup['canInstall'] ?? true;
        }
        return $capability === 'activate_plugins' && ($setup['canActivate'] ?? true);
      },
      'isPluginActive' => $setup['active'] ?? false,
      'getPlugins' => function (string $folder = '') use ($setup): array {
        if ($folder !== '/mailpoet-premium' || !isset($setup['premiumVersion'])) {
          return [];
        }
        return ['mailpoet-premium.php' => ['Version' => $setup['premiumVersion']]];
      },
    ]);
    $dotcom = $this->makeEmpty(DotcomHelperFunctions::class, [
      'isDotcom' => $setup['isDotcom'] ?? false,
    ]);
    return new PremiumInstallState($wp, $dotcom, $freeVersion);
  }
}
