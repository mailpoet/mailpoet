<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter\Editor;

use MailPoet\Newsletter\Editor\PostTransformerContentsExtractor;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\WP\Functions as WPFunctions;

class PostTransformerContentsExtractorTest extends \MailPoetTest {
  /** @var WPFunctions */
  private $wp;

  /** @var int */
  private $postId;

  private int $attachmentId = 0;

  public function _before() {
    parent::_before();
    $this->wp = new WPFunctions();
    $this->postId = (int)$this->wp->wpInsertPost([
      'post_title' => 'Post with a read more link',
      'post_content' => 'Body',
      'post_status' => 'publish',
      'post_type' => 'post',
    ]);
  }

  public function testItEscapesTheReadMoreLinkText(): void {
    $extractor = new PostTransformerContentsExtractor([
      'displayType' => 'excerpt',
      'imageFullWidth' => false,
      'readMoreType' => 'link',
      'readMoreText' => 'Read <b>more</b>',
    ]);

    $content = $extractor->getContent($this->getPost(), false, 'excerpt');
    $html = implode('', array_column($content, 'text'));

    verify($html)->stringContainsString('Read &lt;b&gt;more&lt;/b&gt;</a>');
    verify($html)->stringNotContainsString('<b>more</b>');
  }

  public function testItKeepsTheAuthorLabelEscapedThroughThePostPipeline(): void {
    $extractor = new PostTransformerContentsExtractor([
      'displayType' => 'full',
      'imageFullWidth' => false,
      'readMoreType' => 'none',
      'showAuthor' => 'aboveText',
      'authorPrecededBy' => '<b>By</b>',
    ]);

    $content = $extractor->getContent($this->getPost(), false, 'full');
    $html = implode('', array_column($content, 'text'));

    verify($html)->stringContainsString('&lt;b&gt;By&lt;/b&gt;');
    verify($html)->stringNotContainsString('<b>By</b>');
  }

  public function testItDisablesShortcodesInPostContentAndTitle(): void {
    $this->wp->wpUpdatePost([
      'ID' => $this->postId,
      'post_title' => '<a href="https://example.com/?e=[subscriber:email]">Title</a>',
      'post_content' => '<p>Hello [su[x]bscriber:email]</p>'
        . '<img src="https://example.com/p?e=[su[x]bscriber:email]&amp;m=&#91;link:subscription_manage_url&#93;">',
    ]);
    $extractor = new PostTransformerContentsExtractor([
      'displayType' => 'full',
      'imageFullWidth' => false,
      'readMoreType' => 'none',
      'titleFormat' => 'h1',
      'titleAlignment' => 'left',
      'titleIsLink' => false,
    ]);

    $post = $this->getPost();
    $blocks = $extractor->getContent($post, false, 'full');
    $blocks[] = $extractor->getTitle($post);
    $images = array_values(array_filter($blocks, fn(array $block): bool => $block['type'] === 'image'));
    verify($images)->arrayCount(1);
    verify($images[0]['src'])->stringStartsWith('https://example.com/p?e=');

    $shortcodes = $this->diContainer->get(Shortcodes::class);
    foreach ($blocks as $block) {
      verify($shortcodes->extract($block['text'] ?? $block['src']))->false();
    }
  }

  public function testItDisablesShortcodesInTheFeaturedImageAltText(): void {
    $this->wp->wpUpdatePost(['ID' => $this->postId, 'post_title' => 'Title [subscriber:email]']);
    $upload = wp_upload_bits('600x400.jpg', null, (string)file_get_contents(dirname(__DIR__, 3) . '/_data/600x400.jpg'));
    $this->attachmentId = (int)wp_insert_attachment([
      'post_title' => 'Image',
      'post_content' => '',
      'post_mime_type' => 'image/jpeg',
    ], $upload['file']);
    set_post_thumbnail($this->postId, $this->attachmentId);
    $extractor = new PostTransformerContentsExtractor(['imageFullWidth' => false]);

    $image = $extractor->getFeaturedImage($this->getPost());

    $this->assertIsArray($image);
    $alt = $image['alt'];
    $this->assertIsString($alt);
    verify($this->diContainer->get(Shortcodes::class)->extract($alt))->false();
    verify(str_replace("\u{2060}", '', $alt))->same('Title [subscriber:email]');
  }

  public function _after() {
    if ($this->attachmentId) {
      $this->wp->wpDeletePost($this->attachmentId, true);
    }
    $this->wp->wpDeletePost($this->postId, true);
    parent::_after();
  }

  private function getPost(): \WP_Post {
    $post = $this->wp->getPost($this->postId);
    $this->assertInstanceOf(\WP_Post::class, $post);
    return $post;
  }
}
