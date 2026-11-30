<?php declare(strict_types = 1);

namespace MailPoet\Test\Acceptance;

use Codeception\Scenario;
use MailPoet\Test\DataFactories\Settings;

class PremiumDownloadCest {
  public function downloadDoesNotInstallPremium(\AcceptanceTester $i, Scenario $scenario) {
    $i->wantTo('Download Premium from the key tab without MailPoet installing it');

    if (in_array('mailpoet-premium', $this->installedPlugins($i), true)) {
      $scenario->skip('Skipping, MailPoet Premium is installed in this environment.');
    }

    (new Settings())->withValidPremiumKey('premium-key');

    $i->login();
    $i->amOnMailpoetPage('Settings');
    $i->click('[data-automation-id="activation_settings_tab"]');
    $i->waitForText('MailPoet Premium is not installed.');
    $i->click(['xpath' => '//div[contains(@class, "mailpoet_install_premium_message")]/following-sibling::*[1]']);

    $i->waitForText('Get MailPoet Premium');
    $i->waitForText('Replace current with uploaded');
    $i->waitForElement('form[method="post"][target="_blank"][action^="https://release.mailpoet.com/"] input[name="api_key"]');
    $i->seeElement('a[href$="plugin-install.php?tab=upload"]');
    $i->waitForElementClickable('.mailpoet-premium-download-form button[type="submit"]');
    $i->click('.mailpoet-premium-download-form button[type="submit"]');
    $i->wait(2);

    verify($this->installedPlugins($i))->arrayNotContains('mailpoet-premium');
    $i->dontSee('Plugin installation failed');
  }

  private function installedPlugins(\AcceptanceTester $i): array {
    return $i->cliToArray(['plugin', 'list', '--field=name']);
  }
}
