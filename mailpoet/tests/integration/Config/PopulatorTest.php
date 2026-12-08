<?php declare(strict_types = 1);

namespace MailPoet\Test\Config;

use MailPoet\Config\Populator;
use MailPoet\Cron\Workers\OrphanedSubscriptionsCleanup;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterTemplateEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Settings\Pages;
use MailPoet\Settings\SettingsController;
use MailPoetTest;
use MailPoetVendor\Doctrine\ORM\Query;

class PopulatorTest extends MailPoetTest {
  private const OPTION_FIELD_COUNT = 37;
  private const TEMPLATE_COUNT = 77;

  public function testItInsertsOptionFields(): void {
    $populator = $this->diContainer->get(Populator::class);

    // no option fields
    $this->entityManager->createQueryBuilder()
      ->delete(NewsletterOptionFieldEntity::class, 'f')
      ->getQuery()
      ->execute();
    $optionFields = $this->getAllOptionFields();
    $this->assertSame(0, count($optionFields));

    // insert all option fields
    $populator->up();
    $optionFields = $this->getAllOptionFields();
    $this->assertSame(self::OPTION_FIELD_COUNT, count($optionFields));
    $this->assertStandardExcludeFromArchiveOptionFieldExists();

    // delete only some fields
    $this->entityManager->createQueryBuilder()
      ->delete(NewsletterOptionFieldEntity::class, 'f')
      ->where('f.id IN (:ids)')
      ->setParameter('ids', array_map(fn($field) => $field->getId(), array_slice($optionFields, 0, 10)))
      ->getQuery()
      ->execute();

    $optionFields = $this->getAllOptionFields();
    $this->assertSame(self::OPTION_FIELD_COUNT - 10, count($optionFields));

    // insert new option fields
    $populator->up();
    $optionFields = $this->getAllOptionFields();
    $this->assertSame(self::OPTION_FIELD_COUNT, count($optionFields));
    $this->assertStandardExcludeFromArchiveOptionFieldExists();
  }

  public function testItInsertsTemplates(): void {
    $populator = $this->diContainer->get(Populator::class);

    // no templates
    $templates = $this->getAllTemplates();
    $this->assertSame(0, count($templates));

    // insert all templates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT, count($templates));

    // delete some templates
    $this->entityManager->createQueryBuilder()
      ->delete(NewsletterTemplateEntity::class, 't')
      ->where('t.id IN (:ids)')
      ->setParameter('ids', array_map(fn($template) => $template->getId(), array_slice($templates, 0, 10)))
      ->getQuery()
      ->execute();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT - 10, count($templates));

    // insert new templates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT, count($templates));
  }

  public function testItUpdatesTemplates(): void {
    $populator = $this->diContainer->get(Populator::class);

    // insert all templates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT, count($templates));

    // update some templates in the database
    $templates[0]->setBody(['blocks' => ['test']]);
    $templates[1]->setCategories('["test-cat-1,test-cat-2,test-cat-3"]');
    $templates[2]->setThumbnail('test-thumbnail.jpg');
    $templates[3]->setName('Test template'); // this will cause a new template to be created
    $this->entityManager->flush();

    // update templates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT + 1, count($templates));
    $this->assertNotEquals(['blocks' => ['test']], $templates[0]->getBody());
    $this->assertNotEquals('["test-cat-1,test-cat-2,test-cat-3"]', $templates[1]->getCategories());
    $this->assertNotEquals('test-thumbnail.jpg', $templates[2]->getThumbnail());
    $this->assertSame('Test template', $templates[3]->getName());
    $this->assertNotEmpty(array_filter($templates, fn($template) => $template->getName() === 'Test template'));
  }

  public function testItRemovesDuplicates(): void {
    $populator = $this->diContainer->get(Populator::class);

    // insert all templates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT, count($templates));

    // create some duplicates
    $this->entityManager->persist(clone $templates[0]);
    $this->entityManager->persist(clone $templates[1]);
    $this->entityManager->persist(clone $templates[2]);
    $this->entityManager->flush();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT + 3, count($templates));

    // remove duplicates
    $populator->up();
    $templates = $this->getAllTemplates();
    $this->assertSame(self::TEMPLATE_COUNT, count($templates));
  }

  public function testItPreservesExistingCaptchaPageSetting(): void {
    $populator = $this->diContainer->get(Populator::class);
    $settings = $this->diContainer->get(SettingsController::class);
    $customCaptchaPageId = Pages::createMailPoetPage('custom-captcha-page');

    $settings->set('subscription.pages.captcha', $customCaptchaPageId);

    $populator->up();

    $this->assertSame($customCaptchaPageId, (int)$settings->get('subscription.pages.captcha'));
  }

  public function testItEnablesEditorChoiceModalOnNewInstallsOnly(): void {
    $populator = $this->diContainer->get(Populator::class);
    $settings = $this->diContainer->get(SettingsController::class);

    // fresh install (no db_version yet)
    $settings->delete('db_version');
    $settings->delete('editor_choice_modal');
    $populator->up();
    $this->assertTrue($settings->get('editor_choice_modal.enabled'));

    // existing install
    $settings->set('db_version', '4.0.0');
    $settings->delete('editor_choice_modal');
    $populator->up();
    $this->assertFalse($settings->get('editor_choice_modal.enabled'));

    // an already saved value is never overwritten
    $settings->delete('db_version');
    $populator->up();
    $this->assertFalse($settings->get('editor_choice_modal.enabled'));
  }

  public function testItSchedulesTheOrphanedSubscriptionsCleanupOnce(): void {
    $populator = $this->diContainer->get(Populator::class);

    $populator->up();
    $populator->up();

    $tasks = $this->entityManager->getRepository(ScheduledTaskEntity::class)->findBy(['type' => OrphanedSubscriptionsCleanup::TASK_TYPE]);
    $this->assertCount(1, $tasks);
    $this->assertSame(ScheduledTaskEntity::STATUS_SCHEDULED, $tasks[0]->getStatus());
  }

  private function getAllOptionFields(): array {
    return (array)$this->entityManager->createQueryBuilder()
      ->select('f')
      ->from(NewsletterOptionFieldEntity::class, 'f')
      ->getQuery()
      ->setHint(Query::HINT_REFRESH, true)
      ->getResult();
  }

  private function assertStandardExcludeFromArchiveOptionFieldExists(): void {
    $optionField = $this->entityManager->getRepository(NewsletterOptionFieldEntity::class)->findOneBy([
      'name' => NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE,
      'newsletterType' => NewsletterEntity::TYPE_STANDARD,
    ]);

    $this->assertInstanceOf(NewsletterOptionFieldEntity::class, $optionField);
  }

  private function getAllTemplates(): array {
    return (array)$this->entityManager->createQueryBuilder()
      ->select('t')
      ->from(NewsletterTemplateEntity::class, 't')
      ->orderBy('t.id')
      ->getQuery()
      ->setHint(Query::HINT_REFRESH, true)
      ->getResult();
  }
}
