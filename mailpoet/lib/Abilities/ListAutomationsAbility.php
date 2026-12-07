<?php declare(strict_types = 1);

namespace MailPoet\Abilities;

use MailPoet\Automation\Engine\Data\Automation;
use MailPoet\Automation\Engine\Data\Step;
use MailPoet\Automation\Engine\Registry;
use MailPoet\Automation\Engine\Storage\AutomationStatisticsStorage;
use MailPoet\Automation\Engine\Storage\AutomationStorage;
use MailPoet\Config\AccessControl;
use MailPoet\WP\Functions as WPFunctions;

if (!defined('ABSPATH')) exit;

class ListAutomationsAbility implements Ability {
  public const NAME = 'mailpoet/list-automations';

  private const DEFAULT_LIMIT = 20;
  private const MAX_LIMIT = 50;

  private const STATUSES = [
    Automation::STATUS_ACTIVE,
    Automation::STATUS_DEACTIVATING,
    Automation::STATUS_DRAFT,
  ];

  /** @var AutomationStorage */
  private $automationStorage;

  /** @var AutomationStatisticsStorage */
  private $statisticsStorage;

  /** @var Registry */
  private $registry;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    AutomationStorage $automationStorage,
    AutomationStatisticsStorage $statisticsStorage,
    Registry $registry,
    WPFunctions $wp
  ) {
    $this->automationStorage = $automationStorage;
    $this->statisticsStorage = $statisticsStorage;
    $this->registry = $registry;
    $this->wp = $wp;
  }

  public function getName(): string {
    return self::NAME;
  }

  public function getRegistrationArgs(): array {
    return [
      'label' => __('List MailPoet automations', 'mailpoet'),
      'description' => __('MailPoet automations that are not in the trash, newest first, with their status, triggers and in_progress. Status draft is shown as Inactive in MailPoet; deactivating takes no new subscribers but lets those in it finish. in_progress is the Processing number of the automation listing: subscribers going through the automation now, counted once per run. A trigger name is null when its plugin is inactive. Contains no steps, email content or subscriber data.', 'mailpoet'),
      'input_schema' => [
        'type' => 'object',
        'properties' => [
          'limit' => [
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => self::MAX_LIMIT,
            'default' => self::DEFAULT_LIMIT,
            'description' => __('How many automations to return.', 'mailpoet'),
          ],
        ],
        'additionalProperties' => false,
        'default' => ['limit' => self::DEFAULT_LIMIT],
      ],
      'output_schema' => $this->getOutputSchema(),
      'execute_callback' => [$this, 'execute'],
      'permission_callback' => [$this, 'hasPermission'],
      'meta' => AbilitiesRegistrar::getReadOnlyMeta(),
    ];
  }

  public function hasPermission(): bool {
    return $this->wp->currentUserCan(AccessControl::PERMISSION_MANAGE_AUTOMATIONS);
  }

  /** @param array|null $input */
  public function execute($input = null): array {
    $limit = (int)($input['limit'] ?? self::DEFAULT_LIMIT);
    $automations = $this->automationStorage->getAutomations(self::STATUSES, 'id', 'DESC', 1, $limit);
    $inProgress = $this->statisticsStorage->getInProgressCounts(
      array_map(function (Automation $automation): int {
        return $automation->getId();
      }, $automations)
    );

    return [
      'automations' => array_map(function (Automation $automation) use ($inProgress): array {
        return [
          'id' => $automation->getId(),
          'name' => $automation->getName(),
          'status' => $automation->getStatus(),
          'triggers' => array_values(array_map(function (Step $step): array {
            $trigger = $this->registry->getTrigger($step->getKey());
            return [
              'key' => $step->getKey(),
              'name' => $trigger ? $trigger->getName() : null,
            ];
          }, $automation->getTriggers())),
          'in_progress' => $inProgress[$automation->getId()] ?? 0,
        ];
      }, $automations),
      'total' => $this->automationStorage->getAutomationCount(self::STATUSES),
    ];
  }

  private function getOutputSchema(): array {
    return [
      'type' => 'object',
      'properties' => [
        'automations' => [
          'type' => 'array',
          'items' => [
            'type' => 'object',
            'properties' => [
              'id' => ['type' => 'integer'],
              'name' => ['type' => 'string'],
              'status' => [
                'type' => 'string',
                'enum' => self::STATUSES,
              ],
              'triggers' => [
                'type' => 'array',
                'items' => [
                  'type' => 'object',
                  'properties' => [
                    'key' => ['type' => 'string'],
                    'name' => ['type' => ['string', 'null']],
                  ],
                ],
              ],
              'in_progress' => ['type' => 'integer'],
            ],
          ],
        ],
        'total' => [
          'type' => 'integer',
          'description' => __('All automations that are not in the trash, also those left out by the limit.', 'mailpoet'),
        ],
      ],
    ];
  }
}
