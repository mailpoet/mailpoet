<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Newsletter\NewsletterLock;
use MailPoet\Newsletter\NewsletterSaveController;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Options\NewsletterOptionsRepository;
use MailPoet\Newsletter\Sending\SendingQueuesRepository;
use MailPoet\Test\DataFactories\Newsletter;
use MailPoet\Test\DataFactories\Segment;
use MailPoetVendor\Carbon\Carbon;

require_once __DIR__ . '/AbilitiesTestHelper.php';

/**
 * @phpstan-type ReadDraft array{editable: bool, reason: ?string, blocks: ?array<int, array<string, mixed>>, subject: string, preheader: string, status: string, list_ids: int[], version: string}
 */
class NewsletterDraftEditingAbilitiesTest extends \MailPoetTest {
  private const ALL_BLOCK_TYPES = [
    ['type' => 'heading', 'text' => 'Title & more', 'level' => 1, 'align' => 'center', 'text_color' => '#111111', 'background_color' => '#eeeeee'],
    ['type' => 'heading', 'text' => 'Default level'],
    ['type' => 'paragraph', 'text' => 'Some <strong>bold</strong> and a <a href="https://example.com/a?b=1&amp;c=2">link</a>', 'align' => 'right', 'text_color' => '#222222'],
    ['type' => 'image', 'url' => 'https://example.com/a.png', 'alt' => 'Alt "quoted"'],
    ['type' => 'button', 'text' => 'Read', 'url' => 'https://example.com/read?a=1&b=2', 'align' => 'center', 'text_color' => '#ffffff', 'background_color' => '#0a7d33'],
    ['type' => 'list', 'items' => ['One', 'Two <em>em</em>'], 'ordered' => true, 'text_color' => '#333333'],
    ['type' => 'quote', 'text' => 'Quoted', 'background_color' => '#fafafa'],
    ['type' => 'spacer', 'height' => 30],
    ['type' => 'section', 'background_color' => '#eef2ff', 'text_color' => '#111144', 'blocks' => [
      ['type' => 'paragraph', 'text' => 'Inside'],
      ['type' => 'button', 'text' => 'Go', 'url' => 'https://example.com/go'],
      ['type' => 'separator', 'color' => '#111144'],
      ['type' => 'social_links', 'links' => [['service' => 'x', 'url' => 'https://x.com/mailpoet']]],
    ]],
    ['type' => 'image', 'url' => 'https://example.com/b.png', 'alt' => 'Linked', 'link' => 'https://example.com/b?x=1&y=2', 'width' => 300],
    ['type' => 'separator'],
    ['type' => 'separator', 'color' => '#cf2e2e'],
    ['type' => 'columns', 'columns' => [
      ['blocks' => [['type' => 'heading', 'text' => 'Left', 'level' => 3], ['type' => 'image', 'url' => 'https://example.com/c.png', 'alt' => 'C', 'width' => 150]]],
      ['blocks' => [['type' => 'paragraph', 'text' => 'Middle'], ['type' => 'separator']]],
      ['blocks' => [['type' => 'video', 'url' => 'https://vimeo.com/76979871']]],
    ]],
    ['type' => 'social_links', 'links' => [
      ['service' => 'facebook', 'url' => 'https://facebook.com/mailpoet?a=1&b=--2'],
      ['service' => 'instagram', 'url' => 'https://instagram.com/mailpoet'],
    ]],
    ['type' => 'preformatted', 'text' => "  Line one\n    Line <strong>two</strong> &amp; more", 'text_color' => '#111111'],
    ['type' => 'table', 'rows' => [['Name', 'Price'], ['Tea', '<strong>3</strong>'], ['', 'empty first cell'], ['Total', '3']], 'header' => true, 'footer' => true, 'caption' => 'Prices'],
    ['type' => 'table', 'rows' => [['Only', 'body']]],
    ['type' => 'site_title', 'level' => 2, 'align' => 'center'],
    ['type' => 'site_logo', 'width' => 120, 'align' => 'center'],
    ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10'],
  ];

