<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\NewsletterDraftBlocks;
use MailPoet\Abilities\NewsletterDrafts;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Options\NewsletterOptionsRepository;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\SegmentsSimpleListRepository;
use MailPoet\Segments\WooCommerce;
use MailPoet\Test\DataFactories\Newsletter;
use MailPoet\Test\DataFactories\Segment;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

require_once __DIR__ . '/AbilitiesTestHelper.php';

/**
 * @phpstan-type DraftOptions array{lists: array<int, array<string, mixed>>, site_colors: array<int, array<string, string>>, recent_drafts: array<int, array<string, mixed>>}
 */
class NewsletterDraftOptionsAbilityTest extends \MailPoetTest {
  private const ABILITY = 'mailpoet/get-newsletter-draft-options';

  public function _before(): void {
    AbilitiesTestHelper::registerAll();
    wp_set_current_user((int)$this->tester->createWordPressUser('options-editor@example.com', 'editor'));
  }

  public function _after(): void {
    AbilitiesTestHelper::unregisterAll();
    wp_clean_theme_json_cache();
    wp_set_current_user(0);
    $this->tester->deleteCreatedUsers();
    parent::_after();
  }

  public function testItListsSegmentsWithSubscribedCountsAndNoSubscriberData(): void {
    $list = (new Segment())->withName('Weekly readers')->create();
    (new Subscriber())->withEmail('options-reader@example.com')->withSegments([$list])->create();

    $result = $this->execute();

    $lists = array_column($result['lists'], null, 'name');
    verify($lists['Weekly readers'])->equals([
      'id' => (int)$list->getId(),
      'name' => 'Weekly readers',
      'type' => 'default',
      'subscribers' => 1,
    ]);
    verify((string)wp_json_encode($result))->stringNotContainsString('options-reader@example.com');
  }

  public function testItReturnsOnlyTheHexColorsOfTheSitePalette(): void {
    add_filter('wp_theme_json_data_theme', function ($data) {
      return $data->update_with([
        'version' => 3,
        'settings' => ['color' => ['palette' => [
          ['name' => 'Brand', 'slug' => 'brand', 'color' => '#0a7d33'],
          ['name' => 'Variable', 'slug' => 'variable', 'color' => 'var(--brand)'],
        ]]],
      ]);
    });
    wp_clean_theme_json_cache();

    $result = $this->execute();

    verify($result['site_colors'])->equals([['name' => 'Brand', 'color' => '#0a7d33']]);
  }

  public function testItReturnsTheColorsSavedInGlobalStylesBeforeTheThemePalette(): void {
    $this->useBlockTheme();
    add_filter('wp_theme_json_data_user', function ($data) {
      return $data->update_with([
        'version' => 3,
        'settings' => ['color' => ['palette' => ['custom' => [
          ['name' => 'Terracotta', 'slug' => 'custom-terracotta', 'color' => '#b84a27'],
        ]]]],
        'styles' => [
          'color' => ['background' => '#faf8f4', 'text' => 'var:preset|color|accent-4'],
          'elements' => [
            'button' => ['color' => ['background' => '#222222', 'text' => '#fefefe']],
            'link' => ['color' => ['text' => '#0a5c9e']],
          ],
          'blocks' => ['core/button' => ['color' => ['background' => 'var:preset|color|custom-terracotta']]],
        ],
      ]);
    });
    wp_clean_theme_json_cache();

    $result = $this->execute();

    verify(array_slice($result['site_colors'], 0, 7))->same([
      ['name' => 'Background', 'color' => '#faf8f4'],
      ['name' => 'Text', 'color' => '#686868'],
      ['name' => 'Button background', 'color' => '#b84a27'],
      ['name' => 'Button text', 'color' => '#fefefe'],
      ['name' => 'Link', 'color' => '#0a5c9e'],
      ['name' => 'Terracotta', 'color' => '#b84a27'],
      ['name' => 'Base', 'color' => '#FFFFFF'],
    ]);
  }

