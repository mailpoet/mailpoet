<?php declare(strict_types = 1);

namespace MailPoet\Abilities;

use MailPoet\Config\AccessControl;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\WP\Functions as WPFunctions;

if (!defined('ABSPATH')) exit;

class NewsletterDraftOptionsAbility implements Ability {
  public const NAME = 'mailpoet/get-newsletter-draft-options';

  private const RECENT_DRAFTS_LIMIT = 10;

  /** @var NewsletterDrafts */
  private $drafts;

  /** @var HexColorConverter */
  private $hexColorConverter;

  /** @var NewslettersRepository */
  private $newslettersRepository;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    NewsletterDrafts $drafts,
    HexColorConverter $hexColorConverter,
    NewslettersRepository $newslettersRepository,
    WPFunctions $wp
  ) {
    $this->drafts = $drafts;
    $this->hexColorConverter = $hexColorConverter;
    $this->newslettersRepository = $newslettersRepository;
    $this->wp = $wp;
  }

  public function getName(): string {
    return self::NAME;
  }

  public function getRegistrationArgs(): array {
    return [
      'label' => __('Get MailPoet newsletter draft options', 'mailpoet'),
      'description' => __('Call this before writing a newsletter draft. Returns the subscriber lists with their subscribed counts, so you can ask the user which list the draft is for, the site colors to design with (on block themes, it starts with the colors used for the background, text, buttons and links, and leaves out those that are not set or have no hex value; go by name, not by position, take the first one when a name repeats, and prefer these over the rest of the palette), and recent drafts to open with mailpoet/get-newsletter-draft.', 'mailpoet'),
      'input_schema' => [
        'type' => 'object',
        'additionalProperties' => false,
        'default' => [],
      ],
      'output_schema' => $this->getOutputSchema(),
      'execute_callback' => [$this, 'execute'],
      'permission_callback' => [$this, 'hasPermission'],
      'meta' => AbilitiesRegistrar::getReadOnlyMeta(),
    ];
  }

  public function hasPermission(): bool {
    return $this->wp->currentUserCan(AccessControl::PERMISSION_MANAGE_EMAILS);
  }

  /** @param array|null $input */
  public function execute($input = null): array {
    return [
      'lists' => $this->drafts->getLists(),
      'site_colors' => $this->getSiteColors(),
      'recent_drafts' => array_map(function (NewsletterEntity $newsletter): array {
        $updatedAt = $newsletter->getUpdatedAt();
        return [
          'id' => (int)$newsletter->getId(),
          'subject' => $newsletter->getSubject(),
          'updated_at' => $updatedAt ? $updatedAt->format('c') : null,
        ];
      }, $this->newslettersRepository->findRecentBlockEditorDrafts(self::RECENT_DRAFTS_LIMIT)),
    ];
  }

  /**
   * Themes can define colors as CSS variables or keywords, which mean nothing in an email.
   *
   * @return array<int, array{name: string, color: string}>
   */
  private function getSiteColors(): array {
    $palette = $this->wp->wpGetGlobalSettings(['color', 'palette']);
    $colors = $this->getColorsInUse($palette);
    // Background is the first color in use, if there is one.
    $siteBackground = $colors[0]['color'] ?? '';
    foreach (array_merge($palette['custom'] ?? [], $palette['theme'] ?? []) as $item) {
      if (!is_array($item)) {
        continue;
      }
      $colors[] = [
        'name' => is_string($item['name'] ?? null) ? $item['name'] : '',
        'color' => $this->hexColorConverter->fromColor(is_string($item['color'] ?? null) ? $item['color'] : '', $siteBackground),
      ];
    }
    return array_values(array_filter($colors, function (array $color): bool {
      return $color['color'] !== '';
    }));
  }

  /**
   * Colors picked for the background, text, buttons and links in Global Styles are saved
   * outside the palette. On other than block themes, these can be WordPress defaults that
   * the site doesn't use.
   *
   * @return array<int, array{name: string, color: string}>
   */
  private function getColorsInUse(array $palette): array {
    if (!$this->wp->wpGetTheme()->is_block_theme()) {
      return [];
    }
    $styles = $this->wp->wpGetGlobalStyles([], ['transforms' => ['resolve-variables']]);
    $themeJson = ['styles' => $this->resolvePaletteVariables($styles, $palette)];
    // The Button block's own colors win over the button element on the site.
    $button = ['styles.blocks.core/button', 'styles.elements.button'];
    $background = $this->getBackground($themeJson, ['styles'], '#ffffff');
    $buttonBackground = $this->getBackground($themeJson, $button, $background);
    return [
      [
        /* translators: Name of a color: the page background color of the site. */
        'name' => __('Background', 'mailpoet'),
        'color' => $background,
      ],
      [
        /* translators: Name of a color: the text color of the site. */
        'name' => __('Text', 'mailpoet'),
        'color' => $this->hexColorConverter->fromColor($this->findStyle($themeJson, ['styles'], 'color.text'), $background),
      ],
      [
        /* translators: Name of a color: the background color of buttons on the site. */
        'name' => __('Button background', 'mailpoet'),
        'color' => $buttonBackground,
      ],
      [
        /* translators: Name of a color: the text color of buttons on the site. */
        'name' => __('Button text', 'mailpoet'),
        'color' => $this->hexColorConverter->fromColor($this->findStyle($themeJson, $button, 'color.text'), $buttonBackground ?: $background),
      ],
      [
        /* translators: Name of a color: the color of links on the site. */
        'name' => __('Link', 'mailpoet'),
        'color' => $this->hexColorConverter->fromColor($this->findStyle($themeJson, ['styles.elements.link'], 'color.text'), $background),
      ],
    ];
  }

  /**
   * WordPress resolves variables only once, so a gradient preset made of palette colors
   * still has variables in it.
   */
  private function resolvePaletteVariables(array $styles, array $palette): array {
    $values = [];
    foreach (['default', 'theme', 'custom'] as $origin) {
      foreach ($palette[$origin] ?? [] as $item) {
        if (is_string($item['slug'] ?? null) && is_string($item['color'] ?? null)) {
          $values["var(--wp--preset--color--{$item['slug']})"] = $item['color'];
        }
      }
    }
    array_walk_recursive($styles, function (&$value) use ($values): void {
      if (is_string($value)) {
        $value = strtr($value, $values);
      }
    });
    return $styles;
  }

  /**
   * A gradient covers the solid color, which shows only through its transparent parts.
   *
   * @param string[] $nodes
   */
  private function getBackground(array $themeJson, array $nodes, string $backdrop): string {
    $gradient = '';
    foreach ($nodes as $node) {
      $gradient = $gradient ?: $this->findStyle($themeJson, [$node], 'background.gradient') ?: $this->findStyle($themeJson, [$node], 'color.gradient');
    }
    $solid = $this->hexColorConverter->fromColor($this->findStyle($themeJson, $nodes, 'color.background'), $backdrop);
    return $this->hexColorConverter->fromGradient($gradient, $solid ?: $backdrop) ?: $solid;
  }

  /**
   * @param string[] $nodes Paths in theme.json, the one that wins on the site first.
   */
  private function findStyle(array $themeJson, array $nodes, string $property): string {
    foreach ($nodes as $node) {
      $value = $this->getByPath($themeJson, "$node.$property");
      // A style can point to another one, e.g. {"ref": "styles.color.text"}.
      if (is_array($value) && is_string($value['ref'] ?? null)) {
        $value = $this->getByPath($themeJson, $value['ref']);
      }
      if ($value !== null) {
        return is_string($value) ? $value : '';
      }
    }
    return '';
  }

  /** @return mixed */
  private function getByPath(array $themeJson, string $path) {
    $value = $themeJson;
    foreach (explode('.', $path) as $key) {
      if (!is_array($value)) {
        return null;
      }
      $value = $value[$key] ?? null;
    }
    return $value;
  }

  private function getOutputSchema(): array {
    return [
      'type' => 'object',
      'required' => ['lists', 'site_colors', 'recent_drafts'],
      'additionalProperties' => false,
      'properties' => [
        'lists' => [
          'type' => 'array',
          'items' => [
            'type' => 'object',
            'properties' => [
              'id' => ['type' => 'integer'],
              'name' => ['type' => 'string'],
              'type' => ['type' => 'string'],
              'subscribers' => ['type' => 'integer'],
            ],
          ],
        ],
        'site_colors' => [
          'type' => 'array',
          'items' => [
            'type' => 'object',
            'properties' => [
              'name' => ['type' => 'string'],
              'color' => ['type' => 'string'],
            ],
          ],
        ],
        'recent_drafts' => [
          'type' => 'array',
          'items' => [
            'type' => 'object',
            'properties' => [
              'id' => ['type' => 'integer'],
              'subject' => ['type' => 'string'],
              'updated_at' => ['type' => ['string', 'null']],
            ],
          ],
        ],
      ],
    ];
  }
}
