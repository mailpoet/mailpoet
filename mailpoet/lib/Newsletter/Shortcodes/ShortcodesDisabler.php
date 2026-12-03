<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\Shortcodes;

use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\HTML_Tag_Processor;

/**
 * Keeps MailPoet shortcodes ([subscriber:email]) and personalization tags ([mailpoet/subscriber-email])
 * in post and product content from being replaced when the email is sent.
 *
 * Rendering, CSS inlining and link handling decode HTML entities and URL encoding again,
 * so encoding the brackets is not enough. A word joiner (U+2060) is added after "[" instead.
 * It is invisible and no decoding step removes it.
 */
class ShortcodesDisabler {
  private const WORD_JOINER = "\u{2060}";

  // "[" followed by a shortcode category and ":" or a personalization tag namespace and "/"
  private const TAG_START_PATTERN = '/\[[\w-]+[:\/]/';

  // The same "[", or "[" followed by optional word characters up to the end of the text,
  // when it is not followed by a word joiner yet
  private const TEXT_TAG_START_PATTERN = '/\[(?!\x{2060})(?=[\w-]+[:\/]|[\w-]*\z)/u';

  public function disable(string $html): string {
    if ($html === '' || strpbrk($html, '[&%') === false) {
      return $html;
    }
    $processor = new HTML_Tag_Processor($html);
    while ($processor->next_token()) {
      $tokenType = $processor->get_token_type();
      $text = $processor->get_modifiable_text();
      if ($tokenType === '#text') {
        $newText = $this->disableText($text);
        if ($newText !== $text) {
          $processor->replace_token(htmlspecialchars($newText, ENT_NOQUOTES | ENT_HTML401, 'UTF-8'));
        }
      } elseif ($tokenType === '#tag') {
        $this->disableInAttributes($processor);
        // Text of elements like TEXTAREA and STYLE
        if ($this->hasTag($text)) {
          $processor->set_modifiable_text($this->breakBrackets($this->decode($text)));
        }
      } elseif ($this->hasTag($text)) {
        // Comments and other markup that is not shown
        $processor->replace_token('');
      }
    }
    $processor->flush_updates();
    return $processor->get_updated_html();
  }

  private function disableInAttributes(HTML_Tag_Processor $processor): void {
    foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
      $value = $processor->get_attribute($name);
      if (!is_string($value)) {
        continue;
      }
      $decoded = $this->decode($value);
      if (preg_match(self::TAG_START_PATTERN, $decoded) === 1) {
        $processor->set_attribute($name, $this->breakBrackets($decoded));
      }
    }
  }

  /**
   * A "[" at the end of the text is changed too, because a tag split by markup
   * ("[sub<b></b>scriber:email]") joins again in the plain text version.
   */
  private function disableText(string $text): string {
    $decoded = $this->decode($text);
    if (preg_match(self::TAG_START_PATTERN, $decoded) === 1) {
      $text = $decoded;
    }
    return (string)preg_replace(self::TEXT_TAG_START_PATTERN, '[' . self::WORD_JOINER, $text);
  }

  private function hasTag(string $text): bool {
    return preg_match(self::TAG_START_PATTERN, $this->decode($text)) === 1;
  }

  private function breakBrackets(string $text): string {
    // "[" not followed by a word joiner yet, so running this twice changes nothing
    return (string)preg_replace('/\[(?!\x{2060})/u', '[' . self::WORD_JOINER, $text);
  }

  /**
   * Decodes URL encoding and HTML entities until nothing changes, the same way
   * link tracking and personalization read a URL.
   */
  private function decode(string $value): string {
    for ($i = 0; $i < 10; $i++) {
      $decoded = html_entity_decode(
        \WP_HTML_Decoder::decode_attribute(rawurldecode($value)),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
      );
      if ($decoded === $value) {
        break;
      }
      $value = $decoded;
    }
    return $value;
  }
}
