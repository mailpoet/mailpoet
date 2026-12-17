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

  /**
   * @dataProvider tagsWithOtherCharactersInTheName
   */
  public function testItDisablesTagsWithOtherCharactersInTheName(string $html): void {
    verify(substr_count($this->disabler->disable($html), "[\u{2060}"))->same(1);
  }

  public static function tagsWithOtherCharactersInTheName(): array {
    return [
      'after the bracket' => ['<p>Hello [&#5;subscriber:email]</p>'],
      'inside the name' => ['<p>Hello [sub&#5;scriber:email]</p>'],
      'zero width non-joiner' => ['<p>Hello [&#8204;subscriber:email]</p>'],
      'in an attribute' => ['<img src="https://example.com/a.png" alt="[&#5;mailpoet/subscriber-email]">'],
      'split by markup' => ['<p>Hello [&#5;sub<span>scriber:email]</span></p>'],
      'in a textarea' => ['<textarea>[&#5;subscriber:email]</textarea>'],
    ];
  }

  public function testItDisablesTagsThatJoinWhenALinkIsWritten(): void {
    $html = $this->disabler->disable('<a href="https://example.com/?x=[a/b]&amp;e=[mail{poet/subscriber-email]">Link</a>');
    $this->assertNoTags($html);
    verify($this->disabler->disable($html))->same($html);
    verify(substr_count($html, "\u{2060}") + substr_count($html, '%E2%81%A0'))->same(2);
  }

  public function testItKeepsTheEncodingOfALinkWithAnEncodedTagName(): void {
    $html = $this->disabler->disable(
      '<a href="https://example.com/?p=%5B%C3%A9t%C3%A9/2024%5D&amp;t=a%2Bb%26c">Link</a>'
      . '<a href="https://example.com/?q=%5Bsubscriber%3Aemail%5D&amp;u=c%26d">Link</a>'
    );
    $this->assertNoTags($html);
    verify($html)->stringContainsString('t=a%2Bb%26c');
    verify($html)->stringContainsString('u=c%26d');
  }

  public function testItDisablesATagAfterAVeryLongName(): void {
    $text = $this->withPcreSettings(['pcre.jit' => '0'], function () {
      return $this->disabler->disableInText('[' . str_repeat('a', 1100000) . ' and [sub');
    });
    verify(substr($text, -7))->same("[\u{2060}sub");
  }

  public function testItDisablesTagsWhenMatchingFails(): void {
    $html = $this->withPcreSettings(['pcre.jit' => '0', 'pcre.backtrack_limit' => '1'], function () {
      return $this->disabler->disableInText('Hello [subscriber:email]')
        . $this->disabler->disable('<p>Hello [subscriber:email]</p><a href="https://example.com/?e=%5Bsubscriber:email%5D">Link</a>');
    });
    $this->assertNoTags($html);
  }

  public function testItKeepsEncodedBracketsThatAreNotTags(): void {
    $html = '<a href="https://example.com/?filters=%5B%7B%22k%22%3A%22v%22%7D%5D&amp;tags%5B%5D=a&amp;next=https%3A%2F%2Fexample.com%2F">Link</a>';
    verify($this->disabler->disable($html))->same($html);

    $withTag = $this->disabler->disable('<a href="https://example.com/?tags%5B%5D=a&amp;u=https://example.com&amp;e=[subscriber:email]">Link</a>');
    $this->assertNoTags($withTag);
    verify($withTag)->stringContainsString('?tags%5B%5D=a&');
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

  public function testItKeepsTheEncodingOfTheRestOfTheValue(): void {
    $html = $this->disabler->disable(
      '<a href="https://example.com/?next=a%26b%3Dc&amp;e=[mailpoet/subscriber-email]">Link</a>'
      . '<p>Hello%20there %FF [subscriber:email]</p>'
    );
    $this->assertNoTags($html);
    verify($html)->stringContainsString('?next=a%26b%3Dc&#038;e=');
    verify($html)->stringContainsString('Hello%20there %FF [');
  }

  public function testItKeepsOtherBracketsInAValueWithATag(): void {
    $html = $this->disabler->disable('<a href="https://example.com/?items[]=a&amp;e=[subscriber:email]">Link</a>');
    $this->assertNoTags($html);
    verify(PersonalizationTagLinkResolver::decodeUrl($html))->stringContainsString('?items[]=a&e=');
  }

  public function testItDisablesDoubleEncodedTags(): void {
    $html = $this->disabler->disable('<a href="https://example.com/?e=%255Bsubscriber:email%255D">Link</a>');
    $this->assertNoTags($html);
  }

  public function testItDisablesTagsInPlainText(): void {
    $text = $this->disabler->disableInText('Alt [subscriber:email] & <b>');
    $this->assertNoTags($text);
    verify(str_replace("\u{2060}", '', $text))->same('Alt [subscriber:email] & <b>');
  }

  public function testItChangesNothingTheSecondTime(): void {
    $html = $this->disabler->disable('<p>[subscriber:email]</p><a href="https://example.com/?e=[subscriber:email]">Link</a>');
    verify($this->disabler->disable($html))->same($html);
  }

  /**
   * @param array<string, string> $settings
   * @param callable(): string $callback
   */
  private function withPcreSettings(array $settings, callable $callback): string {
    $previous = [];
    foreach ($settings as $name => $value) {
      $previous[$name] = ini_set($name, $value); // phpcs:ignore WordPress.PHP.IniSet.Risky
    }
    try {
      return $callback();
    } finally {
      foreach ($previous as $name => $value) {
        ini_set($name, (string)$value); // phpcs:ignore WordPress.PHP.IniSet.Risky
      }
    }
  }

  private function assertNoTags(string $html): void {
    verify($this->diContainer->get(Shortcodes::class)->extract($html))->false();
    $decoded = PersonalizationTagLinkResolver::decodeUrl($html);
    verify($decoded)->stringNotContainsString('[subscriber:');
    verify($decoded)->stringNotContainsString('[link:');
    verify($decoded)->stringNotContainsString('[mailpoet/');
  }
}
