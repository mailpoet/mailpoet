<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Newsletter\Editor;

use MailPoet\Newsletter\BlockPostQuery;
use MailPoet\Newsletter\NewsletterHtmlSanitizer;
use MailPoet\Newsletter\Shortcodes\ShortcodesDisabler;
use MailPoet\Util\pQuery\pQuery;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoet\WP\Functions as WPFunctions;

class PostContentManager {
  const WP_POST_CLASS = 'mailpoet_wp_post';

  private const MESSAGING_APP_PROTOCOLS = ['whatsapp', 'viber', 'tg'];

  public $maxExcerptLength = 60;

  /** @var WooCommerceHelper */
  private $woocommerceHelper;

  /** @var WPFunctions */
  private $wp;

  /** @var NewsletterHtmlSanitizer */
  private $htmlSanitizer;

  /** @var ShortcodesDisabler */
  private $shortcodesDisabler;

  public function __construct(
    ?WooCommerceHelper $woocommerceHelper = null,
    ?WPFunctions $wp = null
  ) {
    $this->wp = $wp ?: new WPFunctions;
    $this->maxExcerptLength = $this->wp->applyFilters('mailpoet_newsletter_post_excerpt_length', $this->maxExcerptLength);
    $this->woocommerceHelper = $woocommerceHelper ?: new WooCommerceHelper($this->wp);
    $this->htmlSanitizer = new NewsletterHtmlSanitizer($this->wp);
    $this->shortcodesDisabler = new ShortcodesDisabler();
  }

  /**
   * @param string $passwordProtected How the block handles posts that need a password, one of BlockPostQuery::PASSWORD_PROTECTED_*.
   */
  public function getContent($post, $displayType, $passwordProtected = BlockPostQuery::PASSWORD_PROTECTED_TITLE_ONLY) {
    if ($displayType === 'titleOnly') {
      return '';
    }

    /**
     * Filters whether the body or excerpt of a password-protected post is included in an email.
     *
     * It overrides the block's "Password-protected posts" setting in one direction only: it can include
     * the content the block hides (the default setting). It is not called when the block treats protected
     * posts like any other post, and it can't bring back posts the block leaves out.
     *
     * @param bool                 $show Whether to include the content. Default false.
     * @param \WP_Post|\WC_Product $post The post or WooCommerce product being rendered.
     * @return bool
     */
    if (
      $passwordProtected !== BlockPostQuery::PASSWORD_PROTECTED_FULL
      && $this->hasPassword($post)
      && !$this->wp->applyFilters('mailpoet_newsletter_show_password_protected_post_content', false, $post)
    ) {
      return '';
    }

    if ($this->woocommerceHelper->isWooCommerceActive()) {
      if ($this->isWcProduct($post)) {
        return $this->getContentForProduct($post, $displayType);
      }
      if ($this->wp->getPostType($post) === 'product') {
        $product = $this->woocommerceHelper->wcGetProduct($post->ID);
        if ($product) {
          return $this->getContentForProduct($product, $displayType);
        }
      }
    }

    if ($displayType === 'excerpt') {
      if ($this->wp->hasExcerpt($post)) {
        // Don't use get_the_excerpt() for a post with a password: it returns a "protected post"
        // notice instead of the excerpt, unless the request carries the visitor's post password cookie.
        $excerpt = $this->hasPassword($post)
          ? $this->wp->applyFilters('get_the_excerpt', $post->post_excerpt, $post) // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          : $this->wp->getTheExcerpt($post);
        $content = self::stripShortCodes($excerpt);
        return $this->fixAnchorLinks($content, $post);
      }
      $content = self::stripShortCodes(
        $this->wp->applyFilters(
          'get_the_excerpt',
          $this->generateExcerpt($post->post_content), // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
          $post
        )
      );
      return $this->fixAnchorLinks($content, $post);
    }
    $content = self::stripShortCodes($post->post_content); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $this->fixAnchorLinks($content, $post);
  }

