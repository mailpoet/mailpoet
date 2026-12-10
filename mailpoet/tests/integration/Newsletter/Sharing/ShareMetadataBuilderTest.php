<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter\Sharing;

use MailPoet\Newsletter\Sharing\ShareMetadataBuilder;
use MailPoet\Test\DataFactories\Newsletter;

class ShareMetadataBuilderTest extends \MailPoetTest {
  public function testItInjectsEscapedOpenGraphAndTwitterMetadata() {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Spring <Sale>')
      ->withPreheader('Preview & share')
      ->create();
    $html = '<html><head><title>Email</title></head><body>'
      . '<img src="https://example.com/hero.jpg" alt="Hero & image" width="600" height="300" />'
      . '</body></html>';

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectMetadata($html, $newsletter, 'https://example.com/mailpoet-email/1-spring-sale/');

    verify($result)->stringContainsString('<meta name="robots" content="noindex, nofollow" />');
    verify($result)->stringContainsString('<meta property="og:title" content="Spring &lt;Sale&gt;" />');
    verify($result)->stringContainsString('<meta property="og:description" content="Preview &amp; share" />');
    verify($result)->stringContainsString('<meta property="og:image" content="https://example.com/hero.jpg" />');
    verify($result)->stringContainsString('<meta property="og:image:alt" content="Hero &amp; image" />');
    verify($result)->stringContainsString('<meta name="twitter:card" content="summary_large_image" />');
    verify($result)->stringContainsString('</head>');
  }

  public function testItStillInjectsRobotsMetaEvenWhenTitleIsEmpty() {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('')
      ->create();
    $html = '<html><head></head><body></body></html>';

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectMetadata($html, $newsletter, 'https://example.com/mailpoet-email/abc123/');

    verify($result)->stringContainsString('<meta name="robots" content="noindex, nofollow" />');
    verify($result)->stringNotContainsString('og:title');
  }

  public function testItPreservesDollarDigitSequencesInSubject() {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Save $50 today, $5 off, $0 trial')
      ->create();
    $html = '<html><head></head><body></body></html>';

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectMetadata($html, $newsletter, 'https://example.com/mailpoet-email/1-save/');

    verify($result)->stringContainsString('<meta property="og:title" content="Save $50 today, $5 off, $0 trial" />');
    verify($result)->stringContainsString('<meta name="twitter:title" content="Save $50 today, $5 off, $0 trial" />');
  }

  public function testItOmitsUnsuitableImages() {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Text update')
      ->create();
    $html = '<html><head></head><body>'
      . '<img src="https://example.com/social-icons/facebook.png" width="32" height="32" />'
      . '</body></html>';

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectMetadata($html, $newsletter, 'https://example.com/mailpoet-email/1-text-update/');

    verify($result)->stringContainsString('<meta name="twitter:card" content="summary" />');
    verify($result)->stringNotContainsString('og:image');
  }

  public function testItInjectsShareToolbarOutsideEmailContent(): void {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Shareable update')
      ->create();

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectShareToolbar(
        '<html><body><main>Email content</main></body></html>',
        $newsletter,
        'https://example.com/mailpoet-email/1-shareable-update/'
      );

    verify($result)->stringContainsString('data-mailpoet-share-host');
    verify($result)->stringContainsString('class="mailpoet-share-toolbar"');
    // one Share button in the bar; it opens the native share sheet or the share dialog
    verify($result)->stringContainsString('data-mailpoet-web-share="https://example.com/mailpoet-email/1-shareable-update/"');
    $this->assertMatchesRegularExpression('#<dialog [^>]*class="mailpoet-share-dialog"#', $result);
    // the full list of share options lives in the dialog, not in the bar
    $this->assertMatchesRegularExpression('#<dialog .*data-mailpoet-share-copy="https://example.com/mailpoet-email/1-shareable-update/".*mailpoet-share-dialog__option--facebook.*mailpoet-share-dialog__option--x.*mailpoet-share-dialog__option--whatsapp.*mailpoet-share-dialog__option--email.*</dialog>#s', $result);
    verify($result)->stringNotContainsString('mailpoet-share-toolbar__url');
    verify($result)->stringContainsString('aria-live="polite"');
    // mailto opens in a new tab so clicking it doesn't unload the share page itself.
    $this->assertMatchesRegularExpression('#<a [^>]*href="mailto:\?[^"]*"[^>]*target="_blank"#', $result);
    // brand names are not passed through __() so a translation hook on facebook/whatsapp can't break them
    verify($result)->stringContainsString('>Facebook</span>');
    verify($result)->stringContainsString('>WhatsApp</span>');
    // shadow-DOM promotion, and the dialog as fallback when the native share sheet fails
    verify($result)->stringContainsString('attachShadow');
    verify($result)->stringContainsString('AbortError');
    // toolbar is injected before the <main> content
    verify(strpos($result, 'data-mailpoet-share-host'))->lessThan(strpos($result, '<main>Email content</main>'));
    // and the toolbar markup is fully balanced — the email content is NOT a descendant
    // of the host. (Regression test: if the host wrapper isn't closed before <main>,
    // the shadow-DOM promotion swallows the entire email body into the shadow root.)
    $this->assertSame(
      1,
      preg_match('#<main>Email content</main>#', $result),
      'Email content should be present'
    );
    $dom = \MailPoet\Util\pQuery\pQuery::parseStr($result);
    $main = $dom->query('[data-mailpoet-share-host] main');
    verify(count($main))->equals(0);
    // no replace-state attribute on the public path (the script still references the name)
    verify($result)->stringNotContainsString('data-mailpoet-share-replace-state="');
  }

  public function testToolbarShowsThePageTitleTheReaderSees(): void {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Stored subject')
      ->create();

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectShareToolbar(
        '<html><head><title>Tips &amp; tricks for May</title></head><body><main>Email content</main></body></html>',
        $newsletter,
        'https://example.com/mailpoet-email/1-tips/'
      );

    verify($result)->stringContainsString('<span class="mailpoet-share-toolbar__subject">Tips &amp; tricks for May</span>');
    verify($result)->stringNotContainsString('Stored subject</span>');

    // Entity text the reader sees literally (the tab shows "R&amp;D") stays literal in the bar.
    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectShareToolbar(
        '<html><head><title>R&amp;amp;D update</title></head><body></body></html>',
        $newsletter,
        'https://example.com/mailpoet-email/1-tips/'
      );
    verify($result)->stringContainsString('<span class="mailpoet-share-toolbar__subject">R&amp;amp;D update</span>');
  }

  public function testItScrubsTokenisedUrlFromAddressBarWhenReplaceStateGiven(): void {
    $newsletter = (new Newsletter())
      ->withSentStatus()
      ->withSubject('Recipient update')
      ->create();

    $result = $this->diContainer->get(ShareMetadataBuilder::class)
      ->injectShareToolbar(
        '<html><body><main>Email content</main></body></html>',
        $newsletter,
        'https://example.com/mailpoet-email/1-recipient-update/',
        'https://example.com/mailpoet-email/1-recipient-update/'
      );

    verify($result)->stringContainsString('data-mailpoet-share-replace-state="https://example.com/mailpoet-email/1-recipient-update/"');
    verify($result)->stringContainsString('window.history.replaceState');
    // recipient toolbar carries the same markup as the public one
    verify($result)->stringContainsString('class="mailpoet-share-toolbar"');
    verify($result)->stringContainsString('mailpoet-share-dialog__option--facebook');
  }
}
