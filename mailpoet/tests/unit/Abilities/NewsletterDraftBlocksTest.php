<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use Codeception\Stub;
use MailPoet\Abilities\NewsletterDraftBlocks;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\WP\Functions as WPFunctions;

class NewsletterDraftBlocksTest extends \MailPoetUnitTest {
  public function testItBuildsTheMarkupTheCoreBlocksSave(): void {
    $result = $this->getDraftBlocks()->prepare([
      ['type' => 'heading', 'text' => 'H2 & more'],
      ['type' => 'heading', 'text' => 'H1', 'level' => 1],
      ['type' => 'paragraph', 'text' => 'Some <strong>text</strong>'],
      ['type' => 'image', 'url' => 'https://example.com/a.png', 'alt' => 'Alt "quoted"'],
      ['type' => 'button', 'text' => 'Read', 'url' => 'https://example.com/r?a=1&b=2'],
    ]);

    verify($result['errors'])->equals([]);
    verify($result['warnings'])->equals([]);
    verify($result['markup'])->equals(
      '<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"constrained"}} -->' . "\n"
      . '<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
      . '<!-- wp:heading -->' . "\n"
      . '<h2 class="wp-block-heading">H2 &amp; more</h2>' . "\n"
      . '<!-- /wp:heading -->' . "\n\n"
      . '<!-- wp:heading {"level":1} -->' . "\n"
      . '<h1 class="wp-block-heading">H1</h1>' . "\n"
      . '<!-- /wp:heading -->' . "\n\n"
      . '<!-- wp:paragraph -->' . "\n"
      . '<p>Some <strong>text</strong></p>' . "\n"
      . '<!-- /wp:paragraph -->' . "\n\n"
      . '<!-- wp:image -->' . "\n"
      . '<figure class="wp-block-image"><img src="https://example.com/a.png" alt="Alt &quot;quoted&quot;"/></figure>' . "\n"
      . '<!-- /wp:image -->' . "\n\n"
      . '<!-- wp:buttons -->' . "\n"
      . '<div class="wp-block-buttons"><!-- wp:button -->' . "\n"
      . '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/r?a=1&amp;b=2">Read</a></div>' . "\n"
      . '<!-- /wp:button --></div>' . "\n"
      . '<!-- /wp:buttons -->'
      . '</div>' . "\n"
      . '<!-- /wp:group -->'
    );
  }

