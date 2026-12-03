<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter\Shortcodes;

use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationTagLinkResolver;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\Newsletter\Shortcodes\ShortcodesDisabler;

class ShortcodesDisablerTest extends \MailPoetTest {
  private ShortcodesDisabler $disabler;

  public function _before() {
    parent::_before();
    $this->disabler = $this->diContainer->get(ShortcodesDisabler::class);
  }

  public function testItDisablesShortcodesInText(): void {
    $html = $this->disabler->disable('<p>Hello [subscriber:email] and [mailpoet/subscriber-email]</p>');
    $this->assertNoTags($html);
    verify(str_replace("\u{2060}", '', $html))->same('<p>Hello [subscriber:email] and [mailpoet/subscriber-email]</p>');
  }

  public function testItDisablesShortcodesInAttributes(): void {
    $html = $this->disabler->disable(
      '<img src="https://example.com/p?e=[subscriber:email]&amp;m=[link:subscription_manage_url]">'
      . '<img src="https://example.com/p?e=&#91;subscriber:email&#93">'
      . '<a href="https://example.com/?e=%5Bmailpoet/subscriber-email%5D">Link</a>'
      . '<a href="https://example.com/?e=%26%2391%3Bmailpoet/subscriber-email%26%2393%3B">Link</a>'
      . '<a data-link-href="[mailpoet/subscriber-email]" href="#">Link</a>'
      . '<p style="background:url(https://example.com/?[subscriber:email])">Text</p>'
    );
    $this->assertNoTags($html);
    verify($html)->stringContainsString('https://example.com/p?e=');
  }

  public function testItDisablesShortcodesSplitByMarkup(): void {
    $html = $this->disabler->disable('<p>https://example.com/?e=[sub<b></b>scriber:email]</p>');
    $this->assertNoTags(strip_tags($html));
  }

  public function testItRemovesCommentsWithTags(): void {
    $html = $this->disabler->disable('<p>A<!--[mailpoet/subscriber-email]-->B<!-- note --></p>');
    verify($html)->same('<p>AB<!-- note --></p>');
  }

  public function testItKeepsContentWithoutTags(): void {
    $html = '<p>Rated [Score 3 = good], see [1] &amp; [[builder_box]Box[/builder_box]] &nbsp;</p>'
      . '<a href="https://example.com/?tag[]=draft&amp;a=%20">Link</a>';
    verify($this->disabler->disable($html))->same($html);
  }

  public function testItChangesNothingTheSecondTime(): void {
    $html = $this->disabler->disable('<p>[subscriber:email]</p><a href="https://example.com/?e=[subscriber:email]">Link</a>');
    verify($this->disabler->disable($html))->same($html);
  }

  private function assertNoTags(string $html): void {
    verify($this->diContainer->get(Shortcodes::class)->extract($html))->false();
    $decoded = PersonalizationTagLinkResolver::decodeUrl($html);
    verify($decoded)->stringNotContainsString('[subscriber:');
    verify($decoded)->stringNotContainsString('[link:');
    verify($decoded)->stringNotContainsString('[mailpoet/');
  }
}
