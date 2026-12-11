<?php declare(strict_types = 1);

namespace MailPoet\Test\Segments;

use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Newsletter\Options\NewsletterOptionsRepository;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\WooCommerce;
use MailPoet\Segments\WP;
use MailPoet\Services\Validator;
use MailPoet\Subscribers\ImportExport\Import\Import;
use MailPoet\Subscribers\ImportExport\ImportExportRepository;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Tags\TagRepository;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

/**
 * On some sites the list status column is nullable and has no default.
 *
 * @group woo
 */
class EmptyListStatusTest extends \MailPoetTest {
  /** @var string */
  private $table;

  public function _before(): void {
    parent::_before();
    $this->table = $this->entityManager->getClassMetadata(SubscriberSegmentEntity::class)->getTableName();
    $this->truncateEntity(SubscriberSegmentEntity::class);
    $this->connection->executeStatement("ALTER TABLE {$this->table} MODIFY status varchar(12) NULL DEFAULT NULL");
  }

  public function _after(): void {
    $this->truncateEntity(SubscriberSegmentEntity::class);
    $status = SubscriberEntity::STATUS_SUBSCRIBED;
    $this->connection->executeStatement("ALTER TABLE {$this->table} MODIFY status varchar(12) NOT NULL DEFAULT '{$status}'");
    parent::_after();
  }

  public function testSavingUserKeepsEmptyListStatus(): void {
    $subscriber = $this->createSubscriber();
    $wpSegment = $this->diContainer->get(SegmentsRepository::class)->getWPUsersSegment();
    $this->connection->insert($this->table, ['subscriber_id' => $subscriber->getId(), 'segment_id' => $wpSegment->getId()]);
    $subscribedCalls = 0;
    add_action('mailpoet_segment_subscribed', function () use (&$subscribedCalls) {
      $subscribedCalls++;
    });

    wp_update_user(['ID' => $subscriber->getWpUserId(), 'first_name' => 'Jana']);

    $this->assertSame([null], $this->getStatuses($subscriber, $wpSegment));
    $this->assertSame(0, $subscribedCalls);
  }

  public function testExplicitSubscriptionFillsEmptyListStatus(): void {
    $subscriber = $this->createSubscriber();
    $segment = (new SegmentFactory())->create();
    $this->connection->insert($this->table, ['subscriber_id' => $subscriber->getId(), 'segment_id' => $segment->getId()]);

    $this->diContainer->get(SubscriberSegmentRepository::class)->subscribeToSegments($subscriber, [$segment]);

    $this->assertSame(['subscribed'], $this->getStatuses($subscriber, $segment));
  }

  public function testUsersSyncWritesListStatus(): void {
    $subscriber = $this->createSubscriber();
    $this->truncateEntity(SubscriberSegmentEntity::class);

    $this->diContainer->get(WP::class)->synchronizeUsers();

    $wpSegment = $this->diContainer->get(SegmentsRepository::class)->getWPUsersSegment();
    $this->assertSame(['subscribed'], $this->getStatuses($subscriber, $wpSegment));
  }

  public function testCustomersSyncWritesListStatus(): void {
    // A confirmed subscriber, because the sync resets the status of unconfirmed ones
    $subscriber = $this->createSubscriber((new SubscriberFactory())->withIsWooCommerceUser()->withConfirmedIp('127.0.0.1'));

    $this->diContainer->get(WooCommerce::class)->synchronizeCustomers();

    $wcSegment = $this->diContainer->get(SegmentsRepository::class)->getWooCommerceSegment();
    $this->assertSame(['subscribed'], $this->getStatuses($subscriber, $wcSegment));
  }

  public function testImportWritesListStatus(): void {
    $segment = (new SegmentFactory())->create();
    $import = new Import(
      $this->diContainer->get(WP::class),
      $this->diContainer->get(CustomFieldsRepository::class),
      $this->diContainer->get(ImportExportRepository::class),
      $this->diContainer->get(NewsletterOptionsRepository::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TagRepository::class),
      $this->diContainer->get(Validator::class),
      [
        'subscribers' => [['list-status-import@example.com']],
        'columns' => ['email' => ['index' => 0]],
        'segments' => [$segment->getId()],
        'tags' => [],
        'newSubscribersStatus' => SubscriberEntity::STATUS_SUBSCRIBED,
        'existingSubscribersStatus' => Import::STATUS_DONT_UPDATE,
        'updateSubscribers' => false,
        'timestamp' => time(),
      ]
    );

    $import->process();

    $subscriber = $this->diContainer->get(SubscribersRepository::class)->findOneBy(['email' => 'list-status-import@example.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertSame(['subscribed'], $this->getStatuses($subscriber, $segment));
  }

  private function createSubscriber(?SubscriberFactory $factory = null): SubscriberEntity {
    $userId = $this->tester->createWordPressUser('list-status@example.com', 'customer');
    $this->truncateEntity(SubscriberSegmentEntity::class);
    $this->truncateEntity(SubscriberEntity::class);
    $this->entityManager->clear(); // Drop rows synced on user creation, their IDs are reused
    return ($factory ?? new SubscriberFactory())
      ->withEmail('list-status@example.com')
      ->withWpUserId($userId)
      ->create();
  }

  private function getStatuses(SubscriberEntity $subscriber, SegmentEntity $segment): array {
    return $this->connection->fetchFirstColumn(
      "SELECT status FROM {$this->table} WHERE subscriber_id = ? AND segment_id = ?",
      [$subscriber->getId(), $segment->getId()]
    );
  }
}
