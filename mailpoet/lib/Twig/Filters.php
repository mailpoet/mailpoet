<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Twig;

use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Twig\Extension\AbstractExtension;
use MailPoetVendor\Twig\TwigFilter;

class Filters extends AbstractExtension {
  public function getName() {
    return 'filters';
  }

  public function getFilters() {
    return [
      new TwigFilter(
        'intval',
        'intval'
      ),
      new TwigFilter(
        'replaceLinkTags',
        'MailPoet\Util\Helpers::replaceLinkTags'
      ),
      new TwigFilter(
        'encodeSquareBrackets',
        'MailPoet\Util\Helpers::encodeSquareBrackets',
        ['pre_escape' => 'html', 'is_safe' => ['html']]
      ),
      new TwigFilter(
        'wpKses',
        [$this, 'wpKses'],
        ['is_safe' => ['html']]
      ),
      new TwigFilter(
        'wp_json_encode',
        [$this, 'wpJsonEncode'],
        ['is_safe' => ['js']]
      ),
    ];
  }

  public function wpKses($content, $allowedHtml) {
    $wp = WPFunctions::get();
    return $wp->wpKses($content, $allowedHtml);
  }

  public function wpJsonEncode($data) {
    $wp = WPFunctions::get();
    return $wp->wpJsonEncode($data);
  }
}
