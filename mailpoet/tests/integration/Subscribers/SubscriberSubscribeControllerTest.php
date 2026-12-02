<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use Codeception\Util\Fixtures;
use DateTimeImmutable;
use MailPoet\Captcha\CaptchaConstants;
use MailPoet\Captcha\CaptchaFormRenderer;
use MailPoet\Captcha\CaptchaPhrase;
use MailPoet\Captcha\CaptchaSession;
use MailPoet\Captcha\CaptchaUrlFactory;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\FormEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberCustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberIPEntity;
use MailPoet\Entities\TagEntity;
use MailPoet\Form\Util\FieldNameObfuscator;
use MailPoet\NotFoundException;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\Test\DataFactories\Tag;
use MailPoet\UnexpectedValueException;
use MailPoetVendor\Carbon\Carbon;

class SubscriberSubscribeControllerTest extends \MailPoetTest {
  /** @var SettingsController */
  private $settings;

  /** @var SubscriberSubscribeController */
  private $subscribeController;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var FieldNameObfuscator */
  private $obfuscator;

  /** @var string */
  private $obfuscatedEmail;

  /** @var string */
  private $obfuscatedSegments;

  /** @var string */
  private $obfuscatedFirstName;

  /** @var SubscriberCustomFieldRepository */
  private $subscriberCustomFieldRepository;

  public function _before() {
    parent::_before();
    $this->settings = $this->diContainer->get(SettingsController::class);
    $this->obfuscator = $this->diContainer->get(FieldNameObfuscator::class);
    $this->obfuscatedEmail = $this->obfuscator->obfuscate('email');
    $this->obfuscatedSegments = $this->obfuscator->obfuscate('segments');
    $this->obfuscatedFirstName = $this->obfuscator->obfuscate('first_name');
    $this->subscribeController = $this->diContainer->get(SubscriberSubscribeController::class);
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->subscriberCustomFieldRepository = $this->diContainer->get(SubscriberCustomFieldRepository::class);
  }

  /** @var int[] */
  private $createdPostIds = [];

  /** @var callable|null */
  private $captchaLimitFilter = null;

  /** @var callable|null */
  private $recipientLimitFilter = null;

  public function _after() {
    foreach ($this->createdPostIds as $postId) {
      wp_delete_post($postId, true);
    }
    $this->createdPostIds = [];
    unset($GLOBALS['post']);
    $this->settings->set('captcha', []);
    if ($this->captchaLimitFilter) {
      remove_filter('mailpoet_captcha_session_limit', $this->captchaLimitFilter);
      $this->captchaLimitFilter = null;
      unset($_SERVER['REMOTE_ADDR']);
      global $wpdb;
      $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%MAILPOET\\_captcha\\_sessions\\_%'");
      wp_cache_flush();
    }
    if ($this->recipientLimitFilter) {
      remove_filter('mailpoet_subscription_captcha_recipient_limit', $this->recipientLimitFilter);
      $this->recipientLimitFilter = null;
    }
    add_filter('mailpoet_behavioral_signals_looks_human', '__return_true');
    parent::_after();
  }

