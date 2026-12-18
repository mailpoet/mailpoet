<?php declare(strict_types = 1);

namespace MailPoet\Test\EmailEditor\Integrations\MailPoet\Blocks;

use MailPoet\EmailEditor\Integrations\MailPoet\Blocks\BlockTypes\LatestPosts;
use MailPoet\EmailEditor\Integrations\MailPoet\EmailEditor;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationTagLinkResolver;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterPostEntity;
use MailPoet\Newsletter\NewsletterPostsRepository;
use MailPoet\Newsletter\Renderer\Renderer;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\WP\Functions as WPFunctions;

class LatestPostsTest extends \MailPoetTest {
  private const OWN_BLOCKS = [
    'mailpoet/latest-posts',
    'mailpoet/latest-posts-template',
    'mailpoet/post-content',
  ];

  private LatestPosts $block;
  private WPFunctions $wp;
  private NewsletterPostsRepository $newsletterPostsRepository;

  /** @var int[] */
  private $postIds = [];

  /** @var int[] */
  private $attachmentIds = [];

  /** @var \WP_Post|null */
  private $previousGlobalPost;

  public function _before(): void {
    parent::_before();
    $this->block = $this->diContainer->get(LatestPosts::class);
    $this->wp = $this->diContainer->get(WPFunctions::class);
    $this->newsletterPostsRepository = $this->diContainer->get(NewsletterPostsRepository::class);
    $globalPost = $GLOBALS['post'] ?? null;
    $this->previousGlobalPost = $globalPost instanceof \WP_Post ? $globalPost : null;

    foreach ($this->wp->getPosts(['post_type' => ['post', 'page', 'product'], 'post_status' => 'any', 'numberposts' => -1]) as $post) {
      $this->wp->wpDeletePost((int)$post->ID, true);
    }

    $this->postIds[] = $this->createPost('Latest posts block A', '2020-01-01 01:01:01');
    $this->postIds[] = $this->createPost('Latest posts block B', '2020-02-01 01:01:01');
    $this->postIds[] = $this->createPost('Latest posts block C', '2020-03-01 01:01:01');
  }

  public function _after(): void {
    // Both are process-wide, so a failing test must not leak them into the next one.
    if (function_exists('set_current_screen')) {
      set_current_screen('front');
    }
    $this->clearInlineScript('mailpoet-latest-posts-block');
    foreach ($this->attachmentIds as $attachmentId) {
      $this->wp->wpDeletePost($attachmentId, true);
    }
    foreach ($this->postIds as $postId) {
      $this->wp->wpDeletePost($postId, true);
    }
    $GLOBALS['post'] = $this->previousGlobalPost;
    parent::_after();
  }

