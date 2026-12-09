<?php declare(strict_types = 1);

namespace MailPoet\Newsletter\Listing;

use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterOptionEntity;
use MailPoet\Entities\NewsletterOptionFieldEntity;
use MailPoet\Entities\NewsletterSegmentEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Listing\ListingDateRangeFilterTrait;
use MailPoet\Listing\ListingDefinition;
use MailPoet\Listing\ListingRepository;
use MailPoet\Newsletter\Sending\NewsletterReplayMetadata;
use MailPoet\Newsletter\Sending\TimeZoneCampaignScheduler;
use MailPoet\Util\Helpers;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Doctrine\ORM\EntityManager;
use MailPoetVendor\Doctrine\ORM\QueryBuilder;

class NewsletterListingRepository extends ListingRepository {
  use ListingDateRangeFilterTrait;

  /**
   * Filter-only status: a sending email whose latest send is paused. It is not a
   * stored status and is deliberately absent from $supportedStatuses (listing groups).
   */
  public const FILTER_STATUS_PAUSED = 'paused';

  /** Largest number of values a multi-value filter (status, lists) accepts. */
  public const MAX_FILTER_SET_VALUES = 100;

  private static $supportedStatuses = [
    NewsletterEntity::STATUS_DRAFT,
    NewsletterEntity::STATUS_SCHEDULED,
    NewsletterEntity::STATUS_SENDING,
    NewsletterEntity::STATUS_SENT,
    NewsletterEntity::STATUS_ACTIVE,
  ];

  private static $supportedTypes = [
    NewsletterEntity::TYPE_STANDARD,
    NewsletterEntity::TYPE_RE_ENGAGEMENT,
    NewsletterEntity::TYPE_WELCOME,
    NewsletterEntity::TYPE_AUTOMATIC,
    NewsletterEntity::TYPE_NOTIFICATION,
    NewsletterEntity::TYPE_NOTIFICATION_HISTORY,
  ];

  /** @var WPFunctions */
  private $wp;

  /** @var ListingDefinition|null */
  private $statusCountsDefinition;

  /** @var array<string, array<string, int>> */
  private $statusCounts = [];

  public function __construct(
    EntityManager $entityManager,
    WPFunctions $wp
  ) {
    parent::__construct($entityManager);
    $this->wp = $wp;
  }

  /**
   * @return string[]
   */
  public static function getSupportedStatusesForType(?string $type): array {
    switch ($type) {
      case NewsletterEntity::TYPE_STANDARD:
        return [
          NewsletterEntity::STATUS_DRAFT,
          NewsletterEntity::STATUS_SCHEDULED,
          NewsletterEntity::STATUS_SENDING,
          self::FILTER_STATUS_PAUSED,
          NewsletterEntity::STATUS_SENT,
        ];
      case NewsletterEntity::TYPE_NOTIFICATION_HISTORY:
        return [
          NewsletterEntity::STATUS_SENDING,
          self::FILTER_STATUS_PAUSED,
          NewsletterEntity::STATUS_SENT,
        ];
      case NewsletterEntity::TYPE_NOTIFICATION:
      case NewsletterEntity::TYPE_RE_ENGAGEMENT:
      case NewsletterEntity::TYPE_WELCOME:
      case NewsletterEntity::TYPE_AUTOMATIC:
        return [NewsletterEntity::STATUS_ACTIVE, NewsletterEntity::STATUS_DRAFT];
      default:
        return [];
    }
  }

  /**
   * Groups a listing request or a bulk action may name for the type. Paused is a
   * status tab and filter value only, not a group the listing query applies.
   *
   * @return string[]
   */
  public static function getSupportedGroupsForType(?string $type): array {
    $statuses = array_diff(self::getSupportedStatusesForType($type), [self::FILTER_STATUS_PAUSED]);
    return array_merge(['all'], array_values($statuses), ['trash']);
  }

  /**
   * A list ID filter value: a non-negative integer or a string of digits.
   *
   * @param mixed $value
   * @phpstan-assert-if-true int|string $value
   */
  public static function isListId($value): bool {
    return is_int($value) ? $value >= 0 : (is_string($value) && ctype_digit($value));
  }