  /** @var NewslettersRepository */
  private $newslettersRepository;

  public function _before(): void {
    $this->newslettersRepository = $this->diContainer->get(NewslettersRepository::class);
    AbilitiesTestHelper::registerAll();
    wp_set_current_user((int)$this->tester->createWordPressUser('editing-editor@example.com', 'editor'));
  }

  public function _after(): void {
    AbilitiesTestHelper::unregisterAll();
    wp_set_current_user(0);
    $this->tester->deleteCreatedUsers();
    parent::_after();
  }

  public function testGetReturnsTheBlocksADraftWasCreatedWith(): void {
    $list = (new Segment())->withName('Readers')->create();
    $created = $this->createDraft(['list_ids' => [(int)$list->getId()], 'preheader' => 'Pre']);

    $draft = $this->get($created['id']);

    verify($draft['editable'])->true();
    verify($draft['reason'])->null();
    verify($draft['blocks'])->equals(self::ALL_BLOCK_TYPES);
    verify($draft['subject'])->equals('Original');
    verify($draft['preheader'])->equals('Pre');
    verify($draft['list_ids'])->equals([$list->getId()]);
    verify($draft['version'])->equals($created['version']);
    verify($this->diContainer->get(SendingQueuesRepository::class)->findAll())->empty();
  }

  public function testGetReadsADraftSavedByAUserWithoutUnfilteredHtml(): void {
    $user = wp_get_current_user();
    $user->add_cap('unfiltered_html', false);
    // Setting the same user again is a no-op, and kses only turns on when the user changes.
    wp_set_current_user(0);
    wp_set_current_user($user->ID);
    verify(has_filter('content_save_pre', 'wp_filter_post_kses'))->notEquals(false);

    $draft = $this->get($this->createDraft()['id']);

    verify($draft['blocks'])->equals(self::ALL_BLOCK_TYPES);
  }

  public function testUpdateReplacesTheContentAndKeepsTheDraftAsADraft(): void {
    $list = (new Segment())->withName('Readers')->create();
    $oldList = (new Segment())->withName('Old readers')->create();
    $created = $this->createDraft(['list_ids' => [(int)$oldList->getId()]]);

    $updated = $this->update($created['id'], [
      'version' => $created['version'],
      'subject' => 'Changed',
      'preheader' => 'Changed pre',
      'blocks' => [['type' => 'paragraph', 'text' => 'Back\\slash [subscriber:email]']],
      'list_ids' => [(int)$list->getId()],
    ]);

    $this->assertIsArray($updated);
    verify($updated['subject'])->equals('Changed');
    verify($updated['status'])->equals('draft');
    verify($updated['list_ids'])->equals([$list->getId()]);
    verify((string)wp_json_encode($updated['warnings']))->stringContainsString('blocks[0]');
    verify($updated['version'])->notEquals($created['version']);
    verify(get_post_field('post_title', $created['wp_post_id']))->equals('Changed');
    verify(get_post_status($created['wp_post_id']))->equals('draft');
    $draft = $this->get($created['id']);
    verify($draft['blocks'])->equals([['type' => 'paragraph', 'text' => 'Back\\slash']]);
    verify($draft['preheader'])->equals('Changed pre');
  }

  public function testUpdateKeepsACampaignNameAPersonPicked(): void {
    $created = $this->createDraft();
    wp_update_post(['ID' => $created['wp_post_id'], 'post_title' => 'My campaign']);

    $updated = $this->update($created['id'], ['version' => $this->get($created['id'])['version'], 'subject' => 'New subject']);

    $this->assertIsArray($updated);
    verify($updated['subject'])->equals('New subject');
    verify(get_post_field('post_title', $created['wp_post_id']))->equals('My campaign');
  }

