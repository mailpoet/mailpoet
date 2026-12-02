<?php declare(strict_types = 1);

namespace MailPoet\Statistics;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Util\Helpers;

class GATrackingTest extends \MailPoetTest {

  /** @var string */
  private $internalHost;

  /** @var string */
  private $gaCampaign;

  /** @var string */
  private $link;

  /** @var string[] */
  private $renderedNewsletter;

  /** @var GATracking */
  private $tracking;

  /** @var NewsletterEntity */
  private $newsletter;

  public function _before() {
    $this->tracking = $this->diContainer->get(GATracking::class);
    $this->internalHost = 'newsletters.mailpoet.com';
    $this->gaCampaign = 'SpringEmail';
    $this->link = add_query_arg(['foo' => 'bar', 'baz' => 'xyz'], 'https://www.mailpoet.com/');
    $this->renderedNewsletter = [
      'html' => '<p><a href="' . $this->link . '">Click here</a>. <a href="http://somehost.com/fff/?abc=123&email=[subscriber:email]">Do not process this</a> [link:some_link_shortcode]</p>',
      'text' => '[Click here](' . $this->link . '). [Do not process this](http://somehost.com/fff/?abc=123&email=[subscriber:email]) [link:some_link_shortcode]',
    ];
    $this->newsletter = (new NewsletterFactory())->withGaCampaign($this->gaCampaign)->create();
  }

  public function testItDoesNotSetGACampaignWhenTrackingIsDisabled() {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result)->equals($this->renderedNewsletter);
    verify($result['text'])->stringNotContainsString(add_query_arg([
      'utm_source' => 'mailpoet',
      'utm_medium' => 'email',
      'utm_source_platform' => 'mailpoet',
      'utm_campaign' => $this->gaCampaign,
    ], $this->link));

    $settings->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString(add_query_arg([
      'utm_source' => 'mailpoet',
      'utm_medium' => 'email',
      'utm_source_platform' => 'mailpoet',
      'utm_campaign' => $this->gaCampaign,
    ], $this->link));