  public function getFilters(ListingDefinition $definition): array {
    $parameters = $definition->getParameters();
    $typeParam = $parameters['type'] ?? null;

    // Options are every list linked to any email of the type, trashed or not, whatever the
    // group, so they stay the same when switching tabs. Soft-deleted lists are not excluded.
    $queryBuilder = clone $this->queryBuilder;
    $queryBuilder->from(NewsletterEntity::class, 'n');
    if ($typeParam) {
      $this->applyType($queryBuilder, $typeParam);
    }
    $parentId = $parameters['parentId'] ?? null;
    if ($parentId) {
      $queryBuilder
        ->andWhere('n.parent = :parentId')
        ->setParameter('parentId', $parentId);
    }

    $queryBuilder
      ->select('DISTINCT s.id, s.name')
      ->join('n.newsletterSegments', 'ns')
      ->join('ns.segment', 's')
      ->orderBy('s.name')
      ->addOrderBy('s.id');

    $segmentList = [
      [
        'label' => __('All Lists', 'mailpoet'),
        'value' => '',
      ],
    ];

    foreach ($queryBuilder->getQuery()->getResult() as $item) {
      $segmentList[] = [
        'label' => $item['name'],
        'value' => $item['id'],
      ];
    }
    $filters = ['segment' => $segmentList];
    $statusOptions = is_string($typeParam) ? $this->getStatusOptions($definition, $typeParam, $definition->getGroup() === 'trash') : [];
    if ($statusOptions) {
      $filters['status'] = $statusOptions;
    }
    return $filters;
  }

  /**
   * The status filter options, labelled with the counts of trashed emails on the
   * Trash tab and of the other emails on every other tab.
   *
   * @return array<int, array{label: string, value: string}>
   */
  private function getStatusOptions(ListingDefinition $definition, string $type, bool $trashed): array {
    $statuses = self::getSupportedStatusesForType($type);
    if (!$statuses) {
      return [];
    }

    $counts = $this->getStatusCounts($definition, $type, $trashed);

    $labels = $this->getStatusLabels($type);
    $options = [];
    foreach ($statuses as $status) {
      $options[] = [
        // translators: %1$s is the name of a filter option, %2$s is the number of matching items.
        'label' => sprintf(__('%1$s (%2$s)', 'mailpoet'), $labels[$status], $this->wp->numberFormatI18n($counts[$status] ?? 0)),
        'value' => $status,
      ];
    }
    return $options;
  }

  /**
   * Counts the trashed or live emails of the type (and parent) for each status the way
   * the status filter selects them: “Sending” excludes and “Paused” includes paused
   * emails. getFilters() and getGroups() get the same definition in one listing
   * request, so the counts are kept for that definition only.
   *
   * @return array<string, int>
   */
  private function getStatusCounts(ListingDefinition $definition, string $type, bool $trashed): array {
    if ($this->statusCountsDefinition !== $definition) {
      $this->statusCountsDefinition = $definition;
      $this->statusCounts = [];
    }
    $key = $trashed ? 'trash' : 'live';
    if (isset($this->statusCounts[$key])) {
      return $this->statusCounts[$key];
    }

    $parentId = $definition->getParameters()['parentId'] ?? null;
    $queryBuilder = clone $this->queryBuilder;
    $queryBuilder->from(NewsletterEntity::class, 'n');
    $this->applyParameters($queryBuilder, ['type' => $type, 'parentId' => $parentId ? (int)$parentId : null]);
    $queryBuilder->andWhere($trashed ? 'n.deletedAt IS NOT NULL' : 'n.deletedAt IS NULL');
    $statuses = self::getSupportedStatusesForType($type);
    $pausedCount = 0;
    if (in_array(self::FILTER_STATUS_PAUSED, $statuses, true)) {
      $pausedQueryBuilder = clone $queryBuilder;
      $pausedQueryBuilder
        ->select('COUNT(n)')
        ->andWhere('n.status = :filterSendingStatus')
        ->andWhere($this->getPausedExistsDql($pausedQueryBuilder))
        ->setParameter('filterSendingStatus', NewsletterEntity::STATUS_SENDING);
      $pausedCount = (int)$pausedQueryBuilder->getQuery()->getSingleScalarResult();
    }

    $queryBuilder->select('n.status, COUNT(n) AS newsletterCount')->groupBy('n.status');
    $counts = [];
    foreach ($queryBuilder->getQuery()->getResult() as $row) {
      $counts[$row['status']] = (int)$row['newsletterCount'];
    }
    $counts[NewsletterEntity::STATUS_SENDING] = ($counts[NewsletterEntity::STATUS_SENDING] ?? 0) - $pausedCount;
    $counts[self::FILTER_STATUS_PAUSED] = $pausedCount;
    $this->statusCounts[$key] = $counts;
    return $counts;
  }