  public function testItReturnsTheVisibleColorsOfGradientsAndReferences(): void {
    $this->useBlockTheme();
    add_filter('wp_theme_json_data_user', function ($data) {
      return $data->update_with([
        'version' => 3,
        'settings' => ['color' => ['gradients' => ['custom' => [
          ['name' => 'Accents', 'slug' => 'accents', 'gradient' => 'linear-gradient(90deg,var(--wp--preset--color--accent-3) 0%,#fefefe 100%)'],
        ]]]],
        'styles' => [
          'color' => ['background' => '#000000', 'text' => '#1c1b19'],
          'background' => ['gradient' => 'linear-gradient(135deg,rgba(255,0,0,0.5) 0%,rgb(184,74,39) 100%)'],
          'elements' => ['button' => [
            'background' => ['gradient' => 'linear-gradient(90deg,#0a5c9e 0%,#fefefe 100%)'],
            'color' => ['background' => '#fefefe', 'text' => ['ref' => 'styles.color.background']],
          ]],
          'blocks' => ['core/button' => ['color' => ['gradient' => 'var:preset|gradient|accents']]],
        ],
      ]);
    });
    wp_clean_theme_json_cache();

    $result = $this->execute();

    verify(array_slice($result['site_colors'], 0, 4))->same([
      ['name' => 'Background', 'color' => '#800000'],
      ['name' => 'Text', 'color' => '#1c1b19'],
      ['name' => 'Button background', 'color' => '#503AA8'],
      ['name' => 'Button text', 'color' => '#000000'],
    ]);
  }

  public function testItListsOnlyStandardBlockEditorDraftsNewestFirst(): void {
    $newer = $this->createDraft('Newer draft');
    $older = $this->createDraft('Older draft');
    (new Newsletter())->withSubject('Legacy draft')->withDraftStatus()->create();
    $this->createDraft('Automation email')->setType(NewsletterEntity::TYPE_AUTOMATION);
    $this->createDraft('Trashed draft')->setDeletedAt(new Carbon('2026-03-02 10:00:00'));
    $this->createDraft('Sent email')->setStatus(NewsletterEntity::STATUS_SENT);
    $this->entityManager->flush();
    $table = $this->entityManager->getClassMetadata(NewsletterEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("UPDATE $table SET updated_at = '2026-02-01 10:00:00' WHERE subject = 'Newer draft'");
    $this->entityManager->getConnection()->executeStatement("UPDATE $table SET updated_at = '2026-01-01 10:00:00' WHERE subject = 'Older draft'");
    $this->entityManager->clear();

    $result = $this->execute();

    verify(array_column($result['recent_drafts'], 'id'))->equals([$newer->getId(), $older->getId()]);
    verify($result['recent_drafts'][0]['subject'])->equals('Newer draft');
  }

  public function testAWooCommerceListCannotBePreselectedWhenItIsHidden(): void {
    $wooCommerceList = $this->diContainer->get(SegmentsRepository::class)->getWooCommerceSegment();
    $drafts = new NewsletterDrafts(
      $this->diContainer->get(NewsletterDraftBlocks::class),
      $this->diContainer->get(SegmentsSimpleListRepository::class),
      $this->diContainer->get(SegmentsRepository::class),
      $this->make(WooCommerce::class, ['getNewsletterSegmentTypes' => SegmentEntity::NON_WOO_RELATED_TYPES]),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(NewsletterOptionsRepository::class),
      $this->diContainer->get(WPFunctions::class)
    );

    $prepared = $drafts->prepareInput(['list_ids' => [(int)$wooCommerceList->getId()]]);

    verify(array_column($prepared['errors'], 'field'))->equals(['list_ids']);
  }

  public function testItIsRefusedWithoutTheEmailCapability(): void {
    wp_set_current_user((int)$this->tester->createWordPressUser('options-author@example.com', 'author'));

    $ability = wp_get_ability(self::ABILITY);

    $this->assertInstanceOf(\WP_Ability::class, $ability);
    $result = $ability->execute();
    $this->assertInstanceOf(\WP_Error::class, $result);
    verify($result->get_error_code())->equals('ability_invalid_permissions');
  }

  private function useBlockTheme(): void {
    $theme = function (): string {
      return 'twentytwentyfive';
    };
    add_filter('stylesheet', $theme);
    add_filter('template', $theme);
  }

  private function createDraft(string $subject): NewsletterEntity {
    $postId = wp_insert_post(['post_type' => 'mailpoet_email', 'post_status' => 'draft', 'post_title' => $subject]);
    return (new Newsletter())->withSubject($subject)->withDraftStatus()->withWpPostId((int)$postId)->create();
  }

  /** @return DraftOptions */
  private function execute(): array {
    $ability = wp_get_ability(self::ABILITY);
    $this->assertInstanceOf(\WP_Ability::class, $ability);
    $result = $ability->execute();
    $this->assertIsArray($result);
    /** @var DraftOptions $result */
    return $result;
  }
}
