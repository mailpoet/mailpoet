<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Newsletter\Shortcodes;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Renderer\EscapeHelper;
use MailPoet\Newsletter\Sending\Placeholders\PlaceholderCollector;
use MailPoet\Newsletter\Shortcodes\Categories\CategoryInterface;
use MailPoet\Newsletter\Shortcodes\Categories\Date;
use MailPoet\Newsletter\Shortcodes\Categories\Link;
use MailPoet\Newsletter\Shortcodes\Categories\Newsletter;
use MailPoet\Newsletter\Shortcodes\Categories\Site;
use MailPoet\Newsletter\Shortcodes\Categories\Subscriber;
use MailPoet\WP\Functions as WPFunctions;

class Shortcodes {
  /** @var NewsletterEntity|null */
  private $newsletter;

  /** @var SubscriberEntity|null */
  private $subscriber;

  /** @var SendingQueueEntity|null */
  private $queue;

  /** @var bool */
  private $wpUserPreview = false;

  /** @var Date */
  private $dateCategory;

  /** @var Link */
  private $linkCategory;

  /** @var Newsletter */
  private $newsletterCategory;

  /** @var Subscriber */
  private $subscriberCategory;

  /** @var Site */
  private $siteCategory;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    Date $dateCategory,
    Link $linkCategory,
    Newsletter $newsletterCategory,
    Subscriber $subscriberCategory,
    Site $siteCategory,
    WPFunctions $wp
  ) {
    $this->dateCategory = $dateCategory;
    $this->linkCategory = $linkCategory;
    $this->newsletterCategory = $newsletterCategory;
    $this->subscriberCategory = $subscriberCategory;
    $this->siteCategory = $siteCategory;
    $this->wp = $wp;
  }

  public function setNewsletter(?NewsletterEntity $newsletter = null): void {
    $this->newsletter = $newsletter;
  }

  public function setSubscriber(?SubscriberEntity $subscriber = null): void {
    $this->subscriber = $subscriber;
  }

  public function setQueue(?SendingQueueEntity $queue = null): void {
    $this->queue = $queue;
  }

  public function setWpUserPreview(bool $wpUserPreview): void {
    $this->wpUserPreview = $wpUserPreview;
  }

  public function extract($content, $categories = false) {
    if (is_array($categories)) {
      $normalizedCategories = array_values(array_filter(
        array_map(
          static fn($v): string => is_scalar($v) ? preg_quote((string)$v, '/') : '',
          $categories
        ),
        static fn(string $v): bool => $v !== ''
      ));
      $categories = $normalizedCategories ? implode('|', $normalizedCategories) : false;
    } else {
      $categories = false;
    }
    // match: [category:shortcode] or [category|category|...:shortcode]
    // dot not match: [category://shortcode] - avoids matching http/ftp links
    $regex = sprintf(
      '/\[%s:(?!\/\/).*?\]/i',
      ($categories) ? '(?:' . $categories . ')' : '(?:\w+)'
    );
    preg_match_all($regex, (string)$content, $shortcodes);
    $shortcodes = $shortcodes[0];
    return (count($shortcodes)) ?
      array_values(array_unique($shortcodes)) :
      false;
  }

  /**
   * Parse a MailPoet-style shortcode.
   * The syntax is [category:action | argument:argument_value], it can have a single argument.
   */
  public function match($shortcode) {
    preg_match(
      '/\[(?P<category>\w+)?:(?P<action>\w+)(?:.*?\|.*?(?P<argument>\w+):(?P<argument_value>.*?))?\]/',
      $shortcode,
      $match
    );
    // If argument exists, copy it to the arguments array
    if (!empty($match['argument'])) {
      $match['arguments'] = [$match['argument'] => isset($match['argument_value']) ? $match['argument_value'] : ''];
    }
    return $match;
  }

  /**
   * Parse a WordPress-style shortcode.
   * The syntax is [category:action arg1="value1" arg2="value2"], it can have multiple arguments.
   */
  public function matchWPShortcode($shortcode) {
    // Decode HTML entities in case the shortcode came from HTML content (e.g., &quot; -> ")
    $shortcode = html_entity_decode($shortcode, ENT_QUOTES, 'UTF-8');

    $atts = $this->wp->shortcodeParseAtts(trim($shortcode, '[]/'));
    if (empty($atts[0])) {
      return [];
    }
    $shortcodeName = $atts[0];
    list($category, $action) = explode(':', $shortcodeName);
    $shortcodeDetails = [];
    $shortcodeDetails['category'] = $category;
    $shortcodeDetails['action'] = $action;
    $shortcodeDetails['arguments'] = [];
    foreach ($atts as $attrName => $attrValue) {
      if (is_numeric($attrName)) {
        continue; // Skip unnamed attributes
      }
      // Strip surrounding quotes from attribute values
      $cleanValue = trim($attrValue, '"\' ');
      $shortcodeDetails['arguments'][$attrName] = $cleanValue;
      // Make a shortcut to the first argument
      if (!isset($shortcodeDetails['argument'])) {
        $shortcodeDetails['argument'] = $attrName;
        $shortcodeDetails['argument_value'] = $cleanValue;
      }
    }
    return $shortcodeDetails;
  }

  public function process($shortcodes, $content = '') {
    $processedShortcodes = [];
    foreach ($shortcodes as $shortcode) {
      $shortcodeDetails = $this->match($shortcode);
      if (empty($shortcodeDetails)) {
        // Wrong MailPoet shortcode syntax, try to parse as a native WP shortcode
        $shortcodeDetails = $this->matchWPShortcode($shortcode);
      }
      $shortcodeDetails['shortcode'] = $shortcode;
      $shortcodeDetails['category'] = !empty($shortcodeDetails['category']) ?
        $shortcodeDetails['category'] :
        '';
      $shortcodeDetails['action'] = !empty($shortcodeDetails['action']) ?
        $shortcodeDetails['action'] :
        '';
      $shortcodeDetails['action_argument'] = !empty($shortcodeDetails['argument']) ?
        $shortcodeDetails['argument'] :
        '';
      $shortcodeDetails['action_argument_value'] = !empty($shortcodeDetails['argument_value']) ?
        $shortcodeDetails['argument_value'] :
        '';
      $shortcodeDetails['arguments'] = !empty($shortcodeDetails['arguments']) ?
        $shortcodeDetails['arguments'] : [];

      $category = strtolower($shortcodeDetails['category']);
      $categoryClass = $this->getCategoryObject($category);
      if ($categoryClass instanceof CategoryInterface) {
        $processedShortcodes[] = $categoryClass->process(
          $shortcodeDetails,
          $this->newsletter,
          $this->subscriber,
          $this->queue,
          $content,
          $this->wpUserPreview
        );
      } else {
        $customShortcode = $this->wp->applyFilters(
          'mailpoet_newsletter_shortcode',
          $shortcode,
          $this->newsletter,
          $this->subscriber,
          $this->queue,
          $content,
          $shortcodeDetails['arguments'],
          $this->wpUserPreview
        );
        $processedShortcodes[] = ($customShortcode === $shortcode) ?
          false :
          $customShortcode;
      }

    }
    return $processedShortcodes;
  }

  /**
   * @param bool $isPlainText Content that is never parsed as HTML, such as a subject line,
   *   so values are inserted as they are even where the text looks like a tag.
   */
  public function replace($content, $contentSource = null, $categories = null, bool $isPlainText = false) {
    $shortcodes = $this->extract($content, $categories);
    if (!$shortcodes) {
      return $content;
    }
    // if content contains only shortcodes (e.g., [newsletter:post_title]) but their processing
    // depends on some other content (e.g., "post_id" inside a rendered newsletter),
    // then we should use that content source when processing shortcodes
    $processedShortcodes = $this->process(
      $shortcodes,
      ($contentSource) ? $contentSource : $content
    );
    $content = (string)$content;
    if ($isPlainText) {
      // Category values are escaped for HTML, which plain text must not show.
      $processedShortcodes = array_map(function ($value) {
        return is_string($value) ? htmlspecialchars_decode($value, ENT_QUOTES | ENT_HTML401) : $value;
      }, $processedShortcodes);
    }
    if (!$isPlainText) {
      $content = $this->removeDisallowedUrls($content, $shortcodes, $processedShortcodes);
    }
    $shortcodesInsideTags = $isPlainText ? [] : $this->findShortcodesInsideTags($content, $shortcodes);
    return $this->replaceOccurrences($content, $shortcodes, $processedShortcodes, $shortcodesInsideTags, function (int $index) use ($processedShortcodes): string {
      return self::encodeForAttribute((string)$processedShortcodes[$index]);
    });
  }

  /**
   * Empties every href or src attribute value that contains a shortcode and, once its shortcodes
   * are replaced with $values, has a scheme that is not allowed in links.
   *
   * @param string[] $shortcodes
   * @param array<int, mixed> $values
   */
  private function removeDisallowedUrls(string $content, array $shortcodes, array $values): string {
    $values = array_map(function ($value): string {
      return is_scalar($value) ? (string)$value : '';
    }, $values);
    $result = '';
    $cursor = 0;
    foreach ($this->findTags($content, strlen($content)) as [$tagStart, $tagEnd]) {
      $tag = substr($content, $tagStart, $tagEnd - $tagStart);
      foreach ($this->findUrlAttributeValues($tag) as [$valueOffset, $value]) {
        if (str_replace($shortcodes, '', $value) === $value || !EscapeHelper::hasDisallowedScheme(str_replace($shortcodes, $values, $value))) {
          continue;
        }
        $result .= substr($content, $cursor, $tagStart + $valueOffset - $cursor);
        $cursor = $tagStart + $valueOffset + strlen($value);
      }
    }
    return $result . substr($content, $cursor);
  }

  /**
   * Lists the href and src attribute values of a start tag (without its closing ">")
   * as [offset in $tag, value] pairs.
   *
   * @return array<int, array{int, string}>
   */
  private function findUrlAttributeValues(string $tag): array {
    // Matches one attribute after the tag name: its name, then optionally "=" and a double-quoted,
    // single-quoted or unquoted value. findTagEnd() already made sure every quoted value is closed.
    preg_match_all('/[\s\/]*([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?/', $tag, $attributes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, strcspn($tag, " \t\n\r\f/>", 1) + 1);
    $values = [];
    foreach ($attributes as $attribute) {
      if (!in_array(strtolower($attribute[1][0]), ['href', 'src'], true)) {
        continue;
      }
      for ($group = 2; $group <= 4; $group++) {
        if (isset($attribute[$group]) && $attribute[$group][1] !== -1) {
          $values[] = [$attribute[$group][1], $attribute[$group][0]];
          break;
        }
      }
    }
    return $values;
  }

  /**
   * Replaces every shortcode occurrence, inserting $insideTagReplacement($index) at the positions
   * listed in $shortcodesInsideTags and $replacements[$index] everywhere else. Text around the tagged
   * positions is replaced chunk by chunk, so shortcode-like text inside an inserted value is never
   * replaced a second time.
   *
   * @param string[] $shortcodes
   * @param string[] $replacements
   * @param array<int, int> $shortcodesInsideTags As returned by findShortcodesInsideTags()
   * @param callable(int): string $insideTagReplacement
   */
  private function replaceOccurrences(string $content, array $shortcodes, array $replacements, array $shortcodesInsideTags, callable $insideTagReplacement): string {
    if (!$shortcodesInsideTags) {
      return str_replace($shortcodes, $replacements, $content);
    }
    $result = '';
    $cursor = 0;
    foreach ($shortcodesInsideTags as $position => $index) {
      if ($position < $cursor) {
        continue;
      }
      $result .= str_replace($shortcodes, $replacements, substr($content, $cursor, $position - $cursor));
      $result .= $insideTagReplacement($index);
      $cursor = $position + strlen($shortcodes[$index]);
    }
    return $result . str_replace($shortcodes, $replacements, substr($content, $cursor));
  }

  /**
   * @param string[] $shortcodes
   * @return array<int, int> shortcode index by its position in $content, in position order
   */
  private function findShortcodesInsideTags(string $content, array $shortcodes): array {
    $occurrences = [];
    foreach ($shortcodes as $index => $shortcode) {
      $position = strpos($content, $shortcode);
      while ($position !== false) {
        $occurrences[$position] = $index;
        $position = strpos($content, $shortcode, $position + strlen($shortcode));
      }
    }
    ksort($occurrences);
    $tags = $this->findTags($content, (int)array_key_last($occurrences));
    $tagIndex = 0;
    $found = [];
    foreach ($occurrences as $position => $index) {
      while (isset($tags[$tagIndex]) && $tags[$tagIndex][1] < $position) {
        $tagIndex++;
      }
      if (isset($tags[$tagIndex]) && $tags[$tagIndex][0] < $position) {
        $found[$position] = $index;
      }
    }
    return $found;
  }

  /**
   * Lists start tags beginning before $until as [offset of "<", offset of ">"] pairs,
   * scanning from the start the way a browser does. A start tag is "<" followed by a
   * letter, so text such as "<3" or "< $50" is not one.
   *
   * @return array<int, array{int, int}>
   */
  private function findTags(string $content, int $until): array {
    $tags = [];
    $lastGreaterThan = strrpos($content, '>');
    $start = strpos($content, '<');
    while ($start !== false && $start < $lastGreaterThan && $start < $until) {
      $end = ctype_alpha(substr($content, $start + 1, 1)) ? $this->findTagEnd($content, $start + 1) : null;
      if ($end !== null) {
        $tags[] = [$start, $end];
      }
      $start = strpos($content, '<', $end ?? $start + 1);
    }
    return $tags;
  }

  /**
   * Returns the offset of the ">" that closes the tag, or null when the tag is never
   * closed. As in a browser, a quote opens an attribute value only right after "=",
   * and a ">" inside a quoted value does not close the tag.
   */
  private function findTagEnd(string $content, int $cursor): ?int {
    $length = strlen($content);
    while ($cursor < $length) {
      $cursor += strcspn($content, '"\'>', $cursor);
      if ($cursor >= $length) {
        return null;
      }
      if ($content[$cursor] === '>') {
        return $cursor;
      }
      $beforeQuote = $cursor - 1;
      while (ctype_space($content[$beforeQuote])) {
        $beforeQuote--;
      }
      if ($content[$beforeQuote] !== '=') {
        $cursor++;
        continue;
      }
      $closingQuote = strpos($content, $content[$cursor], $cursor + 1);
      if ($closingQuote === false) {
        return null;
      }
      $cursor = $closingQuote + 1;
    }
    return null;
  }

  public static function encodeForAttribute(string $value): string {
    // Ampersands are left alone: values such as URLs must stay byte-identical, and
    // an ampersand cannot end an attribute value.
    return strtr($value, [
      '"' => '&quot;',
      "'" => '&#039;',
      '<' => '&lt;',
      '>' => '&gt;',
    ]);
  }

  /**
   * The templated counterpart of replace(): every shortcode becomes a placeholder and its value is
   * recorded in the collector with the escaping replace() would have applied at that position.
   *
   * @param string $part One of the PlaceholderCollector::PART_* constants
   */
  public function replaceWithPlaceholders($content, $contentSource, PlaceholderCollector $collector, string $part) {
    $shortcodes = $this->extract($content);
    if (!$shortcodes) {
      return $content;
    }
    $processedShortcodes = $this->process(
      $shortcodes,
      ($contentSource) ? $contentSource : $content
    );
    $content = (string)$content;
    // Only the HTML part is parsed as markup; the subject and text parts never are.
    if ($part === PlaceholderCollector::PART_HTML) {
      $content = $this->removeDisallowedUrls($content, $shortcodes, $processedShortcodes);
    }
    $shortcodesInsideTags = $part === PlaceholderCollector::PART_HTML ? $this->findShortcodesInsideTags($content, $shortcodes) : [];
    $insideTagCounts = array_count_values(array_map(function (int $index) use ($shortcodes): string {
      return $shortcodes[$index];
    }, $shortcodesInsideTags));
    $placeholders = [];
    foreach ($processedShortcodes as $index => $processedShortcode) {
      $processedShortcode = (string)$processedShortcode;
      $token = $shortcodes[$index];
      // A shortcode value may be markup (e.g. [site:homepage_link]), so it is converted for the plain-text parts.
      if ($part === PlaceholderCollector::PART_SUBJECT) {
        $placeholders[] = $collector->addSubjectTextFromHtml($processedShortcode, $token);
      } elseif ($part === PlaceholderCollector::PART_TEXT) {
        $placeholders[] = $collector->addTextFromHtml($processedShortcode, $token);
      } elseif (substr_count($content, $token) > ($insideTagCounts[$token] ?? 0)) {
        $placeholders[] = $collector->addHtml($processedShortcode, $token);
      } else {
        // Every occurrence is inside a tag or was removed with its URL, so no placeholder is
        // issued: the sending service rejects a substitution that the template does not use.
        $placeholders[] = $token;
      }
    }
    return $this->replaceOccurrences($content, $shortcodes, $placeholders, $shortcodesInsideTags, function (int $index) use ($collector, $processedShortcodes, $shortcodes): string {
      return $collector->addHtmlAttribute((string)$processedShortcodes[$index], $shortcodes[$index]);
    });
  }

  private function getCategoryObject($category): ?CategoryInterface {
    if ($category === 'link') {
      return $this->linkCategory;
    } elseif ($category === 'date') {
      return $this->dateCategory;
    } elseif ($category === 'newsletter') {
      return $this->newsletterCategory;
    } elseif ($category === 'subscriber') {
      return $this->subscriberCategory;
    } elseif ($category === 'site') {
      return $this->siteCategory;
    }
    return null;
  }
}
