<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Newsletter;

use DateTimeInterface;
use MailPoet\AutomaticEmails\WooCommerce\Events\AbandonedCart;
use MailPoet\AutomaticEmails\WooCommerce\Events\FirstPurchase;
use MailPoet\AutomaticEmails\WooCommerce\Events\PurchasedInCategory;
use MailPoet\AutomaticEmails\WooCommerce\Events\PurchasedProduct;
use MailPoet\Doctrine\Repository;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Newsletter\Sending\NewsletterReplayMetadata;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Newsletter\Sharing\ShareVisibility;
use MailPoet\Util\Helpers;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\DBAL\ArrayParameterType;
use MailPoetVendor\Doctrine\DBAL\ParameterType;
use MailPoetVendor\Doctrine\ORM\EntityManager;
use MailPoetVendor\Doctrine\ORM\Query\Expr\Join;
use MailPoetVendor\Doctrine\ORM\QueryBuilder;

/**
 * @extends Repository<NewsletterEntity>
 */
class NewslettersRepository extends Repository {
  private LoggerFactory $loggerFactory;

  private ShareVisibility $shareVisibility;

  public function __construct(
    EntityManager $entityManager,
    ShareVisibility $shareVisibility
  ) {
    parent::__construct($entityManager);
    $this->loggerFactory = LoggerFactory::getInstance();
    $this->shareVisibility = $shareVisibility;
  }

  protected function getEntityClassName() {
    return NewsletterEntity::class;
  }

  /**
   * @param string[] $types
   * @return NewsletterEntity[]
   */
  public function findActiveByTypes($types) {
    return $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->setParameter('status', NewsletterEntity::STATUS_ACTIVE)
      ->andWhere('n.deletedAt is null')
      ->andWhere('n.type IN (:types)')
      ->setParameter('types', $types)
      ->orderBy('n.subject')
      ->getQuery()
      ->getResult();
  }

  public function getCountForStatusAndTypes(string $status, array $types): int {
    return intval($this->entityManager
      ->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->andWhere('n.deletedAt is null')
      ->andWhere('n.type IN (:types)')
      ->setParameter('status', $status)
      ->setParameter('types', $types)
      ->getQuery()
      ->getSingleScalarResult());
  }

  /**
   * Counts the emails the user has, trashed ones included. Emails MailPoet
   * creates on their behalf do not count, so this is zero on a fresh install
   * even when WooCommerce or signup confirmation emails were customized.
   */
  public function countUserCreatedNewsletters(): int {
    return intval($this->entityManager
      ->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.type NOT IN (:types)')
      ->setParameter('types', NewsletterEntity::AUTO_CREATED_TYPES, ArrayParameterType::STRING)
      ->getQuery()
      ->getSingleScalarResult());
  }

  public function getCountOfActiveAutomaticEmailsForEvent(string $event): int {
    return intval($this->entityManager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.type IN (:types)')
      ->join('n.options', 'o', Join::WITH, 'o.value = :event')
      ->join('o.optionField', 'f', Join::WITH, 'f.name = :nameEvent AND f.newsletterType IN (:types)')
      ->setParameter('status', NewsletterEntity::STATUS_ACTIVE)
      ->setParameter('nameEvent', NewsletterOptionFieldEntity::NAME_EVENT)
      ->setParameter('types', [NewsletterEntity::TYPE_AUTOMATION_TRANSACTIONAL, NewsletterEntity::TYPE_AUTOMATIC], ArrayParameterType::STRING)
      ->setParameter('event', $event)
      ->getQuery()
      ->getSingleScalarResult());
  }

  public function getCountOfEmailsWithWPPost(): int {
    return intval($this->entityManager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->andWhere('n.wpPost IS NOT NULL')
      ->getQuery()
      ->getSingleScalarResult());
  }

  /**
   * @return NewsletterEntity[]
   */
  public function findActiveByTypeAndGroup(string $type, ?string $group): array {
    $qb = $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->setParameter('status', NewsletterEntity::STATUS_ACTIVE)
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.type = :type')
      ->setParameter('type', $type);

    if ($group) {
      $qb->join('n.options', 'o', Join::WITH, 'o.value = :group')
        ->join('o.optionField', 'f', Join::WITH, 'f.name = :nameGroup AND f.newsletterType = :type')
        ->setParameter('nameGroup', NewsletterOptionFieldEntity::NAME_GROUP)
        ->setParameter('group', $group);
    }

    return $qb->getQuery()->getResult();
  }

  /** @return NewsletterEntity[] */
  public function findRecentBlockEditorDrafts(int $limit): array {
    return $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->setParameter('status', NewsletterEntity::STATUS_DRAFT)
      ->andWhere('n.type = :type')
      ->setParameter('type', NewsletterEntity::TYPE_STANDARD)
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.wpPost IS NOT NULL')
      ->orderBy('n.updatedAt', 'DESC')
      ->setMaxResults($limit)
      ->getQuery()
      ->getResult();
  }

  /**
   * @param string[] $types
   * @return NewsletterEntity[]
   */
  public function findDraftByTypes($types) {
    return $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.status = :status')
      ->setParameter('status', NewsletterEntity::STATUS_DRAFT)
      ->andWhere('n.deletedAt is null')
      ->andWhere('n.type IN (:types)')
      ->setParameter('types', $types)
      ->orderBy('n.subject')
      ->getQuery()
      ->getResult();
  }

