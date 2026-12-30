<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\Shortcodes;

use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\HTML_Tag_Processor;

/**
 * Keeps MailPoet shortcodes ([subscriber:email]), personalization tags ([mailpoet/subscriber-email])
 * and link data tags ([mailpoet_click_data]) in post and product content and in subscriber values
 * from being replaced when the email is sent.
 *
 * Rendering, CSS inlining and link handling decode HTML entities and URL encoding again,
 * so encoding the brackets is not enough. A word joiner (U+2060) is added after "[" instead.
 * It is invisible and no decoding step removes it.
 */
class ShortcodesDisabler {
  private const WORD_JOINER = "\u{2060}";
  private const ENCODED_WORD_JOINER = '%E2%81%A0';

  // One byte of a tag name: a letter, digit, "_" or "-", or a byte later steps may drop
  // (control characters except tab and line breaks, and any non-ASCII byte). Not ASCII punctuation.
  private const NAME_BYTE = '[\w\-\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\xFF]';

  // The same byte, or its percent-encoded form, as a link value can hold it
  private const LINK_NAME_BYTE = '(?:' . self::NAME_BYTE
    . '|%(?:0[0-8BCEF]|1[0-9A-F]|2D|3[0-9]|4[1-9A-F]|5[0-9AF]|6[1-9A-F]|7[0-9AF]|[89A-F][0-9A-F]))';

  // Bytes later steps may drop, as in NAME_BYTE
  private const DROPPED = '[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\xFF]*+';

  // "mailpoet_", the start of a link data tag, with any dropped bytes in it
  private const DATA_TAG_START = self::DROPPED . 'm' . self::DROPPED . 'a' . self::DROPPED . 'i' . self::DROPPED . 'l'
    . self::DROPPED . 'p' . self::DROPPED . 'o' . self::DROPPED . 'e' . self::DROPPED . 't' . self::DROPPED . '_';

  // A name and ":" (shortcode) or "/" (personalization tag), or the start of a link data tag.
  // "++" and "*+" keep a long name from reaching the backtrack limit.
  private const TAG_NAME = self::NAME_BYTE . '++[:\/]|' . self::DATA_TAG_START;

  // "[" with no word joiner after it, then a tag name
  private const TAG_START_PATTERN = '/\[(?!\xE2\x81\xA0)(?:' . self::TAG_NAME . ')/';

  // The same "[", or "[" followed by an optional name up to the end of the text.
  // Bytes, not /u, so invalid UTF-8 cannot make it fail.
  private const TEXT_TAG_START_PATTERN = '/\[(?!\xE2\x81\xA0)(?=' . self::TAG_NAME . '|' . self::NAME_BYTE . '*+\z)/';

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
    // Only when the regex fails, every bracket is changed
    return preg_replace(self::TEXT_TAG_START_PATTERN, '[' . self::WORD_JOINER, $text)
      ?? str_replace('[', '[' . self::WORD_JOINER, $text);
  }

  private function disableInAttributes(HTML_Tag_Processor $processor): void {
    foreach ($processor->get_attribute_names_with_prefix('') ?? [] as $name) {
      $value = $processor->get_attribute($name);
      // Writing a URL attribute drops some characters, which can join a tag again, so the written value is checked too.
      for ($i = 0; $i < 5 && is_string($value) && $this->hasTag($value); $i++) {
        $processor->set_attribute($name, $this->breakTags($value));
        $value = $processor->get_attribute($name);
      }
    }
  }

  private function hasTag(string $text): bool {
    // A failed match counts as a tag
    return preg_match(self::TAG_START_PATTERN, $this->decode($text)) !== 0;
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
    // "[" or "%5B" and the name after it, which can be percent-encoded, so it is decoded for the check
    $broken = preg_replace_callback(
      '/(\[|%5B)(?=(' . self::LINK_NAME_BYTE . '*+(?:[:\/]|%3A|%2F)?))/i',
      function (array $matches): string {
        [, $bracket, $name] = $matches;
        if (preg_match(self::TAG_START_PATTERN, '[' . rawurldecode($name)) === 0) {
          return $bracket;
        }
        return $bracket . ($bracket === '[' ? self::WORD_JOINER : self::ENCODED_WORD_JOINER);
      },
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