  /** @return array<string, string> */
  private function getStatusLabels(string $type): array {
    $isAutomated = in_array($type, [
      NewsletterEntity::TYPE_NOTIFICATION,
      NewsletterEntity::TYPE_RE_ENGAGEMENT,
      NewsletterEntity::TYPE_WELCOME,
      NewsletterEntity::TYPE_AUTOMATIC,
    ], true);
    return [
      NewsletterEntity::STATUS_DRAFT => $isAutomated ? __('Not active', 'mailpoet') : __('Draft', 'mailpoet'),
      NewsletterEntity::STATUS_SCHEDULED => __('Scheduled', 'mailpoet'),
      NewsletterEntity::STATUS_SENDING => __('Sending', 'mailpoet'),
      self::FILTER_STATUS_PAUSED => __('Paused', 'mailpoet'),
      NewsletterEntity::STATUS_SENT => __('Sent', 'mailpoet'),
      NewsletterEntity::STATUS_ACTIVE => __('Active', 'mailpoet'),
    ];
  }

  public function getGroups(ListingDefinition $definition): array {
    $queryBuilder = clone $this->queryBuilder;
    $this->applyFromClause($queryBuilder);
    $this->applyParameters($queryBuilder, $definition->getParameters());

    // total count
    $countQueryBuilder = clone $queryBuilder;
    $countQueryBuilder->select('COUNT(n) AS newsletterCount');
    $countQueryBuilder->andWhere('n.deletedAt IS NULL');
    $totalCount = (int)$countQueryBuilder->getQuery()->getSingleScalarResult();

    // trashed count
    $trashedCountQueryBuilder = clone $queryBuilder;
    $trashedCountQueryBuilder->select('COUNT(n) AS newsletterCount');
    $trashedCountQueryBuilder->andWhere('n.deletedAt IS NOT NULL');
    $trashedCount = (int)$trashedCountQueryBuilder->getQuery()->getSingleScalarResult();

    $groups = [
      [
        'name' => 'all',
        'label' => __('All', 'mailpoet'),
        'count' => $totalCount,
      ],
    ];

    // The status tabs count like the status filter they set, ignoring search and filters.
    $type = $definition->getParameters()['type'] ?? null;
    $statuses = is_string($type) ? self::getSupportedStatusesForType($type) : [];
    if ($statuses) {
      $counts = $this->getStatusCounts($definition, (string)$type, false);
      $labels = $this->getStatusLabels((string)$type);
      foreach ($statuses as $status) {
        $groups[] = [
          'name' => $status,
          'label' => $labels[$status],
          'count' => $counts[$status] ?? 0,
        ];
      }
    }

    $groups[] = [
      'name' => 'trash',
      'label' => __('Trash', 'mailpoet'),
      'count' => $trashedCount,
    ];

    return $groups;
  }

  protected function applySelectClause(QueryBuilder $queryBuilder) {
    $queryBuilder->select("PARTIAL n.{id,subject,hash,type,status,sentAt,createdAt,updatedAt,deletedAt}, PARTIAL wpPost.{id,postTitle}");
  }

  protected function applyFromClause(QueryBuilder $queryBuilder) {
    $queryBuilder->from(NewsletterEntity::class, 'n')
      ->leftJoin('n.wpPost', 'wpPost');
  }

