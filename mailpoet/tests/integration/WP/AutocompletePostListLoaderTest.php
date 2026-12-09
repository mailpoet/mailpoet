<?php declare(strict_types = 1);

namespace MailPoet\WP;

/**
 * @group woo
 */
class AutocompletePostListLoaderTest extends \MailPoetTest {
  /** @var AutocompletePostListLoader */
  private $loader;

  /** @var int[] */
  private $productIds = [];

  /** @var int */
  private $subscriptionId;

  /** @var int */
  private $annualId;

  /** @var int */
  private $anyPlanId;

  public function _before(): void {
    parent::_before();
    $this->loader = $this->diContainer->get(AutocompletePostListLoader::class);

    $subscription = new \WC_Product_Variable_Subscription();
    $subscription->set_name('Membership');
    $plan = new \WC_Product_Attribute();
    $plan->set_name('Plan');
    $plan->set_options(['Annual', 'Monthly']);
    $plan->set_variation(true);
    $subscription->set_attributes([$plan]);
    $this->subscriptionId = $subscription->save();
    $annual = new \WC_Product_Subscription_Variation();
    $annual->set_parent_id($this->subscriptionId);
    $annual->set_attributes(['plan' => 'Annual']);
    $annual->set_status('private');
    $this->annualId = $annual->save();
    // A variation with every attribute set to "Any" has an empty attribute summary.
    $anyPlan = new \WC_Product_Subscription_Variation();
    $anyPlan->set_parent_id($this->subscriptionId);
    $this->anyPlanId = $anyPlan->save();

    $variable = new \WC_Product_Variable();
    $variable->set_name('T-shirt');
    $variableId = $variable->save();
    $shirt = new \WC_Product_Variation();
    $shirt->set_parent_id($variableId);
    $shirt->set_attributes(['size' => 'L']);

    $this->productIds = [$this->subscriptionId, $this->annualId, $variableId, $shirt->save(), $this->anyPlanId];
  }

  public function testVariableProductsIncludeVariableSubscriptions(): void {
    $ids = array_intersect(array_column($this->loader->getVariableProducts(), 'id'), $this->getCreatedIds());
    $this->assertEqualsCanonicalizing([(string)$this->subscriptionId, (string)$this->productIds[2]], $ids);
  }

  public function testSubscriptionProductsIncludeTheirVariations(): void {
    $this->assertSame([
      ['id' => (string)$this->subscriptionId, 'name' => 'Membership'],
      ['id' => (string)$this->anyPlanId, 'name' => "Membership — #{$this->anyPlanId}"],
      ['id' => (string)$this->annualId, 'name' => 'Membership — Plan: Annual'],
    ], array_values(array_filter($this->loader->getSubscriptionProducts(), function (array $product): bool {
      return in_array($product['id'], $this->getCreatedIds(), true);
    })));
  }

  /** @return string[] */
  private function getCreatedIds(): array {
    return array_map('strval', $this->productIds);
  }

  public function _after(): void {
    parent::_after();
    foreach ($this->productIds as $id) {
      wp_delete_post($id, true);
    }
  }
}
