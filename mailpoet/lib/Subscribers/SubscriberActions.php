<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Subscribers;

use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Scheduler\WelcomeScheduler;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ConfirmationEmailResolver;
use MailPoet\UnexpectedValueException;
use MailPoet\Util\Helpers;
use MailPoetVendor\Carbon\Carbon;

class SubscriberActions {
  /**
   * Key in the subscriber's unconfirmed data holding IDs of lists the subscriber
   * left earlier and asked to join again. They are added after confirmation.
   */
  public const SEGMENTS_TO_CONFIRM = 'segments_to_confirm';

  /** @var SettingsController */
  private $settings;

  /** @var NewSubscriberNotificationMailer */
  private $newSubscriberNotificationMailer;

  /** @var ConfirmationEmailMailer */
  private $confirmationEmailMailer;

  /** @var WelcomeScheduler */
  private $welcomeScheduler;

  /** @var SubscriberSaveController */
  private $subscriberSaveController;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var ConfirmationEmailResolver */
  private $confirmationEmailResolver;

  public function __construct(
    SettingsController $settings,
    NewSubscriberNotificationMailer $newSubscriberNotificationMailer,
    ConfirmationEmailMailer $confirmationEmailMailer,
    WelcomeScheduler $welcomeScheduler,
    SegmentsRepository $segmentsRepository,
    SubscriberSaveController $subscriberSaveController,
    SubscribersRepository $subscribersRepository,
    SubscriberSegmentRepository $subscriberSegmentRepository,
    ConfirmationEmailResolver $confirmationEmailResolver
  ) {
    $this->settings = $settings;
    $this->newSubscriberNotificationMailer = $newSubscriberNotificationMailer;
    $this->confirmationEmailMailer = $confirmationEmailMailer;
    $this->welcomeScheduler = $welcomeScheduler;
    $this->subscriberSaveController = $subscriberSaveController;
    $this->subscribersRepository = $subscribersRepository;
    $this->subscriberSegmentRepository = $subscriberSegmentRepository;
    $this->segmentsRepository = $segmentsRepository;
    $this->confirmationEmailResolver = $confirmationEmailResolver;
  }

