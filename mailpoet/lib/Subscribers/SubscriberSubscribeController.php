<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Subscribers;

use MailPoet\Captcha\BehavioralSignals;
use MailPoet\Captcha\CaptchaConstants;
use MailPoet\Captcha\CaptchaSession;
use MailPoet\Captcha\Validator\CaptchaValidator;
use MailPoet\Captcha\Validator\RecaptchaValidator;
use MailPoet\Captcha\Validator\TurnstileValidator;
use MailPoet\Captcha\Validator\ValidationError;
use MailPoet\Entities\FormEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberTagEntity;
use MailPoet\Form\Block\Date as DateBlock;
use MailPoet\Form\FormsRepository;
use MailPoet\Form\Util\FieldNameObfuscator;
use MailPoet\NotFoundException;
use MailPoet\Segments\SubscribersFinder;
use MailPoet\Settings\SettingsController;
use MailPoet\Statistics\StatisticsFormsRepository;
use MailPoet\Subscription\Throttling as SubscriptionThrottling;
use MailPoet\Tags\TagRepository;
use MailPoet\UnexpectedValueException;
use MailPoet\WP\Functions as WPFunctions;

class SubscriberSubscribeController {
  /** @var FormsRepository */
  private $formsRepository;

  /** @var CaptchaSession */
  private $captchaSession;

  /** @var FieldNameObfuscator */
  private $fieldNameObfuscator;

  /** @var SettingsController */
  private $settings;

  /** @var RequiredCustomFieldValidator */
  private $requiredCustomFieldValidator;

  /** @var SubscriberActions */
  private $subscriberActions;

  /** @var WPFunctions */
  private $wp;

  /** @var SubscriptionThrottling */
  private $throttling;

  /** @var StatisticsFormsRepository */
  private $statisticsFormsRepository;

  /** @var SubscribersFinder */
  private $subscribersFinder;

  /** @var TagRepository */
  private $tagRepository;

  /** @var SubscriberTagRepository */
  private $subscriberTagRepository;
  /** @var CaptchaValidator  */
  private $builtInCaptchaValidator;

  /** @var RecaptchaValidator  */
  private $recaptchaValidator;

  /** @var TurnstileValidator  */
  private $turnstileValidator;

  /** @var BehavioralSignals */
  private $behavioralSignals;

  /** @var TrackingConsentCapture */
  private $trackingConsentCapture;

  public function __construct(
    CaptchaSession $captchaSession,
    SubscriberActions $subscriberActions,
    SubscribersFinder $subscribersFinder,
    SubscriptionThrottling $throttling,
    FieldNameObfuscator $fieldNameObfuscator,
    RequiredCustomFieldValidator $requiredCustomFieldValidator,
    SettingsController $settings,
    FormsRepository $formsRepository,
    StatisticsFormsRepository $statisticsFormsRepository,
    TagRepository $tagRepository,
    SubscriberTagRepository $subscriberTagRepository,
    WPFunctions $wp,
    CaptchaValidator $builtInCaptchaValidator,
    RecaptchaValidator $recaptchaValidator,
    TurnstileValidator $turnstileValidator,
    BehavioralSignals $behavioralSignals,
    TrackingConsentCapture $trackingConsentCapture
  ) {
    $this->formsRepository = $formsRepository;
    $this->captchaSession = $captchaSession;
    $this->requiredCustomFieldValidator = $requiredCustomFieldValidator;
    $this->fieldNameObfuscator = $fieldNameObfuscator;
    $this->settings = $settings;
    $this->subscriberActions = $subscriberActions;
    $this->subscribersFinder = $subscribersFinder;
    $this->wp = $wp;
    $this->throttling = $throttling;
    $this->statisticsFormsRepository = $statisticsFormsRepository;
    $this->tagRepository = $tagRepository;
    $this->subscriberTagRepository = $subscriberTagRepository;
    $this->builtInCaptchaValidator = $builtInCaptchaValidator;
    $this->recaptchaValidator = $recaptchaValidator;
    $this->turnstileValidator = $turnstileValidator;
    $this->behavioralSignals = $behavioralSignals;
    $this->trackingConsentCapture = $trackingConsentCapture;
  }

