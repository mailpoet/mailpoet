<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\AbilitiesRegistrar;
use MailPoet\Automation\Engine\Data\Automation;
use MailPoet\Automation\Engine\Data\AutomationRun;
use MailPoet\Automation\Engine\Data\Step;
use MailPoet\Automation\Engine\Storage\AutomationStorage;
use MailPoet\Test\DataFactories\Automation as AutomationFactory;
use MailPoet\Test\DataFactories\AutomationRun as AutomationRunFactory;

require_once __DIR__ . '/AbilitiesTestHelper.php';

class ListAutomationsAbilityTest extends \MailPoetTest {
  private const ABILITY = 'mailpoet/list-automations';

  /** @var Automation */
  private $welcome;

  /** @var Automation */
  private $draft;

  /** @var Automation */
  private $unknownTrigger;

  public function _before(): void {
    (new AutomationFactory())
      ->withName('Old promo')
      ->withSomeoneSubscribesTrigger()
      ->withStatus(Automation::STATUS_TRASH)
      ->create();
    $this->welcome = (new AutomationFactory())
      ->withName('Welcome new subscribers')
      ->withSomeoneSubscribesTrigger()
      ->withDelayAction()
      ->withStatusActive()
      ->create();
    $this->draft = (new AutomationFactory())
      ->withName('Draft follow-up')
      ->create();
    $this->unknownTrigger = (new AutomationFactory())
      ->withName('Order follow-up')
      ->withStep(new Step('trigger', Step::TYPE_TRIGGER, 'unknown:trigger', [], []))
      ->withStatus(Automation::STATUS_DEACTIVATING)
      ->create();

    foreach ([AutomationRun::STATUS_RUNNING, AutomationRun::STATUS_RUNNING, AutomationRun::STATUS_COMPLETE] as $status) {
      (new AutomationRunFactory())->withAutomation($this->welcome)->withStatus($status)->create();
    }

    AbilitiesTestHelper::register($this->diContainer->get(AbilitiesRegistrar::class));
    wp_set_current_user((int)$this->tester->createWordPressUser('list-automations-editor@example.com', 'editor'));
  }

  public function _after(): void {
    AbilitiesTestHelper::unregister();
    parent::_after();
  }

  public function testItListsAutomationsNewestFirstWithoutTrashedOnes(): void {
    $result = $this->getAbility()->execute();

    verify($result)->equals([
      'automations' => [
        [
          'id' => $this->unknownTrigger->getId(),
          'name' => 'Order follow-up',
          'status' => Automation::STATUS_DEACTIVATING,
          'triggers' => [['key' => 'unknown:trigger', 'name' => null]],
          'entered' => 0,
          'in_progress' => 0,
          'exited' => 0,
        ],
        [
          'id' => $this->draft->getId(),
          'name' => 'Draft follow-up',
          'status' => Automation::STATUS_DRAFT,
          'triggers' => [],
          'entered' => 0,
          'in_progress' => 0,
          'exited' => 0,
        ],
        [
          'id' => $this->welcome->getId(),
          'name' => 'Welcome new subscribers',
          'status' => Automation::STATUS_ACTIVE,
          'triggers' => [['key' => 'mailpoet:someone-subscribes', 'name' => 'Someone subscribes']],
          'entered' => 3,
          'in_progress' => 2,
          'exited' => 1,
        ],
      ],
      'total' => 3,
    ]);
  }

  public function testItLimitsTheListButReportsTheTotal(): void {
    $result = $this->getAbility()->execute(['limit' => 1]);

    $this->assertIsArray($result);
    $this->assertIsArray($result['automations']);
    verify(array_column($result['automations'], 'name'))->equals(['Order follow-up']);
    verify($result['total'])->equals(3);
  }

  public function testItReturnsAnEmptyListWithoutAutomations(): void {
    $this->diContainer->get(AutomationStorage::class)->truncate();
    $queries = [];
    add_filter('query', function (string $query) use (&$queries): string {
      $queries[] = $query;
      return $query;
    });

    $result = $this->getAbility()->execute();

    verify($result)->equals(['automations' => [], 'total' => 0]);
    // No automation IDs to count runs for, so no runs query with an empty IN ().
    verify(implode("\n", $queries))->stringNotContainsString('mailpoet_automation_runs');
  }

  public function testItRejectsLimitsAboveFifty(): void {
    $result = $this->getAbility()->execute(['limit' => 51]);

    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('ability_invalid_input');
  }

  public function testItDeniesUsersWhoCannotManageAutomations(): void {
    wp_set_current_user((int)$this->tester->createWordPressUser('list-automations-subscriber@example.com', 'subscriber'));

    $result = $this->getAbility()->execute();

    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('ability_invalid_permissions');
  }

  private function getAbility(): \WP_Ability {
    $ability = wp_get_ability(self::ABILITY);
    $this->assertInstanceOf(\WP_Ability::class, $ability);
    return $ability;
  }
}
