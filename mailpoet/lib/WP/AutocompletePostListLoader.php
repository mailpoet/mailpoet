<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\WP;

use MailPoet\WooCommerce\Helper as WooCommerceHelper;

/**
 * Class AutocompletePostListLoader is used to load data for the frontend autocomplete
 */
class AutocompletePostListLoader {
  /** @var Functions */
  private $wp;

  /** @var WooCommerceHelper */
  private $wooCommerceHelper;

  public function __construct(
    Functions $wp,
    WooCommerceHelper $wooCommerceHelper
  ) {
    $this->wp = $wp;
    $this->wooCommerceHelper = $wooCommerceHelper;
  }

  public function getProducts() {
    global $wpdb;

    $products = $wpdb->get_results($wpdb->prepare(
      "SELECT `ID`, `post_title` FROM {$wpdb->posts} WHERE `post_type` = %s ORDER BY `post_title` ASC;",
      'product'
    ));
    return $this->formatPosts($products);
  }

  public function getVariableProducts() {
    global $wpdb;

    $products = $wpdb->get_results($wpdb->prepare(
      "SELECT DISTINCT p.ID, p.post_title
        FROM {$wpdb->posts} p
        INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
        INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s
        INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug IN (%s, %s)
        WHERE p.post_type = %s
        ORDER BY p.post_title ASC;",
      'product_type',
      'variable',
      'variable-subscription',
      'product'
    ));
    return $this->formatPosts($products);
  }

  public function getMembershipPlans() {
    global $wpdb;
    $products = $wpdb->get_results($wpdb->prepare(
      "SELECT `ID`, `post_title` FROM {$wpdb->posts} WHERE `post_type` = %s AND `post_status` = 'publish' ORDER BY `post_title` ASC;",
      'wc_membership_plan'
    ));
    return $this->formatPosts($products);
  }

  /**
   * Subscription products, and the variations of variable subscription products,
   * so a variation can be picked on its own.
   */
  public function getSubscriptionProducts() {
    global $wpdb;
    $products = $wpdb->get_results($wpdb->prepare(
      "SELECT p.ID, p.post_title, p.post_type FROM {$wpdb->posts} AS p
        INNER JOIN {$wpdb->term_relationships} AS trel ON trel.object_id = p.ID
        INNER JOIN {$wpdb->term_taxonomy} AS ttax ON ttax.term_taxonomy_id = trel.term_taxonomy_id
        INNER JOIN {$wpdb->terms} AS t ON ttax.term_id = t.term_id AND t.slug IN ('subscription', 'variable-subscription')
        WHERE p.post_type = %s
      UNION ALL
      SELECT v.ID, v.post_title, v.post_type FROM {$wpdb->posts} AS v
        INNER JOIN {$wpdb->term_relationships} AS trel ON trel.object_id = v.post_parent
        INNER JOIN {$wpdb->term_taxonomy} AS ttax ON ttax.term_taxonomy_id = trel.term_taxonomy_id
        INNER JOIN {$wpdb->terms} AS t ON ttax.term_id = t.term_id AND t.slug = 'variable-subscription'
        WHERE v.post_type = %s AND v.post_status IN ('publish', 'private')
      ORDER BY post_title ASC;",
      'product',
      'product_variation'
    ), ARRAY_A);
    $result = [];
    foreach ((array)$products as $product) {
      $label = $product['post_type'] === 'product_variation' ? $this->getVariationLabel((int)$product['ID']) : null;
      $result[] = [
        'id' => (string)$product['ID'],
        'name' => $label ?? $product['post_title'],
      ];
    }
    return $result;
  }

  /**
   * WooCommerce leaves the attributes out of a variation's title when it has three or more,
   * so the label is built from the parent's name and the variation's attributes.
   */
  private function getVariationLabel(int $variationId): ?string {
    $variation = $this->wooCommerceHelper->wcGetProduct($variationId);
    if (!$variation instanceof \WC_Product_Variation) {
      return null;
    }
    $parent = $this->wooCommerceHelper->wcGetProduct($variation->get_parent_id());
    $attributes = $this->wooCommerceHelper->wcGetFormattedVariation($variation, true);
    if (!$parent instanceof \WC_Product || $attributes === '') {
      return null;
    }
    return sprintf('%s — %s', $parent->get_name(), $attributes);
  }

  public function getWooCommerceCategories() {
    return $this->formatTerms($this->wp->getCategories(['taxonomy' => 'product_cat', 'orderby' => 'name']));
  }

  public function getPosts() {
    global $wpdb;
    $optionList = $wpdb->get_results('SELECT ID, post_title FROM ' . $wpdb->posts . " WHERE post_type='post' ORDER BY `post_title` ASC;");
    return $this->formatPosts($optionList);
  }

  public function getPages() {
    global $wpdb;
    $optionList = $wpdb->get_results('SELECT ID, post_title FROM ' . $wpdb->posts . " WHERE post_type='page' ORDER BY `post_title` ASC;");
    return $this->formatPosts($optionList);
  }

  public function getWooCommerceTags() {
    return $this->formatTerms($this->wp->getTerms('product_tag'));
  }

  public function getCategories() {
    return $this->formatTerms($this->wp->getCategories());
  }

  public function getTags() {
    return $this->formatTerms($this->wp->getTags());
  }

  private function formatPosts($posts) {
    if (empty($posts)) return [];
    $result = [];
    foreach ($posts as $post) {
      $result[] = [
        'id' => (string)$post->ID,
        'name' => $post->post_title,// phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      ];
    }
    return $result;
  }

  private function formatTerms($terms) {
    if (empty($terms)) return [];
    if (!is_array($terms)) return []; // there can be instance of WP_Error instead of list of terms if woo commerce is not active
    $result = [];
    foreach ($terms as $term) {
      if (!$term instanceof \WP_Term) {
        continue;
      }
      $result[] = [
        'id' => (string)$term->term_id, // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
        'name' => $term->name,
      ];
    }
    return $result;
  }
}
