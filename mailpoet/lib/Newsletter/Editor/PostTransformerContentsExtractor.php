<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Newsletter\Editor;

use MailPoet\Config\Env;
use MailPoet\Newsletter\BlockPostQuery;
use MailPoet\Newsletter\Shortcodes\ShortcodesDisabler;
use MailPoet\WooCommerce\Helper as WooCommerceHelper;
use MailPoet\WP\Functions as WPFunctions;

class PostTransformerContentsExtractor {

  private $args;

  /** @var WPFunctions */
  private $wp;

  /** @var WooCommerceHelper */
  private $woocommerceHelper;

  public function __construct(
    $args
  ) {
    $this->args = $args;
    $this->wp = new WPFunctions();
    $this->woocommerceHelper = new WooCommerceHelper($this->wp);
  }

  public function getContent($post, $withPostClass, $displayType) {
    $contentManager = new PostContentManager();
    $metaManager = new MetaInformationManager();

    // 'full' means no special handling for posts that need a password: the block's display type
    // (full post, excerpt or title only) applies to them like to any other post.
    $content = $contentManager->getContent(
      $post,
      $this->args['displayType'],
      BlockPostQuery::normalizePasswordProtected($this->args['passwordProtected'] ?? null)
    );
    if ($this->isWcProduct($post)) {
      // For WC_Product objects, we need to get the corresponding post
      $postId = $post->get_id();
      $wpPost = $this->wp->getPost($postId);
      if ($wpPost) {
        $content = $metaManager->appendMetaInformation($content, $wpPost, $this->args);
      }
    } else {
      $content = $metaManager->appendMetaInformation($content, $post, $this->args);
    }
    $content = $contentManager->filterContent($content, $displayType, $withPostClass);

    $structureTransformer = new StructureTransformer();
    $content = $structureTransformer->transform($content, $this->args['imageFullWidth'] === true);

    if ($this->isProduct($post)) {
      $content = $this->addProductDataToContent($content, $post);
    }

    $readMoreBtn = $this->getReadMoreButton($post);
    $blocksCount = count($content);
    if (!$readMoreBtn) {
      // Don't attach a button
    } else if ($readMoreBtn['type'] === 'text' && $blocksCount > 0 && $content[$blocksCount - 1]['type'] === 'text') {
      $content[$blocksCount - 1]['text'] .= $readMoreBtn['text'];
    } else {
      $content[] = $readMoreBtn;
    }
    return $content;
  }

  private function getImageInfo($id) {
    /*
     * In some cases wp_get_attachment_image_src ignore the second parameter
     * and use global variable $content_width value instead.
     * By overriding it ourselves when ensure a constant behaviour regardless
     * of the user setup.
     *
     * https://mailpoet.atlassian.net/browse/MAILPOET-1365
     */
    global $content_width; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps, default is NULL

    $contentWidthCopy = $content_width; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $content_width = Env::NEWSLETTER_CONTENT_WIDTH; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $imageInfo = $this->wp->wpGetAttachmentImageSrc($id, 'mailpoet_newsletter_max');
    $content_width = $contentWidthCopy; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps

    return $imageInfo;
  }