  /**
   * Returns the number of standard newsletter campaigns sent in the given period.
   */
  public function getStandardNewsletterSentCount(DateTimeInterface $since): int {
    return (int)$this->doctrineRepository->createQueryBuilder('n')
      ->select('COUNT(n)')
      ->join('n.queues', 'q')
      ->join('q.task', 't')
      ->andWhere('n.type = :type')
      ->andWhere('n.status = :status')
      ->andWhere('t.status = :taskStatus')
      // Intentionally skip "Send latest newsletter" replay sends; they would skew the campaign count.
      // We use only the date of the initial sending.
      ->andWhere('q.meta IS NULL OR q.meta NOT LIKE :latestNewsletterReplayMeta')
      ->andWhere('t.meta IS NULL OR t.meta NOT LIKE :latestNewsletterReplayMeta')
      ->andWhere('t.processedAt >= :since')
      ->setParameter('type', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('status', NewsletterEntity::STATUS_SENT)
      ->setParameter('taskStatus', ScheduledTaskEntity::STATUS_COMPLETED)
      ->setParameter('latestNewsletterReplayMeta', NewsletterReplayMetadata::getMetaLikePattern())
      ->setParameter('since', $since)
      ->getQuery()
      ->getSingleScalarResult() ?: 0;
  }

  /**
   * @return NewsletterEntity[]
   */
  public function findLatestSentStandard(int $limit): array {
    return $this->doctrineRepository->createQueryBuilder('n')
      ->andWhere('n.type = :type')
      ->andWhere('n.status = :status')
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('n.sentAt', 'DESC')
      ->addOrderBy('n.id', 'DESC')
      ->setParameter('type', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('status', NewsletterEntity::STATUS_SENT)
      ->setMaxResults($limit)
      ->getQuery()
      ->getResult();
  }

  public function getGutenbergNewsletterSentCount(): int {
    return intval($this->entityManager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.deletedAt IS NULL')
      ->andWhere('n.wpPost IS NOT NULL')
      ->andWhere('n.status IN (:statuses)')
      ->setParameter('statuses', [NewsletterEntity::STATUS_SENT])
      ->getQuery()
      ->getSingleScalarResult());
  }

  public function getTotalGutenbergNewsletterCount() {
    return intval($this->entityManager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.deletedAt IS NULL')
      ->andWhere('n.wpPost IS NOT NULL')
      ->getQuery()
      ->getSingleScalarResult());
  }

  public function getAnalytics(): array {
    // for automatic emails join 'event' newsletter option to further group the counts
    $eventOptionId = (int)$this->entityManager->createQueryBuilder()
      ->select('nof.id')
      ->from(NewsletterOptionFieldEntity::class, 'nof')
      ->andWhere('nof.newsletterType = :eventOptionFieldType')
      ->andWhere('nof.name = :eventOptionFieldName')
      ->setParameter('eventOptionFieldType', NewsletterEntity::TYPE_AUTOMATIC)
      ->setParameter('eventOptionFieldName', 'event')
      ->getQuery()
      ->getSingleScalarResult();

    $results = $this->doctrineRepository->createQueryBuilder('n')
      ->select('n.type, eventOption.value AS event, COUNT(n) AS cnt')
      ->leftJoin('n.options', 'eventOption', Join::WITH, "eventOption.optionField = :eventOptionId")
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.status IN (:statuses)')
      ->setParameter('eventOptionId', $eventOptionId)
      ->setParameter('statuses', [NewsletterEntity::STATUS_ACTIVE, NewsletterEntity::STATUS_SENT])
      ->groupBy('n.type, eventOption.value')
      ->getQuery()
      ->getResult();

    $analyticsMap = [];
    foreach ($results as $result) {
      $type = $result['type'];
      if ($type === NewsletterEntity::TYPE_AUTOMATIC) {
        if (!isset($analyticsMap[$type]) || !is_array($analyticsMap[$type])) {
          $analyticsMap[$type] = [];
        }
        $analyticsMap[$type][$result['event'] ?? ''] = (int)$result['cnt'];
      } else {
        $analyticsMap[$type] = (int)$result['cnt'];
      }
    }

    $automaticEmailsMap = $analyticsMap[NewsletterEntity::TYPE_AUTOMATIC] ?? [];
    $automaticEmailsMap = is_array($automaticEmailsMap) ? $automaticEmailsMap : [];

    $data = [
      'welcome_newsletters_count' => $analyticsMap[NewsletterEntity::TYPE_WELCOME] ?? 0,
      'notifications_count' => $analyticsMap[NewsletterEntity::TYPE_NOTIFICATION] ?? 0,
      'automatic_emails_count' => array_sum($automaticEmailsMap),
      'automation_emails_count' => $analyticsMap[NewsletterEntity::TYPE_AUTOMATION] ?? 0,
      're-engagement_emails_count' => $analyticsMap[NewsletterEntity::TYPE_RE_ENGAGEMENT] ?? 0,
      'sent_newsletters_count' => $analyticsMap[NewsletterEntity::TYPE_STANDARD] ?? 0,
      'sent_newsletters_7_days' => $this->getStandardNewsletterSentCount(Carbon::now()->subDays(7)),
      'sent_newsletters_3_months' => $this->getStandardNewsletterSentCount(Carbon::now()->subMonths(3)),
      'sent_newsletters_30_days' => $this->getStandardNewsletterSentCount(Carbon::now()->subDays(30)),
      'first_purchase_emails_count' => $automaticEmailsMap[FirstPurchase::SLUG] ?? 0,
      'product_purchased_emails_count' => $automaticEmailsMap[PurchasedProduct::SLUG] ?? 0,
      'product_purchased_in_category_emails_count' => $automaticEmailsMap[PurchasedInCategory::SLUG] ?? 0,
      'abandoned_cart_emails_count' => $automaticEmailsMap[AbandonedCart::SLUG] ?? 0,
      'total_gutenberg_newsletter_count' => $this->getTotalGutenbergNewsletterCount() ?: 0,
      'sent_gutenberg_newsletter_count' => $this->getGutenbergNewsletterSentCount() ?: 0,
    ];
    // Count all campaigns
    $analyticsMap[NewsletterEntity::TYPE_AUTOMATIC] = array_sum($automaticEmailsMap);
    // Post notification history is not a campaign, we count only the parent notification
    unset($analyticsMap[NewsletterEntity::TYPE_NOTIFICATION_HISTORY]);
    $data['campaigns_count'] = array_sum($analyticsMap);
    return $data;
  }

  /**
   * @param array $params
   * @return NewsletterEntity[]
   */
  public function getArchives(array $params = []) {
    $types = [
      NewsletterEntity::TYPE_STANDARD,
      NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
    ];

    $queryBuilder = $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->distinct()
      ->from(NewsletterEntity::class, 'n')
      ->innerJoin(SendingQueueEntity::class, 'sq', Join::WITH, 'sq.newsletter = n.id')
      ->innerJoin(ScheduledTaskEntity::class, 'st', Join::WITH, 'st.id = sq.task')
      ->where('n.type IN (:types)')
      ->andWhere('st.status = :statusCompleted')
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('st.processedAt', 'DESC')
      ->addOrderBy('st.id', 'ASC')
      ->setParameter('types', $types)
      ->setParameter('statusCompleted', SendingQueueEntity::STATUS_COMPLETED);

    $excludeFromArchiveSubQuery = $this->entityManager
      ->createQueryBuilder()
      ->select('1')
      ->from(NewsletterOptionEntity::class, 'archiveOption')
      ->innerJoin('archiveOption.optionField', 'archiveOptionField')
      ->where('archiveOption.newsletter = n')
      ->andWhere('archiveOption.value = :excludeFromArchive')
      ->andWhere('archiveOptionField.name = :excludeFromArchiveOptionName')
      ->getDQL();

    $queryBuilder
      ->andWhere($queryBuilder->expr()->orX(
        'n.type != :standardNewsletterType',
        $queryBuilder->expr()->not($queryBuilder->expr()->exists($excludeFromArchiveSubQuery))
      ))
      ->setParameter('standardNewsletterType', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('excludeFromArchive', '1')
      ->setParameter('excludeFromArchiveOptionName', NewsletterOptionFieldEntity::NAME_EXCLUDE_FROM_ARCHIVE);

    $this->excludePrivateStandardNewsletters($queryBuilder);

    $segmentIds = $params['segmentIds'] ?? [];
    if (!empty($segmentIds)) {
      // An "all subscribers" campaign has no lists, but it went to every list.
      $inSegmentsSubQuery = $this->entityManager
        ->createQueryBuilder()
        ->select('1')
        ->from(NewsletterSegmentEntity::class, 'ns')
        ->where('ns.newsletter = n')
        ->andWhere('ns.segment IN (:segmentIds)')
        ->getDQL();
      $allSubscribersSubQuery = $this->entityManager
        ->createQueryBuilder()
        ->select('1')
        ->from(NewsletterOptionEntity::class, 'allSubscribersOption')
        ->innerJoin('allSubscribersOption.optionField', 'allSubscribersOptionField')
        ->where('allSubscribersOption.newsletter = n')
        ->andWhere("allSubscribersOption.value = '1'")
        ->andWhere('allSubscribersOptionField.name = :allSubscribersOptionName')
        ->getDQL();
      $queryBuilder
        ->andWhere($queryBuilder->expr()->orX(
          $queryBuilder->expr()->exists($inSegmentsSubQuery),
          $queryBuilder->expr()->exists($allSubscribersSubQuery)
        ))
        ->setParameter('segmentIds', $segmentIds)
        ->setParameter('allSubscribersOptionName', NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS);
    }

    $startDate = $params['startDate'] ?? null;
    if ($startDate instanceof DateTimeInterface) {
      $queryBuilder
        ->andWhere('st.processedAt >= :startDate')
        ->setParameter('startDate', $startDate);
    }

    $endDate = $params['endDate'] ?? null;
    if ($endDate instanceof DateTimeInterface) {
      $queryBuilder
        ->andWhere('st.processedAt <= :endDate')
        ->setParameter('endDate', $endDate);
    }

    $subjectContains = $params['subjectContains'] ?? null;
    if (is_string($subjectContains)) {
      $queryBuilder
        ->andWhere($queryBuilder->expr()->like('n.subject', ':subjectContains'))
        ->setParameter('subjectContains', '%' . Helpers::escapeSearch($subjectContains) . '%');
    }

    $limit = $params['limit'] ?? null;
    if (is_int($limit) && $limit > 0) {
      $queryBuilder->setMaxResults($limit);
    }

    return $queryBuilder->getQuery()->getResult();
  }

  /**
   * Private standard emails are left out of public listings. An email without
   * its own visibility follows the site default, so the condition depends on it.
   */
  private function excludePrivateStandardNewsletters(QueryBuilder $queryBuilder): void {
    $shareVisibilitySubQuery = $this->entityManager
      ->createQueryBuilder()
      ->select('1')
      ->from(NewsletterOptionEntity::class, 'shareOption')
      ->innerJoin('shareOption.optionField', 'shareOptionField')
      ->where('shareOption.newsletter = n')
      ->andWhere('shareOption.value = :shareVisibility')
      ->andWhere('shareOptionField.name = :shareVisibilityOptionName')
      ->getDQL();
    $isPrivateByDefault = $this->shareVisibility->getDefaultVisibility() === ShareVisibility::VISIBILITY_PRIVATE;
    $hasShareVisibility = $queryBuilder->expr()->exists($shareVisibilitySubQuery);

    $queryBuilder
      ->andWhere($queryBuilder->expr()->orX(
        'n.type != :shareStandardType',
        $isPrivateByDefault ? $hasShareVisibility : $queryBuilder->expr()->not($hasShareVisibility)
      ))
      ->setParameter('shareStandardType', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('shareVisibility', $isPrivateByDefault ? ShareVisibility::VISIBILITY_PUBLIC : ShareVisibility::VISIBILITY_PRIVATE)
      ->setParameter('shareVisibilityOptionName', NewsletterOptionFieldEntity::NAME_SHARE_VISIBILITY);
  }

  public function findEmbeddableNewsletterById(int $newsletterId): ?NewsletterEntity {
    $queryBuilder = $this->entityManager
      ->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.id = :newsletterId')
      ->andWhere('n.status = :status')
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.type IN (:types)')
      ->setParameter('newsletterId', $newsletterId)
      ->setParameter('status', NewsletterEntity::STATUS_SENT)
      ->setParameter('types', [
        NewsletterEntity::TYPE_STANDARD,
        NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
      ], ArrayParameterType::STRING);
    $this->excludePrivateStandardNewsletters($queryBuilder);
    return $queryBuilder->getQuery()->getOneOrNullResult();
  }

  /**
   * @return array<int, array{id: int, subject: string|null, sentAt: \DateTimeInterface|string|null, type: string|null, wpPostId: int|null}>
   */
  public function findEmbeddableNewsletterRows(string $search = '', int $limit = 20): array {
    $queryBuilder = $this->entityManager
      ->createQueryBuilder()
      ->select('
        n.id,
        n.subject,
        n.type,
        IDENTITY(n.wpPost) AS wpPostId,
        MAX(st.processedAt) AS sentAt
      ')
      ->from(NewsletterEntity::class, 'n')
      ->innerJoin(SendingQueueEntity::class, 'sq', Join::WITH, 'sq.newsletter = n.id')
      ->innerJoin(ScheduledTaskEntity::class, 'st', Join::WITH, 'st.id = sq.task')
      ->where('n.status = :newsletterStatus')
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('n.type IN (:types)')
      ->andWhere('st.status = :taskStatus')
      ->setParameter('newsletterStatus', NewsletterEntity::STATUS_SENT)
      ->setParameter('taskStatus', ScheduledTaskEntity::STATUS_COMPLETED)
      ->setParameter('types', [
        NewsletterEntity::TYPE_STANDARD,
        NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
      ], ArrayParameterType::STRING)
      ->groupBy('n.id')
      ->addGroupBy('n.subject')
      ->addGroupBy('n.type')
      ->addGroupBy('n.wpPost')
      ->orderBy('sentAt', 'DESC')
      ->addOrderBy('n.id', 'DESC')
      ->setMaxResults($limit);
    $this->excludePrivateStandardNewsletters($queryBuilder);

    if ($search !== '') {
      $queryBuilder
        ->andWhere(
          $queryBuilder->expr()->orX(
            $queryBuilder->expr()->like('n.subject', ':search'),
            $queryBuilder->expr()->like('sq.newsletterRenderedSubject', ':search')
          )
        )
        ->setParameter('search', '%' . Helpers::escapeSearch($search) . '%');
    }

    $rows = $queryBuilder->getQuery()->getArrayResult();
    $result = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }

      $subject = $row['subject'] ?? null;
      $type = $row['type'] ?? null;
      $sentAt = $row['sentAt'] ?? null;
      $wpPostId = $row['wpPostId'] ?? null;
      $id = $row['id'] ?? null;
      if (!is_numeric($id)) {
        continue;
      }

      $result[] = [
        'id' => (int)$id,
        'subject' => is_scalar($subject) ? (string)$subject : null,
        'sentAt' => $sentAt instanceof \DateTimeInterface || is_string($sentAt) ? $sentAt : null,
        'type' => is_scalar($type) ? (string)$type : null,
        'wpPostId' => is_numeric($wpPostId) ? (int)$wpPostId : null,
      ];
    }

    return $result;
  }

  /**
   * @return array{newsletter: NewsletterEntity, queue: SendingQueueEntity, task: ScheduledTaskEntity}|null
   */
  public function findLatestSentStandardForSegment(int $segmentId, int $overfetchLimit = 100): ?array {
    $newsletterTable = $this->entityManager->getClassMetadata(NewsletterEntity::class)->getTableName();
    $queueTable = $this->entityManager->getClassMetadata(SendingQueueEntity::class)->getTableName();
    $taskTable = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $newsletterSegmentTable = $this->entityManager->getClassMetadata(NewsletterSegmentEntity::class)->getTableName();
    $optionTable = $this->entityManager->getClassMetadata(NewsletterOptionEntity::class)->getTableName();
    $optionFieldTable = $this->entityManager->getClassMetadata(NewsletterOptionFieldEntity::class)->getTableName();

    $rows = $this->entityManager->getConnection()->executeQuery(
      "
      SELECT n.id AS newsletter_id, sq.id AS queue_id, st.id AS task_id
      FROM {$newsletterTable} n
      INNER JOIN {$queueTable} sq ON sq.newsletter_id = n.id
      INNER JOIN {$taskTable} st ON st.id = sq.task_id
      WHERE n.type = :type
        AND n.status = :newsletterStatus
        AND n.deleted_at IS NULL
        AND st.status = :taskStatus
        AND st.type = :taskType
        AND st.processed_at IS NOT NULL
        AND sq.count_processed > 0
        AND (
          EXISTS (SELECT 1 FROM {$newsletterSegmentTable} ns WHERE ns.newsletter_id = n.id AND ns.segment_id = :segmentId)
          -- An all subscribers campaign has no lists, but it went to every list.
          OR EXISTS (
            SELECT 1 FROM {$optionTable} o
            INNER JOIN {$optionFieldTable} f ON f.id = o.option_field_id
            WHERE o.newsletter_id = n.id AND f.name = :allSubscribersOptionName AND o.value = '1'
          )
        )
        -- Skip replay queues/tasks so we pick the original standard send as the replay source,
        -- not a previous replay (whose processed_at could otherwise win the ORDER BY).
        AND (sq.meta IS NULL OR sq.meta NOT LIKE :latestNewsletterReplayMeta)
        AND (st.meta IS NULL OR st.meta NOT LIKE :latestNewsletterReplayMeta)
      ORDER BY st.processed_at DESC, st.id DESC
      LIMIT :limit
      ",
      [
        'type' => NewsletterEntity::TYPE_STANDARD,
        'newsletterStatus' => NewsletterEntity::STATUS_SENT,
        'taskStatus' => ScheduledTaskEntity::STATUS_COMPLETED,
        'taskType' => 'sending',
        'segmentId' => $segmentId,
        'allSubscribersOptionName' => NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS,
        'latestNewsletterReplayMeta' => NewsletterReplayMetadata::getMetaLikePattern(),
        'limit' => $overfetchLimit,
      ],
      [
        'limit' => ParameterType::INTEGER,
      ]
    )->fetchAllAssociative();

    foreach ($rows as $row) {
      $newsletterId = $row['newsletter_id'] ?? null;
      $queueId = $row['queue_id'] ?? null;
      $taskId = $row['task_id'] ?? null;
      if (!is_numeric($newsletterId) || !is_numeric($queueId) || !is_numeric($taskId)) {
        continue;
      }
      $newsletter = $this->findOneById((int)$newsletterId);
      $queue = $this->entityManager->find(SendingQueueEntity::class, (int)$queueId);
      $task = $this->entityManager->find(ScheduledTaskEntity::class, (int)$taskId);
      if (
        $newsletter instanceof NewsletterEntity
        && $queue instanceof SendingQueueEntity
        && $task instanceof ScheduledTaskEntity
        && !NewsletterReplayMetadata::isLatestNewsletterReplayMeta($queue->getMeta())
        && !NewsletterReplayMetadata::isLatestNewsletterReplayMeta($task->getMeta())
      ) {
        return [
          'newsletter' => $newsletter,
          'queue' => $queue,
          'task' => $task,
        ];
      }
    }

    return null;
  }

  /**
   * @return int - number of processed ids
   */
  public function bulkTrash(array $ids): int {
    if (empty($ids)) {
      return 0;
    }
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_NEWSLETTERS, $attachProcessors = true)->info(
      'MailPoet is moving emails to the trash (trashing newsletters).',
      ['id' => $ids]
    );
    // Fetch children id for trashing
    $childrenIds = $this->fetchChildrenIds($ids);
    $ids = array_merge($ids, $childrenIds);

    $this->entityManager->createQueryBuilder()
      ->update(NewsletterEntity::class, 'n')
      ->set('n.deletedAt', 'CURRENT_TIMESTAMP()')
      ->where('n.id IN (:ids)')
      ->setParameter('ids', $ids)
      ->getQuery()->execute();

    // Trash scheduled tasks
    $scheduledTasksTable = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $sendingQueueTable = $this->entityManager->getClassMetadata(SendingQueueEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("
       UPDATE $scheduledTasksTable t
       JOIN $sendingQueueTable q ON t.`id` = q.`task_id`
       SET t.`deleted_at` = NOW()
       WHERE q.`newsletter_id` IN (:ids)
    ", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);

    // Trash sending queues
    $this->entityManager->getConnection()->executeStatement("
       UPDATE $sendingQueueTable q
       SET q.`deleted_at` = NOW()
       WHERE q.`newsletter_id` IN (:ids)
    ", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);

    // Trash CPT.
    $wpPostIds = $this->getWpPostIds($ids);

    foreach ($wpPostIds as $wpPostId) {
      wp_trash_post($wpPostId);
    }

    return count($ids);
  }

  public function bulkRestore(array $ids) {
    if (empty($ids)) {
      return 0;
    }
    // Fetch children ids to restore
    $childrenIds = $this->fetchChildrenIds($ids);
    $ids = array_merge($ids, $childrenIds);

    $this->entityManager->createQueryBuilder()->update(NewsletterEntity::class, 'n')
      ->set('n.deletedAt', ':deletedAt')
      ->where('n.id IN (:ids)')
      ->setParameter('deletedAt', null)
      ->setParameter('ids', $ids)
      ->getQuery()->execute();

    // Restore scheduled tasks and pause running ones
    $scheduledTasksTable = $this->entityManager->getClassMetadata(ScheduledTaskEntity::class)->getTableName();
    $sendingQueueTable = $this->entityManager->getClassMetadata(SendingQueueEntity::class)->getTableName();
    $this->entityManager->getConnection()->executeStatement("
       UPDATE $scheduledTasksTable t
       JOIN $sendingQueueTable q ON t.`id` = q.`task_id`
       SET t.`deleted_at` = null, t.`status` = IFNULL(t.status, :pausedStatus)
       WHERE q.`newsletter_id` IN (:ids)
    ", [
      'ids' => $ids,
      'pausedStatus' => ScheduledTaskEntity::STATUS_PAUSED,
    ], [
      'ids' => ArrayParameterType::INTEGER,
    ]);

    // Restore sending queues
    $this->entityManager->getConnection()->executeStatement("
       UPDATE $sendingQueueTable q
       SET q.`deleted_at` = null
       WHERE q.`newsletter_id` IN (:ids)
    ", ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);

    // Untrash CPT.
    $wpPostIds = $this->getWpPostIds($ids);

    foreach ($wpPostIds as $wpPostId) {
      wp_untrash_post($wpPostId);
    }
    return count($ids);
  }

  /** @param int[] $ids */
  public function deleteByIds(array $ids): void {
    $this->entityManager->createQueryBuilder()
      ->delete(NewsletterEntity::class, 'n')
      ->where('n.id IN (:ids)')
      ->setParameter('ids', $ids)
      ->getQuery()
      ->execute();

    // delete was done via DQL, make sure the entities are also detached from the entity manager
    $this->detachAll(function (NewsletterEntity $entity) use ($ids) {
      return in_array($entity->getId(), $ids, true);
    });
  }

  /**
   * Parent post-notification newsletters that have at least one history with a
   * paused or invalid sending task — i.e. sending was started but is now
   * stalled and won't progress until the user intervenes (e.g. unauthorized
   * sender domain, deleted segment, manual pause).
   *
   * Results are deduplicated per parent so a single noisy parent (which can
   * accumulate multiple stuck histories — see PostNotificationScheduler::
   * createPostNotificationSendingTask) doesn't crowd out other affected
   * parents up to $limit. `hasInvalid` is true if any of the parent's stuck
   * histories is in the INVALID state (more severe than PAUSED).
   *
   * @return array<int, array{parent: NewsletterEntity, hasInvalid: bool}>
   */
  public function findStuckPostNotificationParents(int $limit = 5): array {
    $rows = $this->entityManager->createQueryBuilder()
      ->select(
        'p',
        'MAX(CASE WHEN t.status = :invalidStatus THEN 1 ELSE 0 END) AS hasInvalid',
        'MAX(t.updatedAt) AS latestUpdate'
      )
      ->from(NewsletterEntity::class, 'p')
      ->join('p.children', 'n')
      ->join('n.queues', 'q')
      ->join('q.task', 't')
      ->where('p.type = :parentType')
      ->andWhere('n.type = :historyType')
      ->andWhere('n.status = :sendingStatus')
      ->andWhere('p.deletedAt IS NULL')
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('t.status IN (:stuckStatuses)')
      ->andWhere('t.status != :pausedStatus OR t.meta IS NULL OR t.meta NOT LIKE :overdueMarker')
      ->setParameter('pausedStatus', ScheduledTaskEntity::STATUS_PAUSED)
      // Held issues have their own notice.
      ->setParameter('overdueMarker', ScheduledTasksRepository::getMetaMarker(ScheduledTaskEntity::META_PAUSE_REASON, ScheduledTaskEntity::PAUSE_REASON_OVERDUE))
      ->setParameter('parentType', NewsletterEntity::TYPE_NOTIFICATION)
      ->setParameter('historyType', NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->setParameter('sendingStatus', NewsletterEntity::STATUS_SENDING)
      ->setParameter('invalidStatus', ScheduledTaskEntity::STATUS_INVALID)
      ->setParameter('stuckStatuses', [
        ScheduledTaskEntity::STATUS_PAUSED,
        ScheduledTaskEntity::STATUS_INVALID,
      ])
      ->groupBy('p.id')
      ->orderBy('latestUpdate', 'DESC')
      ->setMaxResults($limit)
      ->getQuery()->getResult();

    return array_map(static function (array $row): array {
      return [
        'parent' => $row[0],
        'hasInvalid' => (bool)$row['hasInvalid'],
      ];
    }, $rows);
  }

  /**
   * @return NewsletterEntity[]
   */
  public function findSendingNotificationHistoryWithoutPausedOrInvalidTask(NewsletterEntity $newsletter): array {
    return $this->entityManager->createQueryBuilder()
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->join('n.queues', 'q')
      ->join('q.task', 't')
      ->where('n.parent = :parent')
      ->andWhere('n.type = :type')
      ->andWhere('n.status = :status')
      ->andWhere('n.deletedAt IS NULL')
      ->andWhere('t.status != :taskStatusPaused')
      ->andWhere('t.status != :taskStatusInvalid')
      ->setParameter('parent', $newsletter)
      ->setParameter('type', NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->setParameter('status', NewsletterEntity::STATUS_SENDING)
      ->setParameter('taskStatusPaused', ScheduledTaskEntity::STATUS_PAUSED)
      ->setParameter('taskStatusInvalid', ScheduledTaskEntity::STATUS_INVALID)
      ->getQuery()->getResult();
  }

  public function countNotificationHistoriesSentBefore(NewsletterEntity $newsletter): int {
    $queryBuilder = $this->entityManager->createQueryBuilder()
      ->select('COUNT(n.id)')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.parent = :parent')
      // Resending to a failed recipient changes the status back to sending, but keeps sentAt
      ->andWhere('n.status = :status OR n.sentAt IS NOT NULL')
      ->setParameter('parent', $newsletter->getParent())
      ->setParameter('status', NewsletterEntity::STATUS_SENT);

    // Ordered by ID, because sentAt can be missing and is only precise to the second
    if ($newsletter->getStatus() === NewsletterEntity::STATUS_SENT || $newsletter->getSentAt()) {
      $queryBuilder
        ->andWhere('n.id < :id')
        ->setParameter('id', $newsletter->getId());
    }
    return (int)$queryBuilder->getQuery()->getSingleScalarResult();
  }

  /**
   * Returns standard newsletters ordered by sentAt
   * @return NewsletterEntity[]
   */
  public function getStandardNewsletterList(): array {
    return $this->entityManager->createQueryBuilder()
      ->select('PARTIAL n.{id,subject,sentAt}, PARTIAL wpPost.{id, postTitle}')
      ->addSelect('CASE WHEN n.sentAt IS NULL THEN 1 ELSE 0 END as HIDDEN sent_at_is_null')
      ->from(NewsletterEntity::class, 'n')
      ->leftJoin('n.wpPost', 'wpPost')
      ->where('n.type = :typeStandard')
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('sent_at_is_null', 'DESC')
      ->addOrderBy('n.sentAt', 'DESC')
      ->setParameter('typeStandard', NewsletterEntity::TYPE_STANDARD)
      ->getQuery()
      ->getResult();
  }

  /**
   * Returns standard newsletters and active automation emails ordered by sentAt.
   * Drafts (which includes deactivated automations) are excluded to keep the
   * dropdown focused on automations the user is currently running.
   *
   * @return NewsletterEntity[]
   */
  public function getStandardAndAutomationNewsletterList(): array {
    $queryBuilder = $this->entityManager->createQueryBuilder();
    return $queryBuilder
      ->select('PARTIAL n.{id,subject,type,sentAt}, PARTIAL wpPost.{id, postTitle}')
      ->addSelect('CASE WHEN n.sentAt IS NULL THEN 1 ELSE 0 END as HIDDEN sent_at_is_null')
      ->from(NewsletterEntity::class, 'n')
      ->leftJoin('n.wpPost', 'wpPost')
      ->where(
        $queryBuilder->expr()->orX(
          $queryBuilder->expr()->eq('n.type', ':typeStandard'),
          $queryBuilder->expr()->andX(
            $queryBuilder->expr()->in('n.type', ':automationTypes'),
            $queryBuilder->expr()->eq('n.status', ':statusActive')
          )
        )
      )
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('sent_at_is_null', 'DESC')
      ->addOrderBy('n.sentAt', 'DESC')
      ->setParameter('typeStandard', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('automationTypes', [NewsletterEntity::TYPE_AUTOMATION, NewsletterEntity::TYPE_AUTOMATION_TRANSACTIONAL], ArrayParameterType::STRING)
      ->setParameter('statusActive', NewsletterEntity::STATUS_ACTIVE)
      ->getQuery()
      ->getResult();
  }

  /**
   * Returns standard newsletters ordered by sentAt
   * filter by status STATUS_SCHEDULED, STATUS_SENDING, STATUS_SENT
   * @return NewsletterEntity[]
   */
  public function getStandardNewsletterListWithMultipleStatuses($limit): array {
    $statuses = [
      NewsletterEntity::STATUS_SCHEDULED,
      NewsletterEntity::STATUS_SENDING,
      NewsletterEntity::STATUS_SENT,
    ];

    $query = $this->entityManager->createQueryBuilder()
      ->select('PARTIAL n.{id,subject,sentAt}')
      ->addSelect('CASE WHEN n.sentAt IS NULL THEN 1 ELSE 0 END as HIDDEN sent_at_is_null')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.type = :typeStandard')
      ->andWhere('n.status IN (:statuses)')
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('sent_at_is_null', 'DESC')
      ->addOrderBy('n.sentAt', 'DESC')
      ->setParameter('typeStandard', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('statuses', $statuses);

    if (is_int($limit)) {
      $query->setMaxResults($limit);
    }

    $result = $query->getQuery()->getResult();
    if (!is_array($result)) {
      return [];
    }
    /** @var NewsletterEntity[] $result */
    return $result;
  }

  /**
   * Returns sent post-notification history newsletters ordered by sentAt
   * @return NewsletterEntity[]
   */
  public function getNotificationHistoryItems($limit): array {
    $query = $this->entityManager->createQueryBuilder()
      ->select('PARTIAL n.{id,subject,sentAt}')
      ->addSelect('CASE WHEN n.sentAt IS NULL THEN 1 ELSE 0 END as HIDDEN sent_at_is_null')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.type = :typeNotificationHistory')
      ->andWhere('n.status = :status')
      ->andWhere('n.deletedAt IS NULL')
      ->orderBy('sent_at_is_null', 'DESC')
      ->addOrderBy('n.sentAt', 'DESC')
      ->setParameter('typeNotificationHistory', NewsletterEntity::TYPE_NOTIFICATION_HISTORY)
      ->setParameter('status', NewsletterEntity::STATUS_SENT);

    if (is_int($limit)) {
      $query->setMaxResults($limit);
    }

    $result = $query->getQuery()->getResult();
    if (!is_array($result)) {
      return [];
    }
    /** @var NewsletterEntity[] $result */
    return $result;
  }

  public function prefetchOptions(array $newsletters) {
    $this->entityManager->createQueryBuilder()
      ->select('PARTIAL n.{id}, o, opf')
      ->from(NewsletterEntity::class, 'n')
      ->join('n.options', 'o')
      ->join('o.optionField', 'opf')
      ->where('n.id IN (:newsletters)')
      ->setParameter('newsletters', $newsletters)
      ->getQuery()
      ->getResult();
  }

  public function prefetchSegments(array $newsletters) {
    $this->entityManager->createQueryBuilder()
      ->select('PARTIAL n.{id}, ns, s')
      ->from(NewsletterEntity::class, 'n')
      ->join('n.newsletterSegments', 'ns')
      ->join('ns.segment', 's')
      ->where('n.id IN (:newsletters)')
      ->setParameter('newsletters', $newsletters)
      ->getQuery()
      ->getResult();
  }

  /**
   * Returns a list of emails that are either scheduled standard emails
   * or active automatic emails of the provided types.
   *
   * @param array $automaticEmailTypes
   *
   * @return array
   */
  public function getScheduledStandardEmailsAndActiveAutomaticEmails(array $automaticEmailTypes): array {
    $queryBuilder = $this->entityManager->createQueryBuilder();

    $newsletters = $queryBuilder
      ->select('n')
      ->from(NewsletterEntity::class, 'n')
      ->orWhere(
        $queryBuilder->expr()->andX(
          $queryBuilder->expr()->eq('n.type', ':typeStandard'),
          $queryBuilder->expr()->eq('n.status', ':statusScheduled')
        )
      )
      ->orWhere(
        $queryBuilder->expr()->andX(
          $queryBuilder->expr()->in('n.type', ':automaticEmailTypes'),
          $queryBuilder->expr()->eq('n.status', ':statusActive')
        )
      )
      ->setParameter('typeStandard', NewsletterEntity::TYPE_STANDARD)
      ->setParameter('statusScheduled', NewsletterEntity::STATUS_SCHEDULED)
      ->setParameter('automaticEmailTypes', $automaticEmailTypes)
      ->setParameter('statusActive', NewsletterEntity::STATUS_ACTIVE)
      ->getQuery()
      ->getResult();

    return $newsletters;
  }

  public function getCorruptNewsletters(): array {
    return $this->findBy(['status' => NewsletterEntity::STATUS_CORRUPT, 'deletedAt' => null]);
  }

  public function setAsCorrupt(NewsletterEntity $entity): void {
    $entity->setStatus(NewsletterEntity::STATUS_CORRUPT);
    $this->persist($entity);
    $this->flush();
  }

  /**
   * @param int[] $parentIds
   * @return int[]
   */
  public function fetchChildrenIds(array $parentIds): array {
    /** @var string[] $ids */
    $ids = $this->entityManager->createQueryBuilder()
      ->select('n.id')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.parent IN (:ids)')
      ->setParameter('ids', $parentIds)
      ->getQuery()
      ->getSingleColumnResult();
    return array_map('intval', $ids);
  }

  public function getWpPostIds(array $ids): array {
      /** @var string[] $wpPostIds */
      $wpPostIds = $this->entityManager->createQueryBuilder()
        ->select('IDENTITY(n.wpPost) AS id')
        ->from(NewsletterEntity::class, 'n')
        ->where('n.id IN (:ids)')
        ->andWhere('n.wpPost IS NOT NULL')
        ->setParameter('ids', $ids)
        ->getQuery()
        ->getSingleColumnResult();

      $wpPostIds = array_map('intval', $wpPostIds);

      return $wpPostIds;
  }

  /**
   * @param int[] $ids
   * @return int[] the subset of $ids that are not of the given type
   */
  public function getIdsExcludingType(array $ids, string $type): array {
    if (!$ids) {
      return [];
    }
    /** @var string[] $filteredIds */
    $filteredIds = $this->entityManager->createQueryBuilder()
      ->select('n.id')
      ->from(NewsletterEntity::class, 'n')
      ->where('n.id IN (:ids)')
      ->andWhere('n.type != :type')
      ->setParameter('ids', $ids)
      ->setParameter('type', $type)
      ->getQuery()
      ->getSingleColumnResult();
    return array_map('intval', $filteredIds);
  }
}