  public function subscribe(array $data): array {
    $form = $this->getForm($data);

    if (!empty($data['email'])) {
      throw new UnexpectedValueException(__('Please leave the first field empty.', 'mailpoet'));
    }

    $captchaSettings = $this->settings->get('captcha');
    $data = $this->initCaptcha($captchaSettings, $form, $data);
    $data = $this->deobfuscateFormPayload($data);

    if (isset($data['email']) && !is_string($data['email'])) {
      throw new UnexpectedValueException(__('Your email address is invalid!', 'mailpoet'));
    }

    if ($this->hasInvalidName($data)) {
      throw new UnexpectedValueException(__('Please specify a valid name.', 'mailpoet'));
    }

    try {
      $this->requiredCustomFieldValidator->validate($data, $form);
    } catch (\Exception $e) {
      throw new UnexpectedValueException($e->getMessage());
    }

    $segmentIds = $this->getSegmentIds($form, $data['segments'] ?? []);

    // Checked before the CAPTCHA so a visitor who must wait is not asked to solve one
    // and does not use up an answer they already gave.
    $waitTime = $this->throttling->getWaitTime();
    if ($waitTime > 0) {
      return ['error' => $this->getWaitErrorMessage($waitTime)];
    }

    // Keep `segments` in $data until after CAPTCHA validation so that, if the
    // behavioral-baseline path stashes the submission for a deferred challenge,
    // the stash still carries the selected segments for the resubmit.
    $meta = $this->validateCaptcha($captchaSettings, $data, $form);
    if (isset($meta['error'])) {
      return $meta;
    }
    unset($data['segments']);

    $submittedTimeZone = SubscriberEntity::sanitizeTimeZone($data[SubscriberEntity::TIME_ZONE_FIELD_NAME] ?? null);

    // only accept fields defined in the form
    $formFieldIds = array_filter(array_map(function (array $formField): ?string {
      if (!isset($formField['id'])) {
        return null;
      }
      return is_numeric($formField['id']) ? "cf_{$formField['id']}" : $formField['id'];
    }, $form->getBlocksByTypes(FormEntity::FORM_FIELD_TYPES)));
    $data = array_intersect_key($data, array_flip($formFieldIds));
    $datePartsByFieldId = $this->getDatePartsByFieldId($form);
    if ($this->hasUnexpectedFieldValues($data, $datePartsByFieldId)) {
      throw new UnexpectedValueException(__('An unknown error occurred.', 'mailpoet'));
    }
    $completeData = $this->withoutIncompleteDates($data, $datePartsByFieldId);
    if (count($completeData) < count($data)) {
      // A required date that was dropped above still has to stop the sign-up.
      try {
        $this->requiredCustomFieldValidator->validate($completeData, $form);
      } catch (\Exception $e) {
        throw new UnexpectedValueException($e->getMessage());
      }
    }
    $data = $completeData;
    if ($submittedTimeZone !== null) {
      $data[SubscriberEntity::TIME_ZONE_FIELD_NAME] = $submittedTimeZone;
    }
    // The consent checkbox posts a bare 1/0. Translate it and stamp the proof
    // server-side, then drop the raw field and any client-supplied proof so a
    // crafted post cannot set a consent state or forge the record of it.
    $trackingConsentData = $this->getTrackingConsentData($data, $form);
    unset(
      $data[TrackingConsentCapture::FIELD_ID],
      $data['tracking_consent_method'],
      $data['tracking_consent_copy']
    );
    foreach ($trackingConsentData as $consentKey => $consentValue) {
      $data[$consentKey] = $consentValue;
    }

    // Records the subscription. It can still return a wait time when another subscription from the same IP
    // was recorded after the check above. The CAPTCHA answer is already used by then, so the form needs a new one.
    $timeout = $this->throttling->throttle();

    if ($timeout > 0) {
      $meta['refresh_captcha'] = true;
      $meta['error'] = $this->getWaitErrorMessage($timeout);
      return $meta;
    }

    /**
     * Fires before a subscription gets created.
     * To interrupt the subscription process, you can throw an MailPoet\Exception.
     * The error message will then be displayed to the user.
     *
     * @param array      $data       The subscription data.
     * @param array      $segmentIds The segment IDs the user gets subscribed to.
     * @param FormEntity $form       The form the user used to subscribe.
     */
    $this->wp->doAction('mailpoet_subscription_before_subscribe', $data, $segmentIds, $form);

    [$subscriber, $subscriptionMeta] = $this->subscriberActions->subscribe($data, $segmentIds);

    if (
      isset($data['captcha_session_id']) && (
      ($captchaSettings['type'] ?? null) === CaptchaConstants::TYPE_BUILTIN
      || CaptchaConstants::isDisabled($captchaSettings['type'] ?? null)
      )
    ) {
      // Captcha has been verified, invalidate the session vars
      $this->captchaSession->reset($data['captcha_session_id']);
    }

    // record form statistics
    $this->statisticsFormsRepository->record($form, $subscriber);

    // add tags to subscriber if they are filled
    $formSettings = $form->getSettings();
    $this->addTagsToSubscriber($formSettings['tags'] ?? [], $subscriber);

    // Confirmation email failed. We want to show the error message
    if ($subscriptionMeta['confirmationEmailResult'] instanceof \Exception) {
      $meta['error'] = $subscriptionMeta['confirmationEmailResult']->getMessage();
      return $meta;
    }
    if (!empty($subscriptionMeta['error'])) {
      $meta['error'] = $subscriptionMeta['error'];
      return $meta;
    }

    $this->wp->doAction('mailpoet_subscription_after_subscribe', $subscriber, $data, $segmentIds, $form);

    if (!empty($formSettings['on_success'])) {
      if ($formSettings['on_success'] === 'page') {
        $redirectUrl = $this->getSuccessPageUrl((int)($formSettings['success_page'] ?? 0));
        if ($redirectUrl !== null) {
          $meta['redirect_url'] = $redirectUrl;
        }
      } else if ($formSettings['on_success'] === 'url') {
        $successUrl = is_string($formSettings['success_url'] ?? null) ? $formSettings['success_url'] : '';
        $redirectUrl = $this->wp->escUrlRaw($successUrl, ['http', 'https']);
        if ($redirectUrl !== '') {
          $meta['redirect_url'] = $redirectUrl;
        }
      }
    }

    return $meta;
  }

