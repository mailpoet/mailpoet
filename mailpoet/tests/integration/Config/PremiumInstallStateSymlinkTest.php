<?php declare(strict_types = 1);

namespace MailPoet\Config;

use MailPoet\WP\Functions as WPFunctions;

class PremiumInstallStateSymlinkTest extends \MailPoetTest {
  private string $tempDir;

  public function _before() {
    parent::_before();
    $this->tempDir = sys_get_temp_dir() . '/mailpoet-premium-state-' . uniqid('', true);
    mkdir($this->tempDir . '/target', 0777, true);
  }

  public function _after() {
    parent::_after();
    $premiumDir = $this->tempDir . '/mailpoet-premium';
    if (is_link($premiumDir)) {
      unlink($premiumDir);
    } elseif (is_dir($premiumDir)) {
      rmdir($premiumDir);
    }
    rmdir($this->tempDir . '/target');
    rmdir($this->tempDir);
  }

  public function testPremiumFolderThatIsASymlinkIsManagedByPlatform(): void {
    symlink($this->tempDir . '/target', $this->tempDir . '/mailpoet-premium');

    verify($this->createState()->isPremiumManagedByPlatform())->true();
  }

  public function testPremiumFolderThatIsARealFolderIsNotManagedByPlatform(): void {
    mkdir($this->tempDir . '/mailpoet-premium');

    verify($this->createState()->isPremiumManagedByPlatform())->false();
  }

  public function testMissingPremiumFolderIsNotManagedByPlatform(): void {
    verify($this->createState()->isPremiumManagedByPlatform())->false();
  }

  private function createState(): PremiumInstallState {
    $pluginsDir = $this->tempDir;
    return new class(new WPFunctions(), $pluginsDir) extends PremiumInstallState {
      private string $pluginsDir;

      public function __construct(
        WPFunctions $wp,
        string $pluginsDir
      ) {
        parent::__construct($wp);
        $this->pluginsDir = $pluginsDir;
      }

      protected function getPremiumPluginDir(): string {
        return $this->pluginsDir . '/mailpoet-premium';
      }
    };
  }
}