  /**
   * Returns SubscriberEntity and associative array with some metadata related to the subscription (e.g. ['confirmationEmailResult' => $exception])
   * @param array $subscriberData Subscriber data (email, first_name, last_name, etc.)
   * @param array $segmentIds IDs of segments to subscribe to
   * @return array{0: SubscriberEntity, 1: array{confirmationEmailResult: bool|\Exception, error?: string}}
   * @throws UnexpectedValueException When the email address can't be used to sign up
   */
  public function subscribe($subscriberData = [], $segmentIds = []): array {
    if (isset($subscriberData['email']) && !is_string($subscriberData['email'])) {
      throw new UnexpectedValueException(__('Your email address is invalid!', 'mailpoet'));
    }

    // filter out keys from the subscriber_data array
    // that should not be editable when subscribing
    $subscriberData = $this->subscriberSaveController->filterOutReservedColumns($subscriberData);
    unset($subscriberData[self::SEGMENTS_TO_CONFIRM]);

    $signupConfirmationEnabled = (bool)$this->settings->get(
      'signup_confirmation.enabled'
    );

    $subscriberData['subscribed_ip'] = Helpers::getIP();

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $subscriberData['email']]);
    if ($subscriber instanceof SubscriberEntity && !$this->subscribersRepository->hasEmail($subscriber, $subscriberData['email'])) {
      throw new UnexpectedValueException(__('This email address can’t be used to sign up. Please use a different one.', 'mailpoet'));
    }
    $previousStatus = $subscriber instanceof SubscriberEntity ? $subscriber->getStatus() : null;
    $wasAlreadySubscribed = $previousStatus === SubscriberEntity::STATUS_SUBSCRIBED;
    $isUnconfirmedResubscription = (
      $subscriber instanceof SubscriberEntity
      && $subscriber->getStatus() === SubscriberEntity::STATUS_UNCONFIRMED
    );
    $segmentIdsToConfirm = [];
    if (!$subscriber && !isset($subscriberData['source'])) {
      $subscriberData['source'] = Source::FORM;
    }

    if (!$subscriber || !$signupConfirmationEnabled) {
      // create new subscriber or update if no confirmation is required
      $subscriber = $this->subscriberSaveController->createOrUpdate($subscriberData, $subscriber);
      // custom fields should use the same approach as the subscriber main data that means to wait on confirmation
      $this->subscriberSaveController->updateCustomFields($subscriberData, $subscriber);
    } else if ($wasAlreadySubscribed) {
      // Lists the subscriber isn't in yet are added only after confirmation
      $segmentIdsToConfirm = $this->holdSegmentsForConfirmation($subscriber, $segmentIds);
    } else {
      // store subscriber data to be updated after confirmation
      $unconfirmedData = $this->subscriberSaveController->filterOutReservedColumns($subscriberData);
      $unconfirmedData = json_encode($unconfirmedData);
      $subscriber->setUnconfirmedData($unconfirmedData ?: null);
    }

    // restore trashed subscriber
    if ($subscriber->getDeletedAt()) {
      $subscriber->setDeletedAt(null);
    }

    // set status depending on signup confirmation setting
    if ($subscriber->getStatus() !== SubscriberEntity::STATUS_SUBSCRIBED) {
      if ($signupConfirmationEnabled === true) {
        $subscriber->setStatus(SubscriberEntity::STATUS_UNCONFIRMED);
        if ($previousStatus !== SubscriberEntity::STATUS_UNCONFIRMED) {
          $subscriber->setConfirmationsCount(0);
          $subscriber->setLastConfirmationEmailSentAt(null);
          $subscriber->setLastSubscribedAt(Carbon::now()->millisecond(0));
        }
      } else {
        $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
      }
    }

    $this->subscribersRepository->flush();

    $metaData = ['confirmationEmailResult' => false];
    // link subscriber to segments
    $segments = $this->segmentsRepository->findByIds($segmentIds);
    $this->subscriberSegmentRepository->subscribeToSegments(
      $subscriber,
      array_filter($segments, function (SegmentEntity $segment) use ($segmentIdsToConfirm): bool {
        return !in_array((int)$segment->getId(), $segmentIdsToConfirm, true);
      })
    );

    // resolve confirmation settings from segment-level overrides, from the waiting lists if any wait
    $segmentsToConfirm = array_filter($segments, function (SegmentEntity $segment) use ($segmentIdsToConfirm): bool {
      return in_array((int)$segment->getId(), $segmentIdsToConfirm, true);
    });
    [$confirmationEmailId, $confirmationPageId] = $this->confirmationEmailResolver->resolveFromSegments($segmentsToConfirm ?: $segments);

    try {
      if (
        $signupConfirmationEnabled
        && ($isUnconfirmedResubscription || $segmentIdsToConfirm)
        && $subscriber->getConfirmationsCount() >= ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS
      ) {
        $metaData['error'] = $this->getMaxConfirmationEmailsReachedError();
      } else if (!$wasAlreadySubscribed || $segmentIdsToConfirm) {
        $metaData['confirmationEmailResult'] = $this->confirmationEmailMailer->sendConfirmationEmailOnce($subscriber, $confirmationEmailId, $confirmationPageId, true);
      }
    } catch (\Exception $e) {
      $metaData['confirmationEmailResult'] = $e;
    }

    // We want to send the notification on subscribe only when signupConfirmation is disabled
    if ($signupConfirmationEnabled === false && $subscriber->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED) {
      $this->newSubscriberNotificationMailer->send($subscriber, $this->segmentsRepository->findByIds($segmentIds));

      $this->welcomeScheduler->scheduleSubscriberWelcomeNotification(
        $subscriber->getId(),
        $segmentIds
      );
    }

    return [$subscriber, $metaData];
  }

  /**
   * Stores lists the subscriber isn't subscribed to yet in their unconfirmed data, so they
   * are added only after the subscriber confirms. The caller sends the confirmation email.
   * @param array<int|string> $segmentIds IDs of lists the subscriber asked to join
   * @return int[] IDs from $segmentIds that wait for confirmation
   */
  public function holdSegmentsForConfirmation(SubscriberEntity $subscriber, array $segmentIds): array {
    $segmentIdsToConfirm = $this->getSegmentIdsNotSubscribedTo($subscriber, $segmentIds);
    // Lists that were deleted or joined in the meantime don't wait anymore
    $previousSegmentIdsToConfirm = $this->getSegmentIdsNotSubscribedTo($subscriber, $this->getSegmentIdsToConfirm($subscriber));
    // Trashed lists can't be confirmed, so they don't affect the limit
    if (
      $this->segmentsRepository->findActiveNotSubscribedByIds($subscriber, $segmentIdsToConfirm)
      && !$this->segmentsRepository->findActiveNotSubscribedByIds($subscriber, $previousSegmentIdsToConfirm)
    ) {
      // Emails sent for the original sign-up don't count towards the limit for this confirmation
      $subscriber->setConfirmationsCount(0);
    }
    $pendingSegmentIds = array_values(array_unique(array_merge($previousSegmentIdsToConfirm, $segmentIdsToConfirm)));
    $subscriber->setUnconfirmedData(
      $pendingSegmentIds ? (string)json_encode([self::SEGMENTS_TO_CONFIRM => $pendingSegmentIds]) : null
    );
    return $segmentIdsToConfirm;
  }

  /**
   * @param array<int|string> $segmentIds
   * @return int[] IDs from $segmentIds of existing lists the subscriber isn't subscribed to
   */
  private function getSegmentIdsNotSubscribedTo(SubscriberEntity $subscriber, array $segmentIds): array {
    $subscribedSegmentIds = [];
    foreach ($subscriber->getSubscriberSegments() as $subscriberSegment) {
      $segment = $subscriberSegment->getSegment();
      if ($segment instanceof SegmentEntity && $subscriberSegment->getStatus() === SubscriberEntity::STATUS_SUBSCRIBED) {
        $subscribedSegmentIds[] = (int)$segment->getId();
      }
    }
    $existingSegmentIds = array_map(function (SegmentEntity $segment): int {
      return (int)$segment->getId();
    }, $this->segmentsRepository->findByIds($segmentIds));
    $result = [];
    foreach (array_unique(array_map('intval', $segmentIds)) as $segmentId) {
      if (in_array($segmentId, $existingSegmentIds, true) && !in_array($segmentId, $subscribedSegmentIds, true)) {
        $result[] = $segmentId;
      }
    }
    return $result;
  }

  /**
   * @return int[]
   */
  private function getSegmentIdsToConfirm(SubscriberEntity $subscriber): array {
    $unconfirmedData = json_decode((string)$subscriber->getUnconfirmedData(), true);
    return is_array($unconfirmedData) ? self::readSegmentIdsToConfirm($unconfirmedData) : [];
  }

  /**
   * @param array<mixed> $unconfirmedData Decoded unconfirmed data of a subscriber
   * @return int[]
   */
  public static function readSegmentIdsToConfirm(array $unconfirmedData): array {
    $segmentIds = $unconfirmedData[self::SEGMENTS_TO_CONFIRM] ?? [];
    if (!is_array($segmentIds)) {
      return [];
    }
    return array_map(function ($segmentId): int {
      return is_numeric($segmentId) ? (int)$segmentId : 0;
    }, $segmentIds);
  }

  private function getMaxConfirmationEmailsReachedError(): string {
    return __('We\'ve already sent you a confirmation email. Please check your inbox or spam folder.', 'mailpoet');
  }
}