  private function getWaitErrorMessage(int $seconds): string {
    // translators: %s is the amount of time the user has to wait.
    return sprintf(__('You need to wait %s before subscribing again.', 'mailpoet'), $this->throttling->secondsToTimeString($seconds));
  }

  private function getSuccessPageUrl(int $pageId): ?string {
    if ($pageId <= 0) {
      return null;
    }
    $page = $this->wp->getPost($pageId);
    // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if (!$page instanceof \WP_Post || !in_array($page->post_status, ['publish', 'private'], true)) {
      return null;
    }
    $url = $this->wp->getPermalink($page);
    return is_string($url) && $url !== '' ? $url : null;
  }

  /**
   * Turns the form's tracking-consent checkbox into a consent record.
   *
   * The posted value is a bare 1/0, so it is translated here and the proof of
   * how and against what wording consent was given is stamped server-side —
   * the same shape Manage.php uses for the manage-subscription page. The raw
   * field never reaches the subscriber data, so a crafted post cannot set a
   * consent state directly.
   *
   * @param array<string, mixed> $data
   * @return array<string, string>
   */
  private function getTrackingConsentData(array $data, FormEntity $form): array {
    if (!array_key_exists(TrackingConsentCapture::FIELD_ID, $data)) {
      return [];
    }

    $email = $data['email'] ?? null;
    $method = SubscriberEntity::TRACKING_CONSENT_METHOD_FORM;

    return $this->trackingConsentCapture->getConsentDataForEmail(
      (bool)$data[TrackingConsentCapture::FIELD_ID],
      $method,
      $this->trackingConsentCapture->getCopy($method, $this->getFormConsentCopy($form)),
      is_string($email) ? $email : null
    );
  }

  /**
   * The wording the form actually shows next to its consent checkbox, so the
   * stored proof matches what the subscriber read.
   */
  private function getFormConsentCopy(FormEntity $form): ?string {
    foreach ($form->getBlocksByTypes([FormEntity::CHECKBOX_BLOCK_TYPE]) as $block) {
      if (($block['id'] ?? null) !== TrackingConsentCapture::FIELD_ID) {
        continue;
      }
      $value = $block['params']['values'][0]['value'] ?? null;
      return is_string($value) ? $value : null;
    }
    return null;
  }

  /**
   * Checks if the subscriber is subscribed to any segments in the form
   *
   * @param  FormEntity       $form       The form entity
   * @param  SubscriberEntity $subscriber The subscriber entity
   * @return bool True if the subscriber is subscribed to any of the segments in the form
   */
  public function isSubscribedToAnyFormSegments(FormEntity $form, SubscriberEntity $subscriber): bool {
    $formSegments = array_merge($form->getSegmentBlocksSegmentIds(), $form->getSettingsSegmentIds());

    $subscribersFound = $this->subscribersFinder->findSubscribersInSegments([$subscriber->getId()], $formSegments);
    if (!empty($subscribersFound)) return true;

    return false;
  }

  private function deobfuscateFormPayload($data): array {
    return $this->fieldNameObfuscator->deobfuscateFormPayload($data);
  }

  private function initCaptcha(?array $captchaSettings, FormEntity $form, array $data): array {
    $type = $captchaSettings['type'] ?? null;

    if ($type === CaptchaConstants::TYPE_BUILTIN) {
      // Only sessions created by the server are accepted. Anything else is dropped, and the
      // session (with its form stash) is created only once a challenge is shown.
      $sessionId = $data['captcha_session_id'] ?? null;
      if (!is_string($sessionId) || !$this->captchaSession->exists($sessionId)) {
        unset($data['captcha_session_id'], $data['captcha']);
        return $data;
      }

      if (!isset($data['captcha'])) {
        // Save form data to the session
        $this->captchaSession->setSubscriptionFormData($sessionId, array_merge($data, ['form_id' => $form->getId()]));
      } elseif ($this->captchaSession->getFormData($sessionId)) {
        // Restore form data from session, but keep the current request's captcha
        // and behavioral signals so the resubmit reflects accumulated interaction
        // rather than the (possibly bot-like) snapshot from the first submit.
        $preserve = ['captcha' => $data['captcha'], 'captcha_session_id' => $sessionId];
        if (isset($data[BehavioralSignals::FIELD_NAME])) {
          $preserve[BehavioralSignals::FIELD_NAME] = $data[BehavioralSignals::FIELD_NAME];
        }
        $data = array_merge($this->captchaSession->getFormData($sessionId), $preserve);
      }
      return $data;
    }

    // Disabled with behavioral baseline: restore stashed form data on resubmit
    // (after a previous behavioral escalation). The first submit stashes inside
    // the escalation path; here we only handle the restore side.
    if (
      CaptchaConstants::isDisabled($type)
      && isset($data['captcha_session_id'], $data['captcha'])
      && $this->captchaSession->isValidId($data['captcha_session_id'])
    ) {
      $stashed = $this->captchaSession->getFormData($data['captcha_session_id']);
      if (is_array($stashed)) {
        // Keep the current request's behavioral signals over the stash so the
        // resubmit's signal check reflects accumulated interaction, not the
        // (possibly bot-like) snapshot that triggered the original challenge.
        $preserve = [
          'captcha' => $data['captcha'],
          'captcha_session_id' => $data['captcha_session_id'],
        ];
        if (isset($data[BehavioralSignals::FIELD_NAME])) {
          $preserve[BehavioralSignals::FIELD_NAME] = $data[BehavioralSignals::FIELD_NAME];
        }
        $data = array_merge($stashed, $preserve);
      }
    }

    return $data;
  }

  /**
   * Names must pass the character check the subscription form also runs in the browser.
   */
  private function hasInvalidName(array $data): bool {
    foreach (['first_name', 'last_name'] as $field) {
      if (isset($data[$field]) && is_string($data[$field]) && strpbrk($data[$field], '<>') !== false) {
        return true;
      }
    }
    return false;
  }

  /**
   * The parts each date field of the form shows (day, month, year), by field ID.
   *
   * @return array<string, string[]>
   */
  private function getDatePartsByFieldId(FormEntity $form): array {
    $datePartsByFieldId = [];
    foreach ($form->getBlocksByTypes([FormEntity::DATE_BLOCK_TYPE]) as $dateBlock) {
      if (isset($dateBlock['id']) && is_numeric($dateBlock['id'])) {
        $params = is_array($dateBlock['params'] ?? null) ? $dateBlock['params'] : [];
        $datePartsByFieldId["cf_{$dateBlock['id']}"] = DateBlock::getPostedDateParts($params);
      }
    }
    return $datePartsByFieldId;
  }

  /**
   * Date fields post their day, month and year as separate values. Every other field posts one value.
   *
   * @param array<string, string[]> $datePartsByFieldId
   */
  private function hasUnexpectedFieldValues(array $data, array $datePartsByFieldId): bool {
    foreach ($data as $fieldId => $value) {
      if (!is_array($value)) {
        continue;
      }
      if (!isset($datePartsByFieldId[$fieldId]) || !$this->isDateValue($value)) {
        return true;
      }
    }
    return false;
  }

  /**
   * @param array<mixed> $value
   */
  private function isDateValue(array $value): bool {
    $parts = array_map('strval', array_keys($value));
    if (array_diff($parts, ['day', 'month', 'year']) !== []) {
      return false;
    }
    foreach ($value as $part) {
      if (!is_scalar($part) && $part !== null) {
        return false;
      }
    }
    return true;
  }

  /**
   * A page cached before a date field's format changed can post fewer or more parts than the field
   * now shows. Extra parts are ignored when the date is saved; a date missing a part is not saved.
   *
   * @param array<string, string[]> $datePartsByFieldId
   */
  private function withoutIncompleteDates(array $data, array $datePartsByFieldId): array {
    foreach ($datePartsByFieldId as $fieldId => $expectedParts) {
      if (!isset($data[$fieldId]) || !is_array($data[$fieldId])) {
        continue;
      }
      $parts = array_map('strval', array_keys($data[$fieldId]));
      if (array_diff($expectedParts, $parts) !== []) {
        unset($data[$fieldId]);
      }
    }
    return $data;
  }

  private function validateCaptcha($captchaSettings, $data, FormEntity $form): array {
    $type = $captchaSettings['type'] ?? null;
    try {
      if (CaptchaConstants::isDisabled($type)) {
        $this->enforceBehavioralBaseline($data, $form);
        return [];
      }
      if ($type === CaptchaConstants::TYPE_BUILTIN) {
        $this->validateBuiltInCaptcha($data, $form);
      }
      if (CaptchaConstants::isReCaptcha($type)) {
        $this->recaptchaValidator->validate($data);
      }
      if (CaptchaConstants::isTurnstile($type)) {
        $this->turnstileValidator->validate($data);
      }
    } catch (ValidationError $error) {
      return $error->getMeta();
    }
    return [];
  }

  /**
   * Baseline protection when no CAPTCHA is configured: behavioral signals must
   * look human, otherwise escalate to the built-in CAPTCHA inline challenge.
   * isRequired()'s IP-history heuristic is intentionally bypassed here — the
   * decision is made on per-submission signals, not on the IP's CAPTCHA history.
   * On resubmit (after a previous escalation), signals are re-checked so that
   * solving the CAPTCHA alone isn't enough to bypass the baseline.
   */
  private function enforceBehavioralBaseline(array $data, FormEntity $form): void {
    $solved = false;
    if (!empty($data['captcha_session_id'])) {
      $this->builtInCaptchaValidator->validateChallenge($data);
      $solved = true;
    }
    $this->requireHumanSignals($data, $form, $solved);
  }

  /**
   * An answer for an existing session is always verified, so a solved challenge
   * waives the render-stamp check even when no CAPTCHA is required for the
   * visitor. Anything else follows the usual "is a CAPTCHA required" decision.
   */
  private function validateBuiltInCaptcha(array $data, FormEntity $form): void {
    $solved = false;
    $sessionId = $data['captcha_session_id'] ?? null;
    if (
      !empty($data['captcha'])
      && $this->captchaSession->isValidId($sessionId)
      && $this->captchaSession->exists($sessionId)
    ) {
      $this->builtInCaptchaValidator->validateChallenge($data);
      $solved = true;
    } else {
      $this->builtInCaptchaValidator->validate($data);
    }
    $this->requireHumanSignals($data, $form, $solved);
  }

  /**
   * Throws a fresh CAPTCHA challenge unless behavioral signals look human.
   * Admin/editor exempt. The suspect signals are dropped from the stash so the
   * resubmit is evaluated on the current request's freshest counters (via
   * initCaptcha's preserve step). A CAPTCHA solved in this request waives only
   * the render-stamp check; the counters are still evaluated.
   */
  private function requireHumanSignals(array $data, FormEntity $form, bool $challengeSolved): void {
    if ($this->builtInCaptchaValidator->isUserExemptFromCaptcha()) {
      return;
    }
    if ($this->behavioralSignals->looksHuman($data, !$challengeSolved)) {
      return;
    }
    $stash = array_merge($data, ['form_id' => $form->getId()]);
    unset($stash[BehavioralSignals::FIELD_NAME]);
    throw new ValidationError(
      __('Please fill in the CAPTCHA.', 'mailpoet'),
      $this->builtInCaptchaValidator->getInlineCaptchaChallenge($stash)
    );
  }

  private function getSegmentIds(FormEntity $form, array $segmentIds): array {

    // If form contains segment selection blocks allow only segments ids configured in those blocks
    $segmentBlocksSegmentIds = $form->getSegmentBlocksSegmentIds();
    if (!empty($segmentBlocksSegmentIds)) {
      $segmentIds = array_intersect($segmentIds, $segmentBlocksSegmentIds);
    } else {
      $segmentIds = $form->getSettingsSegmentIds();
    }

    if (empty($segmentIds)) {
      throw new UnexpectedValueException(__('Please select a list.', 'mailpoet'));
    }

    return $segmentIds;
  }

  private function getForm(array $data): FormEntity {
    $formId = (isset($data['form_id']) ? (int)$data['form_id'] : false);
    $form = $this->formsRepository->findOneById($formId);

    if (!$form || $form->getDeletedAt() || $form->getStatus() !== FormEntity::STATUS_ENABLED) {
      throw new NotFoundException(__('Please specify a valid form ID.', 'mailpoet'));
    }

    return $form;
  }

  /**
   * @param string[] $tagNames
   */
  private function addTagsToSubscriber(array $tagNames, SubscriberEntity $subscriber): void {
    foreach ($tagNames as $tagName) {
      $tag = $this->tagRepository->createOrUpdate(['name' => $tagName]);

      $subscriberTag = $subscriber->getSubscriberTag($tag);
      if (!$subscriberTag) {
        $subscriberTag = new SubscriberTagEntity($tag, $subscriber);
        $subscriber->getSubscriberTags()->add($subscriberTag);
        $this->subscriberTagRepository->persist($subscriberTag);
        $this->subscriberTagRepository->flush();
        $this->wp->doAction('mailpoet_subscriber_tag_added', $subscriberTag);
      }
    }
  }
}