  public function testItRendersLatestPosts(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 2]);

    verify($html)->stringContainsString('Latest posts block C');
    verify($html)->stringContainsString('Latest posts block B');
    verify($html)->stringNotContainsString('Latest posts block A');
  }

  public function testItRendersOnlyTheComposedInnerBlocks(): void {
    // Each render uses its own newsletter so cross-block deduplication does not
    // carry the selected post over between the two independent renders.
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));
    $titleOnly = $this->render(['perPage' => 1], [], [$this->block('core/post-title')]);
    verify($titleOnly)->stringContainsString('Latest posts block C');
    verify($titleOnly)->stringNotContainsString('excerpt content');

    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));
    $withExcerpt = $this->render(['perPage' => 1], [], [
      $this->block('core/post-title'),
      $this->block('core/post-excerpt'),
    ]);
    verify($withExcerpt)->stringContainsString('Latest posts block C');
    verify($withExcerpt)->stringContainsString('excerpt content');
  }

  public function testItRendersReadMoreWithoutScreenReaderText(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/read-more')]);

    verify($html)->stringContainsString('Read more');
    verify($html)->stringNotContainsString('screen-reader-text');
    verify($html)->stringNotContainsString(': Latest posts block C');
    verify(has_filter('render_block_core/read-more'))->false();
  }

  public function testItRemovesUnregisteredShortcodesFromExcerpt(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts page builder post',
      '[builder_section layout="1"][builder_text]Builder text [Update] with more words here[/builder_text][/builder_section]'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt', ['excerptLength' => 4])]);

    verify($html)->stringContainsString('Builder text [Update] with');
    verify($html)->stringNotContainsString('builder_');
    verify($html)->stringNotContainsString('more words');
    verify(has_filter('the_content', [$this->block, 'removeUnregisteredShortcodes']))->false();
  }

  public function testItKeepsBracketedTextWithAnEqualsSign(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts equals sign post',
      'Rated [Score 3 = good] by [builder_rating value=3 style="stars"] readers'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt', ['excerptLength' => 20])]);

    verify($html)->stringContainsString('Rated [Score 3 = good] by readers');
    verify($html)->stringNotContainsString('builder_rating');
  }

  public function testItRemovesUnregisteredShortcodesFromManualExcerpt(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts manual excerpt post',
      'Post content',
      ['post_excerpt' => '[builder_text layout="1"]Manual excerpt [Update] text[/builder_text]']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt')]);

    verify($html)->stringContainsString('Manual excerpt [Update] text');
    verify($html)->stringNotContainsString('builder_');
    verify(has_filter('get_the_excerpt', [$this->block, 'removeUnregisteredShortcodes']))->false();
  }

  public function testItKeepsEscapedShortcodesInExcerpt(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts escaped shortcode post',
      'Write [[builder_text layout=1]] or [[builder_box]Box[/builder_box]] in a post'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt')]);

    verify($html)->stringContainsString('Write [[builder_text layout=1]] or [[builder_box]Box[/builder_box]] in a post');
  }

  public function testItRendersDefaultLayoutWhenInsertedWithoutInnerBlocks(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    // Patterns and templates insert the block as self-closing (no inner blocks).
    $html = $this->block->renderEmail('', [
      'blockName' => 'mailpoet/latest-posts',
      'attrs' => ['query' => ['perPage' => 2]],
      'innerBlocks' => [],
    ], null);

    verify($html)->stringContainsString('Latest posts block C');
    verify($html)->stringContainsString('Latest posts block B');
    verify($html)->stringContainsString('excerpt content');
  }

  public function testItDoesNotRepeatPostsAcrossBlocksInTheSameNewsletter(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $firstBlockHtml = $this->render(['perPage' => 1]);
    $secondBlockHtml = $this->render(['perPage' => 1]);

    verify($firstBlockHtml)->stringContainsString('Latest posts block C');
    verify($firstBlockHtml)->stringNotContainsString('Latest posts block B');
    verify($secondBlockHtml)->stringNotContainsString('Latest posts block C');
    verify($secondBlockHtml)->stringContainsString('Latest posts block B');
  }

  public function testItRendersOnlyPostsNewerThanLastSentForNotificationHistory(): void {
    $notification = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_NOTIFICATION);
    $history = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, $notification);
    $this->setCurrentEmailPostForNewsletter($history);

    $newsletterPost = new NewsletterPostEntity($notification, $this->postIds[1]);
    $this->newsletterPostsRepository->persist($newsletterPost);
    $this->newsletterPostsRepository->flush();
    $newsletterPost->setCreatedAt(new \DateTime('2020-02-15 01:01:01'));
    $this->newsletterPostsRepository->flush();

    $html = $this->render(['perPage' => 3]);

    verify($html)->stringContainsString('Latest posts block C');
    verify($html)->stringNotContainsString('Latest posts block B');
    verify($html)->stringNotContainsString('Latest posts block A');
  }

  public function testItRendersBackdatedPostPublishedAfterLastSentForNotificationHistory(): void {
    $notification = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_NOTIFICATION);
    $history = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_NOTIFICATION_HISTORY, $notification);
    $this->setCurrentEmailPostForNewsletter($history);

    $newsletterPost = new NewsletterPostEntity($notification, $this->postIds[1]);
    $this->newsletterPostsRepository->persist($newsletterPost);
    $this->newsletterPostsRepository->flush();
    $newsletterPost->setCreatedAt(new \DateTime('2020-02-15 01:01:01'));
    $this->newsletterPostsRepository->flush();
    // Created after the last email, dated 5 hours before it (e.g. Postie's time offset)
    $this->createPost('Latest posts block D', '2020-02-14 20:01:01');

    $html = $this->render(['perPage' => 3]);

    verify($html)->stringContainsString('Latest posts block D');
    verify($html)->stringContainsString('Latest posts block C');
    verify($html)->stringNotContainsString('Latest posts block B');
  }

  public function testItSupportsPages(): void {
    $this->postIds[] = $this->createPost('Latest pages block A', '2020-04-01 01:01:01', 'page');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['postType' => 'page']);

    verify($html)->stringContainsString('Latest pages block A');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItIgnoresCategoryTermsForPages(): void {
    // Categories/tags are post-only, so stale terms left over from a "post"
    // selection must not filter out pages (which belong to no such taxonomy).
    $this->postIds[] = $this->createPost('Latest pages block A', '2020-04-01 01:01:01', 'page');
    $categoryId = $this->createTerm('Latest posts category', 'category');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'postType' => 'page',
      'terms' => [['taxonomy' => 'category', 'id' => $categoryId]],
      'inclusionType' => 'include',
    ]);

    verify($html)->stringContainsString('Latest pages block A');
  }

  /**
   * @group woo
   */
  public function testItSupportsCustomPostTypes(): void {
    $this->postIds[] = $this->createPost('Latest products block A', '2020-04-01 01:01:01', 'product');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['postType' => 'product']);

    verify($html)->stringContainsString('Latest products block A');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItRendersNoPostsForAnUnlistedType(): void {
    $this->postIds[] = $this->createPost('Latest reusable block A', '2020-04-01 01:01:01', 'wp_block');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['postType' => 'wp_block']);

    verify($html)->stringContainsString('No posts found.');
    verify($html)->stringNotContainsString('Latest reusable block A');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItRespectsOldestOrder(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1, 'order' => 'oldest']);

    verify($html)->stringContainsString('Latest posts block A');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItRendersPostsInColumns(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 2], ['columns' => 2]);

    // Columns are rendered with the core email Columns/Column renderers, so the
    // output matches how the editor renders a real core/columns block.
    verify($html)->stringContainsString('email-block-columns');
    verify(substr_count($html, 'email-block-column-content'))->equals(2);
    verify($html)->stringContainsString('Latest posts block C');
    verify($html)->stringContainsString('Latest posts block B');
  }

  public function testItIncludesPostsFromSelectedCategory(): void {
    $categoryId = $this->createTerm('Latest posts category', 'category');
    wp_set_object_terms($this->postIds[0], [$categoryId], 'category');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'perPage' => 10,
      'terms' => [['taxonomy' => 'category', 'id' => $categoryId]],
      'inclusionType' => 'include',
    ]);

    verify($html)->stringContainsString('Latest posts block A');
    verify($html)->stringNotContainsString('Latest posts block B');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItExcludesPostsFromSelectedCategory(): void {
    $categoryId = $this->createTerm('Latest posts category', 'category');
    wp_set_object_terms($this->postIds[0], [$categoryId], 'category');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'perPage' => 10,
      'terms' => [['taxonomy' => 'category', 'id' => $categoryId]],
      'inclusionType' => 'exclude',
    ]);

    verify($html)->stringNotContainsString('Latest posts block A');
    verify($html)->stringContainsString('Latest posts block B');
    verify($html)->stringContainsString('Latest posts block C');
  }

  public function testItRendersManuallySelectedPosts(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'selectionMode' => 'manual',
      'posts' => [$this->postIds[0]],
    ]);

    verify($html)->stringContainsString('Latest posts block A');
    verify($html)->stringNotContainsString('Latest posts block B');
    verify($html)->stringNotContainsString('Latest posts block C');
  }

  public function testItPreservesTheOrderOfManuallySelectedPosts(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    // Pick in an order that is neither ascending nor descending by date.
    $html = $this->render([
      'selectionMode' => 'manual',
      'posts' => [$this->postIds[1], $this->postIds[0], $this->postIds[2]],
    ]);

    $positionB = strpos($html, 'Latest posts block B');
    $positionA = strpos($html, 'Latest posts block A');
    $positionC = strpos($html, 'Latest posts block C');
    $this->assertIsInt($positionB);
    $this->assertIsInt($positionA);
    $this->assertIsInt($positionC);
    verify($positionB)->lessThan($positionA);
    verify($positionA)->lessThan($positionC);
  }

  public function testItRendersNoPostsMessageForEmptyManualSelection(): void {
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'selectionMode' => 'manual',
      'posts' => [],
    ]);

    verify($html)->stringContainsString('No posts found.');
    verify($html)->stringNotContainsString('Latest posts block');
  }

  public function testItRendersFeaturedImageAsRegularImageBlock(): void {
    // core/post-featured-image renders as a bare <figure> with a fixed height
    // and object-fit:cover. It must be routed through the email image renderer
    // so it is table-wrapped and scales by width like a regular image block.
    [$attachmentId, $url] = $this->createAttachment();
    $figure = sprintf(
      '<figure class="wp-block-post-featured-image"><img width="600" height="400" src="%s" class="wp-post-image" alt="" style="object-fit:cover;" srcset="%s 600w" sizes="100vw" /></figure>',
      $url,
      $url
    );

    $html = $this->block->renderImageBlockForEmail($figure, [
      'blockName' => 'core/post-featured-image',
      'attrs' => ['id' => $attachmentId, 'sizeSlug' => 'full'],
      'email_attrs' => ['width' => '320px'],
    ], $this->renderingContext());

    verify($html)->stringContainsString('<table');
    verify($html)->stringNotContainsString('<figure');
    verify($html)->stringContainsString($url);

    $image = $this->getImageAttributes($html);
    // Filling the available width (capped by the 600px intrinsic size).
    verify($image['width'])->equals(320);
    // No fixed height + no object-fit means it keeps its natural aspect ratio.
    verify($image['height'])->null();
    verify((string)$image['style'])->stringNotContainsString('object-fit');

  }

  public function testItRendersAvatarAsRegularImageBlockKeepingItsSize(): void {
    // core/avatar renders as a <div><img> at a fixed pixel size. It must be
    // table-wrapped like an image while keeping that size (not stretched).
    $avatar = '<div class="wp-block-avatar">'
      . '<img src="http://example.com/avatar.jpg" alt="" class="avatar" height="96" width="96" />'
      . '</div>';

    $html = $this->block->renderImageBlockForEmail($avatar, [
      'blockName' => 'core/avatar',
      'attrs' => [],
      'email_attrs' => ['width' => '600px'],
    ], $this->renderingContext());

    verify($html)->stringContainsString('<table');
    verify($html)->stringNotContainsString('<div class="wp-block-avatar"');

    $image = $this->getImageAttributes($html);
    verify($image['width'])->equals(96);
    verify($image['height'])->null();
  }

  public function testItAppliesTheBlocksOwnTopMarginToTheFirstRow(): void {
    // The block itself is a render_email_callback, so the engine never wraps it
    // in add_spacer. We carry the block's engine-assigned margin-top onto the
    // first row: present when a block precedes us, absent when we are first.
    $template = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":1},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template --><!-- wp:post-title /--><!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';

    $whenFirst = $this->getRenderedBlockOutput($template);
    $whenPreceded = $this->getRenderedBlockOutput('<!-- wp:paragraph --><p>Intro</p><!-- /wp:paragraph -->' . $template);

    verify($this->firstLayoutStyle($whenFirst))->stringNotContainsString('margin-top');
    verify($this->firstLayoutStyle($whenPreceded))->stringContainsString('margin-top');
  }

  /**
   * Renders an email and returns the raw HTML our latest-posts block produced
   * (captured before CSS inlining via the engine's render_block filter).
   */
  private function getRenderedBlockOutput(string $content): string {
    $captured = '';
    $capture = static function ($blockContent, $parsedBlock) use (&$captured) {
      if (($parsedBlock['blockName'] ?? '') === 'mailpoet/latest-posts') {
        $captured = (string)$blockContent;
      }
      return $blockContent;
    };
    add_filter('render_block', $capture, 11, 2);
    try {
      $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);
      $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    } finally {
      remove_filter('render_block', $capture, 11);
    }
    return $captured;
  }

  private function firstLayoutStyle(string $html): string {
    $processor = new \WP_HTML_Tag_Processor($html);
    while ($processor->next_tag('div')) {
      $class = (string)$processor->get_attribute('class');
      if (strpos($class, 'email-block-layout') !== false) {
        return (string)$processor->get_attribute('style');
      }
    }
    return '';
  }

  public function testItSpacesRowsUsingTheEngineLayoutSpacerNotABespokeMargin(): void {
    // Posts/rows must be separated with the engine's own add_spacer output
    // (`email-block-layout` margin-top), like every other block, not a custom
    // margin wrapper.
    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":3},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template --><!-- wp:post-title /--><!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);
    $html = $rendered['html'] ?? '';
    $this->assertIsString($html);

    verify($html)->stringNotContainsString('margin:0 0');
    verify($html)->stringContainsString('email-block-layout');
    verify($html)->stringContainsString('margin-top');
  }

  public function testItFitsColumnsAndGapWithinTheAvailableWidth(): void {
    // The engine applies the column gap as padding on top of the column widths,
    // which would overflow the row. We pre-shrink the split so the columns plus
    // the gap add up to the available width: the single-column image width.
    [$attachmentId] = $this->createAttachment();
    set_post_thumbnail($this->postIds[1], $attachmentId);
    set_post_thumbnail($this->postIds[2], $attachmentId);
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $singleColumn = $this->render(['perPage' => 1], ['columns' => 1], [$this->block('core/post-featured-image', ['sizeSlug' => 'full'])]);
    $available = $this->getImageAttributes($singleColumn)['width'];
    $this->assertIsInt($available);

    $twoColumns = $this->render(['perPage' => 2], ['columns' => 2], [$this->block('core/post-featured-image', ['sizeSlug' => 'full'])]);
    $layout = $this->getColumnLayout($twoColumns);

    verify(count($layout['widths']))->equals(2);
    verify($layout['widths'][0])->equals($layout['widths'][1]);
    verify($layout['gap'])->greaterThan(0);
    // Columns + the inter-column gap must not exceed the available width.
    verify($layout['widths'][0] + $layout['widths'][1] + $layout['gap'])->lessThanOrEqual($available);

  }

  public function testItRendersFeaturedImageAtFullWidthInSingleColumn(): void {
    // In a single-column layout the featured image fills the whole content
    // width (capped only by its 600px intrinsic size).
    [$attachmentId] = $this->createAttachment();
    set_post_thumbnail($this->postIds[2], $attachmentId);

    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":1},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template -->'
      . '<!-- wp:post-featured-image {"sizeSlug":"full"} /-->'
      . '<!-- wp:post-title /-->'
      . '<!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);
    $html = $rendered['html'] ?? '';
    $this->assertIsString($html);

    $src = wp_get_attachment_image_url($attachmentId, 'full');
    $this->assertIsString($src);
    $image = $this->getImageAttributesBySrc($html, basename($src));
    $this->assertNotNull($image);
    $this->assertNotNull($image['width']);
    // Single column: image spans the full content width, well above a column.
    verify($image['width'])->greaterThan(400);
    verify($image['height'])->null();

  }

  public function testItConstrainsFeaturedImageToColumnWidthInRenderedEmail(): void {
    // In a multi-column layout the featured image must be capped to the column
    // width, not the full email width, or it overflows the email container.
    [$attachmentId] = $this->createAttachment();
    set_post_thumbnail($this->postIds[2], $attachmentId);

    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":1},"displayLayout":{"columns":2}} -->'
      . '<!-- wp:mailpoet/latest-posts-template -->'
      . '<!-- wp:post-featured-image {"sizeSlug":"full"} /-->'
      . '<!-- wp:post-title /-->'
      . '<!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);
    $html = $rendered['html'] ?? '';
    $this->assertIsString($html);

    $src = wp_get_attachment_image_url($attachmentId, 'full');
    $this->assertIsString($src);
    $image = $this->getImageAttributesBySrc($html, basename($src));
    $this->assertNotNull($image);
    $this->assertNotNull($image['width']);
    // Content width 600px in two columns leaves ~290px per column.
    verify($image['width'])->lessThanOrEqual(320);
    // No fixed height keeps the natural aspect ratio.
    verify($image['height'])->null();

  }

  public function testItLeavesTheAllowedBlockTypesFilterAlone(): void {
    // Turning `true` into a list makes it a hard allow-list, which hides blocks
    // that other plugins register in JavaScript only.
    $context = new \WP_Block_Editor_Context(['post' => $this->wp->getPost($this->postIds[0])]);

    verify($this->wp->applyFilters('allowed_block_types_all', true, $context))->equals(true);
  }

  public function testItKeepsItsEditorScriptRegisteredForEveryEditor(): void {
    // The script must keep loading everywhere: it is what registers the blocks
    // on the client, and dropping it from other editors breaks the site editor.
    $this->ensurePostContentBlockRegistered();
    $registry = \WP_Block_Type_Registry::get_instance();

    foreach (self::OWN_BLOCKS as $blockName) {
      $blockType = $registry->get_registered($blockName);
      $this->assertInstanceOf(\WP_Block_Type::class, $blockType);
      verify($blockType->editor_script_handles)->equals(['mailpoet-latest-posts-block']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    }
  }

  public function testItTellsTheEditorScriptWhichScreenItIsOn(): void {
    // The script is loaded in every editor and hides the block from the inserter
    // unless this flag says it is the email editor.
    $this->ensurePostContentBlockRegistered();
    $scriptHandle = 'mailpoet-latest-posts-block';

    $this->setCurrentScreen('post');
    $this->block->markEmailEditorScreen();
    verify($this->grabInlineScript($scriptHandle))->stringContainsString('window.mailpoet_is_email_editor = false;');

    $this->clearInlineScript($scriptHandle);
    $this->setCurrentScreen(EmailEditor::MAILPOET_EMAIL_POST_TYPE);
    $this->block->markEmailEditorScreen();
    verify($this->grabInlineScript($scriptHandle))->stringContainsString('window.mailpoet_is_email_editor = true;');
  }

  public function testItCapsTheNumberOfManuallySelectedPosts(): void {
    $manual = $this->postIds;
    for ($i = 0; $i < 100; $i++) {
      $postId = $this->createPost('Manual cap post ' . $i, '2021-01-01 01:01:01');
      $this->postIds[] = $postId;
      $manual[] = $postId;
    }

    $html = $this->render(['selectionMode' => 'manual', 'posts' => $manual]);

    // The same limit as the latest-posts query keeps huge selections in check.
    verify(substr_count($html, 'data-post-id'))->equals(100);
  }

  public function testItTagsEachPostWithADataPostIdForNotificationHistory(): void {
    // Post notifications detect already-sent posts by scanning the rendered
    // email for data-post-id attributes, so every post must carry exactly one.
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 2]);

    verify(substr_count($html, 'data-post-id'))->equals(2);
    verify($html)->stringContainsString('data-post-id="' . $this->postIds[2] . '"');
    verify($html)->stringContainsString('data-post-id="' . $this->postIds[1] . '"');

    // The IDs must be readable by the sending task's extraction regex.
    preg_match_all('/data-post-id="(\d+)"/', $html, $matches);
    verify(array_map('intval', $matches[1]))->equals([$this->postIds[2], $this->postIds[1]]);
  }

  public function testItKeepsDataPostIdThroughTheFullRenderingPipeline(): void {
    // The attribute must survive CSS inlining so the sending task can read it
    // from the final email HTML.
    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":2},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template --><!-- wp:post-title /--><!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);
    $html = $rendered['html'] ?? '';
    $this->assertIsString($html);

    verify(substr_count($html, 'data-post-id'))->equals(2);
  }

  public function testItRewritesLinkColorSelectorSoItCanBeInlined(): void {
    // WordPress styles link colors with a `:where()` selector the email CSS
    // inliner cannot parse; it must be rewritten to a `:not()` equivalent.
    $styles = '.wp-elements-abc a:where(:not(.wp-element-button)){color:#ff0000;}';

    $result = $this->block->makeLinkColorStylesInlineable($styles);

    verify($result)->stringContainsString('a:not(.wp-element-button)');
    verify($result)->stringNotContainsString(':where(');
  }

  public function testItRendersFullContentOfBlockPosts(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts full content',
      '<!-- wp:paragraph --><p>Full block paragraph</p><!-- /wp:paragraph -->'
      . '<!-- wp:verse --><pre class="wp-block-verse">Verse text here</pre><!-- /wp:verse -->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('Full block paragraph');
    // core/verse has no email support, so it is left out.
    verify($html)->stringNotContainsString('Verse text here');
  }

  public function testItDropsUnsupportedBlocksNestedInSupportedOnes(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts nested content',
      '<!-- wp:group --><div class="wp-block-group">'
      . '<!-- wp:paragraph --><p>Nested safe paragraph</p><!-- /wp:paragraph -->'
      . '<!-- wp:verse --><pre class="wp-block-verse">Nested verse</pre><!-- /wp:verse -->'
      . '</div><!-- /wp:group -->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('Nested safe paragraph');
    verify($html)->stringNotContainsString('Nested verse');
  }

  public function testItRendersClassicContentAsEmailSafeHtml(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts classic content',
      "Classic intro text\n\n<iframe src=\"https://example.com/embed\"></iframe>More classic text [gallery]"
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('<p>Classic intro text</p>');
    verify($html)->stringContainsString('More classic text');
    verify($html)->stringNotContainsString('<iframe');
    verify($html)->stringNotContainsString('[gallery]');
  }

  public function testItRemovesUnregisteredShortcodesFromClassicContent(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts classic builder content',
      '[builder_section layout="1"][builder_text]Builder text [Update] here[/builder_text][builder_divider /][/builder_section]'
      . ' Write [[builder_text layout=1]] to show a tag.'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('Builder text [Update] here');
    verify($html)->stringContainsString('[[builder_text layout=1]]');
    verify($html)->stringNotContainsString('[builder_section');
    verify($html)->stringNotContainsString('[/builder_text]');
    verify($html)->stringNotContainsString('builder_divider');
  }

  public function testItKeepsSquareBracketsThatAreNotShortcodes(): void {
    // Brackets that only look like a tag must survive: an array query
    // parameter, a footnote.
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts bracket link',
      'Read <a href="https://example.com/?tag[]=draft">the list</a> and note [1]'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('?tag[]=draft');
    verify($html)->stringContainsString('[1]');
  }

  public function testItDisablesShortcodesAndPersonalizationTagsInPostContent(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts tags in content',
      '<!-- wp:paragraph --><p>Hello [subscriber:email]'
      . ' <a href="https://example.com/?e=%5Bmailpoet/subscriber-email%5D">Link</a>'
      . '<img src="https://example.com/p?e=[subscriber:email]"></p><!-- /wp:paragraph -->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content'), $this->block('core/post-excerpt')]);

    verify($html)->stringContainsString('Hello [');
    verify($this->diContainer->get(Shortcodes::class)->extract($html))->false();
    verify(PersonalizationTagLinkResolver::decodeUrl($html))->stringNotContainsString('[mailpoet/');
    verify(has_filter('get_the_excerpt', [$this->block, 'disableShortcodes']))->false();
  }

  public function testItDisablesTagsInAuthorTermAndImageBlocks(): void {
    $authorId = $this->tester->createWordPressUser('latest-posts-author@example.com', 'author');
    wp_update_user([
      'ID' => $authorId,
      'display_name' => 'Name [subscriber:email]',
      'description' => 'Bio [subscriber:email] <a href="https://example.com/bio?e=[subscriber:email]">Link</a>',
    ]);
    $postId = $this->createPostWithContent('Latest posts author fields', 'Post content', ['post_author' => $authorId]);
    $this->postIds[] = $postId;
    $termId = $this->tester->createWordPressTerm('Tag [subscriber:email]', 'post_tag', ['slug' => '%5Bsubscriber%3Aemail%5D']);
    wp_set_object_terms($postId, [$termId], 'post_tag');
    [$attachmentId] = $this->createAttachment();
    update_post_meta($attachmentId, '_wp_attachment_image_alt', 'Alt [subscriber:email]');
    set_post_thumbnail($postId, $attachmentId);
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [
      $this->block('core/post-featured-image'),
      $this->block('core/post-author', ['showBio' => true]),
      $this->block('core/avatar'),
      $this->block('core/post-author-name'),
      $this->block('core/post-author-biography'),
      $this->block('core/post-terms', ['term' => 'post_tag']),
    ]);

    foreach (['Name [', 'Bio [', 'Tag [', 'Alt [', 'https://example.com/bio?e='] as $renderedField) {
      verify($html)->stringContainsString($renderedField);
    }
    verify($this->diContainer->get(Shortcodes::class)->extract($html))->false();
    verify(PersonalizationTagLinkResolver::decodeUrl($html))->stringNotContainsString('[subscriber:');
    $hooks = [
      'the_title',
      'get_the_excerpt',
      'get_the_author_display_name',
      'get_the_author_description',
      'get_the_author_user_description',
      'get_the_terms',
      'term_link',
      'post_link',
      'post_type_link',
      'page_link',
      'attachment_link',
      'render_block_core/post-featured-image',
    ];
    foreach ($hooks as $hook) {
      verify($this->hasBlockFilter($hook))->false();
    }
  }

  public function testItDisablesTagsInPostLinks(): void {
    $this->postIds[] = $this->createPostWithContent('Latest posts link', 'Post content', ['post_name' => '%5Bmailpoet%2Fsubscriber-email%5D']);
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));
    $html = $this->render(['perPage' => 1], [], [
      $this->block('core/post-title', ['isLink' => true]),
      $this->block('core/read-more'),
    ]);

    verify(substr_count(strtolower($html), '%5b%e2%81%a0mailpoet%2fsubscriber-email%5d'))->same(2);
    verify(PersonalizationTagLinkResolver::decodeUrl($html))->stringNotContainsString('[mailpoet/');
  }

  public function testItKeepsTheHostOfATermLink(): void {
    $url = $this->block->disableShortcodesInUrl('http://[2001:db8::1]/tag/%5Bsubscriber%3Aemail%5D/');
    verify($url)->same('http://[2001:db8::1]/tag/%5B%E2%81%A0subscriber%3Aemail%5D/');
    verify($this->block->disableShortcodesInUrl('//[2001:db8::1]:8080/tag/news/'))->same('//[2001:db8::1]:8080/tag/news/');
    verify($this->block->disableShortcodesInUrl('/tag/%5Bsubscriber%3Aemail%5D/'))->same('/tag/%5B%E2%81%A0subscriber%3Aemail%5D/');
    verify($this->block->disableShortcodesInUrl('http://example.com[subscriber:email]/tag/'))->same("http://example.com[\u{2060}subscriber:email]/tag/");
  }

  public function testItDisablesTagsInAnImageTakenFromPostContent(): void {
    $content = '<p>Text</p><img src="https://example.com/p.png?e=[mailpoet/subscriber-email]" alt="Alt [subscriber:email]">';
    $this->postIds[] = $this->createPostWithContent('Latest posts first image', $content);
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [
      $this->block('core/post-featured-image', ['useFirstImageFromPost' => true]),
    ]);

    verify($html)->stringContainsString('https://example.com/p.png');
    verify($html)->stringContainsString('Alt [');
    verify($this->diContainer->get(Shortcodes::class)->extract($html))->false();
    verify(PersonalizationTagLinkResolver::decodeUrl($html))->stringNotContainsString('[mailpoet/');
  }

  public function testItKeepsTheEmailAuthorsTagsInAuthorAndTermBlocks(): void {
    $tag = '<!--[mailpoet/subscriber-firstname]-->';
    $authorId = $this->tester->createWordPressUser('latest-posts-own-tags@example.com', 'author');
    $postId = $this->createPostWithContent('Latest posts own tags', 'Post content', ['post_author' => $authorId]);
    $this->postIds[] = $postId;
    wp_set_object_terms($postId, [$this->tester->createWordPressTerm('Own tags term', 'post_tag')], 'post_tag');
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [
      $this->block('core/post-author', ['byline' => 'Byline ' . $tag]),
      $this->block('core/post-terms', ['term' => 'post_tag', 'prefix' => 'Prefix ' . $tag]),
    ]);

    verify($html)->stringContainsString('Byline ' . $tag);
    verify($html)->stringContainsString('Prefix ' . $tag);
  }

  public function testItKeepsTagsWithOtherCharactersAsTextInTheRenderedEmail(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Tags [&#5;subscriber:email] in title',
      '<!-- wp:paragraph --><p>Hello [&#5;subscriber:email] and [sub&#5;scriber:email]</p><!-- /wp:paragraph -->'
    );
    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":1},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template --><!-- wp:post-title /--><!-- wp:mailpoet/post-content /--><!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);

    verify($rendered['html'])->stringContainsString('Hello [');
    verify($this->diContainer->get(Shortcodes::class)->extract($rendered['html']))->false();
    verify($this->diContainer->get(Shortcodes::class)->extract($rendered['text']))->false();
  }

  public function testItRemovesUnregisteredShortcodesWithDigitNames(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts digit shortcode post',
      '[2column width="50"]Column text[/2column] and note [1] here'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt', ['excerptLength' => 20])]);

    verify($html)->stringContainsString('Column text and note [1] here');
    verify($html)->stringNotContainsString('2column');
  }

  public function testItKeepsRemovingShortcodesAfterANestedLatestPostsBlock(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts nested post',
      '[builder_text]Builder text here[/builder_text]'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));
    $isNested = false;
    $renderNested = function (string $content) use (&$isNested): string {
      if ($isNested) {
        return $content;
      }
      $isNested = true;
      return $content . $this->render(['perPage' => 1]);
    };

    add_filter('render_block_core/post-title', $renderNested);
    try {
      $html = $this->render(['perPage' => 1], [], [
        $this->block('core/post-title'),
        $this->block('core/post-excerpt'),
      ]);
    } finally {
      remove_filter('render_block_core/post-title', $renderNested);
    }

    verify($isNested)->true();
    verify($html)->stringContainsString('Builder text here');
    verify($html)->stringNotContainsString('builder_');
    verify(has_filter('the_content', [$this->block, 'removeUnregisteredShortcodes']))->false();
  }

  public function testItRemovesUnregisteredSelfClosingShortcodes(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts self-closing shortcode post',
      'Intro text [builder_widget compact /] and [Update] here'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt', ['excerptLength' => 20])]);

    verify($html)->stringContainsString('Intro text');
    verify($html)->stringContainsString('[Update] here');
    verify($html)->stringNotContainsString('builder_widget');
  }

  public function testItKeepsPlainTagsWhenOnlyAnEscapedClosingTagMatches(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts escaped closing tag post',
      'Type [[/note]] to close and [note] stays'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-excerpt', ['excerptLength' => 20])]);

    verify($html)->stringContainsString('[[/note]]');
    verify($html)->stringContainsString('[note] stays');
  }

  public function testItStripsRegisteredShortcodesFromBlockContent(): void {
    // Block content renders as HTML, so only the registered tags are removed
    // there. Guessing by syntax would damage attribute values and comments.
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts block shortcode',
      '<!-- wp:paragraph --><p>Block intro text [gallery ids="1,2"]</p><!-- /wp:paragraph -->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('Block intro text');
    verify($html)->stringNotContainsString('[gallery');
  }

  public function testItSkipsContentOfPasswordProtectedPosts(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected content',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringNotContainsString('Hidden protected content');
  }

  public function testItExcludesPasswordProtectedPostsWhenSetToExclude(): void {
    // The newest post, so asking for a single post proves the query itself left
    // it out instead of the renderer dropping it afterwards.
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected excluded',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret'] + $this->publishedOn('2020-06-01 01:01:01')
    );
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts public kept',
      '<!-- wp:paragraph --><p>Public content</p><!-- /wp:paragraph -->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1, 'passwordProtected' => 'exclude']);

    verify($html)->stringContainsString('Latest posts public kept');
    verify($html)->stringNotContainsString('Latest posts protected excluded');
  }

  public function testItShowsNoPostsWhenEveryPostIsLeftOut(): void {
    foreach ($this->postIds as $postId) {
      $this->wp->wpDeletePost($postId, true);
    }
    $this->postIds = [$this->createPostWithContent(
      'Latest posts only protected',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    )];
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 10, 'passwordProtected' => 'exclude']);

    verify($html)->stringContainsString('No posts found.');
    verify($html)->stringNotContainsString('Latest posts only protected');
  }

  public function testItRendersPasswordProtectedPostsLikeOthersWhenSetToFull(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected in full',
      '<!-- wp:paragraph --><p>Protected content in full</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret', 'post_excerpt' => 'Excerpt in full']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(
      ['perPage' => 1, 'passwordProtected' => 'full'],
      [],
      [$this->block('core/post-title'), $this->block('mailpoet/post-content'), $this->block('core/post-excerpt')]
    );

    verify($html)->stringContainsString('Protected content in full');
    verify($html)->stringContainsString('Excerpt in full');
    // The prefix belongs to the front end, whatever the block shows of the post.
    verify($html)->stringNotContainsString('Protected:');
  }

  public function testItHidesExcerptOfPasswordProtectedPostsByDefault(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected excerpt',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret', 'post_excerpt' => 'Hand written excerpt'] + $this->publishedOn('2020-06-01 01:01:01')
    );
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts public excerpt',
      '<!-- wp:paragraph --><p>Public content</p><!-- /wp:paragraph -->',
      ['post_excerpt' => 'Excerpt of a public post']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(
      ['perPage' => 2],
      [],
      [$this->block('core/post-title'), $this->block('core/post-excerpt')]
    );

    verify($html)->stringContainsString('Latest posts protected excerpt');
    verify($html)->stringNotContainsString('Hand written excerpt');
    verify($html)->stringNotContainsString('There is no excerpt because this is a protected post.');
    // Only the post that needs a password loses its excerpt.
    verify($html)->stringContainsString('Excerpt of a public post');
  }

  public function testItHidesContentOfPasswordProtectedPostsWhenPasswordCookieIsSet(): void {
    $this->ensurePostContentBlockRegistered();
    $postId = $this->createPostWithContent(
      'Latest posts protected cookie',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret', 'post_excerpt' => 'Hand written excerpt']
    );
    $this->postIds[] = $postId;
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    require_once ABSPATH . WPINC . '/class-phpass.php';
    $cookieName = 'wp-postpass_' . constant('COOKIEHASH');
    $_COOKIE[$cookieName] = (new \PasswordHash(8, true))->HashPassword('secret');
    try {
      verify(post_password_required($postId))->false();
      $html = $this->render(
        ['perPage' => 1],
        [],
        [$this->block('mailpoet/post-content'), $this->block('core/post-excerpt')]
      );
    } finally {
      unset($_COOKIE[$cookieName]);
    }

    verify($html)->stringNotContainsString('Hidden protected content');
    verify($html)->stringNotContainsString('Hand written excerpt');
  }

  public function testItDropsTheProtectedPrefixFromTheTitle(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected title',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('core/post-title')]);

    verify($html)->stringContainsString('Latest posts protected title');
    verify($html)->stringNotContainsString('Protected:');
  }

  public function testItExcludesPasswordProtectedPostsPickedManually(): void {
    $protectedId = $this->createPostWithContent(
      'Latest posts manual protected',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $publicId = $this->createPostWithContent(
      'Latest posts manual public',
      '<!-- wp:paragraph --><p>Public content</p><!-- /wp:paragraph -->'
    );
    $this->postIds[] = $protectedId;
    $this->postIds[] = $publicId;
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render([
      'selectionMode' => 'manual',
      'posts' => [$protectedId, $publicId],
      'passwordProtected' => 'exclude',
    ]);

    verify($html)->stringContainsString('Latest posts manual public');
    verify($html)->stringNotContainsString('Latest posts manual protected');
  }

  public function testItHidesContentOnAnUnknownPasswordProtectedValue(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected unknown mode',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(
      ['perPage' => 1, 'passwordProtected' => 'nonsense'],
      [],
      [$this->block('core/post-title'), $this->block('mailpoet/post-content')]
    );

    verify($html)->stringContainsString('Latest posts protected unknown mode');
    verify($html)->stringNotContainsString('Hidden protected content');
  }

  public function testItRestoresDefaultHandlingAfterABlockSetToFull(): void {
    $this->ensurePostContentBlockRegistered();
    $postId = $this->createPostWithContent(
      'Latest posts protected twice',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->postIds[] = $postId;
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    // A manual selection is not deduplicated, so both blocks render the post.
    $manualQuery = ['selectionMode' => 'manual', 'posts' => [$postId]];
    $templateBlocks = [$this->block('mailpoet/post-content')];

    $hooksBefore = $this->passwordHookCallbackCounts();
    $full = $this->render($manualQuery + ['passwordProtected' => 'full'], [], $templateBlocks);
    $default = $this->render($manualQuery, [], $templateBlocks);

    verify($full)->stringContainsString('Hidden protected content');
    verify($default)->stringNotContainsString('Hidden protected content');
    verify($this->passwordHookCallbackCounts())->equals($hooksBefore);
  }

  public function testItRestoresTheHooksWhenTheRenderFails(): void {
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts protected failing render',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $failingBlock = 'mailpoet/test-failing-block';
    register_block_type($failingBlock, [
      'render_callback' => static function (): string {
        throw new \RuntimeException('Rendering a block failed');
      },
    ]);

    $hooksBefore = $this->passwordHookCallbackCounts();
    try {
      $this->render(['perPage' => 1], [], [$this->block($failingBlock)]);
      $this->fail('The render was expected to throw.');
    } catch (\RuntimeException $e) {
      verify($e->getMessage())->equals('Rendering a block failed');
    } finally {
      unregister_block_type($failingBlock);
    }

    verify($this->passwordHookCallbackCounts())->equals($hooksBefore);
  }

  /**
   * Core's own callback answers with the password form, and in a full render
   * the engine swaps that callback for a stateless renderer that prints the
   * post content without asking for a password at all. Neither may reach the
   * email, so the block empties this one out whatever rendered it.
   */
  public function testItHidesTheCoreContentBlockOfPasswordProtectedPosts(): void {
    $postId = $this->createPostWithContent(
      'Latest posts core content protected',
      '<!-- wp:paragraph --><p>Hidden protected content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->postIds[] = $postId;
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $manualQuery = ['selectionMode' => 'manual', 'posts' => [$postId]];
    $templateBlocks = [$this->block('core/post-content')];

    $default = $this->render($manualQuery, [], $templateBlocks);
    $full = $this->render($manualQuery + ['passwordProtected' => 'full'], [], $templateBlocks);

    verify($default)->stringNotContainsString('Hidden protected content');
    verify($default)->stringNotContainsString('post-password-form');
    verify($full)->stringContainsString('Hidden protected content');
  }

  public function testItLeavesPasswordProtectedPostsOfOtherBlocksAlone(): void {
    $ourId = $this->createPostWithContent(
      'Latest posts protected ours',
      '<!-- wp:paragraph --><p>Protected content in full</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $otherId = $this->createPostWithContent(
      'Latest posts protected elsewhere',
      '<!-- wp:paragraph --><p>Someone else content</p><!-- /wp:paragraph -->',
      ['post_password' => 'secret']
    );
    $this->postIds[] = $ourId;
    $this->postIds[] = $otherId;
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $otherPostStillNeedsPassword = null;
    $otherPostTitle = null;
    $observe = static function ($blockContent, $parsedBlock, $instance) use (&$otherPostStillNeedsPassword, &$otherPostTitle, $otherId) {
      if ($otherPostStillNeedsPassword === null) {
        $otherPostStillNeedsPassword = post_password_required($otherId);
        $otherPostTitle = get_the_title($otherId);
      }
      return $blockContent;
    };
    add_filter('render_block', $observe, 5, 3);
    try {
      $html = $this->render(
        ['selectionMode' => 'manual', 'posts' => [$ourId], 'passwordProtected' => 'full'],
        [],
        [$this->block('core/post-title')]
      );
    } finally {
      remove_filter('render_block', $observe, 5);
    }

    verify($html)->stringContainsString('Latest posts protected ours');
    verify($otherPostStillNeedsPassword)->true();
    verify($otherPostTitle)->stringContainsString('Protected:');
  }

  public function testItDoesNotRenderItsOwnBlocksInsidePostContent(): void {
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts recursive content',
      '<!-- wp:paragraph --><p>Recursive safe paragraph</p><!-- /wp:paragraph -->'
      . '<!-- wp:mailpoet/post-content /-->'
      . '<!-- wp:mailpoet/latest-posts /-->'
    );
    $this->setCurrentEmailPostForNewsletter($this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD));

    $html = $this->render(['perPage' => 1], [], [$this->block('mailpoet/post-content')]);

    verify($html)->stringContainsString('Recursive safe paragraph');
    // Rendering exactly one post means the nested blocks did not run the loop again.
    verify(substr_count($html, 'Recursive safe paragraph'))->equals(1);
  }

  public function testItDoesNotWrapPostContentInnerBlocksWithRootPadding(): void {
    // The whole block already sits inside the email root padding; inner blocks
    // with their own wrapper would be indented twice.
    $this->ensurePostContentBlockRegistered();
    $this->postIds[] = $this->createPostWithContent(
      'Latest posts padding post',
      '<!-- wp:paragraph --><p>Padding check paragraph</p><!-- /wp:paragraph -->'
      . '<!-- wp:heading --><h2 class="wp-block-heading">Padding check heading</h2><!-- /wp:heading -->'
    );
    $content = '<!-- wp:mailpoet/latest-posts {"query":{"perPage":1},"displayLayout":{"columns":1}} -->'
      . '<!-- wp:mailpoet/latest-posts-template --><!-- wp:post-title /--><!-- wp:mailpoet/post-content /--><!-- /wp:mailpoet/latest-posts-template -->'
      . '<!-- /wp:mailpoet/latest-posts -->';
    $newsletter = $this->createBlockEmailNewsletter(NewsletterEntity::TYPE_STANDARD, null, $content);

    $rendered = $this->diContainer->get(Renderer::class)->renderAsPreview($newsletter);
    $this->assertIsArray($rendered);
    $html = $rendered['html'] ?? '';
    $this->assertIsString($html);

    $start = strpos($html, 'data-post-id');
    $end = strpos($html, 'Padding check heading');
    $this->assertIsInt($start);
    $this->assertIsInt($end);
    $this->assertGreaterThan($start, $end);

    verify(substr($html, $start, $end - $start))->stringNotContainsString('email-root-padding');
  }

  /**
   * @param array<string, mixed> $query
   * @param array<string, mixed> $displayLayout
   * @param array<int, array<string, mixed>> $templateBlocks
   */
  private function render(array $query = [], array $displayLayout = [], array $templateBlocks = []): string {
    if (!$templateBlocks) {
      $templateBlocks = [$this->block('core/post-title')];
    }

    $parsedBlock = [
      'blockName' => 'mailpoet/latest-posts',
      'attrs' => [
        'query' => $query,
        'displayLayout' => $displayLayout,
      ],
      'innerHTML' => '',
      'innerContent' => [],
      'innerBlocks' => [
        [
          'blockName' => 'mailpoet/latest-posts-template',
          'attrs' => [],
          'innerHTML' => '',
          'innerContent' => [],
          'innerBlocks' => $templateBlocks,
        ],
      ],
    ];

    return $this->block->renderEmail('', $parsedBlock, null);
  }

  private function hasBlockFilter(string $hook): bool {
    global $wp_filter;
    foreach ($wp_filter[$hook]->callbacks ?? [] as $callbacks) {
      foreach ($callbacks as $callback) {
        if (is_array($callback['function']) && $callback['function'][0] === $this->block) {
          return true;
        }
      }
    }
    return false;
  }

  /**
   * @param array<string, mixed> $attrs
   * @return array<string, mixed>
   */
  private function block(string $blockName, array $attrs = []): array {
    return [
      'blockName' => $blockName,
      'attrs' => $attrs,
      'innerHTML' => '',
      'innerContent' => [],
      'innerBlocks' => [],
    ];
  }

  private function createTerm(string $name, string $taxonomy): int {
    $term = wp_insert_term($name, $taxonomy);
    if ($term instanceof \WP_Error) {
      $existingId = $term->get_error_data('term_exists');
      $this->assertIsNumeric($existingId);
      return (int)$existingId;
    }
    $this->assertIsArray($term);
    return (int)$term['term_id'];
  }

  private function clearInlineScript(string $handle): void {
    wp_scripts()->add_data($handle, 'before', []);
  }

  private function grabInlineScript(string $handle): string {
    $data = wp_scripts()->get_data($handle, 'before');
    return is_array($data) ? implode("\n", array_filter($data, 'is_string')) : '';
  }

  private function setCurrentScreen(string $hookName): void {
    if (!function_exists('set_current_screen')) {
      require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
      require_once ABSPATH . 'wp-admin/includes/screen.php';
    }
    set_current_screen($hookName);
  }

  private function ensurePostContentBlockRegistered(): void {
    if (!\WP_Block_Type_Registry::get_instance()->is_registered('mailpoet/post-content')) {
      $this->block->initialize();
    }
    $this->assertTrue(
      \WP_Block_Type_Registry::get_instance()->is_registered('mailpoet/post-content'),
      'mailpoet/post-content is not registered; run `pnpm compile:js` to generate its dist block.json first.'
    );
  }

  /**
   * How many callbacks sit on the hooks the password handling uses. Comparing
   * it before and after a render catches a filter left behind, which would
   * decide for whatever renders next.
   *
   * @return array<string, int>
   */
  private function passwordHookCallbackCounts(): array {
    $registered = $GLOBALS['wp_filter'] ?? [];
    $this->assertIsArray($registered);

    $counts = [];
    $hooks = ['post_password_required', 'protected_title_format', 'render_block', 'render_block_context'];
    foreach ($hooks as $hook) {
      $hookCallbacks = $registered[$hook] ?? null;
      $counts[$hook] = $hookCallbacks instanceof \WP_Hook ? count($hookCallbacks->callbacks, COUNT_RECURSIVE) : 0;
    }
    return $counts;
  }

  /**
   * @return array{post_date: string, post_date_gmt: string}
   */
  private function publishedOn(string $date): array {
    return [
      'post_date' => $date,
      'post_date_gmt' => $this->wp->getGmtFromDate($date),
    ];
  }

  /**
   * @param array<string, mixed> $extra
   */
  private function createPostWithContent(string $title, string $content, array $extra = []): int {
    $publishDate = '2020-05-01 01:01:01';
    return $this->wp->wpInsertPost(array_merge([
      'post_title' => $title,
      'post_content' => $content,
      'post_status' => 'publish',
      'post_date' => $publishDate,
      'post_date_gmt' => $this->wp->getGmtFromDate($publishDate),
      'post_type' => 'post',
    ], $extra));
  }

  private function createPost(string $title, string $publishDate, string $postType = 'post'): int {
    return $this->wp->wpInsertPost([
      'post_title' => $title,
      'post_content' => $title . ' excerpt content',
      'post_status' => 'publish',
      'post_date' => $publishDate,
      'post_date_gmt' => $this->wp->getGmtFromDate($publishDate),
      'post_type' => $postType,
    ]);
  }

  private function createBlockEmailNewsletter(string $type, ?NewsletterEntity $parent = null, string $content = '<!-- wp:mailpoet/latest-posts /-->'): NewsletterEntity {
    $postId = $this->wp->wpInsertPost([
      'post_type' => EmailEditor::MAILPOET_EMAIL_POST_TYPE,
      'post_status' => 'publish',
      'post_title' => 'Latest posts email',
      'post_content' => $content,
    ]);
    $this->assertGreaterThan(0, $postId);
    $this->postIds[] = $postId;

    $factory = (new NewsletterFactory())
      ->withType($type)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->withWpPostId($postId);

    if ($parent instanceof NewsletterEntity) {
      $factory->withParent($parent);
    }

    return $factory->create();
  }

  private function setCurrentEmailPostForNewsletter(NewsletterEntity $newsletter): void {
    $wpPostId = $newsletter->getWpPostId();
    $this->assertIsInt($wpPostId);
    $post = $this->wp->getPost($wpPostId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    $GLOBALS['post'] = $post;
  }

  /**
   * @return array{0: int, 1: string}
   */
  private function createAttachment(): array {
    $filename = dirname(__DIR__, 5) . '/_data/600x400.jpg';
    $contents = file_get_contents($filename);
    $this->assertIsString($contents);
    $upload = wp_upload_bits('600x400.jpg', null, $contents);
    $this->assertEmpty($upload['error']);

    $attachmentId = wp_insert_attachment([
      'post_title' => basename($upload['file']),
      'post_content' => '',
      'post_type' => 'attachment',
      'post_mime_type' => 'image/jpeg',
      'guid' => $upload['url'],
    ], $upload['file']);
    $this->assertIsInt($attachmentId);
    $this->attachmentIds[] = $attachmentId;
    require_once ABSPATH . 'wp-admin/includes/image.php';
    $metadata = wp_generate_attachment_metadata($attachmentId, $upload['file']);
    wp_update_attachment_metadata($attachmentId, $metadata);

    return [$attachmentId, $upload['url']];
  }

  private function renderingContext(): \Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context {
    return new \Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context(new \WP_Theme_JSON());
  }

  /**
   * Returns the numeric width/height of the first <img> whose src contains the
   * given needle. A null value means the attribute is absent.
   *
   * @return array{width: ?int, height: ?int}|null
   */
  private function getImageAttributesBySrc(string $html, string $srcNeedle): ?array {
    $processor = new \WP_HTML_Tag_Processor($html);
    while ($processor->next_tag('img')) {
      $src = $processor->get_attribute('src');
      if (!is_string($src) || strpos($src, $srcNeedle) === false) {
        continue;
      }
      $width = $processor->get_attribute('width');
      $height = $processor->get_attribute('height');
      return [
        'width' => (is_string($width) && is_numeric($width)) ? (int)$width : null,
        'height' => (is_string($height) && is_numeric($height)) ? (int)$height : null,
      ];
    }
    return null;
  }

  /**
   * Reads the per-column cell widths and the inter-column gap (padding-left of
   * the non-first columns) from a rendered core/columns row.
   *
   * @return array{widths: int[], gap: int}
   */
  private function getColumnLayout(string $html): array {
    $widths = [];
    $gap = 0;
    $processor = new \WP_HTML_Tag_Processor($html);
    while ($processor->next_tag('td')) {
      $class = (string)$processor->get_attribute('class');
      if (strpos($class, 'email-block-column') === false || strpos($class, 'content') !== false) {
        continue;
      }
      $width = $processor->get_attribute('width');
      $widths[] = (is_string($width) && is_numeric($width)) ? (int)$width : 0;

      $style = (string)$processor->get_attribute('style');
      foreach (explode(';', $style) as $declaration) {
        [$property, $value] = array_pad(explode(':', $declaration, 2), 2, '');
        if (trim($property) === 'padding-left') {
          $gap = max($gap, (int)round((float)str_replace('px', '', trim($value))));
        }
      }
    }
    return ['widths' => $widths, 'gap' => $gap];
  }

  /**
   * Returns the numeric width/height attributes and style of the first <img>.
   * A null width/height means the attribute is absent.
   *
   * @return array{width: ?int, height: ?int, style: ?string}
   */
  private function getImageAttributes(string $html): array {
    $processor = new \WP_HTML_Tag_Processor($html);
    if (!$processor->next_tag('img')) {
      return ['width' => null, 'height' => null, 'style' => null];
    }
    $width = $processor->get_attribute('width');
    $height = $processor->get_attribute('height');
    $style = $processor->get_attribute('style');
    return [
      'width' => (is_string($width) && is_numeric($width)) ? (int)$width : null,
      'height' => (is_string($height) && is_numeric($height)) ? (int)$height : null,
      'style' => is_string($style) ? $style : null,
    ];
  }
}