  public function filterContent($content, $displayType, $withPostClass = true) {
    $content = self::convertEmbeddedContent($content);

    // convert h4 h5 h6 to h3
    $content = preg_replace('/<([\/])?h[456](.*?)>/', '<$1h3$2>', $content);

    // convert currency signs
    $content = str_replace(
      ['$', '€', '£', '¥'],
      ['&#36;', '&euro;', '&pound;', '&#165;'],
      $content
    );

    // strip useless tags
    $tagsNotBeingStripped = [
      '<p>', '<em>', '<span>', '<b>', '<strong>', '<i>',
      '<a>', '<ul>', '<ol>', '<li>', '<br>', '<blockquote>',
    ];
    if ($displayType === 'full') {
      $tagsNotBeingStripped = array_merge($tagsNotBeingStripped, ['<figure>', '<img>', '<h1>', '<h2>', '<h3>', '<hr>']);
    }

    if (is_array($content)) {
      $content = implode(' ', $content);
    }

    $content = strip_tags($content, implode('', $tagsNotBeingStripped));
    // Removing shortcodes in getContent() and the rewrites above can change attribute values
    // after WordPress filtered the post. Keep this after the last change to the HTML.
    $content = $this->filterHtml($content);
    if ($withPostClass) {
      $dOMParser = new pQuery();
      $DOM = $dOMParser->parseStr(WPFunctions::get()->wpautop($content));
      $paragraphs = $DOM->query('p');
      foreach ($paragraphs as $paragraph) {
        // We replace the class attribute to avoid conflicts in the newsletter editor
        $paragraph->removeAttr('class');
        $paragraph->addClass(self::WP_POST_CLASS);
      }
      $content = $DOM->__toString();
    } else {
      $content = WPFunctions::get()->wpautop($content);
    }
    $content = trim($content);

    return $this->shortcodesDisabler->disable($content);
  }

  private function getContentForProduct($product, $displayType) {
    if ($displayType === 'excerpt') {
      return $product->get_short_description();
    }
    return $product->get_description();
  }

  private function generateExcerpt($content) {
    // remove image captions in gutenberg
    $content = preg_replace(
      "/<figcaption.*?>.*?<\/figcaption>/",
      '',
      $content
    );
    // remove image captions in classic posts
    $content = preg_replace(
      "/\[caption.*?\](.*?)\[\/caption\]/",
      '',
      $content
    );

    $content = self::stripShortCodes($content);

    // if excerpt is empty then try to find the "more" tag
    $excerpts = explode('<!--more-->', $content);
    if (count($excerpts) > 1) {
      // <!--more--> separator was present
      return $excerpts[0];
    } else {
      // Separator not present, try to shorten long posts
      return WPFunctions::get()->wpTrimWords($content, $this->maxExcerptLength, ' &hellip;');
    }
  }

  /**
   * Works like wp_kses_post(), but also keeps numeric colors such as rgb(1, 2, 3) and messaging app links.
   */
  private function filterHtml(string $content): string {
    $allowColors = function ($allowed, $css): bool {
      // allowRgbInCss() accepts only numeric rgb(), so this applies the same check to the other color functions
      $css = str_replace(['rgba(', 'hsla(', 'hsl('], 'rgb(', (string)$css);
      return $this->htmlSanitizer->allowRgbInCss($allowed, $css);
    };
    $this->wp->addFilter('safecss_filter_attr_allow_css', $allowColors, 10, 2);
    $content = $this->wp->wpKses(
      $content,
      'post',
      array_merge($this->wp->wpAllowedProtocols(), self::MESSAGING_APP_PROTOCOLS)
    );
    $this->wp->removeFilter('safecss_filter_attr_allow_css', $allowColors, 10);
    return $content;
  }

  private function stripShortCodes($content) {
    // remove captions
    $content = preg_replace(
      "/\[caption.*?\](.*<\/a>)(.*?)\[\/caption\]/",
      '$1',
      $content
    );

    // remove other shortcodes
    $content = preg_replace('/\[[^\[\]]*\]/', '', $content);

    return $content;
  }

  private function convertEmbeddedContent($content = '') {
    // remove embedded video and replace with links
    $content = preg_replace(
      '#<iframe.*?src=\"(.+?)\".*><\/iframe>#',
      '<a href="$1">' . __('Click here to view media.', 'mailpoet') . '</a>',
      $content
    );

    // replace youtube links
    $content = preg_replace(
      '#http://www.youtube.com/embed/([a-zA-Z0-9_-]*)#Ui',
      'http://www.youtube.com/watch?v=$1',
      $content
    );

    return $content;
  }

  private function isWcProduct($post) {
    return class_exists('\WC_Product') && $post instanceof \WC_Product;
  }

  /**
   * Don't use post_password_required() here: it returns false when the current
   * request carries the visitor's post password cookie, e.g. an admin who
   * unlocked the post on the front end, and the content would end up in emails.
   */
  private function hasPassword($post): bool {
    $password = $this->isWcProduct($post) ? $post->get_post_password() : ($post->post_password ?? ''); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $password !== '';
  }

  private function fixAnchorLinks($content, $post) {
    if (empty($content) || !$post) {
      return $content;
    }

    // Get the post's permalink to use as base URL
    $postUrl = $this->wp->getPermalink($post);
    if (!$postUrl) {
      return $content;
    }

    // Find and replace anchor-only links (href="#...") with full URLs
    $content = preg_replace_callback(
      '/(<a[^>]+href=["\'])#([^"\']*)(["\'])/i',
      function($matches) use ($postUrl) {
        return $matches[1] . $postUrl . '#' . $matches[2] . $matches[3];
      },
      $content
    );

    return $content;
  }
}
