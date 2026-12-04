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
  private const ENCODED_WORD_JOINER = '%E2%81%A0';

  // "[" followed by a shortcode category and ":" or a personalization tag namespace and "/"
  private const TAG_START_PATTERN = '/\[[\w-]+[:\/]/';

  // The same "[", or "[" followed by optional word characters up to the end of the text,
  // when it is not followed by a word joiner yet. Bytes, not /u, so invalid UTF-8 cannot make it fail.
  private const TEXT_TAG_START_PATTERN = '/\[(?!\xE2\x81\xA0)(?=[\w-]+[:\/]|[\w-]*\z)/';

  public function disable(string $html): string {
    if ($html === '' || strpbrk($html, '[&%') === false) {
      return $html;
    }
    $processor = new HTML_Tag_Processor($html);
    while ($processor->next_token()) {
      $tokenType = $processor->get_token_type();
      $text = $processor->get_modifiable_text();
      if ($tokenType === '#text') {
        $newText = $this->disableInText($text);
        if ($newText !== $text) {
          $processor->replace_token(htmlspecialchars($newText, ENT_NOQUOTES | ENT_HTML401 | ENT_SUBSTITUTE, 'UTF-8'));
        }
      } elseif ($tokenType === '#tag') {
        $this->disableInAttributes($processor);
        // Text of elements like TEXTAREA and STYLE
        if ($this->hasTag($text)) {
          $processor->set_modifiable_text($this->breakTags($text));
        }
      } elseif ($this->hasTag($text)) {
        // Comments and other markup that is not shown
        $processor->replace_token('');
      }
    }
    $processor->flush_updates();
    return $processor->get_updated_html();
  }

  /**
   * For plain text, such as an image alt text.
   * A "[" at the end of the text is changed too, because a tag split by markup
   * ("[sub<b></b>scriber:email]") joins again in the plain text version.
   */
  public function disableInText(string $text): string {
    if ($this->hasTag($text)) {
      $text = $this->breakTags($text);
    }
    return preg_replace(self::TEXT_TAG_START_PATTERN, '[' . self::WORD_JOINER, $text) ?? $text;
  }

  private function disableInAttributes(HTML_Tag_Processor $processor): void {
    foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
      $value = $processor->get_attribute($name);
      if (is_string($value) && $this->hasTag($value)) {
        $processor->set_attribute($name, $this->breakTags($value));
      }
    }
  }

  private function hasTag(string $text): bool {
    return preg_match(self::TAG_START_PATTERN, $this->decode($text)) === 1;
  }

  /**
   * Adds the word joiner after "[" and "%5B" where a tag starts and keeps the rest of the value as it is.
   * Only when a tag is still left after that (e.g. "%255B" decodes to "[" in two steps),
   * the value is decoded first.
   */
  private function breakTags(string $value): string {
    $broken = $this->breakBrackets($value);
    return $this->hasTag($broken) ? $this->breakBrackets($this->decode($value)) : $broken;
  }

  private function breakBrackets(string $value): string {
    // "[" or "%5B" followed by a tag name and ":" or "/". After the word joiner there is no tag name,
    // so running this twice changes nothing. A tag in another form is left to the decoding fallback.
    $broken = preg_replace(
      ['/\[(?=[\w-]+[:\/])/', '/%5B(?=[\w-]+[:\/])/i'],
      ['[' . self::WORD_JOINER, '$0' . self::ENCODED_WORD_JOINER],
      $value
    );
    // Only when the regex fails, every bracket is changed
    return $broken ?? str_ireplace(['[', '%5B'], ['[' . self::WORD_JOINER, '%5B' . self::ENCODED_WORD_JOINER], $value);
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
