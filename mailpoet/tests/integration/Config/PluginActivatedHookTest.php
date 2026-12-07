<?php declare(strict_types = 1);

namespace MailPoet\Config;

use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\WP\Functions as WPFunctions;

class PluginActivatedHookTest extends \MailPoetTest {
  /** @var PluginActivatedHook */
  private $hook;
  /** @var array */
  private $originalGet = [];
  /** @var array|null */
  private $originalActivePlugins = null;

  public function testItAddsANewMessageIfNetworkActivation() {
    $deferredAdminNotices = Stub::makeEmpty(
      'MailPoet\Config\DeferredAdminNotices',
      [
        'addNetworkAdminNotice' => Expected::exactly(1, function () {
        }),
      ],
      $this
    );
    $hook = new PluginActivatedHook($deferredAdminNotices);
    $hook->action("mailpoet/mailpoet.php", true);
  }

  public function testItDoesntAddAMessageIfPluginNameDiffers() {
    $deferredAdminNotices = Stub::makeEmpty(
      'MailPoet\Config\DeferredAdminNotices',
      [
        'addNetworkAdminNotice' => Expected::never(),
      ],
      $this
    );
    $hook = new PluginActivatedHook($deferredAdminNotices);
    $hook->action("some/plugin.php", true);
  }

  public function testItDoesntAddAMessageIfNoNetworkActivation() {
    $deferredAdminNotices = Stub::makeEmpty(
      'MailPoet\Config\DeferredAdminNotices',
      [
        'addNetworkAdminNotice' => Expected::never(),
      ],
      $this
    );
    $hook = new PluginActivatedHook($deferredAdminNotices);
    $hook->action("mailpoet/mailpoet.php", false);
  }

  public function testItRedirectsToKeyActivationAfterPremiumActivatedFromMailPoet() {
    $_GET['mailpoet_premium_return'] = '1';
    $this->hook->action('mailpoet-premium/mailpoet-premium.php', false);

    $location = WPFunctions::get()->applyFilters('wp_redirect', admin_url('plugins.php?activate=true&plugin_status=all&paged=1&s='), 302);

    verify($location)->same(admin_url('admin.php?page=mailpoet-settings&mailpoet_premium_activated=1#/premium'));
  }

  /**
   * @dataProvider unchangedRedirectProvider
   */
  public function testItKeepsCoreRedirect(array $query, string $plugin, bool $networkWide, string $path) {
    $_GET = array_merge($_GET, $query);
    $this->hook->action($plugin, $networkWide);

    $location = WPFunctions::get()->applyFilters('wp_redirect', admin_url($path), 302);

    verify($location)->same(admin_url($path));
  }

  public static function unchangedRedirectProvider(): array {
    return [
      'no marker' => [[], 'mailpoet-premium/mailpoet-premium.php', false, 'plugins.php?activate=true&plugin_status=all&paged=1&s='],
      'network-wide' => [['mailpoet_premium_return' => '1'], 'mailpoet-premium/mailpoet-premium.php', true, 'plugins.php?activate=true&plugin_status=all&paged=1&s='],
      'other plugin' => [['mailpoet_premium_return' => '1'], 'some/plugin.php', false, 'plugins.php?activate=true&plugin_status=all&paged=1&s='],
      'bulk activation' => [['mailpoet_premium_return' => '1', 'activate-multi' => 'true'], 'mailpoet-premium/mailpoet-premium.php', false, 'plugins.php?activate=true&plugin_status=all&paged=1&s='],
      'not the activate redirect' => [['mailpoet_premium_return' => '1'], 'mailpoet-premium/mailpoet-premium.php', false, 'plugins.php?error=true&plugin=mailpoet-premium%2Fmailpoet-premium.php'],
    ];
  }

  public function testItAddsTheReturnMarkerToCoreActivateLinkAfterUploadingPremium() {
    $this->setActivePlugins([]);
    $actions = [
      'activate_plugin' => '<a class="button button-primary" href="plugins.php?action=activate&amp;plugin=mailpoet-premium%2Fmailpoet-premium.php&amp;_wpnonce=abc123" target="_parent">Activate Plugin</a>',
      'plugins_page' => '<a href="http://example.com/wp-admin/plugin-install.php">Go to Plugin Installer</a>',
    ];

    $result = $this->hook->filterInstallCompleteActions($actions, new \stdClass(), 'mailpoet-premium/mailpoet-premium.php');

    verify($result)->same([
      'activate_plugin' => '<a class="button button-primary" href="plugins.php?action=activate&#038;plugin=mailpoet-premium%2Fmailpoet-premium.php&#038;_wpnonce=abc123&#038;mailpoet_premium_return=1" target="_parent">Activate Plugin</a>',
      'plugins_page' => '<a href="http://example.com/wp-admin/plugin-install.php">Go to Plugin Installer</a>',
    ]);
  }

  public function testItAddsGoBackLinkAfterReplacingActivePremium() {
    $this->setActivePlugins(['mailpoet-premium/mailpoet-premium.php']);
    $actions = [
      'plugins_page' => '<a href="http://example.com/wp-admin/plugin-install.php">Go to Plugin Installer</a>',
    ];

    $result = $this->hook->filterInstallCompleteActions($actions, new \stdClass(), 'mailpoet-premium/mailpoet-premium.php');

    verify($result)->same([
      'plugins_page' => '<a href="http://example.com/wp-admin/plugin-install.php">Go to Plugin Installer</a>',
      'go_back_to_mailpoet' => '<a href="' . esc_url(admin_url('admin.php?page=mailpoet-settings#/premium')) . '" target="_parent">Go back to MailPoet</a>',
    ]);
  }

  public function testItLeavesOtherPluginsInstallActionsUntouched() {
    $this->setActivePlugins(['some-plugin/some-plugin.php']);
    $actions = [
      'activate_plugin' => '<a class="button button-primary" href="plugins.php?action=activate&amp;plugin=some-plugin%2Fsome-plugin.php&amp;_wpnonce=abc123" target="_parent">Activate Plugin</a>',
    ];

    verify($this->hook->filterInstallCompleteActions($actions, new \stdClass(), 'some-plugin/some-plugin.php'))->same($actions);
  }

  public function testItLeavesNetworkActivateLinkUntouched() {
    $this->setActivePlugins([]);
    $actions = [
      'network_activate' => '<a class="button button-primary" href="plugins.php?action=activate&amp;networkwide=1&amp;plugin=mailpoet-premium%2Fmailpoet-premium.php&amp;_wpnonce=abc123" target="_parent">Network Activate</a>',
    ];

    verify($this->hook->filterInstallCompleteActions($actions, new \stdClass(), 'mailpoet-premium/mailpoet-premium.php'))->same($actions);
  }

  public function _before() {
    parent::_before();
    $this->originalGet = $_GET;
    $this->hook = new PluginActivatedHook(new DeferredAdminNotices());
  }

  public function _after() {
    remove_filter('wp_redirect', [$this->hook, 'redirectToPremiumKeyActivation']);
    $_GET = $this->originalGet;
    if ($this->originalActivePlugins !== null) {
      update_option('active_plugins', $this->originalActivePlugins);
      $this->originalActivePlugins = null;
    }
    parent::_after();
  }

  private function setActivePlugins(array $plugins): void {
    if ($this->originalActivePlugins === null) {
      $this->originalActivePlugins = (array)get_option('active_plugins', []);
    }
    update_option('active_plugins', $plugins);
  }
}