  public function testItBuildsTheMarkupOfStyledAndNewBlocks(): void {
    $result = $this->getDraftBlocks()->prepare([
      ['type' => 'heading', 'text' => 'Title', 'align' => 'center', 'text_color' => '#111111', 'background_color' => '#eeeeee'],
      ['type' => 'paragraph', 'text' => 'Text', 'align' => 'right', 'text_color' => '#222222'],
      ['type' => 'button', 'text' => 'Go', 'url' => 'https://example.com/g', 'align' => 'center', 'text_color' => '#ffffff', 'background_color' => '#0a7d33'],
      ['type' => 'list', 'items' => ['One', 'Two <strong>bold</strong>'], 'ordered' => true, 'text_color' => '#7a003c'],
      ['type' => 'quote', 'text' => 'Quoted', 'background_color' => '#fafafa'],
      ['type' => 'spacer', 'height' => '30'],
      ['type' => 'section', 'background_color' => '#eef2ff', 'blocks' => [['type' => 'paragraph', 'text' => 'Inside']]],
    ]);

    verify($result['errors'])->equals([]);
    verify($result['markup'])->stringContainsString(
      '<!-- wp:heading {"textAlign":"center","style":{"color":{"text":"#111111","background":"#eeeeee"}}} -->' . "\n"
      . '<h2 class="wp-block-heading has-text-align-center has-text-color has-background" style="color:#111111;background-color:#eeeeee">Title</h2>' . "\n"
      . '<!-- /wp:heading -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:paragraph {"align":"right","style":{"color":{"text":"#222222"}}} -->' . "\n"
      . '<p class="has-text-align-right has-text-color" style="color:#222222">Text</p>' . "\n"
      . '<!-- /wp:paragraph -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:buttons {"layout":{"type":"flex","justifyContent":"center"}} -->' . "\n"
      . '<div class="wp-block-buttons"><!-- wp:button {"style":{"color":{"text":"#ffffff","background":"#0a7d33"}}} -->' . "\n"
      . '<div class="wp-block-button"><a class="wp-block-button__link has-text-color has-background wp-element-button" href="https://example.com/g" style="color:#ffffff;background-color:#0a7d33">Go</a></div>' . "\n"
      . '<!-- /wp:button --></div>' . "\n"
      . '<!-- /wp:buttons -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:list {"ordered":true,"style":{"color":{"text":"#7a003c"}}} -->' . "\n"
      . '<ol style="color:#7a003c" class="wp-block-list has-text-color"><!-- wp:list-item -->' . "\n"
      . '<li>One</li>' . "\n"
      . '<!-- /wp:list-item -->' . "\n\n"
      . '<!-- wp:list-item -->' . "\n"
      . '<li>Two <strong>bold</strong></li>' . "\n"
      . '<!-- /wp:list-item --></ol>' . "\n"
      . '<!-- /wp:list -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:quote {"style":{"color":{"background":"#fafafa"}}} -->' . "\n"
      . '<blockquote class="wp-block-quote has-background" style="background-color:#fafafa"><!-- wp:paragraph -->' . "\n"
      . '<p>Quoted</p>' . "\n"
      . '<!-- /wp:paragraph --></blockquote>' . "\n"
      . '<!-- /wp:quote -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:spacer {"height":"30px"} -->' . "\n"
      . '<div style="height:30px" aria-hidden="true" class="wp-block-spacer"></div>' . "\n"
      . '<!-- /wp:spacer -->'
    );
    verify($result['markup'])->stringContainsString(
      '<!-- wp:group {"style":{"color":{"background":"#eef2ff"},"spacing":{"padding":{"top":"20px","right":"20px","bottom":"20px","left":"20px"}}},"layout":{"type":"constrained"}} -->' . "\n"
      . '<div class="wp-block-group has-background" style="background-color:#eef2ff;padding-top:20px;padding-right:20px;padding-bottom:20px;padding-left:20px"><!-- wp:paragraph -->' . "\n"
      . '<p>Inside</p>' . "\n"
      . '<!-- /wp:paragraph --></div>' . "\n"
      . '<!-- /wp:group -->'
    );
  }

