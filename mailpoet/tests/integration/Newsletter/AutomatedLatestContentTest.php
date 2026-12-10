<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter;

use MailPoet\Newsletter\AutomatedLatestContent;
use MailPoet\Newsletter\BlockPostQuery;

class AutomatedLatestContentTest extends \MailPoetTest {
  /** @var AutomatedLatestContent */
  public $alc;

  /** @var int[] */
  private $postIds = [];

  public function _before() {
    parent::_before();
    $this->alc = $this->diContainer->get(AutomatedLatestContent::class);
  }

  public function _after() {
    foreach ($this->postIds as $postId) {
      wp_delete_post($postId, true);
    }
    parent::_after();
  }

  public function testItCategorizesTermsToTaxonomies() {
    $args = [
      'terms' => [
        [
          'id' => 1,
          'taxonomy' => 'post_tag',
        ],
        [
          'id' => 2,
          'taxonomy' => 'product_tag',
        ],
        [
          'id' => 3,
          'taxonomy' => 'post_tag',
        ],
      ],
      'inclusionType' => 'include',
    ];

    $query = new BlockPostQuery(['args' => $args]);
    verify($query->getQueryParams()['tax_query'])->equals([
      [
        [
          'taxonomy' => 'post_tag',
          'field' => 'id',
          'terms' => [1, 3],
        ],
        [
          'taxonomy' => 'product_tag',
          'field' => 'id',
          'terms' => [2],
        ],
        'relation' => 'OR',
      ],
    ]);
  }

  public function testItCanExcludeTaxonomies() {
    $args = [
      'terms' => [
        [
          'id' => 7,
          'taxonomy' => 'post_tag',
        ],
        [
          'id' => 8,
          'taxonomy' => 'post_tag',
        ],
      ],
      'inclusionType' => 'exclude',
    ];

    $query = (new BlockPostQuery(['args' => $args]))->getQueryParams()['tax_query'];

    verify($query[0][0]['operator'])->equals('NOT IN');
    verify($query[0]['relation'])->equals('AND');
  }

  public function testItFindsNoPostsForAnUnlistedType() {
    $postId = wp_insert_post([
      'post_title' => 'Reusable block',
      'post_status' => 'publish',
      'post_type' => 'wp_block',
    ]);
    $this->postIds = [$postId, wp_insert_post([
      'post_title' => 'Published post',
      'post_status' => 'publish',
    ])];

    $posts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => 'wp_block']]));
    $manualPosts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => 'wp_block', 'posts' => [$postId]]]));

    verify($posts)->arrayCount(0);
    verify($manualPosts)->arrayCount(0);
  }

  public function testItKeepsTheTypesTheEditorLists() {
    foreach (['post', 'page'] as $postType) {
      $this->postIds[] = wp_insert_post([
        'post_title' => "Published $postType",
        'post_status' => 'publish',
        'post_type' => $postType,
      ]);
      $posts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => $postType, 'posts' => $this->postIds]]));
      verify(array_column($posts, 'post_title'))->arrayContains("Published $postType");
    }
  }

  public function testItKeepsPagesHiddenFromSearch() {
    global $wp_post_types;
    $this->postIds[] = wp_insert_post([
      'post_title' => 'Published page',
      'post_status' => 'publish',
      'post_type' => 'page',
    ]);
    $wp_post_types['page']->exclude_from_search = true;
    try {
      $posts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => 'page', 'posts' => $this->postIds]]));
    } finally {
      $wp_post_types['page']->exclude_from_search = false;
    }
    verify(array_column($posts, 'post_title'))->arrayContains('Published page');
  }

  public function testItKeepsPublicTypesHiddenFromSearch() {
    register_post_type('mailpoet_test_event', ['public' => true, 'exclude_from_search' => true]);
    try {
      $this->postIds[] = wp_insert_post([
        'post_title' => 'Published event',
        'post_status' => 'publish',
        'post_type' => 'mailpoet_test_event',
      ]);
      $posts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => 'mailpoet_test_event', 'posts' => $this->postIds]]));
    } finally {
      unregister_post_type('mailpoet_test_event');
    }
    verify(array_column($posts, 'post_title'))->arrayContains('Published event');
  }

  public function testItKeepsTheProductIdsOfAQuery() {
    $params = (new BlockPostQuery(['args' => ['contentType' => 'wp_block'], 'includeProductIds' => [5]]))->getQueryParams();
    verify($params['post__in'])->equals([5]);
  }

  /**
   * @group woo
   */
  public function testItKeepsProducts() {
    $this->postIds[] = wp_insert_post([
      'post_title' => 'Published product',
      'post_status' => 'publish',
      'post_type' => 'product',
    ]);
    $posts = $this->alc->getPosts(new BlockPostQuery(['args' => ['contentType' => 'product', 'posts' => $this->postIds]]));
    verify(array_column($posts, 'post_title'))->arrayContains('Published product');
  }

  public function testItRendersPasswordProtectedPostContentPerBlockSetting() {
    $postId = wp_insert_post([
      'post_title' => 'Protected post',
      'post_content' => 'Protected body',
      'post_status' => 'publish',
      'post_password' => 'secret',
    ]);
    $this->postIds[] = $postId;
    $posts = [get_post($postId)];
    $block = [
      'type' => 'automatedLatestContentLayout',
      'withLayout' => true,
      'contentType' => 'post',
      'displayType' => 'excerpt',
      'titleFormat' => 'h2',
      'titleAlignment' => 'left',
      'titleIsLink' => false,
      'imageFullWidth' => false,
      'titlePosition' => 'abovePost',
      'featuredImagePosition' => 'none',
      'fullPostFeaturedImagePosition' => 'none',
      'showAuthor' => 'no',
      'showCategories' => 'no',
      'readMoreType' => 'link',
      'readMoreText' => 'Read more',
      'sortBy' => 'newest',
      'showDivider' => false,
    ];

    $rendered = (string)json_encode($this->alc->transformPosts($block, $posts));
    verify($rendered)->stringContainsString('Protected post');
    verify($rendered)->stringNotContainsString('Protected body');

    $rendered = (string)json_encode($this->alc->transformPosts($block + ['passwordProtected' => BlockPostQuery::PASSWORD_PROTECTED_FULL], $posts));
    verify($rendered)->stringContainsString('Protected body');
  }

  public function testItLeavesOutPasswordProtectedPostsWhenTheBlockSaysSo() {
    $this->postIds[] = wp_insert_post([
      'post_title' => 'Protected post',
      'post_status' => 'publish',
      'post_password' => 'secret',
    ]);
    $this->postIds[] = wp_insert_post([
      'post_title' => 'Public post',
      'post_status' => 'publish',
    ]);

    // The Posts block sends the IDs the user picked, the ALC block only its filters.
    foreach ([['posts' => $this->postIds], []] as $selection) {
      $args = $selection + ['contentType' => 'post', 'amount' => 10];
      $titles = array_column($this->alc->getPosts(new BlockPostQuery(['args' => $args])), 'post_title');
      verify($titles)->arrayContains('Protected post');

      $args['passwordProtected'] = BlockPostQuery::PASSWORD_PROTECTED_EXCLUDE;
      $titles = array_column($this->alc->getPosts(new BlockPostQuery(['args' => $args])), 'post_title');
      verify($titles)->arrayContains('Public post');
      verify($titles)->arrayNotContains('Protected post');
    }
  }
}