  protected function applyGroup(QueryBuilder $queryBuilder, string $group) {
    // include/exclude deleted
    if ($group === 'trash') {
      $queryBuilder->andWhere('n.deletedAt IS NOT NULL');
    } else {
      $queryBuilder->andWhere('n.deletedAt IS NULL');
    }

    if (!in_array($group, self::$supportedStatuses)) {
      return;
    }

    $queryBuilder
      ->andWhere('n.status = :status')
      ->setParameter('status', $group);
  }

  protected function applySearch(QueryBuilder $queryBuilder, string $search, array $parameters = []) {
    $search = Helpers::escapeSearch($search);

    $type = $parameters['type'] ?? null;

    if ($type && $type === NewsletterEntity::TYPE_NOTIFICATION_HISTORY) {
      $queryBuilder
        ->leftJoin('n.queues', 'sq')
        ->andWhere('sq.newsletterRenderedSubject LIKE :search or n.subject LIKE :search')
        ->setParameter('search', "%$search%");
    } else {
      $queryBuilder
        ->andWhere('n.subject LIKE :search')
        ->setParameter('search', "%$search%");
    }
  }

  protected function applyConstraints(QueryBuilder $queryBuilder, ListingDefinition $definition) {
    parent::applyConstraints($queryBuilder, $definition);
    // The status filter depends on the email type, which applyFilters() does not receive.
    $type = $definition->getParameters()['type'] ?? null;
    $this->applyStatusFilter(
      $queryBuilder,
      $definition->getFilters()['status'] ?? null,
      is_string($type) ? $type : null
    );
  }

  protected function applyFilters(QueryBuilder $queryBuilder, array $filters) {
    $segmentId = $filters['segment'] ?? null;
    if ($segmentId !== null && $segmentId !== '') {
      if (!self::isListId($segmentId)) {
        $queryBuilder->andWhere('1 = 0');
        return;
      }
      $queryBuilder
        ->andWhere($this->getListMembershipCondition($queryBuilder, 'nsLegacy', 'segmentId'))
        ->setParameter('segmentId', [(int)$segmentId]);
    }

    $this->applySentAtBound($queryBuilder, $filters['sent_at_from'] ?? null, false);
    $this->applySentAtBound($queryBuilder, $filters['sent_at_to'] ?? null, true);

    // Filter by segment IDs with advanced operators
    $segmentIds = $filters['segment_ids'] ?? null;
    if ($segmentIds === null || $segmentIds === '' || $segmentIds === []) {
      return;
    }
    $segmentOperator = $filters['segment_operator'] ?? null;
    $segmentIds = $this->normalizeSegmentIds($segmentIds);
    if ($segmentIds === null || !in_array($segmentOperator, ['isAny', 'isNone'], true)) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }

    $queryBuilder
      ->andWhere(($segmentOperator === 'isNone' ? 'NOT ' : '') . $this->getListMembershipCondition($queryBuilder, 'nsIds', 'segmentIds'))
      ->setParameter('segmentIds', $segmentIds);
  }

  /**
   * Matches `sent_at` only, so scheduled and other unsent emails never match. A
   * `yyyy-MM-dd` value is a whole site-local day; any other value matches nothing.
   *
   * @param mixed $value
   */
  private function applySentAtBound(QueryBuilder $queryBuilder, $value, bool $isUpperBound): void {
    if ($value === null || $value === '') {
      return;
    }
    $param = $isUpperBound ? 'sentToUtc' : 'sentFromUtc';
    if (!is_string($value)) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }
    $dayStart = $this->getSiteDayStartInUtc($value, $isUpperBound ? 1 : 0);
    if ($dayStart === null) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }
    $queryBuilder
      ->andWhere('n.sentAt ' . ($isUpperBound ? '<' : '>=') . " :$param")
      ->setParameter($param, $dayStart);
  }

  /**
   * Whether the filtered newsletters (every page) go to more than one list,
   * counting only what the Lists column shows: lists that are not deleted, and
   * "All subscribers" for campaigns sent to everyone.
   */
  public function hasNewslettersInSeveralLists(ListingDefinition $definition): bool {
    $lists = $this->createFilteredQueryBuilder($definition)
      ->select('DISTINCT IDENTITY(listMembership.segment)')
      ->join('n.newsletterSegments', 'listMembership')
      ->join('listMembership.segment', 'listSegment')
      ->andWhere('listSegment.deletedAt IS NULL')
      ->setMaxResults(2)
      ->getQuery()
      ->getScalarResult();
    if (count($lists) !== 1) {
      return count($lists) > 1;
    }
    $allSubscribersCampaigns = $this->createFilteredQueryBuilder($definition)
      ->select('n.id')
      ->join('n.options', 'allSubscribersOption')
      ->join('allSubscribersOption.optionField', 'allSubscribersOptionField')
      ->andWhere("allSubscribersOption.value = '1'")
      ->andWhere('allSubscribersOptionField.name = :allSubscribersColumnOptionName')
      ->setParameter('allSubscribersColumnOptionName', NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS)
      ->setMaxResults(1)
      ->getQuery()
      ->getScalarResult();
    return count($allSubscribersCampaigns) > 0;
  }

  /**
   * The newsletter goes to one of the lists. An "all subscribers" campaign has no
   * lists but goes to every list, so it matches too.
   */
  private function getListMembershipCondition(QueryBuilder $queryBuilder, string $alias, string $parameter): string {
    $entityManager = $queryBuilder->getEntityManager();
    $inLists = $entityManager->createQueryBuilder()
      ->select('1')
      ->from(NewsletterSegmentEntity::class, $alias)
      ->where("$alias.newsletter = n")
      ->andWhere("$alias.segment IN (:$parameter)")
      ->getDQL();
    $allSubscribers = $entityManager->createQueryBuilder()
      ->select('1')
      ->from(NewsletterOptionEntity::class, "{$alias}AllOption")
      ->innerJoin("{$alias}AllOption.optionField", "{$alias}AllField")
      ->where("{$alias}AllOption.newsletter = n")
      ->andWhere("{$alias}AllOption.value = '1'")
      ->andWhere("{$alias}AllField.name = :allSubscribersOptionName")
      ->getDQL();
    $queryBuilder->setParameter('allSubscribersOptionName', NewsletterOptionFieldEntity::NAME_SEND_TO_ALL_SUBSCRIBERS);
    return "(EXISTS ($inLists) OR EXISTS ($allSubscribers))";
  }

  /**
   * @param mixed $segmentIds
   * @return int[]|null Null when the value is not a list of list IDs
   */
  private function normalizeSegmentIds($segmentIds): ?array {
    if (!is_array($segmentIds)) {
      return null;
    }
    $ids = [];
    foreach ($segmentIds as $id) {
      if (!self::isListId($id)) {
        return null;
      }
      $ids[] = (int)$id;
    }
    return $ids;
  }

  /**
   * @param mixed $status A status string or a list of them
   */
  private function applyStatusFilter(QueryBuilder $queryBuilder, $status, ?string $type): void {
    if ($status === null || $status === '' || $status === []) {
      return;
    }
    $requested = array_filter(is_array($status) ? $status : [$status], 'is_string');
    $statuses = array_values(array_intersect(self::getSupportedStatusesForType($type), $requested));
    if ($statuses === []) {
      $queryBuilder->andWhere('1 = 0');
      return;
    }

    $conditions = [];
    $plainStatuses = array_values(array_diff($statuses, [NewsletterEntity::STATUS_SENDING, self::FILTER_STATUS_PAUSED]));
    if ($plainStatuses) {
      $conditions[] = 'n.status IN (:filterStatuses)';
      $queryBuilder->setParameter('filterStatuses', $plainStatuses);
    }
    $wantsSending = in_array(NewsletterEntity::STATUS_SENDING, $statuses, true);
    $wantsPaused = in_array(self::FILTER_STATUS_PAUSED, $statuses, true);
    if ($wantsSending || $wantsPaused) {
      $queryBuilder->setParameter('filterSendingStatus', NewsletterEntity::STATUS_SENDING);
      if ($wantsSending && $wantsPaused) {
        $conditions[] = 'n.status = :filterSendingStatus';
      } else {
        $isPaused = $this->getPausedExistsDql($queryBuilder);
        $conditions[] = 'n.status = :filterSendingStatus AND ' . ($wantsPaused ? '' : 'NOT ') . $isPaused;
      }
    }
    $queryBuilder->andWhere('(' . implode(') OR (', $conditions) . ')');
  }

  /**
   * Mirrors the “paused” label: a non-time-zone email is paused when its latest
   * non-replay queue is paused, a time zone campaign when any of its batches is.
   * Known gap: batches of an older time zone campaign also count; those queues are
   * deleted when a campaign is rescheduled, so this needs a started campaign to be
   * replaced by a newer queue.
   */
  private function getPausedExistsDql(QueryBuilder $queryBuilder): string {
    $entityManager = $queryBuilder->getEntityManager();
    $latestQueueId = $entityManager->createQueryBuilder()
      ->select('MAX(pausedLatest.id)')
      ->from(SendingQueueEntity::class, 'pausedLatest')
      ->where('pausedLatest.newsletter = n.id')
      ->andWhere('pausedLatest.meta IS NULL OR pausedLatest.meta NOT LIKE :pausedReplayMeta')
      ->getDQL();
    $pausedQueue = $entityManager->createQueryBuilder()
      ->select('1')
      ->from(SendingQueueEntity::class, 'pausedQueue')
      ->join('pausedQueue.task', 'pausedTask')
      ->where('pausedQueue.newsletter = n.id')
      ->andWhere('pausedTask.status = :pausedTaskStatus')
      ->andWhere('pausedQueue.meta IS NULL OR pausedQueue.meta NOT LIKE :pausedReplayMeta')
      ->andWhere("pausedQueue.id = ($latestQueueId) OR pausedQueue.meta LIKE :pausedTimeZoneMeta")
      ->getDQL();
    $queryBuilder
      ->setParameter('pausedTaskStatus', ScheduledTaskEntity::STATUS_PAUSED)
      ->setParameter('pausedReplayMeta', NewsletterReplayMetadata::getMetaLikePattern())
      ->setParameter('pausedTimeZoneMeta', '%"' . TimeZoneCampaignScheduler::META_SEND_BY_TIMEZONE . '":true%');
    return 'EXISTS (' . $pausedQueue . ')';
  }

  protected function applyParameters(QueryBuilder $queryBuilder, array $parameters) {
    $type = $parameters['type'] ?? null;
    $group = $parameters['group'] ?? null;
    $parentId = $parameters['parentId'] ?? null;

    if ($type) {
      $this->applyType($queryBuilder, $type, $group);
    }

    if ($parentId) {
      $queryBuilder
        ->andWhere('n.parent = :parentId')
        ->setParameter('parentId', $parentId);
    }
  }

  protected function applySorting(QueryBuilder $queryBuilder, string $sortBy, string $sortOrder) {
    if ($sortBy === 'name') {
      $queryBuilder->addSelect('CONCAT(COALESCE(wpPost.postTitle, \'\'), n.subject) AS HIDDEN sortingName');
      $queryBuilder->addOrderBy("sortingName", $sortOrder);
      $queryBuilder->addOrderBy('n.id', $sortOrder);
      return;
    }
    if ($sortBy === 'sentAt') {
      $queryBuilder->addSelect('CASE WHEN n.sentAt IS NULL THEN 1 ELSE 0 END AS HIDDEN sentAtIsNull');
      $queryBuilder->addOrderBy('sentAtIsNull', 'DESC');
    }
    $queryBuilder->addOrderBy("n.$sortBy", $sortOrder);
    if ($sortBy !== 'id') {
      $queryBuilder->addOrderBy('n.id', $sortOrder);
    }
  }

  private function applyType(QueryBuilder $queryBuilder, string $type, ?string $group = null) {
    if (!in_array($type, self::$supportedTypes)) {
      return;
    }

    if ($type === NewsletterEntity::TYPE_AUTOMATIC && $group) {
      $queryBuilder
        ->join('n.options', 'o')
        ->join('o.optionField', 'opf')
        ->andWhere('o.value = :group')
        ->setParameter('group', $group)
        ->andWhere('opf.newsletterType = n.type');
    } else {
      $queryBuilder
        ->andWhere('n.type = :type')
        ->setParameter('type', $type);
    }
  }
}
