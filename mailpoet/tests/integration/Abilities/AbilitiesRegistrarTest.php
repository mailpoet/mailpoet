<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\AbilitiesRegistrar;

require_once __DIR__ . '/AbilitiesTestHelper.php';

class AbilitiesRegistrarTest extends \MailPoetTest {
  /** @var AbilitiesRegistrar */
  private $registrar;

  public function _before(): void {
    $this->registrar = $this->diContainer->get(AbilitiesRegistrar::class);
  }

  public function _after(): void {
    AbilitiesTestHelper::unregister();
    parent::_after();
  }

  public function testItRegistersAllAbilitiesInMailPoetCategory(): void {
    AbilitiesTestHelper::register($this->registrar);

    verify(wp_has_ability_category('mailpoet'))->true();
    verify(AbilitiesRegistrar::ABILITY_NAMES)->equals([
      'mailpoet/get-sending-status',
      'mailpoet/get-unsubscribe-trend',
      'mailpoet/list-recent-newsletters',
      'mailpoet/list-automations',
      'mailpoet/get-newsletter-draft-options',
      'mailpoet/create-newsletter-draft',
      'mailpoet/get-newsletter-draft',
      'mailpoet/update-newsletter-draft',
      'mailpoet/send-newsletter-draft-test',
    ]);
    // Every ability in the category is listed, so the annotation test below covers it.
    $registered = array_map(function (\WP_Ability $ability): string {
      return $ability->get_name();
    }, array_filter(wp_get_abilities(), function (\WP_Ability $ability): bool {
      return $ability->get_category() === AbilitiesRegistrar::CATEGORY;
    }));
    $this->assertEqualsCanonicalizing(AbilitiesRegistrar::ABILITY_NAMES, array_values($registered));
    foreach (AbilitiesRegistrar::ABILITY_NAMES as $name) {
      $ability = wp_get_ability($name);
      $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
      $meta = $ability->get_meta();
      verify($ability->get_category())->equals('mailpoet');
      $this->assertSame(true, $meta['show_in_rest'], $name);
      $this->assertSame(['public' => true, 'type' => 'tool'], $meta['mcp'], $name);
    }
  }

  /**
   * Clients read the annotations to decide whether to ask the user first and whether to retry,
   * and the WordPress.com list of reviewed abilities refuses an ability whose annotations change.
   */
  public function testItMarksEachAbilityByWhatACallChanges(): void {
    AbilitiesTestHelper::register($this->registrar);

    $readOnly = ['readonly' => true, 'destructive' => false, 'idempotent' => true];
    $expected = [
      'mailpoet/get-sending-status' => $readOnly,
      'mailpoet/get-unsubscribe-trend' => $readOnly,
      'mailpoet/list-recent-newsletters' => $readOnly,
      'mailpoet/list-automations' => $readOnly,
      'mailpoet/get-newsletter-draft-options' => $readOnly,
      'mailpoet/create-newsletter-draft' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
      'mailpoet/get-newsletter-draft' => $readOnly,
      // It replaces all blocks of the draft.
      'mailpoet/update-newsletter-draft' => ['readonly' => false, 'destructive' => true, 'idempotent' => false],
      'mailpoet/send-newsletter-draft-test' => ['readonly' => false, 'destructive' => false, 'idempotent' => false],
    ];
    $this->assertSame(AbilitiesRegistrar::ABILITY_NAMES, array_keys($expected));
    foreach ($expected as $name => $annotations) {
      $ability = wp_get_ability($name);
      $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
      $this->assertSame($annotations, $ability->get_meta()['annotations'], $name);
    }
  }

  public function testItKeepsDescriptionsShort(): void {
    AbilitiesTestHelper::register($this->registrar);

    // MCP clients load every description into the model's context on each request.
    foreach (AbilitiesRegistrar::ABILITY_NAMES as $name) {
      $ability = wp_get_ability($name);
      $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
      $this->assertLessThanOrEqual(500, strlen($ability->get_description()), $name);
    }
  }
}
