<?php declare(strict_types = 1);

namespace MailPoet\Abilities;

use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\WP\Functions as WPFunctions;

if (!defined('ABSPATH')) exit;

/**
 * Turns the flat blocks an agent sends into the block markup of a newsletter.
 * The markup has to match what the core blocks save, otherwise the editor offers block recovery.
 *
 * @phpstan-type DraftError array{field: string, message: string}
 * @phpstan-type BlockColors array{attributes: array<string, string>, classes: string[], styles: string[], errors: string[]}
 */
class NewsletterDraftBlocks {
  public const TYPE_HEADING = 'heading';
  public const TYPE_PARAGRAPH = 'paragraph';
  public const TYPE_BUTTON = 'button';
  public const TYPE_IMAGE = 'image';
  public const TYPE_LIST = 'list';
  public const TYPE_QUOTE = 'quote';
  public const TYPE_SPACER = 'spacer';
  public const TYPE_SEPARATOR = 'separator';
  public const TYPE_SOCIAL_LINKS = 'social_links';
  public const TYPE_PREFORMATTED = 'preformatted';
  public const TYPE_TABLE = 'table';
  public const TYPE_SITE_TITLE = 'site_title';
  public const TYPE_SITE_LOGO = 'site_logo';
  public const TYPE_VIDEO = 'video';
  public const TYPE_SECTION = 'section';
  public const TYPE_COLUMNS = 'columns';
  public const ALIGNMENTS = ['left', 'center', 'right'];
  public const SOCIAL_SERVICES = ['bluesky', 'facebook', 'github', 'instagram', 'linkedin', 'mastodon', 'pinterest', 'threads', 'tiktok', 'whatsapp', 'x', 'youtube'];
  // The video hosts the email renderer shows as a thumbnail (VIDEO_PROVIDERS in the email editor's
  // Renderer/Blocks/class-embed.php), by host name without "www.".
  public const VIDEO_PROVIDERS = [
    'youtube.com' => 'youtube',
    'm.youtube.com' => 'youtube',
    'youtu.be' => 'youtube',
    'vimeo.com' => 'vimeo',
    'player.vimeo.com' => 'vimeo',
    'tiktok.com' => 'tiktok',
    'dailymotion.com' => 'dailymotion',
    'dai.ly' => 'dailymotion',
    'videopress.com' => 'videopress',
    'video.wordpress.com' => 'videopress',
  ];
  // What the email editor sets when a person inserts the block.
  public const SOCIAL_LINKS_ATTRIBUTES = ['openInNewTab' => true, 'align' => 'center', 'className' => 'is-style-logos-only'];
  public const DEFAULT_SITE_LOGO_WIDTH = 120;
  public const DEFAULT_SITE_LOGO_ALIGN = 'center';
  // The block default, which the editor doesn't write to the block.
  public const DEFAULT_SITE_TITLE_LEVEL = 1;

  private const NESTED_TYPES = [
    self::TYPE_HEADING,
    self::TYPE_PARAGRAPH,
    self::TYPE_BUTTON,
    self::TYPE_IMAGE,
    self::TYPE_LIST,
    self::TYPE_QUOTE,
    self::TYPE_SPACER,
    self::TYPE_SEPARATOR,
    self::TYPE_SOCIAL_LINKS,
    self::TYPE_PREFORMATTED,
    self::TYPE_TABLE,
    self::TYPE_SITE_TITLE,
    self::TYPE_SITE_LOGO,
    self::TYPE_VIDEO,
  ];
  private const HEADING_MAX_LENGTH = 300;
  private const BUTTON_TEXT_MAX_LENGTH = 100;
  private const DEFAULT_HEADING_LEVEL = 2;
  private const SECTION_PADDING = '20px';
  private const URL_PROTOCOLS = ['http', 'https'];
  private const PARAGRAPH_LINK_PROTOCOLS = ['http', 'https', 'mailto'];
  private const PARAGRAPH_HTML = [
    'strong' => [],
    'em' => [],
    'a' => ['href' => true],
  ];
  private const PREFORMATTED_HTML = self::PARAGRAPH_HTML + ['br' => []];
  // The form of a personalization tag: [namespace/slug], with optional arguments.
  private const PERSONALIZATION_TAG_PATTERN = '/\[[a-zA-Z0-9-]+\/[a-zA-Z0-9\/-]+(?:\s+[^\]]+)?\]/';
  private const REQUIRED_FIELDS = [
    self::TYPE_HEADING => ['text'],
    self::TYPE_PARAGRAPH => ['text'],
    self::TYPE_BUTTON => ['text', 'url'],
    self::TYPE_IMAGE => ['url', 'alt'],
    self::TYPE_LIST => ['items'],
    self::TYPE_QUOTE => ['text'],
    self::TYPE_SPACER => ['height'],
    self::TYPE_SEPARATOR => [],
    self::TYPE_SOCIAL_LINKS => ['links'],
    self::TYPE_PREFORMATTED => ['text'],
    self::TYPE_TABLE => ['rows'],
    self::TYPE_SITE_TITLE => [],
    self::TYPE_SITE_LOGO => [],
    self::TYPE_VIDEO => ['url'],
    self::TYPE_SECTION => ['blocks'],
    self::TYPE_COLUMNS => ['columns'],
  ];
  private const OPTIONAL_FIELDS = [
    self::TYPE_HEADING => ['level', 'align', 'text_color', 'background_color'],
    self::TYPE_PARAGRAPH => ['align', 'text_color', 'background_color'],
    self::TYPE_BUTTON => ['align', 'text_color', 'background_color'],
    self::TYPE_IMAGE => ['link', 'width'],
    self::TYPE_LIST => ['ordered', 'text_color', 'background_color'],
    self::TYPE_QUOTE => ['text_color', 'background_color'],
    self::TYPE_SPACER => [],
    self::TYPE_SEPARATOR => ['color'],
    self::TYPE_SOCIAL_LINKS => [],
    self::TYPE_PREFORMATTED => ['text_color', 'background_color'],
    self::TYPE_TABLE => ['header', 'footer', 'caption'],
    self::TYPE_SITE_TITLE => ['level', 'align'],
    self::TYPE_SITE_LOGO => ['width', 'align'],
    self::TYPE_VIDEO => [],
    self::TYPE_SECTION => ['text_color', 'background_color'],
    self::TYPE_COLUMNS => [],
  ];

