<?php declare(strict_types = 1);

namespace MailPoet\PHPStan\Extensions\PluginInstallsExtension;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Free MailPoet must not install, activate, update or copy other plugins, Premium included.
 * WordPress.org guideline 8: https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/#8-plugins-may-not-send-executable-code-via-third-party-systems
 *
 * @implements Rule<CallLike>
 */
class PluginInstallRule implements Rule {
  private const FORBIDDEN_FUNCTIONS = [
    'activate_plugin', 'activate_plugins', 'copy_dir', 'move_dir', 'unzip_file', 'symlink', 'link',
  ];

  // WP_Upgrader and its subclasses install and update code; Language_Pack_Upgrader only installs MailPoet's translations
  private const ALLOWED_UPGRADERS = ['language_pack_upgrader'];

  private const FORBIDDEN_UPDATERS = ['wp_upgrader', 'wp_automatic_updater'];

  private const HOOK_FUNCTIONS = ['add_filter', 'add_action', 'addfilter', 'addaction'];

  // Hooks that add plugins to WordPress's update list, answer plugin information requests or change downloads
  private const FORBIDDEN_HOOKS = [
    'pre_set_site_transient_update_plugins', 'site_transient_update_plugins', 'pre_site_transient_update_plugins',
    'transient_update_plugins', 'plugins_api', 'plugins_api_result', 'upgrader_pre_download',
    'upgrader_package_options', 'auto_update_plugin',
  ];

  // Core's update_plugins_{hostname} filter
  private const FORBIDDEN_HOOK_PREFIX = 'update_plugins_';

  private const OPTION_FUNCTIONS = [
    'add_option', 'update_option', 'add_site_option', 'update_site_option', 'set_transient', 'set_site_transient',
    'addoption', 'updateoption', 'addsiteoption', 'updatesiteoption', 'settransient', 'setsitetransient',
  ];

  private const FORBIDDEN_OPTIONS = ['active_plugins', 'active_sitewide_plugins', 'update_plugins'];

  // PHP, WP_Filesystem and ZipArchive calls that write files, with the position of their destination argument.
  // Only a destination that names WP_PLUGIN_DIR in the call itself is caught, not one stored in a variable first.
  private const FILE_WRITE_FUNCTIONS = [
    'copy' => 1, 'rename' => 1, 'move' => 1, 'file_put_contents' => 0, 'put_contents' => 0,
    'mkdir' => 0, 'wp_mkdir_p' => 0, 'touch' => 0, 'extractto' => 0,
  ];

  private const PLUGIN_DIR_CONSTANTS = ['WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR'];

  // Free MailPoet still serves Premium updates until the release of 26 Jan 2027 (STOMAIL-8846).
  // Remove these entries in the PR that removes that code.
  private const ALLOWED_HOOKS = [
    '/lib/Config/Updater.php' => ['pre_set_site_transient_update_plugins'],
    '/lib/Config/Installer.php' => ['plugins_api'],
    // Adds only translation packs (free's and Premium's) to the update list, no plugin entries
    '/lib/Config/TranslationUpdater.php' => ['pre_set_site_transient_update_plugins'],
  ];

  private ReflectionProvider $reflectionProvider;

  public function __construct(
    ReflectionProvider $reflectionProvider
  ) {
    $this->reflectionProvider = $reflectionProvider;
  }

  public function getNodeType(): string {
    return CallLike::class;
  }

  public function processNode(Node $node, Scope $scope): array {
    $file = str_replace('\\', '/', $scope->getFile());
    if (strpos($file, '/mailpoet/lib/') === false) {
      return [];
    }
    $message = $node instanceof New_
      ? $this->checkNew($node, $scope)
      : $this->checkCall($node, $scope, $file);
    if ($message === null) {
      return [];
    }
    return [
      RuleErrorBuilder::message($message . ' Free MailPoet must not install, activate, update or copy other plugins (WordPress.org guideline 8, see AGENTS.md).')
        ->identifier('mailpoet.pluginInstall')
        ->build(),
    ];
  }

  private function checkNew(New_ $node, Scope $scope): ?string {
    if (!$node->class instanceof Name) {
      return null;
    }
    $class = $scope->resolveName($node->class);
    if (!$this->reflectionProvider->hasClass($class)) {
      return null;
    }
    $reflection = $this->reflectionProvider->getClass($class);
    $name = strtolower($reflection->getName());
    if (in_array($name, self::ALLOWED_UPGRADERS, true)) {
      return null;
    }
    foreach (self::FORBIDDEN_UPDATERS as $forbidden) {
      if ($name === $forbidden || $reflection->isSubclassOf($forbidden)) {
        return sprintf('Don’t create %s.', $reflection->getName());
      }
    }
    return null;
  }

  private function checkCall(CallLike $node, Scope $scope, string $file): ?string {
    $name = $this->getCallName($node, $scope);
    if ($name === null) {
      return null;
    }
    $args = $node->getArgs();
    if ($node instanceof FuncCall && in_array($name, self::FORBIDDEN_FUNCTIONS, true)) {
      return sprintf('Don’t call %s().', $name);
    }
    if (in_array($name, self::HOOK_FUNCTIONS, true)) {
      foreach ($this->getConstantStrings($args[0] ?? null, $scope) as $hook) {
        if ($this->isForbiddenHook($hook) && !in_array($hook, $this->getAllowedHooks($file), true)) {
          return sprintf('Don’t hook into %s.', $hook);
        }
      }
    }
    if (in_array($name, self::OPTION_FUNCTIONS, true)) {
      foreach ($this->getConstantStrings($args[0] ?? null, $scope) as $option) {
        if (in_array($option, self::FORBIDDEN_OPTIONS, true)) {
          return sprintf('Don’t write the %s option.', $option);
        }
      }
    }
    $destination = $args[self::FILE_WRITE_FUNCTIONS[$name] ?? -1] ?? null;
    if ($destination !== null && $this->usesPluginDir($destination)) {
      return 'Don’t write files into the plugins folder.';
    }
    return null;
  }

  private function getCallName(CallLike $node, Scope $scope): ?string {
    if ($node instanceof FuncCall) {
      if (!$node->name instanceof Name) {
        return null;
      }
      // Resolve namespaced fallback, so `copy()` in a namespace is still PHP's copy()
      return $this->reflectionProvider->hasFunction($node->name, $scope)
        ? strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName())
        : $node->name->toLowerString();
    }
    if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
      return $node->name instanceof Identifier ? $node->name->toLowerString() : null;
    }
    return null;
  }

  /**
   * @return string[]
   */
  private function getConstantStrings(?Arg $arg, Scope $scope): array {
    if ($arg === null) {
      return [];
    }
    return array_map(
      function ($type): string {
        return $type->getValue();
      },
      $scope->getType($arg->value)->getConstantStrings()
    );
  }

  private function isForbiddenHook(string $hook): bool {
    return in_array($hook, self::FORBIDDEN_HOOKS, true) || strpos($hook, self::FORBIDDEN_HOOK_PREFIX) === 0;
  }

  /**
   * @return string[]
   */
  private function getAllowedHooks(string $file): array {
    foreach (self::ALLOWED_HOOKS as $path => $hooks) {
      if (substr($file, -strlen($path)) === $path) {
        return $hooks;
      }
    }
    return [];
  }

  private function usesPluginDir(Arg $arg): bool {
    $found = (new NodeFinder())->findFirst($arg->value, function (Node $node): bool {
      return $node instanceof ConstFetch && in_array($node->name->toString(), self::PLUGIN_DIR_CONSTANTS, true);
    });
    return $found !== null;
  }
}
