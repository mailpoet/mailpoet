<?php declare(strict_types = 1);

namespace MailPoet\PHPStan\Extensions\WordPressCallsExtension;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Plugin code calls WordPress through MailPoet\WP\Functions, so the calls can be mocked in tests.
 *
 * @implements Rule<FuncCall>
 */
class DirectWordPressCallRule implements Rule {
  private const ALLOWED_FUNCTIONS = [
    // Translation: the .pot file is built from these names
    '__', '_e', '_x', '_ex', '_n', '_nx', '_n_noop', '_nx_noop',
    'esc_html__', 'esc_html_e', 'esc_html_x', 'esc_attr__', 'esc_attr_e', 'esc_attr_x',
    // Escaping and sanitizing: phpcs WordPress.Security sniffs only recognize these names
    'esc_attr', 'esc_html', 'esc_js', 'esc_sql', 'esc_textarea', 'esc_url', 'esc_url_raw',
    'absint', 'sanitize_email', 'sanitize_key', 'sanitize_text_field', 'sanitize_textarea_field',
    'wp_check_invalid_utf8', 'wp_kses', 'wp_kses_post', 'wp_strip_all_tags', 'wp_unslash',
  ];

  private const WORDPRESS_STUBS = __DIR__ . '/../../vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';

  private ReflectionProvider $reflectionProvider;

  /** @var array<string, true>|null */
  private ?array $wordPressFunctions = null;

  public function __construct(
    ReflectionProvider $reflectionProvider
  ) {
    $this->reflectionProvider = $reflectionProvider;
  }

  public function getNodeType(): string {
    return FuncCall::class;
  }

  public function processNode(Node $node, Scope $scope): array {
    if (!$node->name instanceof Name || !$this->isPluginCode($scope->getFile())) {
      return [];
    }
    if (!$this->reflectionProvider->hasFunction($node->name, $scope)) {
      return [];
    }
    // The name decides, not the file: the unit test bootstrap defines fallbacks of some WordPress functions
    $name = strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName());
    if (in_array($name, self::ALLOWED_FUNCTIONS, true) || !isset($this->getWordPressFunctions()[$name])) {
      return [];
    }
    return [
      RuleErrorBuilder::message(sprintf('Call %s() through MailPoet\WP\Functions, not directly.', $name))
        ->identifier('mailpoet.directWordPressCall')
        ->build(),
    ];
  }

  /**
   * @return array<string, true>
   */
  private function getWordPressFunctions(): array {
    if ($this->wordPressFunctions === null) {
      $stubs = (string)file_get_contents(self::WORDPRESS_STUBS);
      // Functions are indented by four spaces inside "namespace {"; class methods by eight, so they don't match
      preg_match_all('/^ {4}function\s+&?\s*(\w+)\s*\(/m', $stubs, $matches);
      $this->wordPressFunctions = array_fill_keys(array_map('strtolower', $matches[1]), true);
    }
    return $this->wordPressFunctions;
  }

  private function isPluginCode(string $file): bool {
    $file = str_replace('\\', '/', $file);
    if (strpos($file, '/mailpoet/lib/') === false) {
      return false;
    }
    // The wrappers themselves
    foreach (['/lib/WP/Functions.php', '/lib/Automation/Engine/WordPress.php'] as $wrapper) {
      if (substr($file, -strlen($wrapper)) === $wrapper) {
        return false;
      }
    }
    return true;
  }
}
