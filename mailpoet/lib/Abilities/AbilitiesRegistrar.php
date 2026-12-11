<?php declare(strict_types = 1);

namespace MailPoet\Abilities;

use MailPoet\DI\ContainerWrapper;
use MailPoet\WP\Functions as WPFunctions;

if (!defined('ABSPATH')) exit;

/**
 * Registers MailPoet abilities through the core Abilities API, independent of
 * WooCommerce.
 */
class AbilitiesRegistrar {
  public const CATEGORY = 'mailpoet';

  public const ABILITY_NAMES = [
    SendingStatusAbility::NAME,
    UnsubscribeTrendAbility::NAME,
    RecentNewslettersAbility::NAME,
    ListAutomationsAbility::NAME,
    NewsletterDraftOptionsAbility::NAME,
    CreateNewsletterDraftAbility::NAME,
    GetNewsletterDraftAbility::NAME,
    UpdateNewsletterDraftAbility::NAME,
    SendNewsletterDraftTestAbility::NAME,
  ];

  // Resolved only when the abilities are registered, so other requests don't build their services.
  private const DRAFT_ABILITIES = [
    NewsletterDraftOptionsAbility::class,
    CreateNewsletterDraftAbility::class,
    GetNewsletterDraftAbility::class,
    UpdateNewsletterDraftAbility::class,
    SendNewsletterDraftTestAbility::class,
  ];

  /** @var WPFunctions */
  private $wp;

  /** @var Ability[] */
  private $abilities;

  /** @var ContainerWrapper */
  private $container;

  /** @var AbilityUsageTracker */
  private $usageTracker;

  public function __construct(
    WPFunctions $wp,
    SendingStatusAbility $sendingStatusAbility,
    UnsubscribeTrendAbility $unsubscribeTrendAbility,
    RecentNewslettersAbility $recentNewslettersAbility,
    ListAutomationsAbility $listAutomationsAbility,
    ContainerWrapper $container,
    AbilityUsageTracker $usageTracker
  ) {
    $this->wp = $wp;
    $this->abilities = [
      $sendingStatusAbility,
      $unsubscribeTrendAbility,
      $recentNewslettersAbility,
      $listAutomationsAbility,
    ];
    $this->container = $container;
    $this->usageTracker = $usageTracker;
  }

  public function init(): void {
    $this->wp->addAction('wp_abilities_api_categories_init', [$this, 'registerCategory']);
    $this->wp->addAction('wp_abilities_api_init', [$this, 'registerAbilities']);
    $this->usageTracker->init();
  }

  public function registerCategory(): void {
    $this->wp->registerAbilityCategory(self::CATEGORY, [
      'label' => __('MailPoet', 'mailpoet'),
      'description' => __('MailPoet email marketing: sending health, subscriber limits, email statistics, automations and newsletter drafts.', 'mailpoet'),
    ]);
  }

  public function registerAbilities(): void {
    $abilities = $this->abilities;
    foreach (self::DRAFT_ABILITIES as $class) {
      $abilities[] = $this->container->get($class);
    }
    foreach ($abilities as $ability) {
      $args = $ability->getRegistrationArgs();
      $args['execute_callback'] = $this->usageTracker->wrapExecuteCallback($ability->getName(), $args['execute_callback']);
      $this->wp->registerAbility(
        $ability->getName(),
        array_merge($args, ['category' => self::CATEGORY])
      );
    }
  }

  public static function getReadOnlyMeta(): array {
    return self::getMeta(true, false, true);
  }

  public static function getWriteMeta(bool $destructive = false): array {
    return self::getMeta(false, $destructive, false);
  }

  private static function getMeta(bool $readonly, bool $destructive, bool $idempotent): array {
    return [
      'show_in_rest' => true,
      'mcp' => [
        'public' => true,
        'type' => 'tool',
      ],
      'annotations' => [
        'readonly' => $readonly,
        'destructive' => $destructive,
        'idempotent' => $idempotent,
      ],
    ];
  }
}