    $settings->set('tracking.level', TrackingConfig::LEVEL_FULL);
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString(add_query_arg([
      'utm_source' => 'mailpoet',
      'utm_medium' => 'email',
      'utm_source_platform' => 'mailpoet',
      'utm_campaign' => $this->gaCampaign,
    ], $this->link));
  }

  public function testItGetsGACampaignFromParentNewsletterForPostNotifications() {
    $notificationHistory = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->withParent($this->newsletter)
      ->create();

    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $notificationHistory, $this->internalHost);
    verify($result)->notEquals($this->renderedNewsletter);
  }

  public function testItCanAddGAParamsToLinks() {
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString('utm_campaign=' . urlencode($this->gaCampaign));
    verify($result['html'])->stringContainsString('utm_campaign=' . urlencode($this->gaCampaign));
  }

  public function testItKeepsShorcodes() {
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString('email=[subscriber:email]');
    verify($result['html'])->stringContainsString('email=[subscriber:email]');
  }

  public function testItDoesntBreakSpecialHtmlComments() {
    $this->renderedNewsletter = [
      'html' => '<p><!--[if !mso]><!-- -->Test</p>',
      'text' => 'Test',
    ];
    $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['html'])->stringContainsString('<!--[if !mso]><!-- -->');
  }

  public function testItDoesNotOverwriteExistingParameters() {
    $link = add_query_arg(
      [
        'utm_source' => 'another_source',
        'utm_medium' => 'another_medium',
      ],
      $this->link
    );
    $renderedNewsletter = [
      'html' => '<p><a href="' . $link . '">Click here</a></p>',
      'text' => '[Click here](' . $link . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringNotContainsString('utm_source=mailpoet');
    verify($result['html'])->stringContainsString('utm_source=another_source');
    verify($result['text'])->stringNotContainsString('utm_medium=email');
    verify($result['html'])->stringContainsString('utm_medium=another_medium');
  }

  public function testItPreservesShortcodesInInternalLinks() {
    $internalLink = 'http://newsletters.mailpoet.com/?email=[subscriber:email]&name=[subscriber:firstname|default:reader]';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    // Should contain GA tracking parameters
    verify($result['text'])->stringContainsString('utm_source=mailpoet');
    verify($result['html'])->stringContainsString('utm_source=mailpoet');
    // Should preserve shortcodes without URL encoding
    verify($result['text'])->stringContainsString('email=[subscriber:email]');
    verify($result['html'])->stringContainsString('email=[subscriber:email]');
    verify($result['text'])->stringContainsString('name=[subscriber:firstname|default:reader]');
    verify($result['html'])->stringContainsString('name=[subscriber:firstname|default:reader]');
    // Should NOT contain URL-encoded shortcodes
    verify($result['text'])->stringNotContainsString('email=%5Bsubscriber%3Aemail%5D');
    verify($result['html'])->stringNotContainsString('email=%5Bsubscriber%3Aemail%5D');
  }

  public function testItPreservesComplexShortcodesInInternalLinks() {
    // Test with multiple complex shortcodes including various special characters
    $internalLink = 'http://newsletters.mailpoet.com/?user=[subscriber:email]&first=[subscriber:firstname|default:Guest User]&last=[subscriber:lastname]&custom=[subscriber:cf_1:custom field|default:N/A]';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    // Should contain GA tracking parameters
    verify($result['text'])->stringContainsString('utm_source=mailpoet');
    verify($result['html'])->stringContainsString('utm_source=mailpoet');
    verify($result['text'])->stringContainsString('utm_campaign=' . urlencode($this->gaCampaign));
    verify($result['html'])->stringContainsString('utm_campaign=' . urlencode($this->gaCampaign));
    // Should preserve all shortcodes exactly as they were
    verify($result['text'])->stringContainsString('user=[subscriber:email]');
    verify($result['html'])->stringContainsString('user=[subscriber:email]');
    verify($result['text'])->stringContainsString('first=[subscriber:firstname|default:Guest User]');
    verify($result['html'])->stringContainsString('first=[subscriber:firstname|default:Guest User]');
    verify($result['text'])->stringContainsString('last=[subscriber:lastname]');
    verify($result['html'])->stringContainsString('last=[subscriber:lastname]');
    verify($result['text'])->stringContainsString('custom=[subscriber:cf_1:custom field|default:N/A]');
    verify($result['html'])->stringContainsString('custom=[subscriber:cf_1:custom field|default:N/A]');
  }

  public function testItPreservesShortcodesInArrayParameters() {
    // Test with array parameters (e.g., filters[email]=[subscriber:email])
    $internalLink = 'http://newsletters.mailpoet.com/?filters[email]=[subscriber:email]&filters[name]=[subscriber:firstname]&regular=value';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    // Should contain GA tracking parameters
    verify($result['text'])->stringContainsString('utm_source=mailpoet');
    verify($result['html'])->stringContainsString('utm_source=mailpoet');
    // Should preserve shortcodes in array parameters (brackets will be URL-encoded by add_query_arg)
    // WordPress encodes [ as %5B and ] as %5D, but shortcodes should remain unencoded
    verify($result['text'])->stringContainsString('filters%5Bemail%5D=[subscriber:email]');
    verify($result['html'])->stringContainsString('filters%5Bemail%5D=[subscriber:email]');
    verify($result['text'])->stringContainsString('filters%5Bname%5D=[subscriber:firstname]');
    verify($result['html'])->stringContainsString('filters%5Bname%5D=[subscriber:firstname]');
    // Should preserve regular parameters
    verify($result['text'])->stringContainsString('regular=value');
    verify($result['html'])->stringContainsString('regular=value');
  }

  public function testItHandlesEdgeCasesInShortcodes() {
    // Test 1: Very long strings between brackets (ReDoS protection test)
    $longText = str_repeat('a', 500); // Exceeds 400 char limit
    $internalLink = 'http://newsletters.mailpoet.com/?param=[' . $longText . ']';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    // Should complete without hanging (ReDoS protection)
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString('utm_source=mailpoet');

    // Test 2: Nested brackets (inner bracket gets protected but final ] may be URL-encoded)
    $internalLink = 'http://newsletters.mailpoet.com/?param=[outer[inner]text]';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    // Both [inner] and [outer[inner]text] are valid patterns, inner gets matched first
    // The behavior depends on regex matching order
    verify($result['text'])->stringContainsString('[inner]');

    // Test 3: Multiple shortcodes in one parameter
    $internalLink = 'http://newsletters.mailpoet.com/?greeting=Hello [subscriber:firstname] [subscriber:lastname]';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString('[subscriber:firstname]');
    verify($result['text'])->stringContainsString('[subscriber:lastname]');

    // Test 4: Non-shortcode bracketed text (should still be preserved)
    $internalLink = 'http://newsletters.mailpoet.com/?note=[random text]&email=[subscriber:email]';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $internalLink . '">Click here</a></p>',
      'text' => '[Click here](' . $internalLink . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['text'])->stringContainsString('note=[random text]');
    verify($result['text'])->stringContainsString('email=[subscriber:email]');
  }

  public function testItEncodesCampaignInInternalUrl() {
    $newsletter = (new NewsletterFactory())->withGaCampaign('Spring "sale" \'x\' & more')->create();
    $url = $this->tracking->addParamsToUrl(home_url('/review/'), $newsletter);
    verify($url)->equals(home_url('/review/?utm_source=mailpoet&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=Spring%20%22sale%22%20%27x%27%20%26%20more'));
  }

  public function testItEncodesCampaignInLinks() {
    $newsletter = (new NewsletterFactory())->withGaCampaign('c"\' data-x=y')->create();
    $link = 'https://' . $this->internalHost . '/page/';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $link . '">Click here</a></p>',
      'text' => '[Click here](' . $link . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $newsletter, $this->internalHost);
    $params = 'utm_source=mailpoet&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=c%22%27%20data-x%3Dy';
    verify($result['html'])->equals('<p><a href="' . $link . '?' . $params . '">Click here</a></p>');
    verify($result['text'])->equals('[Click here](' . $link . '?' . $params . ')');
  }

  public function testItPassesTheCampaignAsSavedToTheLinkFilter() {
    $newsletter = (new NewsletterFactory())->withGaCampaign('Spring sale')->create();
    $receivedParams = null;
    $callback = function ($link, $originalLink, $params) use (&$receivedParams) {
      $receivedParams = $params;
      return $link;
    };
    add_filter('mailpoet_ga_tracking_link', $callback, 10, 3);
    $this->tracking->addParamsToUrl(home_url('/review/'), $newsletter);
    remove_filter('mailpoet_ga_tracking_link', $callback, 10);
    $this->assertIsArray($receivedParams);
    verify($receivedParams['utm_campaign'])->equals('Spring sale');
  }

  public function testItAddsParamsToInternalUrl() {
    $url = $this->tracking->addParamsToUrl(home_url('/review/'), $this->newsletter);
    verify($url)->equals(home_url('/review/?utm_source=mailpoet&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=SpringEmail'));
  }

  public function testItDoesNotAddParamsToExternalUrl() {
    $url = $this->tracking->addParamsToUrl('https://example.org/review/', $this->newsletter);
    verify($url)->equals('https://example.org/review/');
  }

  public function testItDoesNotAddParamsToHostsThatOnlyContainTheSiteDomain() {
    $internalHost = (string)parse_url(home_url(), PHP_URL_HOST);
    foreach (['https://' . $internalHost . '.example.org/', 'https://not' . $internalHost . '/'] as $url) {
      verify($this->tracking->addParamsToUrl($url, $this->newsletter))->equals($url);
    }
    $subdomainUrl = 'https://shop.' . $internalHost . '/';
    verify($this->tracking->addParamsToUrl($subdomainUrl, $this->newsletter))->stringContainsString('utm_source=mailpoet');
  }

  public function testItKeepsExistingQueryParamsOfUrl() {
    $url = $this->tracking->addParamsToUrl(home_url('/review/?key=wc_order_abc&utm_source=shop'), $this->newsletter);
    verify($url)->equals(home_url('/review/?key=wc_order_abc&utm_source=shop&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=SpringEmail'));
  }

  public function testItAddsParamsWhoseNameOnlyAppearsInsideAnotherQueryParam() {
    $url = $this->tracking->addParamsToUrl(home_url('/review/?return=utm_source=shop&xutm_medium=x'), $this->newsletter);
    verify($url)->stringContainsString('&utm_source=mailpoet');
    verify($url)->stringContainsString('&utm_medium=email');
  }

  public function testItDoesNotOverwriteExistingParametersBehindEncodedAmpersands() {
    $link = 'http://newsletters.mailpoet.com/?a=1&amp;utm_source=shop&amp;utm_medium=social';
    $renderedNewsletter = [
      'html' => '<p><a href="' . $link . '">Click here</a></p>',
      'text' => '',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['html'])->stringNotContainsString('utm_source=mailpoet');
    verify($result['html'])->stringNotContainsString('utm_medium=email');
    verify($result['html'])->stringContainsString('utm_source_platform=mailpoet');
  }

  public function testItDoesNotAddParamsToMailPoetUrls() {
    $routerUrl = home_url('/?mailpoet_router&endpoint=view_in_browser&action=view&data=abc');
    $pageUrl = home_url('/?mailpoet_page=subscriptions&mailpoet_router&endpoint=subscription&action=manage&data=abc');
    verify($this->tracking->addParamsToUrl($routerUrl, $this->newsletter))->equals($routerUrl);
    verify($this->tracking->addParamsToUrl($pageUrl, $this->newsletter))->equals($pageUrl);
  }

  public function testItDoesNotAddParamsToUrlWhenTrackingIsDisabled() {
    $this->diContainer->get(SettingsController::class)->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    verify($this->tracking->addParamsToUrl(home_url('/review/'), $this->newsletter))->equals(home_url('/review/'));
  }

  public function testItAddsParentCampaignToUrlForPostNotifications() {
    $notificationHistory = (new NewsletterFactory())
      ->withType(NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->withParent($this->newsletter)
      ->create();

    $url = $this->tracking->addParamsToUrl(home_url('/review/'), $notificationHistory);
    verify($url)->stringContainsString('utm_campaign=SpringEmail');
  }

  public function testItAppliesLinkFilterToUrl() {
    $filter = function (string $link, string $originalLink, array $params, string $type): string {
      return $link . '&filtered=' . $type . '-' . count($params);
    };
    add_filter('mailpoet_ga_tracking_link', $filter, 10, 4);
    try {
      $url = $this->tracking->addParamsToUrl(home_url('/review/'), $this->newsletter);
    } finally {
      remove_filter('mailpoet_ga_tracking_link', $filter, 10);
    }
    verify($url)->stringEndsWith('&filtered=link-4');
  }

  public function testItKeepsLinksUndecoratedWhenLinkFilterReturnsNonString() {
    $filter = function () {
      return false;
    };
    add_filter('mailpoet_ga_tracking_link', $filter);
    try {
      $url = $this->tracking->addParamsToUrl(home_url('/review/'), $this->newsletter);
      $result = $this->tracking->applyGATracking($this->renderedNewsletter, $this->newsletter, $this->internalHost);
    } finally {
      remove_filter('mailpoet_ga_tracking_link', $filter);
    }
    verify($url)->equals(home_url('/review/'));
    verify($result)->equals($this->renderedNewsletter);
  }

  public function testItKeepsHtmlAndTextWholeForAnyPostTitle() {
    $renderedNewsletter = [
      'html' => '<h3>Big news ' . Helpers::DIVIDER . ' today</h3><p><a href="' . $this->link . '">Click here</a></p>',
      'text' => 'Big news ' . Helpers::DIVIDER . ' today' . "\n" . '[Click here](' . $this->link . ')',
    ];
    $result = $this->tracking->applyGATracking($renderedNewsletter, $this->newsletter, $this->internalHost);
    verify($result['html'])->stringStartsWith('<h3>Big news ' . Helpers::DIVIDER . ' today</h3><p><a href="');
    verify($result['html'])->stringContainsString('utm_campaign=' . $this->gaCampaign);
    verify($result['text'])->stringStartsWith('Big news ' . Helpers::DIVIDER . ' today' . "\n" . '[Click here](');
    verify($result['text'])->stringNotContainsString('<');
  }
}