  /**
   * @dataProvider dataForUnusableCaptchaSessionIds
   */
  public function testBuiltInCaptchaReplacesSessionIdsItDoesNotKnow(string $suppliedId): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
      'captcha_session_id' => $suppliedId,
      'captcha' => 'abc',
    ]));

    verify($meta['show_captcha'])->true();
    $newId = $meta['captcha_session_id'];
    verify($newId)->notEquals($suppliedId);
    verify($captchaSession->isValidId($newId))->true();
    verify($captchaSession->exists($suppliedId))->false();
    $stash = $captchaSession->getFormData($newId);
    verify($stash['email'])->equals($email);
    verify($stash)->arrayHasNotKey('captcha');
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($newId);
  }

  public function testBuiltInCaptchaStashDropsRegisterOnlyKeysAndIsNotShownAsARegisterPage(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->settings->set(CaptchaConstants::ON_REGISTER_FORMS_SETTING_NAME, true);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    try {
      $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
        'referrer_form' => CaptchaUrlFactory::REFERER_WP_FORM,
        'referrer_form_url' => 'https://other-site.example/register',
        'rendered' => true,
        'action_url' => 'https://other-site.example/register',
      ]));

      verify($meta['show_captcha'])->true();
      $sessionId = $meta['captcha_session_id'];
      $stash = $captchaSession->getFormData($sessionId);
      verify($stash['email'])->equals($email);
      verify($stash)->arrayHasNotKey('referrer_form');
      verify($stash)->arrayHasNotKey('referrer_form_url');
      verify($stash)->arrayHasNotKey('rendered');
      verify($stash)->arrayHasNotKey('action_url');
      $page = $this->diContainer->get(CaptchaFormRenderer::class)->render([
        'captcha_session_id' => $sessionId,
        'referrer_form' => CaptchaUrlFactory::REFERER_WP_FORM,
      ]);
      $this->assertIsString($page);
      $this->assertStringContainsString('This CAPTCHA page has expired.', $page);
      $this->assertStringNotContainsString('<form', $page);
      $this->assertStringNotContainsString($email, $page);
      $this->assertStringNotContainsString('other-site.example', $page);
      $captchaSession->reset($sessionId);
    } finally {
      $this->settings->set(CaptchaConstants::ON_REGISTER_FORMS_SETTING_NAME, false);
    }
  }

  public function dataForUnusableCaptchaSessionIds(): array {
    return [
      'too short' => ['short'],
      'too long' => [str_repeat('a', 33)],
      'invalid characters' => [str_repeat('a', 31) . '-'],
      'well formed but unknown' => [str_repeat('b', 32)],
    ];
  }

  /**
   * @dataProvider dataForCaptchaTypesUsingSessions
   */
  public function testItStartsANewChallengeWhenTheSessionIdIsNotAString(?string $captchaType): void {
    $this->settings->set('captcha', ['type' => $captchaType]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
      'captcha_session_id' => ['not', 'a', 'string'],
      'captcha' => 'abc',
    ]));

    verify($meta['show_captcha'])->true();
    verify($captchaSession->isValidId($meta['captcha_session_id']))->true();
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($meta['captcha_session_id']);
  }

  public function dataForCaptchaTypesUsingSessions(): array {
    return [
      'built-in' => [CaptchaConstants::TYPE_BUILTIN],
      'disabled' => [CaptchaConstants::TYPE_DISABLED],
    ];
  }

  public function testBuiltInCaptchaSubscribesAfterTheSessionWasReplaced(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
      'captcha_session_id' => str_repeat('c', 32),
      'captcha' => 'abc',
    ]));
    $newId = $meta['captcha_session_id'];
    $phrase = $captchaSession->getCaptchaHash($newId)['phrase'] ?? null;
    $this->assertNotEmpty($phrase);

    $result = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $newId,
      'captcha' => $phrase,
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($result)->arrayHasNotKey('error');
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $captchaSession->reset($newId);
  }

  public function testBuiltInCaptchaSubscribesWithTheNewChallengeAfterTooManyWrongAnswers(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $first = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));
    $oldId = $first['captcha_session_id'];

    $meta = $first;
    for ($i = 0; $i < CaptchaPhrase::MAX_ATTEMPTS; $i++) {
      $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
        'captcha_session_id' => $oldId,
        'captcha' => 'not-a-phrase',
      ]));
    }
    verify($meta['error'])->equals('Too many incorrect attempts. Here’s a new CAPTCHA to try.');
    $newId = $meta['captcha_session_id'];
    verify($newId)->notEquals($oldId);
    verify($captchaSession->exists($oldId))->false();
    verify($captchaSession->getFormData($newId))->notEmpty();

    $phrase = $captchaSession->getCaptchaHash($newId)['phrase'] ?? null;
    $this->assertNotEmpty($phrase);
    $result = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $newId,
      'captcha' => $phrase,
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($result)->arrayHasNotKey('error');
    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $captchaSession->reset($newId);
  }

  public function testBuiltInCaptchaSubscribesAfterSignalsAskedForANewChallenge(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    // The test environment treats every submission as human. Use the production check.
    remove_filter('mailpoet_behavioral_signals_looks_human', '__return_true');
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $submission = $this->getCaptchaSubmission($form, $segment, $email, []);
    unset($submission['behavioral_signals']);
    $first = $this->subscribeController->subscribe($submission);
    $firstPhrase = $captchaSession->getCaptchaHash($first['captcha_session_id'])['phrase'];

    $second = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $first['captcha_session_id'],
      'captcha' => $firstPhrase,
    ]);
    verify($second['show_captcha'])->true();
    verify($second['captcha_session_id'])->notEquals($first['captcha_session_id']);
    $secondPhrase = $captchaSession->getCaptchaHash($second['captcha_session_id'])['phrase'];

    $third = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $second['captcha_session_id'],
      'captcha' => $secondPhrase,
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($third)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($first['captcha_session_id']);
    $captchaSession->reset($second['captcha_session_id']);
  }

  public function testASolvedChallengeCannotBeReusedAfterSignalsAskedForAnotherOne(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_DISABLED]);
    // The test environment treats every submission as human. Use the production check.
    remove_filter('mailpoet_behavioral_signals_looks_human', '__return_true');
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $implausibleSignals = array_merge($this->getHumanSignals(), ['time_ms' => 100]);
    $submission = $this->getCaptchaSubmission($form, $segment, $email, []);
    $submission['behavioral_signals'] = $implausibleSignals;
    $first = $this->subscribeController->subscribe($submission);
    verify($first['show_captcha'])->true();
    $sessionId = $first['captcha_session_id'];
    $phrase = $captchaSession->getCaptchaHash($sessionId)['phrase'];

    $solved = [
      'form_id' => $form->getId(),
      'captcha_session_id' => $sessionId,
      'captcha' => $phrase,
      'behavioral_signals' => $implausibleSignals,
    ];
    $second = $this->subscribeController->subscribe($solved);
    verify($second['show_captcha'])->true();
    verify($second['captcha_session_id'])->notEquals($sessionId);
    verify($captchaSession->getCaptchaHash($sessionId))->false();

    $third = $this->subscribeController->subscribe($solved);
    verify($third['error'])->equals('Please fill in the CAPTCHA.');
    verify($third['captcha_session_id'])->notEquals($sessionId);
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($sessionId);
    $captchaSession->reset($second['captcha_session_id']);
    $captchaSession->reset($third['captcha_session_id']);
  }

  /**
   * @dataProvider dataForCaptchaTypesUsingSessions
   */
  public function testHumanCountersWithoutRenderStampAreAskedForCaptcha(?string $captchaType): void {
    $this->settings->set('captcha', ['type' => $captchaType]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    foreach ([null, 'fresh', $this->makeStamp(30) . 'x', 'not-a-stamp'] as $stamp) {
      // Build the fresh stamp right before its request. Built up front, it could
      // pass the minimum form time while the earlier requests run.
      if ($stamp === 'fresh') {
        $stamp = $this->makeStamp(0);
      }
      $submission = $this->getCaptchaSubmission($form, $segment, $email, []);
      if ($stamp !== null) {
        $submission['form_stamp'] = $stamp;
      }
      $meta = $this->subscribeController->subscribe($submission);
      verify($meta['show_captcha'])->true();
      $captchaSession->reset($meta['captcha_session_id']);
    }
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
  }

  /**
   * @dataProvider dataForCaptchaTypesUsingSessions
   */
  public function testHumanCountersWithRenderStampSkipTheCaptcha(?string $captchaType): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => $captchaType]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $submission = $this->getCaptchaSubmission($form, $segment, $email, ['form_stamp' => $this->makeStamp(10)]);
    $result = $this->subscribeController->subscribe($submission);

    verify($result)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));
  }

  /**
   * @dataProvider dataForCaptchaTypesUsingSessions
   */
  public function testSubmissionWithoutRenderStampCompletesAfterOneSolvedChallenge(?string $captchaType): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => $captchaType]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $first = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));
    verify($first['show_captcha'])->true();
    $sessionId = $first['captcha_session_id'];
    $phrase = $captchaSession->getCaptchaHash($sessionId)['phrase'];

    $second = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $sessionId,
      'captcha' => $phrase,
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($second)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($sessionId);
  }

  /**
   * @dataProvider dataForCaptchaTypesUsingSessions
   */
  public function testSolvedChallengeStillNeedsPlausibleSignals(?string $captchaType): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => $captchaType]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $first = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));
    $firstId = $first['captcha_session_id'];
    $firstPhrase = $captchaSession->getCaptchaHash($firstId)['phrase'];

    $tooFast = array_merge($this->getHumanSignals(), ['kd_count' => 5000]);
    $second = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $firstId,
      'captcha' => $firstPhrase,
      'behavioral_signals' => $tooFast,
    ]);
    verify($second['show_captcha'])->true();
    verify($second['captcha_session_id'])->notEquals($firstId);
    verify($this->subscribersRepository->findOneBy(['email' => $email]))->null();
    $secondId = $second['captcha_session_id'];
    $secondPhrase = $captchaSession->getCaptchaHash($secondId)['phrase'];

    $third = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $secondId,
      'captcha' => $secondPhrase,
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($third)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($firstId);
    $captchaSession->reset($secondId);
  }

  public function testAnAnswerWithoutAKnownSessionDoesNotSkipTheRenderStampCheck(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    foreach ([str_repeat('d', 32), 'malformed'] as $sessionId) {
      $meta = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, [
        'captcha_session_id' => $sessionId,
        'captcha' => 'abc',
      ]));
      verify($meta['show_captcha'])->true();
      $captchaSession->reset($meta['captcha_session_id']);
    }
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
  }

  public function testBuiltInCaptchaVerifiesAnAnswerEvenWhenNoCaptchaIsRequired(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->useProductionSignalCheck();
    $this->allowSubmissionsWithoutCaptchaHistory();
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'captcha' . rand(0, 100000) . '@example.com';

    $first = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));
    $sessionId = $first['captcha_session_id'];

    $meta = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $sessionId,
      'captcha' => 'wrong-answer',
      'behavioral_signals' => $this->getHumanSignals(),
    ]);

    verify($meta['error'])->equals('The characters entered do not match with the previous CAPTCHA.');
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
    $captchaSession->reset($sessionId);
  }

  public function testBuiltInCaptchaRejectsNewSessionsOverTheSourceLimit(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $submission = $this->getCaptchaSubmission($form, $segment, 'limit@example.com', []);

    $this->limitCaptchaSessions(1);
    $first = $this->subscribeController->subscribe($submission);
    verify($first['show_captcha'])->true();

    $second = $this->subscribeController->subscribe($submission);

    verify($second['error'])->equals('Too many CAPTCHA requests from your network. Please wait a few minutes and try again.');
    verify($second)->arrayHasNotKey('show_captcha');
    $captchaSession->reset($first['captcha_session_id']);
  }

  public function testASubscriptionThatNeedsNoChallengeConsumesNoSessionBudget(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->allowSubmissionsWithoutCaptchaHistory();
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);

    $this->limitCaptchaSessions(1);
    $email = 'budget' . rand(0, 100000) . '@example.com';
    $result = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));

    verify($result)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));

    global $wpdb;
    $budgetRows = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_MAILPOET\\_captcha\\_sessions\\_%'");
    verify($budgetRows)->equals(0);
  }

  public function testASubscriptionThatNeedsNoChallengeLeavesNoFormStash(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->allowSubmissionsWithoutCaptchaHistory();
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $stashesBefore = $this->countFormStashes();

    $email = 'nostash' . rand(0, 100000) . '@example.com';
    $result = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, $email, []));

    verify($result)->arrayHasNotKey('error');
    $this->assertInstanceOf(SubscriberEntity::class, $this->subscribersRepository->findOneBy(['email' => $email]));
    verify($this->countFormStashes())->equals($stashesBefore);
  }

  public function testASubmissionOverTheSourceLimitLeavesNoFormStash(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $submission = $this->getCaptchaSubmission($form, $segment, 'limit@example.com', []);
    $this->limitCaptchaSessions(1);
    $first = $this->subscribeController->subscribe($submission);
    $stashesAfterFirst = $this->countFormStashes();

    $second = $this->subscribeController->subscribe($submission);

    verify($second['error'])->equals('Too many CAPTCHA requests from your network. Please wait a few minutes and try again.');
    verify($this->countFormStashes())->equals($stashesAfterFirst);
    $captchaSession->reset($first['captcha_session_id']);
  }

  public function testItReportsTheSourceLimitWhenSignalsNeedANewChallenge(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    remove_filter('mailpoet_behavioral_signals_looks_human', '__return_true');
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $submission = $this->getCaptchaSubmission($form, $segment, 'limit@example.com', []);
    unset($submission['behavioral_signals']);

    $this->limitCaptchaSessions(1);
    $first = $this->subscribeController->subscribe($submission);
    $phrase = $captchaSession->getCaptchaHash($first['captcha_session_id'])['phrase'];

    $second = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $first['captcha_session_id'],
      'captcha' => $phrase,
    ]);

    verify($second['error'])->equals('Too many CAPTCHA requests from your network. Please wait a few minutes and try again.');
    verify($second)->arrayHasNotKey('show_captcha');
    $captchaSession->reset($first['captcha_session_id']);
  }

  public function testItRedirectsToPublishedSuccessPage(): void {
    $pageId = $this->createPage('publish');
    $meta = $this->subscribeWithSuccessPage($pageId);
    verify($meta['redirect_url'])->equals(get_permalink($pageId));
  }

  public function testItRedirectsToPrivateSuccessPage(): void {
    $pageId = $this->createPage('private');
    $meta = $this->subscribeWithSuccessPage($pageId);
    verify($meta['redirect_url'])->equals(get_permalink($pageId));
  }

  public function testItDoesNotRedirectToDraftSuccessPage(): void {
    $meta = $this->subscribeWithSuccessPage($this->createPage('draft'));
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItDoesNotRedirectToTrashedSuccessPage(): void {
    $pageId = $this->createPage('publish');
    wp_trash_post($pageId);
    $meta = $this->subscribeWithSuccessPage($pageId);
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItDoesNotRedirectToDeletedSuccessPage(): void {
    $pageId = $this->createPage('publish');
    wp_delete_post($pageId, true);
    $meta = $this->subscribeWithSuccessPage($pageId);
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItRedirectsToSuccessUrl(): void {
    $meta = $this->subscribeWithSuccessUrl('https://example.com/thanks');
    verify($meta['redirect_url'])->equals('https://example.com/thanks');
  }

  public function testItDoesNotRedirectToSuccessUrlWithUnsupportedScheme(): void {
    $meta = $this->subscribeWithSuccessUrl('ftp://example.com/thanks');
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItDoesNotRedirectWhenSuccessPageHasNoPermalink(): void {
    $pageId = $this->createPage('publish');
    add_filter('page_link', '__return_empty_string');
    try {
      $meta = $this->subscribeWithSuccessPage($pageId);
    } finally {
      remove_filter('page_link', '__return_empty_string');
    }
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItDoesNotRedirectToCurrentPostWhenSuccessPageIsNotSet(): void {
    $GLOBALS['post'] = get_post($this->createPage('publish'));
    $meta = $this->subscribeWithSuccessPage(0);
    verify($meta)->arrayHasNotKey('redirect_url');
  }

  public function testItCanSubscribeSubscriberWithoutConfirmation(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);

    $data = [
      $this->obfuscatedEmail => 'subscriber' . rand(0, 10000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ];
    $this->subscribeController->subscribe($data);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $data[$this->obfuscatedEmail]]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber)->instanceOf(SubscriberEntity::class);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
  }

  public function testItCanSubscribeSubscriberWithConfirmation(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);

    $data = [
      $this->obfuscatedEmail => 'subscriber' . rand(0, 10000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ];
    $this->subscribeController->subscribe($data);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $data[$this->obfuscatedEmail]]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber)->instanceOf(SubscriberEntity::class);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
  }

  public function testItReturnsInfoAboutErrorWhenConfirmationEmailFails(): void {
    $confirmationEmailMailerMock = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailerMock->method('sendConfirmationEmailOnce')
      ->willThrowException(new \Exception('Confirmation email error'));
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, ['confirmationEmailMailer' => $confirmationEmailMailerMock]);
    $subscriberController = $this->getServiceWithOverrides(SubscriberSubscribeController::class, ['subscriberActions' => $subscriberActions]);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);

    $data = [
      $this->obfuscatedEmail => 'subscriber' . rand(0, 10000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ];
    $result = $subscriberController->subscribe($data);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $data[$this->obfuscatedEmail]]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($result)->arrayHasKey('error');
    verify($result['error'])->equals('Confirmation email error');
  }

  public function testItThrottlesRapidSameIpResubmitBeforeUpdatingExistingSubscriber(): void {
    wp_set_current_user(0);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . rand(1, 254);
    $this->settings->set('signup_confirmation.enabled', true);

    $confirmationEmailMailerMock = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailerMock->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->willReturn(true);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, ['confirmationEmailMailer' => $confirmationEmailMailerMock]);
    $subscriberController = $this->getServiceWithOverrides(SubscriberSubscribeController::class, ['subscriberActions' => $subscriberActions]);

    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'throttled-resubmit-' . rand(0, 10000) . '@example.com';
    $data = [
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ];

    $firstResult = $subscriberController->subscribe($data);
    $this->assertArrayNotHasKey('error', $firstResult);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $lastConfirmationEmailSentAt = new DateTimeImmutable('2026-04-27 10:00:00');
    $subscriber->setConfirmationsCount(2);
    $subscriber->setLastConfirmationEmailSentAt($lastConfirmationEmailSentAt);
    $subscriber->setUnconfirmedData('{"first_name":"Original"}');
    $this->subscribersRepository->flush();

    $secondResult = $subscriberController->subscribe($data);

    verify($secondResult)->arrayHasNotKey('refresh_captcha');
    verify($secondResult['error'])->stringContainsString('You need to wait');
    $this->subscribersRepository->refresh($subscriber);
    verify($subscriber->getConfirmationsCount())->equals(2);
    verify($subscriber->getLastConfirmationEmailSentAt())->equals($lastConfirmationEmailSentAt);
    verify($subscriber->getUnconfirmedData())->equals('{"first_name":"Original"}');
  }

  public function testItAsksThrottledVisitorsToWaitBeforeShowingACaptcha(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.60';
    $this->createSubscriberIP('203.0.113.60', Carbon::now());
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $stashesBefore = $this->countFormStashes();
    $sessionBudgetsBefore = $this->countCaptchaSessionBudgets();

    $result = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, 'throttled@example.com', []));

    verify($result['error'])->stringContainsString('You need to wait');
    verify($result)->arrayHasNotKey('show_captcha');
    verify($result)->arrayHasNotKey('refresh_captcha');
    verify($this->countFormStashes())->equals($stashesBefore);
    verify($this->countCaptchaSessionBudgets())->equals($sessionBudgetsBefore);
  }

  public function testItKeepsASolvedCaptchaWhenTheVisitorIsThrottled(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $_SERVER['REMOTE_ADDR'] = '203.0.113.61';
    $captchaSession = $this->diContainer->get(CaptchaSession::class);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $challenge = $this->subscribeController->subscribe($this->getCaptchaSubmission($form, $segment, 'solved@example.com', []));
    $sessionId = $challenge['captcha_session_id'];
    $phrase = $captchaSession->getCaptchaHash($sessionId)['phrase'];
    $this->createSubscriberIP('203.0.113.61', Carbon::now());

    $result = $this->subscribeController->subscribe([
      'form_id' => $form->getId(),
      'captcha_session_id' => $sessionId,
      'captcha' => $phrase,
    ]);

    verify($result['error'])->stringContainsString('You need to wait');
    verify($result)->arrayHasNotKey('refresh_captcha');
    verify($captchaSession->getCaptchaHash($sessionId)['phrase'] ?? null)->equals($phrase);
    $captchaSession->reset($sessionId);
  }

  public function testItReturnsHelpfulErrorWhenUnconfirmedSubscriberReachedConfirmationEmailLimit(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'confirmation-limit-' . rand(0, 10000) . '@example.com';
    (new SubscriberFactory())
      ->withEmail($email)
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withCountConfirmations(ConfirmationEmailMailer::MAX_CONFIRMATION_EMAILS)
      ->create();

    $result = $this->subscribeController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ]);

    verify($result['error'])->equals(__('We\'ve already sent you a confirmation email. Please check your inbox or spam folder.', 'mailpoet'));
  }

  public function testItResubscribesExistingUnconfirmedSubscriber(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $confirmationEmailMailerMock = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailerMock->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->with($this->isInstanceOf(SubscriberEntity::class), null, null, true)
      ->willReturn(true);
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, ['confirmationEmailMailer' => $confirmationEmailMailerMock]);
    $subscriberController = $this->getServiceWithOverrides(SubscriberSubscribeController::class, ['subscriberActions' => $subscriberActions]);

    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'unconfirmed-resubscribe-' . rand(0, 10000) . '@example.com';
    $subscriber = (new SubscriberFactory())
      ->withEmail($email)
      ->withFirstName('Original')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withCountConfirmations(1)
      ->create();

    $result = $subscriberController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedFirstName => 'Updated',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ]);

    $this->assertArrayNotHasKey('error', $result);
    $this->subscribersRepository->refresh($subscriber);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_UNCONFIRMED);
    verify($subscriber->getFirstName())->equals('Original');
    verify($subscriber->getUnconfirmedData())->equals(json_encode([
      'email' => $email,
      'first_name' => 'Updated',
    ]));
  }

  public function testItRejectsAnInvalidFirstName(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'invalid-first-name-' . rand(0, 10000) . '@example.com';

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedFirstName => 'Jane > Doe',
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('Please specify a valid name.');
      verify($this->subscribersRepository->findOneBy(['email' => $email]))->null();
    }
  }

  public function testItRejectsAnInvalidLastName(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $email = 'invalid-last-name-' . rand(0, 10000) . '@example.com';

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscator->obfuscate('last_name') => 'Doe >',
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('Please specify a valid name.');
      verify($this->subscribersRepository->findOneBy(['email' => $email]))->null();
    }
  }

  /**
   * @dataProvider dataForEmailsThatAreNotOneString
   * @param mixed $email
   */
  public function testItRejectsAnEmailThatIsNotOneString($email): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $trashedSubscriber = (new SubscriberFactory())
      ->withEmail('trashed-subscriber@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withDeletedAt(new Carbon('-1 day'))
      ->create();
    $subscriberCount = $this->subscribersRepository->countBy([]);

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('Your email address is invalid!');
    }

    $this->subscribersRepository->refresh($trashedSubscriber);
    verify($trashedSubscriber->getDeletedAt())->notNull();
    verify($trashedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($this->subscribersRepository->countBy([]))->equals($subscriberCount);
  }

  public function testItRejectsAnEmailThatIsNotOneStringBeforeTheCaptchaCheck(): void {
    $this->settings->set('captcha', ['type' => CaptchaConstants::TYPE_BUILTIN]);
    $this->recipientLimitFilter = function () {
      return 1;
    };
    add_filter('mailpoet_subscription_captcha_recipient_limit', $this->recipientLimitFilter);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    (new SubscriberFactory())
      ->withEmail('confirmed-twice@example.com')
      ->withCountConfirmations(1)
      ->create();

    $this->expectException(UnexpectedValueException::class);
    $this->expectExceptionMessage('Your email address is invalid!');
    $this->subscribeController->subscribe($this->getCaptchaSubmission(
      $form,
      $segment,
      'unused@example.com',
      [$this->obfuscatedEmail => ['nobody-1@example.com', 'confirmed-twice@example.com']]
    ));
  }

  public function dataForEmailsThatAreNotOneString(): array {
    return [
      'list with a known address' => [['nobody-1@example.com', 'trashed-subscriber@example.com']],
      'list without a known address' => [['nobody-1@example.com', 'nobody-2@example.com']],
      'keyed list' => [['key' => 'trashed-subscriber@example.com']],
      'nested list' => [[['trashed-subscriber@example.com']]],
      'number' => [42],
    ];
  }

  public function testItCanSubscribeSubscriberWithCustomField(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $customField = $this->createCustomField('Custom Field');
    $form = $this->createForm($segment, [$customField]);

    $data = [
      $this->obfuscatedEmail => 'subscriber' . rand(0, 10000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $customField->getId() => 'field value',
    ];
    $this->subscribeController->subscribe($data);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $data[$this->obfuscatedEmail]]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber)->instanceOf(SubscriberEntity::class);
    verify($subscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriberCustomFields = $this->subscriberCustomFieldRepository->findBy(['subscriber' => $subscriber]);
    verify($subscriberCustomFields)->arrayCount(1);
    $subscriberCustomField = reset($subscriberCustomFields);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField)->instanceOf(SubscriberCustomFieldEntity::class);
    verify($subscriberCustomField->getSubscriber())->equals($subscriber);
    verify($subscriberCustomField->getCustomField())->equals($customField);
    verify($subscriberCustomField->getValue())->equals($data['cf_' . $customField->getId()]);
  }

  /**
   * @dataProvider dataForKnownAndUnknownEmails
   */
  public function testItRejectsSeveralValuesInATextField(string $email): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $customField = $this->createCustomField('Custom Field');
    $form = $this->createForm($segment, [$customField]);
    $trashedSubscriber = (new SubscriberFactory())
      ->withEmail('trashed-subscriber@example.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withDeletedAt(new Carbon('-1 day'))
      ->create();
    $subscriberCount = $this->subscribersRepository->countBy([]);

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
        'cf_' . $customField->getId() => ['first value', 'second value'],
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('An unknown error occurred.');
    }

    $this->subscribersRepository->refresh($trashedSubscriber);
    verify($trashedSubscriber->getDeletedAt())->notNull();
    verify($trashedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    verify($this->subscribersRepository->countBy([]))->equals($subscriberCount);
  }

  public function dataForKnownAndUnknownEmails(): array {
    return [
      'known address' => ['trashed-subscriber@example.com'],
      'unknown address' => ['nobody-1@example.com'],
    ];
  }

  public function testItSubscribesWithADateField(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField();
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    $this->subscribeController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $dateField->getId() => ['day' => '5', 'month' => '3', 'year' => '1990'],
    ]);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberCustomField = $subscriber->getSubscriberCustomField($dateField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField->getValue())->stringStartsWith('1990-03-05');
  }

  public function testItSubscribesWithAMonthOnlyDateField(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField('month', 'MM');
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    $this->subscribeController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $dateField->getId() => ['month' => '3'],
    ]);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriber->getSubscriberCustomField($dateField));
  }

  public function testItIgnoresADatePartTheFieldNoLongerShows(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField('year_month', 'MM/YYYY');
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    $this->subscribeController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $dateField->getId() => ['day' => '5', 'month' => '3', 'year' => '1990'],
    ]);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriberCustomField = $subscriber->getSubscriberCustomField($dateField);
    $this->assertInstanceOf(SubscriberCustomFieldEntity::class, $subscriberCustomField);
    verify($subscriberCustomField->getValue())->stringStartsWith('1990-03-01');
  }

  public function testItSubscribesWithoutADateThatMissesAPartTheFieldShows(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField();
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    $this->subscribeController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $dateField->getId() => ['month' => '3', 'year' => '1990'],
    ]);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $email]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSubscriberCustomField($dateField))->null();
  }

  public function testItRejectsARequiredDateThatMissesAPartTheFieldShows(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField();
    $dateField->setParams(array_merge((array)$dateField->getParams(), ['required' => '1']));
    $this->entityManager->flush();
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
        'cf_' . $dateField->getId() => ['month' => '3', 'year' => '1990'],
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('Missing value for custom field "Birthday"');
    }
    verify($this->subscribersRepository->findOneBy(['email' => $email]))->null();
  }

  public function testItKeepsAStoredDateWhenTheSubmittedDateMissesAPart(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField();
    $form = $this->createForm($segment, [$dateField]);
    $subscriber = (new SubscriberFactory())->withEmail('stored-date@example.com')->create();
    $storedDate = new SubscriberCustomFieldEntity($subscriber, $dateField, '1985-07-04 00:00:00');
    $this->entityManager->persist($storedDate);
    $this->entityManager->flush();

    $this->subscribeController->subscribe([
      $this->obfuscatedEmail => 'stored-date@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'cf_' . $dateField->getId() => ['month' => '3', 'year' => '1990'],
    ]);

    $this->entityManager->refresh($storedDate);
    verify($storedDate->getValue())->equals('1985-07-04 00:00:00');
  }

  /**
   * @dataProvider dataForDateValuesThatDoNotMatchTheDateType
   */
  public function testItRejectsADateValueThatDoesNotMatchTheDateType(array $dateValue): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $dateField = $this->createDateCustomField();
    $form = $this->createForm($segment, [$dateField]);
    $email = 'date-field-' . rand(0, 10000) . '@example.com';

    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
        'cf_' . $dateField->getId() => $dateValue,
      ]);
      $this->fail('Expected UnexpectedValueException was not thrown.');
    } catch (UnexpectedValueException $e) {
      verify($e->getMessage())->equals('An unknown error occurred.');
    }
    verify($this->subscribersRepository->findOneBy(['email' => $email]))->null();
  }

  public function dataForDateValuesThatDoNotMatchTheDateType(): array {
    return [
      'parts without names' => [['5', '3', '1990']],
      'part no date field has' => [['day' => '5', 'month' => '3', 'year' => '1990', 'hour' => '1']],
      'several values in a part' => [['day' => ['5', '6'], 'month' => '3', 'year' => '1990']],
    ];
  }

  public function testItCanSubscribeSubscriberWithTags(): void {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $tag = (new Tag())->withName('My Tag')->create();
    $form = $this->createForm($segment, [], [$tag]);

    $data = [
      $this->obfuscatedEmail => 'subscriber' . rand(0, 10000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ];
    $this->subscribeController->subscribe($data);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => $data[$this->obfuscatedEmail]]);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertEquals(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
    $this->assertCount(1, $subscriber->getSubscriberTags());
    $this->assertNotNull($subscriber->getSubscriberTag($tag));
  }

  public function testItAddsFormTagsToAlreadySubscribedSubscriberWithConfirmationEnabled(): void {
    $this->settings->set('signup_confirmation.enabled', true);
    $confirmationEmailMailerMock = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationEmailMailerMock->expects($this->never())
      ->method('sendConfirmationEmailOnce');
    $subscriberActions = $this->getServiceWithOverrides(SubscriberActions::class, ['confirmationEmailMailer' => $confirmationEmailMailerMock]);
    $subscriberController = $this->getServiceWithOverrides(SubscriberSubscribeController::class, ['subscriberActions' => $subscriberActions]);

    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $tag = (new Tag())->withName('Already Subscribed Tag')->create();
    $form = $this->createForm($segment, [], [$tag]);
    $email = 'already-subscribed-tags-' . rand(0, 10000) . '@example.com';
    $subscriber = (new SubscriberFactory())
      ->withEmail($email)
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$segment])
      ->create();

    $subscriberController->subscribe([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ]);

    $this->subscribersRepository->refresh($subscriber);
    $this->assertEquals(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());
    $this->assertCount(1, $subscriber->getSubscriberTags());
    $this->assertNotNull($subscriber->getSubscriberTag($tag));
  }

  public function testItDoesNotSubscribeThroughDisabledForm(): void {
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $form->setStatus(FormEntity::STATUS_DISABLED);
    $this->entityManager->flush();

    $this->assertSubscriptionRejected($form, $segment);
  }

  public function testItDoesNotSubscribeThroughTrashedForm(): void {
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $form->setDeletedAt(new DateTimeImmutable());
    $this->entityManager->flush();

    $this->assertSubscriptionRejected($form, $segment);
  }

  private function createPage(string $status): int {
    $pageId = wp_insert_post(['post_type' => 'page', 'post_title' => 'Success', 'post_status' => $status]);
    $this->createdPostIds[] = $pageId;
    return $pageId;
  }

  private function subscribeWithSuccessPage(int $pageId): array {
    return $this->subscribeWithSuccessSettings(['on_success' => 'page', 'success_page' => $pageId]);
  }

  private function subscribeWithSuccessUrl(string $url): array {
    return $this->subscribeWithSuccessSettings(['on_success' => 'url', 'success_url' => $url]);
  }

  private function subscribeWithSuccessSettings(array $successSettings): array {
    $this->settings->set('signup_confirmation.enabled', false);
    $segment = $this->segmentsRepository->createOrUpdate('Segment 1');
    $form = $this->createForm($segment);
    $form->setSettings(array_merge($form->getSettings() ?? [], $successSettings));
    $this->entityManager->flush();
    return $this->subscribeController->subscribe([
      $this->obfuscatedEmail => 'redirect' . rand(0, 100000) . '@example.com',
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
    ]);
  }

  private function useProductionSignalCheck(): void {
    // The test environment treats every submission as human. Use the production check.
    remove_filter('mailpoet_behavioral_signals_looks_human', '__return_true');
  }

  private function allowSubmissionsWithoutCaptchaHistory(): void {
    $filter = function () {
      return 1000;
    };
    add_filter('mailpoet_subscription_captcha_recipient_limit', $filter);
    $this->recipientLimitFilter = $filter;
  }

  private function makeStamp(int $ageInSeconds): string {
    $timestamp = time() - $ageInSeconds;
    return $timestamp . '.' . hash_hmac('sha256', (string)$timestamp, wp_salt('nonce'));
  }

  private function createSubscriberIP(string $ip, Carbon $createdAt): void {
    $subscriberIP = new SubscriberIPEntity($ip);
    $subscriberIP->setCreatedAt($createdAt);
    $this->entityManager->persist($subscriberIP);
    $this->entityManager->flush();
  }

  private function countCaptchaSessionBudgets(): int {
    global $wpdb;
    wp_cache_flush();
    return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_MAILPOET\\_captcha\\_sessions\\_%'");
  }

  private function countFormStashes(): int {
    global $wpdb;
    wp_cache_flush();
    return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_MAILPOET\\_%\\_form'");
  }

  private function limitCaptchaSessions(int $limit): void {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.50';
    $this->captchaLimitFilter = function () use ($limit) {
      return $limit;
    };
    add_filter('mailpoet_captcha_session_limit', $this->captchaLimitFilter);
  }

  private function getCaptchaSubmission(FormEntity $form, SegmentEntity $segment, string $email, array $captchaData): array {
    return array_merge([
      $this->obfuscatedEmail => $email,
      $this->obfuscatedSegments => [$segment->getId()],
      'form_id' => $form->getId(),
      'behavioral_signals' => $this->getHumanSignals(),
    ], $captchaData);
  }

  private function getHumanSignals(): array {
    return [
      'time_ms' => 5000,
      'mm_count' => 5,
      'kd_count' => 5,
      'scroll_count' => 0,
      'focus_count' => 1,
      'touch' => false,
    ];
  }

  private function assertSubscriptionRejected(FormEntity $form, SegmentEntity $segment): void {
    $email = 'inactive-form-' . rand(0, 10000) . '@example.com';
    try {
      $this->subscribeController->subscribe([
        $this->obfuscatedEmail => $email,
        $this->obfuscatedSegments => [$segment->getId()],
        'form_id' => $form->getId(),
      ]);
      $this->fail('Expected NotFoundException was not thrown.');
    } catch (NotFoundException $e) {
      $this->assertSame('Please specify a valid form ID.', $e->getMessage());
    }
    $this->assertNull($this->subscribersRepository->findOneBy(['email' => $email]));
  }

  /**
   * @param CustomFieldEntity[] $customFields
   * @param TagEntity[] $tags
   */
  private function createForm(
    SegmentEntity $segment,
    array $customFields = [],
    array $tags = []
  ): FormEntity {
    $form = new FormEntity('Form' . rand(0, 10000));
    $body = Fixtures::get('form_body_template');
    // Add segment selection block
    $body[] = [
      'type' => 'segment',
      'params' => [
        'values' => [['id' => $segment->getId()]],
      ],
    ];
    foreach ($customFields as $customField) {
      $body[] = [
        'type' => $customField->getType(),
        'name' => $customField->getName(),
        'id' => $customField->getId(),
        'params' => $customField->getParams(),
      ];
    }
    $tagNames = [];
    foreach ($tags as $tag) {
      $tagNames[] = $tag->getName();
    }

    $form->setBody($body);
    $form->setSettings([
      'segments_selected_by' => 'user',
      'segments' => [$segment->getId()],
      'tags' => $tagNames,
    ]);
    $this->entityManager->persist($form);
    $this->entityManager->flush();
    return $form;
  }

  private function createCustomField(string $name): CustomFieldEntity {
    $customField = new CustomFieldEntity();
    $customField->setType(CustomFieldEntity::TYPE_TEXT);
    $customField->setName($name);
    $this->entityManager->persist($customField);
    $this->entityManager->flush();
    return $customField;
  }

  private function createDateCustomField(string $dateType = 'year_month_day', string $dateFormat = 'MM/DD/YYYY'): CustomFieldEntity {
    $customField = new CustomFieldEntity();
    $customField->setType(CustomFieldEntity::TYPE_DATE);
    $customField->setName('Birthday');
    $customField->setParams(['date_type' => $dateType, 'date_format' => $dateFormat]);
    $this->entityManager->persist($customField);
    $this->entityManager->flush();
    return $customField;
  }
}