  /**
   * The expected markup comes from blocks inserted in the email editor, or from the editor's own
   * serializer for settings the inserter doesn't set.
   */
  public function testItBuildsTheMarkupTheEditorSavesForMoreBlocks(): void {
    $result = $this->getDraftBlocks()->prepare([
      ['type' => 'image', 'url' => 'https://example.com/a.png', 'alt' => 'A', 'link' => 'https://example.com/go?a=1&b=2', 'width' => 300],
      ['type' => 'separator'],
      ['type' => 'separator', 'color' => '#cf2e2e'],
      ['type' => 'columns', 'columns' => [
        ['blocks' => [['type' => 'paragraph', 'text' => 'A']]],
        ['blocks' => [['type' => 'social_links', 'links' => [['service' => 'x', 'url' => 'https://x.com/a'], ['service' => 'facebook', 'url' => 'https://facebook.com/a?b=1&c=--x']]]]],
      ]],
      ['type' => 'preformatted', 'text' => "a\nb <strong>c</strong>"],
      ['type' => 'table', 'rows' => [['H1', 'H2'], ['a', 'b'], ['f1', 'f2']], 'header' => true, 'footer' => true, 'caption' => 'Cap'],
      ['type' => 'site_title', 'level' => 2, 'align' => 'center'],
      ['type' => 'site_logo'],
      ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    ]);

    verify($result['errors'])->equals([]);
    verify($result['markup'])->stringContainsString(
      '<!-- wp:image {"width":"300px","linkDestination":"custom"} -->' . "\n"
      . '<figure class="wp-block-image is-resized"><a href="https://example.com/go?a=1&amp;b=2"><img src="https://example.com/a.png" alt="A" style="width:300px;height:auto"/></a></figure>' . "\n"
      . '<!-- /wp:image -->' . "\n\n"
      . '<!-- wp:separator -->' . "\n"
      . '<hr class="wp-block-separator has-alpha-channel-opacity"/>' . "\n"
      . '<!-- /wp:separator -->' . "\n\n"
      . '<!-- wp:separator {"style":{"color":{"background":"#cf2e2e"}}} -->' . "\n"
      . '<hr class="wp-block-separator has-text-color has-alpha-channel-opacity has-background" style="background-color:#cf2e2e;color:#cf2e2e"/>' . "\n"
      . '<!-- /wp:separator -->' . "\n\n"
      . '<!-- wp:columns -->' . "\n"
      . '<div class="wp-block-columns"><!-- wp:column -->' . "\n"
      . '<div class="wp-block-column"><!-- wp:paragraph -->' . "\n"
      . '<p>A</p>' . "\n"
      . '<!-- /wp:paragraph --></div>' . "\n"
      . '<!-- /wp:column -->' . "\n\n"
      . '<!-- wp:column -->' . "\n"
      . '<div class="wp-block-column"><!-- wp:social-links {"openInNewTab":true,"align":"center","className":"is-style-logos-only"} -->' . "\n"
      . '<ul class="wp-block-social-links aligncenter is-style-logos-only"><!-- wp:social-link {"url":"https://x.com/a","service":"x"} /-->' . "\n\n"
      . '<!-- wp:social-link {"url":"https://facebook.com/a?b=1\u0026c=\u002d\u002dx","service":"facebook"} /--></ul>' . "\n"
      . '<!-- /wp:social-links --></div>' . "\n"
      . '<!-- /wp:column --></div>' . "\n"
      . '<!-- /wp:columns -->' . "\n\n"
      . '<!-- wp:preformatted -->' . "\n"
      . '<pre class="wp-block-preformatted">a<br>b <strong>c</strong></pre>' . "\n"
      . '<!-- /wp:preformatted -->' . "\n\n"
      . '<!-- wp:table -->' . "\n"
      . '<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th>H1</th><th>H2</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody><tfoot><tr><td>f1</td><td>f2</td></tr></tfoot></table><figcaption class="wp-element-caption">Cap</figcaption></figure>' . "\n"
      . '<!-- /wp:table -->' . "\n\n"
      . '<!-- wp:site-title {"level":2,"style":{"typography":{"textAlign":"center"}}} /-->' . "\n\n"
      . '<!-- wp:site-logo {"width":120,"align":"center"} /-->' . "\n\n"
      . '<!-- wp:embed {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ","type":"video","providerNameSlug":"youtube"} -->' . "\n"
      . '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . "\n"
      . 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' . "\n"
      . '</div></figure>' . "\n"
      . '<!-- /wp:embed -->'
    );
  }

  private function getDraftBlocks(): NewsletterDraftBlocks {
    $passThrough = function (string $text): string {
      return $text;
    };
    $escape = function (string $text): string {
      return htmlspecialchars($text, ENT_QUOTES);
    };
    $wp = Stub::make(WPFunctions::class, [
      'sanitizeTextField' => $passThrough,
      'sanitizeHexColor' => $passThrough,
      'wpKses' => $passThrough,
      'forceBalanceTags' => $passThrough,
      'wpStripAllTags' => function (string $text): string {
        return strip_tags($text);
      },
      'wpKsesAllowedHtml' => ['a' => [], 'br' => [], 'em' => [], 'strong' => []],
      'escUrlRaw' => $passThrough,
      'wpParseUrl' => function (string $url, int $component = -1) {
        return parse_url($url, $component);
      },
      // What serialize_block_attributes() does.
      'serializeBlockAttributes' => function (array $attributes): string {
        return str_replace(
          ['--', '<', '>', '&', '\\"'],
          ['\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022'],
          (string)json_encode($attributes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
      },
      'escHtml' => $escape,
      'escAttr' => $escape,
      // The schema checks are covered by the integration tests.
      'restValidateValueFromSchema' => true,
      'restSanitizeValueFromSchema' => function ($value) {
        return $value;
      },
    ]);
    return new NewsletterDraftBlocks($wp, Stub::makeEmptyExcept(Shortcodes::class, 'extract'));
  }
}