  /** @var WPFunctions */
  private $wp;

  /** @var Shortcodes */
  private $shortcodes;

  /** @var array<string, mixed>|null */
  private $htmlTagNames = null;

  public function __construct(
    WPFunctions $wp,
    Shortcodes $shortcodes
  ) {
    $this->wp = $wp;
    $this->shortcodes = $shortcodes;
  }

  /**
   * The schema of the blocks field. Sections and columns hold one level of other blocks. Spelling
   * those out in the schema would repeat the block schema in each place that holds them, since the
   * core validator has no references, so they are only described here and prepare() checks them.
   */
  public function getBlocksSchema(): array {
    $nestedBlocks = [
      'type' => 'array',
      'minItems' => 1,
      'maxItems' => 20,
      'items' => [
        'type' => 'object',
        'description' => __('A block with the same fields as a top-level block, but not a section or columns.', 'mailpoet'),
      ],
    ];
    $block = $this->getBlockSchema(array_merge(self::NESTED_TYPES, [self::TYPE_SECTION, self::TYPE_COLUMNS]));
    $block['properties']['type']['description'] = __('heading: text (at most 300 characters), optional level, align. paragraph: text, which may use strong, em and a href, optional align. button: text (at most 100 characters), url, optional align. image: url, alt, optional link, width in pixels. list: items, each may use strong, em and a href, optional ordered. quote: text. preformatted: text, line breaks kept. table: rows of cells, which may use strong, em and a href, optional header and footer (first and last row), caption. spacer: height in pixels. separator: a short line, optional color. social_links: links, each a service and url. video: url on YouTube, Vimeo, TikTok, Dailymotion or VideoPress, shown as a linked thumbnail. site_title: the site name, optional level, align. site_logo: the site logo, if the site has one, optional width, align. section: blocks, one level, on a shared background. columns: 2 or 3 columns side by side, each with its blocks, only at the top level. text_color and background_color work on heading, paragraph, button, list, quote, preformatted and section. Text is HTML, so write < as &lt;. Other fields are rejected.', 'mailpoet');
    $block['properties']['blocks'] = $nestedBlocks;
    $block['properties']['columns'] = [
      'type' => 'array',
      'minItems' => 2,
      'maxItems' => 3,
      'items' => ['type' => 'object', 'required' => ['blocks'], 'additionalProperties' => false, 'properties' => ['blocks' => $nestedBlocks]],
    ];
    return ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => $block];
  }

  /** @param string[] $types */
  private function getBlockSchema(array $types): array {
    $color = ['type' => 'string', 'maxLength' => 7];
    return [
      'type' => 'object',
      'required' => ['type'],
      'additionalProperties' => false,
      'properties' => [
        'type' => ['type' => 'string', 'enum' => $types],
        'text' => ['type' => 'string', 'maxLength' => 5000],
        'level' => ['type' => 'integer', 'enum' => [1, 2, 3]],
        'url' => ['type' => 'string', 'format' => 'uri'],
        'alt' => ['type' => 'string', 'maxLength' => 300],
        'align' => ['type' => 'string', 'enum' => self::ALIGNMENTS],
        'text_color' => $color,
        'background_color' => $color,
        'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 1000]],
        'ordered' => ['type' => 'boolean'],
        'height' => ['type' => 'integer', 'minimum' => 4, 'maximum' => 120],
        'link' => ['type' => 'string', 'format' => 'uri'],
        // The email content is 660 pixels wide.
        'width' => ['type' => 'integer', 'minimum' => 20, 'maximum' => 660],
        'color' => $color,
        'links' => [
          'type' => 'array',
          'minItems' => 1,
          'maxItems' => 12,
          'items' => [
            'type' => 'object',
            'required' => ['service', 'url'],
            'additionalProperties' => false,
            'properties' => ['service' => ['type' => 'string', 'enum' => self::SOCIAL_SERVICES], 'url' => ['type' => 'string', 'format' => 'uri']],
          ],
        ],
        'rows' => [
          'type' => 'array',
          'minItems' => 1,
          'maxItems' => 30,
          'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 6, 'items' => ['type' => 'string', 'maxLength' => 1000]],
        ],
        'header' => ['type' => 'boolean'],
        'footer' => ['type' => 'boolean'],
        'caption' => ['type' => 'string', 'maxLength' => 300],
      ],
    ];
  }

  /**
   * @param array<int, array<string, mixed>> $blocks
   * @return array{markup: string, errors: DraftError[], warnings: string[]}
   */
  public function prepare(array $blocks): array {
    $errors = [];
    $warnings = [];
    $markup = $this->prepareBlocks($blocks, 'blocks', $errors, $warnings, false);
    return [
      'markup' => $this->wrapInGroup(implode("\n\n", $markup)),
      'errors' => $errors,
      'warnings' => $warnings,
    ];
  }

  /**
   * @param array<int, array<string, mixed>> $blocks
   * @param DraftError[] $errors
   * @param string[] $warnings
   * @return string[]
   */
  private function prepareBlocks(array $blocks, string $parentField, array &$errors, array &$warnings, bool $nested): array {
    $markup = [];
    $nestedSchema = $nested ? $this->getBlockSchema(self::NESTED_TYPES) : null;
    foreach ($blocks as $index => $block) {
      $field = $parentField . "[$index]";
      if ($nestedSchema) {
        $valid = $this->wp->restValidateValueFromSchema($block, $nestedSchema, $field);
        if ($valid instanceof \WP_Error) {
          $errors[] = ['field' => $field, 'message' => $valid->get_error_message()];
          continue;
        }
        // Validation lets through values it can convert, such as "false" for a boolean.
        /** @var array<string, mixed> $block The block schema converts an object to an array. */
        $block = $this->wp->restSanitizeValueFromSchema($block, $nestedSchema, $field);
      }
      $removed = false;
      $result = $this->prepareBlock($block, $field, $removed, $errors, $warnings);
      if ($removed) {
        $warnings[] = $this->getRemovedContentWarning($field);
      }
      if (is_array($result)) {
        $errors[] = ['field' => $field, 'message' => implode(' ', $result)];
      } else {
        $markup[] = $result;
      }
    }
    return $markup;
  }

  public function sanitizeText(string $text, bool &$removed): string {
    return $this->sanitize($text, [$this->wp, 'sanitizeTextField'], $removed);
  }

  public function getRemovedContentWarning(string $field): string {
    // translators: %s is the name of an input field, for example blocks[2].
    return sprintf(__('%s: personalization tags, shortcodes and HTML comments are not supported in drafts, so they were removed.', 'mailpoet'), $field);
  }

  /**
   * @param array<string, mixed> $block
   * @param DraftError[] $errors
   * @param string[] $warnings
   * @return string|string[] the block markup, or the errors
   */
  private function prepareBlock(array $block, string $field, bool &$removed, array &$errors, array &$warnings) {
    $type = $this->stringField($block, 'type');
    $fieldErrors = $this->validateFields($type, $block);
    if ($fieldErrors) {
      return $fieldErrors;
    }
    $colors = $this->prepareColors($block);
    if ($colors['errors']) {
      return $colors['errors'];
    }
    switch ($type) {
      case self::TYPE_HEADING:
        return $this->buildHeading($block, $colors, $removed);
      case self::TYPE_PARAGRAPH:
        return $this->buildParagraph($block, $colors, $removed);
      case self::TYPE_BUTTON:
        return $this->buildButton($block, $colors, $removed);
      case self::TYPE_LIST:
        return $this->buildList($block, $colors, $removed);
      case self::TYPE_QUOTE:
        return $this->buildQuote($block, $colors, $removed);
      case self::TYPE_SPACER:
        return $this->buildSpacer($block);
      case self::TYPE_SEPARATOR:
        return $this->buildSeparator($block);
      case self::TYPE_SOCIAL_LINKS:
        return $this->buildSocialLinks($block, $removed);
      case self::TYPE_PREFORMATTED:
        return $this->buildPreformatted($block, $colors, $removed);
      case self::TYPE_TABLE:
        return $this->buildTable($block, $removed);
      case self::TYPE_SITE_TITLE:
        return $this->buildSiteTitle($block);
      case self::TYPE_SITE_LOGO:
        return $this->buildSiteLogo($block);
      case self::TYPE_VIDEO:
        return $this->buildVideo($block, $removed);
      case self::TYPE_SECTION:
        $inner = $this->prepareBlocks($this->arrayField($block, 'blocks'), $field . '.blocks', $errors, $warnings, true);
        return $this->buildSection($inner, $colors);
      case self::TYPE_COLUMNS:
        $columns = [];
        foreach ($this->arrayField($block, 'columns') as $index => $column) {
          $columnField = $field . ".columns[$index].blocks";
          $columns[] = $this->prepareBlocks($this->arrayField($column, 'blocks'), $columnField, $errors, $warnings, true);
        }
        return $this->buildColumns($columns);
      default:
        return $this->buildImage($block, $removed);
    }
  }

  /**
   * @param array<string, mixed> $block
   * @return string[]
   */
  private function validateFields(string $type, array $block): array {
    $errors = [];
    foreach (self::REQUIRED_FIELDS[$type] as $field) {
      if (!isset($block[$field])) {
        // translators: %1$s is a field name, %2$s is a block type.
        $errors[] = sprintf(__('%1$s is required for the %2$s block.', 'mailpoet'), $field, $type);
      }
    }
    $allowed = array_merge(['type'], self::REQUIRED_FIELDS[$type], self::OPTIONAL_FIELDS[$type]);
    foreach (array_diff(array_keys($block), $allowed) as $field) {
      // translators: %1$s is a field name, %2$s is a block type.
      $errors[] = sprintf(__('%1$s does not belong to the %2$s block.', 'mailpoet'), $field, $type);
    }
    return $errors;
  }

  /**
   * @param array<string, mixed> $block
   * @return BlockColors
   */
  private function prepareColors(array $block): array {
    $colors = ['attributes' => [], 'classes' => [], 'styles' => [], 'errors' => []];
    $fields = [
      'text_color' => ['text', 'has-text-color', 'color'],
      'background_color' => ['background', 'has-background', 'background-color'],
    ];
    foreach ($fields as $field => [$attribute, $class, $property]) {
      if (!isset($block[$field])) {
        continue;
      }
      $color = $this->sanitizeColor($block, $field);
      if ($color === null) {
        $colors['errors'][] = $this->getColorError($field);
        continue;
      }
      $colors['attributes'][$attribute] = $color;
      $colors['classes'][] = $class;
      $colors['styles'][] = "$property:$color";
    }
    return $colors;
  }

  /**
   * @param array<string, mixed> $block
   * @return array<int, array<string, mixed>> The input schema allows only objects here.
   */
  private function arrayField(array $block, string $field): array {
    /** @var array<int, array<string, mixed>> $value */
    $value = is_array($block[$field] ?? null) ? array_values(array_filter($block[$field], 'is_array')) : [];
    return $value;
  }

  /** @param array<string, mixed> $block */
  private function sanitizeColor(array $block, string $field): ?string {
    $color = $this->wp->sanitizeHexColor($this->stringField($block, $field));
    // The core check lets a trailing newline through.
    return !is_string($color) || $color === '' || $color !== trim($color) ? null : $color;
  }

  private function getColorError(string $field): string {
    // translators: %s is a field name.
    return sprintf(__('%s must be a hex color like #1a2b3c.', 'mailpoet'), $field);
  }

  /** @param array<string, mixed> $block */
  private function stringField(array $block, string $field): string {
    return is_string($block[$field] ?? null) ? $block[$field] : '';
  }

  /** @param array<string, mixed> $block */
  private function intField(array $block, string $field, int $default): int {
    // The input schema also accepts integers written as strings.
    return is_numeric($block[$field] ?? null) ? (int)$block[$field] : $default;
  }

  /**
   * Writes the attributes the way the editor does, which also keeps "--" in a URL from ending
   * the comment.
   *
   * @param array<string, mixed> $attributes
   */
  private function openingDelimiter(string $name, array $attributes, bool $selfClosing = false): string {
    $json = $attributes ? ' ' . $this->wp->serializeBlockAttributes($attributes) : '';
    return "<!-- wp:$name$json " . ($selfClosing ? '/-->' : '-->');
  }

  /**
   * @param string[] $classes
   * @param string[] $styles
   */
  private function htmlAttributes(array $classes, array $styles): string {
    $html = $classes ? ' class="' . implode(' ', $classes) . '"' : '';
    return $html . $this->styleAttribute($styles);
  }

  /** @param string[] $styles */
  private function styleAttribute(array $styles): string {
    return $styles ? ' style="' . implode(';', $styles) . '"' : '';
  }

  /**
   * @param BlockColors $colors
   * @return array<string, mixed>
   */
  private function colorAttributes(array $colors): array {
    return $colors['attributes'] ? ['style' => ['color' => $colors['attributes']]] : [];
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildHeading(array $block, array $colors, bool &$removed) {
    $text = $this->sanitizeText($this->stringField($block, 'text'), $removed);
    $errors = $this->validateText($text, self::HEADING_MAX_LENGTH);
    if ($errors) {
      return $errors;
    }
    $level = $this->intField($block, 'level', self::DEFAULT_HEADING_LEVEL);
    $attributes = isset($block['align']) ? ['textAlign' => $this->stringField($block, 'align')] : [];
    if ($level !== self::DEFAULT_HEADING_LEVEL) {
      $attributes['level'] = $level;
    }
    $classes = array_merge(['wp-block-heading'], $this->alignClass($block), $colors['classes']);
    return $this->openingDelimiter('heading', array_merge($attributes, $this->colorAttributes($colors))) . "\n"
      . "<h$level" . $this->htmlAttributes($classes, $colors['styles']) . '>' . $this->wp->escHtml($text) . "</h$level>\n"
      . '<!-- /wp:heading -->';
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildParagraph(array $block, array $colors, bool &$removed) {
    $text = $this->sanitizeInlineHtml($this->stringField($block, 'text'), $removed);
    $errors = $this->validateText($text, null);
    if ($errors) {
      return $errors;
    }
    $attributes = isset($block['align']) ? ['align' => $this->stringField($block, 'align')] : [];
    $classes = array_merge($this->alignClass($block), $colors['classes']);
    return $this->openingDelimiter('paragraph', array_merge($attributes, $this->colorAttributes($colors))) . "\n"
      . '<p' . $this->htmlAttributes($classes, $colors['styles']) . ">$text</p>\n"
      . '<!-- /wp:paragraph -->';
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildButton(array $block, array $colors, bool &$removed) {
    $text = $this->sanitizeText($this->stringField($block, 'text'), $removed);
    $url = $this->sanitizeUrl($this->stringField($block, 'url'), $removed);
    $errors = array_merge($this->validateText($text, self::BUTTON_TEXT_MAX_LENGTH), $this->validateUrl($url));
    if ($errors) {
      return $errors;
    }
    $buttonsAttributes = isset($block['align']) ? ['layout' => ['type' => 'flex', 'justifyContent' => $this->stringField($block, 'align')]] : [];
    $classes = array_merge(['wp-block-button__link'], $colors['classes'], ['wp-element-button']);
    $styles = $this->styleAttribute($colors['styles']);
    return $this->openingDelimiter('buttons', $buttonsAttributes) . "\n"
      . '<div class="wp-block-buttons">' . $this->openingDelimiter('button', $this->colorAttributes($colors)) . "\n"
      . '<div class="wp-block-button"><a class="' . implode(' ', $classes) . '" href="' . $this->wp->escAttr($url) . '"' . $styles . '>' . $this->wp->escHtml($text) . "</a></div>\n"
      . "<!-- /wp:button --></div>\n"
      . '<!-- /wp:buttons -->';
  }

  /**
   * @param array<string, mixed> $block
   * @return string|string[]
   */
  private function buildImage(array $block, bool &$removed) {
    $url = $this->sanitizeUrl($this->stringField($block, 'url'), $removed);
    $alt = $this->sanitizeText($this->stringField($block, 'alt'), $removed);
    $link = isset($block['link']) ? $this->sanitizeUrl($this->stringField($block, 'link'), $removed) : null;
    $errors = array_merge($this->validateUrl($url), $link === null ? [] : $this->validateUrl($link, 'link'));
    if ($errors) {
      return $errors;
    }
    $attributes = [];
    $classes = ['wp-block-image'];
    $style = '';
    if (isset($block['width'])) {
      $width = $this->intField($block, 'width', 0) . 'px';
      $attributes['width'] = $width;
      $classes[] = 'is-resized';
      $style = ' style="width:' . $width . ';height:auto"';
    }
    $image = '<img src="' . $this->wp->escAttr($url) . '" alt="' . $this->wp->escAttr($alt) . "\"$style/>";
    if ($link !== null) {
      $attributes['linkDestination'] = 'custom';
      $image = '<a href="' . $this->wp->escAttr($link) . "\">$image</a>";
    }
    return $this->openingDelimiter('image', $attributes) . "\n"
      . '<figure class="' . implode(' ', $classes) . "\">$image</figure>\n"
      . '<!-- /wp:image -->';
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildList(array $block, array $colors, bool &$removed) {
    $items = [];
    $blockItems = is_array($block['items']) ? $block['items'] : [];
    foreach ($blockItems as $item) {
      $text = $this->sanitizeInlineHtml(is_string($item) ? $item : '', $removed);
      $errors = $this->validateText($text, null);
      if ($errors) {
        return $errors;
      }
      $items[] = "<!-- wp:list-item -->\n<li>$text</li>\n<!-- /wp:list-item -->";
    }
    $ordered = !empty($block['ordered']);
    $tag = $ordered ? 'ol' : 'ul';
    $attributes = $ordered ? ['ordered' => true] : [];
    $classes = implode(' ', array_merge(['wp-block-list'], $colors['classes']));
    // The list block saves its style before its class.
    $style = $this->styleAttribute($colors['styles']);
    return $this->openingDelimiter('list', array_merge($attributes, $this->colorAttributes($colors))) . "\n"
      . "<$tag$style class=\"$classes\">" . implode("\n\n", $items) . "</$tag>\n"
      . '<!-- /wp:list -->';
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildQuote(array $block, array $colors, bool &$removed) {
    $text = $this->sanitizeInlineHtml($this->stringField($block, 'text'), $removed);
    $errors = $this->validateText($text, null);
    if ($errors) {
      return $errors;
    }
    $classes = array_merge(['wp-block-quote'], $colors['classes']);
    return $this->openingDelimiter('quote', $this->colorAttributes($colors)) . "\n"
      . '<blockquote' . $this->htmlAttributes($classes, $colors['styles']) . "><!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph --></blockquote>\n"
      . '<!-- /wp:quote -->';
  }

  /** @param array<string, mixed> $block */
  private function buildSpacer(array $block): string {
    $height = $this->intField($block, 'height', 0) . 'px';
    return $this->openingDelimiter('spacer', ['height' => $height]) . "\n"
      . '<div style="height:' . $height . "\" aria-hidden=\"true\" class=\"wp-block-spacer\"></div>\n"
      . '<!-- /wp:spacer -->';
  }

  /**
   * @param array<string, mixed> $block
   * @return string|string[]
   */
  private function buildSeparator(array $block) {
    $classes = ['wp-block-separator', 'has-alpha-channel-opacity'];
    if (!isset($block['color'])) {
      return $this->openingDelimiter('separator', []) . "\n"
        . '<hr class="' . implode(' ', $classes) . "\"/>\n"
        . '<!-- /wp:separator -->';
    }
    $color = $this->sanitizeColor($block, 'color');
    if ($color === null) {
      return [$this->getColorError('color')];
    }
    // The separator draws its line in the background color, and the editor sets both.
    return $this->openingDelimiter('separator', ['style' => ['color' => ['background' => $color]]]) . "\n"
      . "<hr class=\"wp-block-separator has-text-color has-alpha-channel-opacity has-background\" style=\"background-color:$color;color:$color\"/>\n"
      . '<!-- /wp:separator -->';
  }

  /**
   * @param array<string, mixed> $block
   * @return string|string[]
   */
  private function buildSocialLinks(array $block, bool &$removed) {
    $links = [];
    $errors = [];
    foreach ($this->arrayField($block, 'links') as $index => $link) {
      $service = $this->stringField($link, 'service');
      $url = $this->sanitizeUrl($this->stringField($link, 'url'), $removed);
      if (!in_array($service, self::SOCIAL_SERVICES, true)) {
        // translators: %1$s is a field name like links[0], %2$s is a list of service names.
        $errors[] = sprintf(__('%1$s: service must be one of %2$s.', 'mailpoet'), "links[$index]", implode(', ', self::SOCIAL_SERVICES));
      }
      $errors = array_merge($errors, $this->validateUrl($url, "links[$index].url"));
      $links[] = $this->openingDelimiter('social-link', ['url' => $url, 'service' => $service], true);
    }
    if (!$links) {
      return [__('links needs at least one link.', 'mailpoet')];
    }
    if ($errors) {
      return $errors;
    }
    return $this->openingDelimiter('social-links', self::SOCIAL_LINKS_ATTRIBUTES) . "\n"
      . '<ul class="wp-block-social-links aligncenter is-style-logos-only">' . implode("\n\n", $links) . "</ul>\n"
      . '<!-- /wp:social-links -->';
  }

  /**
   * @param array<string, mixed> $block
   * @param BlockColors $colors
   * @return string|string[]
   */
  private function buildPreformatted(array $block, array $colors, bool &$removed) {
    // Spaces at the start of a line are part of preformatted text, so they're kept.
    $text = $this->sanitizeInlineHtml($this->stringField($block, 'text'), $removed, self::PREFORMATTED_HTML, false, true);
    $errors = $this->validateText($text, null);
    if ($errors) {
      return $errors;
    }
    // The editor keeps line breaks in this block as <br>. wp_kses() has already encoded every "<" and ">"
    // that isn't part of a tag, so a line break followed by ">" with no "<" before it is inside a tag,
    // such as in a link address, and the regular expression skips it.
    $text = (string)preg_replace('/\r?\n(?![^<>]*>)/', '<br>', $text);
    $classes = array_merge(['wp-block-preformatted'], $colors['classes']);
    return $this->openingDelimiter('preformatted', $this->colorAttributes($colors)) . "\n"
      . '<pre' . $this->htmlAttributes($classes, $colors['styles']) . ">$text</pre>\n"
      . '<!-- /wp:preformatted -->';
  }

  /**
   * @param array<string, mixed> $block
   * @return string|string[]
   */
  private function buildTable(array $block, bool &$removed) {
    $rows = [];
    foreach (is_array($block['rows'] ?? null) ? $block['rows'] : [] as $row) {
      $cells = [];
      foreach (is_array($row) ? $row : [] as $cell) {
        // An empty cell is fine, the editor makes them too.
        $cells[] = $this->sanitizeInlineHtml(is_string($cell) ? $cell : '', $removed, self::PARAGRAPH_HTML, true, true);
      }
      $rows[] = $cells;
    }
    $header = !empty($block['header']) ? array_shift($rows) : null;
    $footer = !empty($block['footer']) ? array_pop($rows) : null;
    if (!$rows) {
      return [__('rows needs at least one row besides the header and footer.', 'mailpoet')];
    }
    // An empty caption is the same as none, as in the editor.
    $caption = $this->sanitizeInlineHtml($this->stringField($block, 'caption'), $removed, self::PARAGRAPH_HTML, true, true);
    $html = $header === null ? '' : '<thead>' . $this->tableRow($header, 'th') . '</thead>';
    $html .= '<tbody>' . implode('', array_map(function (array $cells): string {
      return $this->tableRow($cells, 'td');
    }, $rows)) . '</tbody>';
    $html .= $footer === null ? '' : '<tfoot>' . $this->tableRow($footer, 'td') . '</tfoot>';
    $caption = $caption === '' ? '' : "<figcaption class=\"wp-element-caption\">$caption</figcaption>";
    return $this->openingDelimiter('table', []) . "\n"
      . "<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\">$html</table>$caption</figure>\n"
      . '<!-- /wp:table -->';
  }

  /** @param string[] $cells */
  private function tableRow(array $cells, string $tag): string {
    return '<tr>' . implode('', array_map(function (string $cell) use ($tag): string {
      return "<$tag>$cell</$tag>";
    }, $cells)) . '</tr>';
  }

  /** @param array<string, mixed> $block */
  private function buildSiteTitle(array $block): string {
    $level = $this->intField($block, 'level', self::DEFAULT_SITE_TITLE_LEVEL);
    $attributes = $level === self::DEFAULT_SITE_TITLE_LEVEL ? [] : ['level' => $level];
    if (isset($block['align'])) {
      $attributes['style'] = ['typography' => ['textAlign' => $this->stringField($block, 'align')]];
    }
    return $this->openingDelimiter('site-title', $attributes, true);
  }

  /** @param array<string, mixed> $block */
  private function buildSiteLogo(array $block): string {
    return $this->openingDelimiter('site-logo', [
      'width' => $this->intField($block, 'width', self::DEFAULT_SITE_LOGO_WIDTH),
      'align' => isset($block['align']) ? $this->stringField($block, 'align') : self::DEFAULT_SITE_LOGO_ALIGN,
    ], true);
  }

  /**
   * Written as the editor writes a video embed before it has loaded the preview.
   *
   * @param array<string, mixed> $block
   * @return string|string[]
   */
  private function buildVideo(array $block, bool &$removed) {
    $url = $this->sanitizeUrl($this->stringField($block, 'url'), $removed);
    $errors = $this->validateUrl($url);
    if ($errors) {
      return $errors;
    }
    $provider = $this->getVideoProvider($url);
    if ($provider === null) {
      return [__('url must be a video on YouTube, Vimeo, TikTok, Dailymotion or VideoPress.', 'mailpoet')];
    }
    return $this->openingDelimiter('embed', ['url' => $url, 'type' => 'video', 'providerNameSlug' => $provider]) . "\n"
      . "<figure class=\"wp-block-embed is-type-video is-provider-$provider wp-block-embed-$provider\"><div class=\"wp-block-embed__wrapper\">\n"
      . $this->wp->escHtml($url) . "\n"
      . "</div></figure>\n"
      . '<!-- /wp:embed -->';
  }

  private function getVideoProvider(string $url): ?string {
    $host = strtolower((string)$this->wp->wpParseUrl($url, PHP_URL_HOST));
    if (strpos($host, 'www.') === 0) {
      $host = substr($host, 4);
    }
    return self::VIDEO_PROVIDERS[$host] ?? null;
  }

  /** @param string[][] $columns The markup of the blocks in each column. */
  private function buildColumns(array $columns): string {
    $columnsMarkup = array_map(function (array $blocks): string {
      return $this->openingDelimiter('column', []) . "\n"
        . '<div class="wp-block-column">' . implode("\n\n", $blocks) . "</div>\n"
        . '<!-- /wp:column -->';
    }, $columns);
    return $this->openingDelimiter('columns', []) . "\n"
      . '<div class="wp-block-columns">' . implode("\n\n", $columnsMarkup) . "</div>\n"
      . '<!-- /wp:columns -->';
  }

  /**
   * @param string[] $inner
   * @param BlockColors $colors
   */
  private function buildSection(array $inner, array $colors): string {
    $style = $colors['attributes'] ? ['color' => $colors['attributes']] : [];
    $style['spacing'] = ['padding' => ['top' => self::SECTION_PADDING, 'right' => self::SECTION_PADDING, 'bottom' => self::SECTION_PADDING, 'left' => self::SECTION_PADDING]];
    $styles = array_merge($colors['styles'], array_map(function (string $side): string {
      return "padding-$side:" . self::SECTION_PADDING;
    }, ['top', 'right', 'bottom', 'left']));
    $classes = array_merge(['wp-block-group'], $colors['classes']);
    return $this->openingDelimiter('group', ['style' => $style, 'layout' => ['type' => 'constrained']]) . "\n"
      . '<div' . $this->htmlAttributes($classes, $styles) . '>' . implode("\n\n", $inner) . "</div>\n"
      . '<!-- /wp:group -->';
  }

  /**
   * @param array<string, mixed> $block
   * @return string[]
   */
  private function alignClass(array $block): array {
    return isset($block['align']) ? ['has-text-align-' . $this->stringField($block, 'align')] : [];
  }

  /**
   * @param array<string, array<string, bool>> $allowedHtml
   * @param bool $keepCode keep text that looks like a tag but isn't HTML, such as List<int> in code
   */
  private function sanitizeInlineHtml(
    string $text,
    bool &$removed,
    array $allowedHtml = self::PARAGRAPH_HTML,
    bool $trim = true,
    bool $keepCode = false
  ): string {
    $html = $this->sanitize($text, function (string $text) use ($allowedHtml, $keepCode): string {
      if ($keepCode) {
        $text = $this->encodeLessThanOutsideTags($text);
      }
      // Unbalanced tags would make the editor offer block recovery.
      return $this->wp->forceBalanceTags($this->wp->wpKses($text, $allowedHtml, self::PARAGRAPH_LINK_PROTOCOLS));
    }, $removed, $trim);
    // So would tags with no text, such as the <strong></strong> left around a removed tag.
    return trim($this->wp->wpStripAllTags($html)) === '' ? '' : $html;
  }

  /**
   * wp_kses() removes anything that looks like a tag, so it would turn List<int> into List.
   * This encodes every "<" that doesn't start an HTML tag, so it stays as text. Other HTML tags
   * are still removed by wp_kses(). The regular expression matches "<", an optional "/", and
   * a tag name followed by a space, "/" or ">", if there is one.
   */
  private function encodeLessThanOutsideTags(string $text): string {
    if ($this->htmlTagNames === null) {
      $this->htmlTagNames = array_change_key_case((array)$this->wp->wpKsesAllowedHtml('post'));
    }
    return (string)preg_replace_callback('/<(\/?[a-zA-Z][a-zA-Z0-9]*[\s\/>])?/', function (array $found): string {
      $tag = $found[1] ?? '';
      $name = strtolower(rtrim(ltrim($tag, '/'), "/> \t\r\n\f\v"));
      return $tag !== '' && isset($this->htmlTagNames[$name]) ? $found[0] : '&lt;' . $tag;
    }, $text);
  }

  /** @return string[] */
  private function validateText(string $text, ?int $maxLength): array {
    if ($text === '') {
      return [__('text is empty after removing unsupported content.', 'mailpoet')];
    }
    if ($maxLength !== null && mb_strlen($text) > $maxLength) {
      // translators: %d is a number of characters.
      return [sprintf(__('text is longer than %d characters.', 'mailpoet'), $maxLength)];
    }
    return [];
  }

  /** @return string[] */
  private function validateUrl(string $url, string $field = 'url'): array {
    $parts = $this->wp->wpParseUrl($url);
    if (is_array($parts) && in_array($parts['scheme'] ?? '', self::URL_PROTOCOLS, true) && !empty($parts['host'])) {
      return [];
    }
    // translators: %s is a field name, for example url or links[0].url.
    return [sprintf(__('%s must be a full http or https address.', 'mailpoet'), $field)];
  }

  private function sanitizeUrl(string $url, bool &$removed): string {
    return $this->sanitize($url, function (string $url): string {
      return $this->wp->escUrlRaw($url, self::URL_PROTOCOLS);
    }, $removed);
  }

  /**
   * Repeats until nothing changes, because removing one piece can form another.
   */
  private function sanitize(string $text, callable $filter, bool &$removed, bool $trim = true): string {
    do {
      $before = $text;
      $clean = $this->removeTags($this->removeComments($text));
      if ($clean !== $text) {
        $removed = true;
      }
      $text = (string)$filter($clean);
    } while ($text !== $before);
    return $trim ? trim($text) : $text;
  }

  /**
   * Block delimiters and personalization tags are HTML comments, and wp_kses keeps comments.
   * The regular expression matches from "<!--" to the nearest "-->", or to the end of an
   * unterminated comment.
   */
  private function removeComments(string $text): string {
    do {
      $before = $text;
      $text = (string)preg_replace('/<!--.*?(?:-->|\z)/s', '', $text);
    } while ($text !== $before);
    return $text;
  }

  /**
   * Sending replaces shortcodes in the rendered email, and rendering decodes entities. In links,
   * the email editor replaces personalization tags after decoding entities and URL encoding, and
   * the layers can be mixed. So every decoded form counts, layer by layer, but a decoded form is
   * used only when it contains a tag, because decoding changes the text around it.
   */
  private function removeTags(string $text): string {
    $candidate = $text;
    do {
      $tags = $this->findTags($candidate);
      if ($tags) {
        return $this->removeTags(str_replace($tags, '', $candidate));
      }
      $previous = $candidate;
      $candidate = html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if ($candidate === $previous) {
        $candidate = urldecode($candidate);
      }
    } while ($candidate !== $previous);
    return $text;
  }

  /** @return string[] */
  private function findTags(string $text): array {
    preg_match_all(self::PERSONALIZATION_TAG_PATTERN, $text, $matches);
    return array_merge($this->shortcodes->extract($text) ?: [], $matches[0], $this->findWordPressShortcodes($text));
  }

  /**
   * The email renderer runs registered WordPress shortcodes, also in attributes, after it has
   * decoded the text. Core's pattern matches only the registered ones, and with none registered
   * it would match other text in brackets.
   *
   * @return string[]
   */
  private function findWordPressShortcodes(string $text): array {
    $registered = $GLOBALS['shortcode_tags'] ?? null;
    if (!is_array($registered) || !$registered || strpos($text, '[') === false) {
      return [];
    }
    preg_match_all('/' . $this->wp->getShortcodeRegex(array_keys($registered)) . '/', $text, $matches);
    return $matches[0];
  }

  private function wrapInGroup(string $content): string {
    $padding = ['right' => 'var:preset|spacing|40', 'left' => 'var:preset|spacing|40'];
    return $this->openingDelimiter('group', ['style' => ['spacing' => ['padding' => $padding]], 'layout' => ['type' => 'constrained']]) . "\n"
      . '<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">'
      . $content
      . "</div>\n"
      . '<!-- /wp:group -->';
  }
}