  public function getFeaturedImage($post) {
    if ($this->isWcProduct($post)) {
      $postId = $post->get_id();
      $postTitle = $this->sanitizeTitle($post->get_name());
    } else {
      $postId = $post->ID;
      $postTitle = $this->sanitizeTitle($post->post_title); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
    $imageFullWidth = (bool)filter_var($this->args['imageFullWidth'], FILTER_VALIDATE_BOOLEAN);

    if (!has_post_thumbnail($postId)) {
      return false;
    }

    $thumbnailId = $this->wp->getPostThumbnailId($postId);
    $imageInfo = $this->getImageInfo($thumbnailId);

    // get alt text
    $rawAlt = get_post_meta(
      $thumbnailId,
      '_wp_attachment_image_alt',
      true
    );
    $altText = trim($this->wp->wpStripAllTags(is_string($rawAlt) ? $rawAlt : ''));
    if (strlen($altText) === 0) {
      // if the alt text is empty then use the post title
      $altText = trim($this->wp->wpStripAllTags($postTitle));
    }
    $altText = (new ShortcodesDisabler())->disableInText($altText);

    return [
      'type' => 'image',
      'link' => $this->wp->getPermalink($postId),
      'src' => $imageInfo[0],
      'alt' => $altText,
      'fullWidth' => $imageFullWidth,
      'width' => $imageInfo[1],
      'height' => $imageInfo[2],
      'styles' => [
        'block' => [
          'textAlign' => 'center',
        ],
      ],
    ];
  }

  private function getReadMoreButton($post) {
    if ($this->args['readMoreType'] === 'none') {
      return false;
    }

    $postId = $this->isWcProduct($post) ? $post->get_id() : $post->ID;

    if ($this->args['readMoreType'] === 'button') {
      $button = $this->args['readMoreButton'];
      $button['url'] = $this->wp->getPermalink($postId);
      return $button;
    }

    $readMoreText = sprintf(
      '<p><a href="%s">%s</a></p>',
      $this->wp->getPermalink($postId),
      $this->wp->escHtml($this->args['readMoreText'])
    );

    return [
      'type' => 'text',
      'text' => $readMoreText,
    ];
  }

  public function getTitle($post) {
    if ($this->isWcProduct($post)) {
      $title = $post->get_name();
      $postId = $post->get_id();
    } else {
      $title = $post->post_title; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      $postId = $post->ID;
    }

    if (filter_var($this->args['titleIsLink'], FILTER_VALIDATE_BOOLEAN)) {
      $title = '<a href="' . $this->wp->getPermalink($postId) . '">' . $title . '</a>';
    }

    if (in_array($this->args['titleFormat'], ['h1', 'h2', 'h3'])) {
      $tag = $this->args['titleFormat'];
    } elseif ($this->args['titleFormat'] === 'ul') {
      $tag = 'li';
    } else {
      $tag = 'h1';
    }

    $alignment = (in_array($this->args['titleAlignment'], ['left', 'right', 'center'])) ? $this->args['titleAlignment'] : 'left';

    $title = '<' . $tag . ' data-post-id="' . $postId . '" style="text-align: ' . $alignment . ';">' . $title . '</' . $tag . '>';

    // The allowed HTML is based on all the possible ways we might construct a $title above
    $commonAttributes = [
      'data-post-id' => [],
      'style' => [],
    ];

    $allowedTitleHtml = [
      'a' => [
        'href' => [],
      ],
      'li' => $commonAttributes,
      'h1' => $commonAttributes,
      'h2' => $commonAttributes,
      'h3' => $commonAttributes,
      'b' => [],
      'i' => [],
      'strong' => [],
      'em' => [],
      'small' => [],
    ];

    return [
      'type' => 'text',
      'text' => (new ShortcodesDisabler())->disable(wp_kses($title, $allowedTitleHtml)),
    ];
  }

  private function getPrice($post) {
    $price = null;
    $product = null;
    if ($this->woocommerceHelper->isWooCommerceActive()) {
      if ($this->isWcProduct($post)) {
        $product = $post;
      } else {
        $product = $this->woocommerceHelper->wcGetProduct($post->ID);
      }
    }
    if ($product) {
      $price = '<h2>' . strip_tags($product->get_price_html(), '<span><del>') . '</h2>';
    }
    return $price;
  }

  private function addProductDataToContent($content, $post) {
    if (!isset($this->args['pricePosition']) || $this->args['pricePosition'] === 'hidden') {
      return $content;
    }
    $price = $this->getPrice($post);
    $blocksCount = count($content);
    if ($blocksCount > 0 && $content[$blocksCount - 1]['type'] === 'text') {
      if ($this->args['pricePosition'] === 'below') {
        $content[$blocksCount - 1]['text'] = $content[$blocksCount - 1]['text'] . $price;
      } else {
        $content[$blocksCount - 1]['text'] = $price . $content[$blocksCount - 1]['text'];
      }
    } else {
      $content[] = [
        'type' => 'text',
        'text' => $price,
      ];
    }
    return $content;
  }

  public function isProduct($post) {
    return $this->isWcProduct($post) || $this->isPostTypeProduct($post);
  }

  public function isWcProduct($post) {
    return class_exists('\WC_Product') && $post instanceof \WC_Product;
  }

  public function isPostTypeProduct($post) {
    return isset($post->post_type) && $post->post_type === 'product'; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  /**
   * Replaces double quote character with a unicode
   * alternative to avoid problems when inlining CSS.
   * [MAILPOET-1937]
   *
   * @param  string $title
   * @return string
   */
  private function sanitizeTitle($title) {
    return str_replace('"', '＂', $title);
  }
}
