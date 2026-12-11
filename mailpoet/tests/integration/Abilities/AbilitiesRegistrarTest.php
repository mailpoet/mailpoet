<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\AbilitiesRegistrar;
use MailPoet\Entities\FeatureFlagEntity;

require_once __DIR__ . '/AbilitiesTestHelper.php';

class AbilitiesRegistrarTest extends \MailPoetTest {
  private const CONTRACT_FILE = __DIR__ . '/abilities-contract.json';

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
      'mailpoet/get-newsletter-draft-options',
      'mailpoet/create-newsletter-draft',
      'mailpoet/get-newsletter-draft',
      'mailpoet/update-newsletter-draft',
      'mailpoet/send-newsletter-draft-test',
    ]);
    // The contract test covers the abilities in this list, so none may be registered without it.
    $registered = array_map(function (\WP_Ability $ability): string {
      return $ability->get_name();
    }, array_filter(wp_get_abilities(), function (\WP_Ability $ability): bool {
      return $ability->get_category() === AbilitiesRegistrar::CATEGORY;
    }));
    $this->assertEqualsCanonicalizing(AbilitiesRegistrar::ABILITY_NAMES, array_values($registered));
    foreach (AbilitiesRegistrar::ABILITY_NAMES as $name) {
      $ability = wp_get_ability($name);
      $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
      verify($ability->get_category())->equals('mailpoet');
    }
  }

  public function testItIgnoresTheRemovedFeatureFlag(): void {
    // Sites that tried the draft abilities have the flag stored, possibly turned off.
    $flag = new FeatureFlagEntity('mcp_write_abilities', false);
    $this->entityManager->persist($flag);
    $this->entityManager->flush();
    AbilitiesTestHelper::resetFeatureCache();

    AbilitiesTestHelper::register($this->registrar);

    foreach (AbilitiesRegistrar::ABILITY_NAMES as $name) {
      verify(wp_has_ability($name))->true();
    }
  }

  /**
   * Names, input and output schemas and annotations are a public contract: agents and MCP clients
   * rely on them, and the WordPress.com list of reviewed abilities refuses an ability whose input
   * schema or annotations change. When this fails, the change needs a BC review. Make it additive
   * (a new optional input, a new output field, a new ability) and update abilities-contract.json
   * in the same PR.
   */
  public function testTheContractDoesNotChange(): void {
    AbilitiesTestHelper::register($this->registrar);

    $contract = [];
    foreach (AbilitiesRegistrar::ABILITY_NAMES as $name) {
      $ability = wp_get_ability($name);
      $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
      $meta = $ability->get_meta();
      $contract[$name] = [
        'input_schema' => $ability->get_input_schema(),
        'output_schema' => $ability->get_output_schema(),
        'annotations' => $meta['annotations'],
        'mcp' => $meta['mcp'],
        'show_in_rest' => $meta['show_in_rest'],
      ];
    }

    // Compared as the JSON clients get, so true and 1 or 12 and "12" count as different.
    $actual = json_decode((string)json_encode($contract), true);
    $expected = json_decode((string)file_get_contents(self::CONTRACT_FILE), true);
    $this->assertSame($expected, $actual);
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
