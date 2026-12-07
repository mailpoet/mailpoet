<?php declare(strict_types = 1);

namespace MailPoet\Test\Acceptance;

use MailPoet\Test\DataFactories\Settings;

class PremiumDownloadCest {
  public function keyPageOffersTheDownloadStep(\AcceptanceTester $i) {
    $i->wantTo('See the Premium download step on the key tab');

    (new Settings())->withValidPremiumKey('premium-key');

    $i->login();
    $i->amOnMailpoetPage('Settings');
    $i->click('[data-automation-id="activation_settings_tab"]');

    if ($i->checkPluginIsActive('mailpoet-premium/mailpoet-premium.php')) {
      $i->waitForText('MailPoet Premium is active');
      return;
    }

    $i->waitForText('MailPoet Premium isn’t installed yet.');
    $i->click(['xpath' => '//div[contains(@class, "mailpoet_install_premium_message")]/following-sibling::*[1]']);

    $i->waitForElementVisible('.mailpoet-premium-modal');
    $i->waitForText('Your plan includes MailPoet Premium. Install it in three steps.', 10, '.mailpoet-premium-modal');
    $i->waitForText('Download MailPoet Premium', 10, '.mailpoet-premium-modal .mailpoet-premium-steps');
    $i->waitForElement('.mailpoet-premium-modal form[method="post"][target="_blank"][action^="https://release.mailpoet.com/"] input[type="hidden"][name="api_key"]');
    $i->waitForElementClickable('.mailpoet-premium-download-form button[type="submit"]');
  }
}