  public function testUpdateChangesOnlyTheFieldsItIsGiven(): void {
    $list = (new Segment())->withName('Readers')->create();
    $created = $this->createDraft(['list_ids' => [(int)$list->getId()], 'preheader' => 'Pre']);

    $updated = $this->update($created['id'], ['version' => $created['version'], 'subject' => 'Only subject']);
    $this->assertIsArray($updated);
    $draft = $this->get($created['id']);
    verify($draft['blocks'])->equals(self::ALL_BLOCK_TYPES);
    verify($draft['subject'])->equals('Only subject');
    verify($draft['preheader'])->equals('Pre');
    verify($draft['list_ids'])->equals([$list->getId()]);

    $table = $this->entityManager->getClassMetadata(NewsletterEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("UPDATE $table SET updated_at = '2026-01-01 10:00:00' WHERE id = ?", [$created['id']]);
    $this->entityManager->clear();
    $updated = $this->update($created['id'], ['version' => $draft['version'], 'blocks' => [['type' => 'paragraph', 'text' => 'Only blocks']]]);
    $this->assertIsArray($updated);
    $this->entityManager->clear();
    $newsletter = $this->newslettersRepository->findOneById($created['id']);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    verify($newsletter->getUpdatedAt())->greaterThan(new Carbon('2026-01-02'));
    $draft = $this->get($created['id']);
    verify($draft['blocks'])->equals([['type' => 'paragraph', 'text' => 'Only blocks']]);
    verify($draft['subject'])->equals('Only subject');
    verify(get_post_field('post_title', $created['wp_post_id']))->equals('Only subject');
  }

  public function testADraftSavedByTheEditorCanStillBeRead(): void {
    $created = $this->createDraft();
    // Based on a real save. The editor writes alignment, apostrophes and some attributes
    // differently from this ability.
    $saved = '<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)"><!-- wp:heading {"level":3,"style":{"typography":{"textAlign":"left"}}} -->
<h3 class="wp-block-heading has-text-align-left">What\'s new > here</h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"style":{"color":{"text":"#333333","background":"#e7f5ff"},"typography":{"textAlign":"right"}}} -->
<p class="has-text-align-right has-text-color has-background" style="color:#333333;background-color:#e7f5ff">Edited in the editor</p>
<!-- /wp:paragraph -->

<!-- wp:list {"style":{"color":{"text":"#7a003c"}}} -->
<ul style="color:#7a003c" class="wp-block-list has-text-color"><!-- wp:list-item -->
<li>Item</li>
<!-- /wp:list-item --></ul>
<!-- /wp:list -->

<!-- wp:group {"style":{"color":{"background":"#eef2ff","text":"#111144"},"spacing":{"padding":{"top":"20px","right":"20px","bottom":"20px","left":"20px"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group has-text-color has-background" style="color:#111144;background-color:#eef2ff;padding-top:20px;padding-right:20px;padding-bottom:20px;padding-left:20px"><!-- wp:paragraph -->
<p>Inside</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group --></div>
<!-- /wp:group -->';
    $this->setContent($created['wp_post_id'], $saved);

    verify($this->get($created['id'])['blocks'])->equals([
      ['type' => 'heading', 'text' => "What's new > here", 'level' => 3, 'align' => 'left'],
      ['type' => 'paragraph', 'text' => 'Edited in the editor', 'align' => 'right', 'text_color' => '#333333', 'background_color' => '#e7f5ff'],
      ['type' => 'list', 'items' => ['Item'], 'text_color' => '#7a003c'],
      ['type' => 'section', 'background_color' => '#eef2ff', 'text_color' => '#111144', 'blocks' => [['type' => 'paragraph', 'text' => 'Inside']]],
    ]);
  }

  public function testBlocksInsertedInTheEditorCanBeRead(): void {
    $created = $this->createDraft();
    // Based on real saves of blocks inserted in the email editor.
    $saved = '<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"constrained"}} -->
<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)"><!-- wp:separator -->
<hr class="wp-block-separator has-alpha-channel-opacity"/>
<!-- /wp:separator -->

<!-- wp:separator {"style":{"color":{"background":"#cf2e2e"}}} -->
<hr class="wp-block-separator has-text-color has-alpha-channel-opacity has-background" style="background-color:#cf2e2e;color:#cf2e2e"/>
<!-- /wp:separator -->

<!-- wp:social-links {"openInNewTab":true,"align":"center","className":"is-style-logos-only"} -->
<ul class="wp-block-social-links aligncenter is-style-logos-only"><!-- wp:social-link {"url":"https://www.facebook.com/WordPress/?a=1\u0026b=\u002d\u002d2","service":"facebook"} /-->

<!-- wp:social-link {"url":"https://x.com/WordPress","service":"x"} /--></ul>
<!-- /wp:social-links -->

<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>A</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:paragraph -->
<p>B</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:image {"width":"300px","linkDestination":"custom"} -->
<figure class="wp-block-image is-resized"><a href="https://example.com/go"><img src="https://example.com/a.png" alt="A" style="width:300px;height:auto"/></a></figure>
<!-- /wp:image -->

<!-- wp:preformatted -->
<pre class="wp-block-preformatted">a<br>b <strong>c</strong></pre>
<!-- /wp:preformatted -->

<!-- wp:table -->
<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th>H1</th><th>H2</th></tr></thead><tbody><tr><td>a</td><td>b</td></tr></tbody><tfoot><tr><td>f1</td><td>f2</td></tr></tfoot></table><figcaption class="wp-element-caption">Cap</figcaption></figure>
<!-- /wp:table -->

<!-- wp:site-title {"level":2,"style":{"typography":{"textAlign":"center"}}} /-->

<!-- wp:site-logo {"width":120,"align":"center"} /-->

<!-- wp:embed {"url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ","type":"video","providerNameSlug":"youtube"} -->
<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">
https://www.youtube.com/watch?v=dQw4w9WgXcQ
</div></figure>
<!-- /wp:embed --></div>
<!-- /wp:group -->';
    $this->setContent($created['wp_post_id'], $saved);

    verify($this->get($created['id'])['blocks'])->equals([
      ['type' => 'separator'],
      ['type' => 'separator', 'color' => '#cf2e2e'],
      ['type' => 'social_links', 'links' => [
        ['service' => 'facebook', 'url' => 'https://www.facebook.com/WordPress/?a=1&b=--2'],
        ['service' => 'x', 'url' => 'https://x.com/WordPress'],
      ]],
      ['type' => 'columns', 'columns' => [
        ['blocks' => [['type' => 'paragraph', 'text' => 'A']]],
        ['blocks' => [['type' => 'paragraph', 'text' => 'B']]],
      ]],
      ['type' => 'image', 'url' => 'https://example.com/a.png', 'alt' => 'A', 'link' => 'https://example.com/go', 'width' => 300],
      ['type' => 'preformatted', 'text' => "a\nb <strong>c</strong>"],
      ['type' => 'table', 'rows' => [['H1', 'H2'], ['a', 'b'], ['f1', 'f2']], 'header' => true, 'footer' => true, 'caption' => 'Cap'],
      ['type' => 'site_title', 'level' => 2, 'align' => 'center'],
      ['type' => 'site_logo', 'width' => 120, 'align' => 'center'],
      ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    ]);
  }

  /**
   * A person can save these in the editor. They go beyond the format, so the draft can't be
   * edited, and reading it must not fail.
   */
  public function testNewBlocksWithSettingsTheFormatCannotHoldMakeADraftNotEditable(): void {
    $column = "<!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column -->";
    $blocks = [
      'one column' => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">$column</div>\n<!-- /wp:columns -->",
      'four columns' => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">" . str_repeat($column, 4) . "</div>\n<!-- /wp:columns -->",
      'empty column' => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">$column<!-- wp:column -->\n<div class=\"wp-block-column\"></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
      'column width' => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">$column<!-- wp:column {\"width\":\"66.66%\"} -->\n<div class=\"wp-block-column\" style=\"flex-basis:66.66%\"><!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
      'section in a column' => "<!-- wp:columns -->\n<div class=\"wp-block-columns\">$column<!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
      'wide separator' => "<!-- wp:separator {\"className\":\"is-style-wide\"} -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity is-style-wide\"/>\n<!-- /wp:separator -->",
      'unknown service' => "<!-- wp:social-links {\"openInNewTab\":true,\"align\":\"center\",\"className\":\"is-style-logos-only\"} -->\n<ul class=\"wp-block-social-links aligncenter is-style-logos-only\"><!-- wp:social-link {\"url\":\"https://myspace.com/a\",\"service\":\"myspace\"} /--></ul>\n<!-- /wp:social-links -->",
      'social link without url' => "<!-- wp:social-links {\"openInNewTab\":true,\"align\":\"center\",\"className\":\"is-style-logos-only\"} -->\n<ul class=\"wp-block-social-links aligncenter is-style-logos-only\"><!-- wp:social-link {\"service\":\"x\"} /--></ul>\n<!-- /wp:social-links -->",
      'empty social links' => "<!-- wp:social-links {\"openInNewTab\":true,\"align\":\"center\",\"className\":\"is-style-logos-only\"} -->\n<ul class=\"wp-block-social-links aligncenter is-style-logos-only\"></ul>\n<!-- /wp:social-links -->",
      'image in percent' => "<!-- wp:image {\"width\":\"50%\"} -->\n<figure class=\"wp-block-image is-resized\"><img src=\"https://example.com/a.png\" alt=\"A\" style=\"width:50%;height:auto\"/></figure>\n<!-- /wp:image -->",
      'empty table' => "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"></table></figure>\n<!-- /wp:table -->",
      'table cell alignment' => "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"><tbody><tr><td class=\"has-text-align-center\" data-align=\"center\">a</td></tr></tbody></table></figure>\n<!-- /wp:table -->",
      'other video host' => "<!-- wp:embed {\"url\":\"https://example.com/video\",\"type\":\"video\",\"providerNameSlug\":\"example\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-example wp-block-embed-example\"><div class=\"wp-block-embed__wrapper\">\nhttps://example.com/video\n</div></figure>\n<!-- /wp:embed -->",
      'site title as paragraph' => '<!-- wp:site-title {"level":0} /-->',
      'wide site title' => '<!-- wp:site-title {"align":"wide"} /-->',
    ];
    $created = $this->createDraft();
    $group = '<!-- wp:group {"style":{"spacing":{"padding":{"right":"var:preset|spacing|40","left":"var:preset|spacing|40"}}},"layout":{"type":"constrained"}} -->' . "\n"
      . '<div class="wp-block-group" style="padding-right:var(--wp--preset--spacing--40);padding-left:var(--wp--preset--spacing--40)">%s</div>' . "\n"
      . '<!-- /wp:group -->';

    foreach ($blocks as $name => $block) {
      $this->setContent($created['wp_post_id'], sprintf($group, $block));
      $draft = $this->get($created['id']);
      verify($draft['blocks'])->null($name);
      verify($draft['editable'])->false($name);
    }
  }

  public function testUpdateIsRefusedWhenThePersonChangedTheDraftSinceItWasRead(): void {
    $created = $this->createDraft();
    $content = str_replace('Inside', 'Edited by a person', $this->getPostContent($created['wp_post_id']));
    $this->setContent($created['wp_post_id'], $content);

    $result = $this->update($created['id'], ['version' => $created['version'], 'blocks' => [['type' => 'paragraph', 'text' => 'Agent']]]);

    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('mailpoet_draft_changed');
    verify($this->getPostContent($created['wp_post_id']))->stringContainsString('Edited by a person');
  }

  public function testUpdateIsRefusedWhenThePersonChangedTheListsSinceItWasRead(): void {
    $list = (new Segment())->withName('Chosen by a person')->create();
    $created = $this->createDraft();
    $this->diContainer->get(NewsletterSaveController::class)->save(['id' => $created['id'], 'segments' => [['id' => (int)$list->getId()]]]);

    $result = $this->update($created['id'], ['version' => $created['version'], 'subject' => 'Changed']);

    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('mailpoet_draft_changed');
  }

  public function testUpdateWritesNothingWhenTheInputIsInvalid(): void {
    $created = $this->createDraft();

    $result = $this->update($created['id'], [
      'version' => $created['version'],
      'subject' => 'Changed',
      'blocks' => [['type' => 'heading']],
    ]);

    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('mailpoet_invalid_input');
    $draft = $this->get($created['id']);
    verify($draft['subject'])->equals('Original');
    verify($draft['version'])->equals($created['version']);
  }

  public function testADraftWithContentTheFormatCannotHoldIsNotEditable(): void {
    $created = $this->createDraft();
    $content = str_replace('<p>Inside</p>', '<p>Inside <!--[mailpoet/subscriber-firstname]--></p>', $this->getPostContent($created['wp_post_id']));
    $this->setContent($created['wp_post_id'], $content);

    $draft = $this->get($created['id']);
    $result = $this->update($created['id'], ['version' => $draft['version'], 'blocks' => [['type' => 'paragraph', 'text' => 'Agent']]]);

    verify($draft['editable'])->false();
    verify($draft['blocks'])->null();
    verify($draft['reason'])->notEmpty();
    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('mailpoet_draft_not_editable');
    verify($this->getPostContent($created['wp_post_id']))->equals($content);
  }

  public function testADraftWithoutTheWrappingGroupIsNotEditable(): void {
    $created = $this->createDraft();
    $this->setContent($created['wp_post_id'], "<!-- wp:paragraph -->\n<p>No wrapping group</p>\n<!-- /wp:paragraph -->");

    verify($this->get($created['id'])['blocks'])->null();
  }

  public function testContentOutsideTheBlocksMakesADraftNotEditable(): void {
    $created = $this->createDraft();
    $this->setContent($created['wp_post_id'], '<p>Text outside any block</p>' . "\n\n" . $this->getPostContent($created['wp_post_id']));

    verify($this->get($created['id'])['blocks'])->null();
  }

  public function testUnfinishedHtmlInABlockMakesADraftNotEditable(): void {
    $created = $this->createDraft();
    $content = str_replace('<p>Inside</p>', '<p>Inside</p><textarea>kept text', $this->getPostContent($created['wp_post_id']));
    $this->setContent($created['wp_post_id'], $content);

    verify($this->get($created['id'])['blocks'])->null();
  }

  public function testABlockWithMoreStylingThanTheFormatHoldsMakesADraftNotEditable(): void {
    $created = $this->createDraft();
    $content = str_replace(
      "<!-- wp:paragraph -->\n<p>Inside</p>",
      '<!-- wp:paragraph {"fontSize":"small"} -->' . "\n" . '<p class="has-small-font-size">Inside</p>',
      $this->getPostContent($created['wp_post_id'])
    );
    $this->setContent($created['wp_post_id'], $content);

    verify($this->get($created['id'])['blocks'])->null();
  }

  public function testABlockTheInputSchemaRejectsMakesADraftNotEditable(): void {
    $created = $this->createDraft();
    $content = str_replace(
      '<!-- wp:heading -->' . "\n" . '<h2 class="wp-block-heading">Default level</h2>' . "\n" . '<!-- /wp:heading -->',
      '<!-- wp:heading {"level":4} -->' . "\n" . '<h4 class="wp-block-heading">Default level</h4>' . "\n" . '<!-- /wp:heading -->',
      $this->getPostContent($created['wp_post_id'])
    );
    $this->setContent($created['wp_post_id'], $content);

    verify($this->get($created['id'])['blocks'])->null();
  }

  public function testASentNewsletterIsNotEditable(): void {
    $created = $this->createDraft();
    $this->getNewsletter($created['id'])->setStatus(NewsletterEntity::STATUS_SENT);
    $this->entityManager->flush();

    $draft = $this->get($created['id']);
    $result = $this->update($created['id'], ['version' => $draft['version'], 'subject' => 'Changed']);

    verify($draft['editable'])->false();
    verify($draft['status'])->equals('sent');
    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('mailpoet_draft_not_editable');
    verify($this->get($created['id'])['subject'])->equals('Original');
  }

  public function testUpdateSeesWhatAnotherRequestChanged(): void {
    global $wpdb;
    $scheduled = $this->createDraft();
    $edited = $this->createDraft();
    // Direct queries leave the loaded entities and the post cache as they are, like another request does.
    $newslettersTable = $this->newslettersRepository->getTableName();
    $wpdb->update($newslettersTable, ['status' => NewsletterEntity::STATUS_SCHEDULED], ['id' => $scheduled['id']]);
    $content = str_replace('Inside', 'Edited by a person', $this->getPostContent($edited['wp_post_id']));
    $wpdb->update($wpdb->posts, ['post_content' => $content], ['ID' => $edited['wp_post_id']]);
    $toLists = $this->createDraft();
    $optionsTable = $this->diContainer->get(NewsletterOptionsRepository::class)->getTableName();
    $wpdb->update($optionsTable, ['value' => '0'], ['newsletter_id' => $toLists['id'], 'value' => '1']);

    $scheduledResult = $this->update($scheduled['id'], ['version' => $scheduled['version'], 'subject' => 'Changed']);
    $editedResult = $this->update($edited['id'], ['version' => $edited['version'], 'subject' => 'Changed']);
    $toListsResult = $this->update($toLists['id'], ['version' => $toLists['version'], 'subject' => 'Changed']);

    $this->assertInstanceOf(\WP_Error::class, $scheduledResult);
    verify($scheduledResult->get_error_code())->equals('mailpoet_draft_not_editable');
    $this->assertInstanceOf(\WP_Error::class, $editedResult);
    verify($editedResult->get_error_code())->equals('mailpoet_draft_changed');
    $this->assertInstanceOf(\WP_Error::class, $toListsResult);
    verify($toListsResult->get_error_code())->equals('mailpoet_draft_changed');
  }

  public function testUpdateHoldsTheNewsletterLockWhileItSaves(): void {
    global $wpdb;
    $created = $this->createDraft();
    $lockName = $this->diContainer->get(NewsletterLock::class)->getName('newsletter_' . $created['id']);
    $isFree = null;
    $check = function () use (&$isFree, $wpdb, $lockName): void {
      $isFree = $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lockName));
    };
    add_action('post_updated', $check);

    $this->update($created['id'], ['version' => $created['version'], 'blocks' => [['type' => 'paragraph', 'text' => 'Agent']]]);

    remove_action('post_updated', $check);
    verify($isFree)->equals('0');
  }

  public function testADraftWithASendingQueueIsNotEditable(): void {
    $created = $this->createDraft();
    $withQueue = (new Newsletter())->withDraftStatus()->withWpPostId($created['wp_post_id'])->withSendingQueue()->create();

    $draft = $this->get((int)$withQueue->getId());

    verify($draft['status'])->equals('draft');
    verify($draft['blocks'])->notNull();
    verify($draft['editable'])->false();
  }

  public function testOnlyStandardBlockEditorNewslettersAreFound(): void {
    $created = $this->createDraft();
    $trashed = $this->createDraft();
    $this->getNewsletter($trashed['id'])->setDeletedAt(new Carbon());
    $this->getNewsletter($created['id'])->setType(NewsletterEntity::TYPE_AUTOMATION);
    $this->entityManager->flush();
    $legacy = (new Newsletter())->withDraftStatus()->create();

    foreach ([$legacy->getId(), $trashed['id'], $created['id']] as $id) {
      $result = $this->ability('mailpoet/get-newsletter-draft')->execute(['id' => (int)$id]);
      $this->assertInstanceOf(\WP_Error::class, $result);
      verify($result->get_error_code())->equals('mailpoet_draft_not_found');
    }
  }

  /**
   * @dataProvider editorLockProvider
   */
  public function testUpdateIsRefusedWhileTheDraftIsOpenInTheEditor(bool $sameUser, int $lockAge, bool $refused): void {
    $created = $this->createDraft();
    $lockUser = $sameUser ? get_current_user_id() : (int)$this->tester->createWordPressUser('editing-other@example.com', 'editor');
    update_post_meta($created['wp_post_id'], '_edit_lock', (time() - $lockAge) . ':' . $lockUser);

    $result = $this->update($created['id'], ['version' => $created['version'], 'subject' => 'Changed', 'blocks' => [['type' => 'paragraph', 'text' => 'Agent']]]);

    if ($refused) {
      $this->assertInstanceOf(\WP_Error::class, $result);
      verify($result->get_error_code())->equals('mailpoet_draft_open_in_editor');
      verify($this->getNewsletter($created['id'])->getSubject())->equals('Original');
      verify($this->getPostContent($created['wp_post_id']))->stringNotContainsString('Agent');
    } else {
      $this->assertIsArray($result);
      verify($result['subject'])->equals('Changed');
    }
  }

  public function editorLockProvider(): array {
    return [
      'another user has it open' => [false, 10, true],
      'the same user has it open' => [true, 10, true],
      'the lock is stale' => [true, 151, false],
    ];
  }

  public function testUsersWhoCannotManageEmailsAreRefused(): void {
    $created = $this->createDraft();
    wp_set_current_user((int)$this->tester->createWordPressUser('editing-author@example.com', 'author'));

    $read = $this->ability('mailpoet/get-newsletter-draft')->execute(['id' => $created['id']]);
    $write = $this->update($created['id'], ['version' => $created['version'], 'subject' => 'Changed']);

    $this->assertInstanceOf(\WP_Error::class, $read);
    verify($read->get_error_code())->equals('ability_invalid_permissions');
    $this->assertInstanceOf(\WP_Error::class, $write);
    verify($write->get_error_code())->equals('ability_invalid_permissions');
  }

  /**
   * @param array<string, mixed> $input
   * @return array{id: int, wp_post_id: int, version: string}
   */
  private function createDraft(array $input = []): array {
    $result = $this->ability('mailpoet/create-newsletter-draft')->execute(array_merge([
      'subject' => 'Original',
      'blocks' => self::ALL_BLOCK_TYPES,
    ], $input));
    $this->assertIsArray($result);
    /** @var array{id: int, wp_post_id: int, version: string} $result */
    return $result;
  }

  /** @return ReadDraft */
  private function get(int $id): array {
    $result = $this->ability('mailpoet/get-newsletter-draft')->execute(['id' => $id]);
    $this->assertIsArray($result);
    /** @var ReadDraft $result */
    return $result;
  }

  /**
   * @param array<string, mixed> $input
   * @return mixed
   */
  private function update(int $id, array $input) {
    return $this->ability('mailpoet/update-newsletter-draft')->execute(array_merge(['id' => $id], $input));
  }

  private function setContent(int $postId, string $content): void {
    wp_update_post(wp_slash(['ID' => $postId, 'post_content' => $content]));
  }

  private function getNewsletter(int $id): NewsletterEntity {
    $newsletter = $this->newslettersRepository->findOneById($id);
    $this->assertInstanceOf(NewsletterEntity::class, $newsletter);
    return $newsletter;
  }

  private function ability(string $name): \WP_Ability {
    $ability = wp_get_ability($name);
    $this->assertInstanceOf(\WP_Ability::class, $ability);
    return $ability;
  }

  private function getPostContent(int $postId): string {
    $content = get_post_field('post_content', $postId);
    $this->assertIsString($content);
    return $content;
  }
}
