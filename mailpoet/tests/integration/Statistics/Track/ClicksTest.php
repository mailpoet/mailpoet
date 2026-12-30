<?php declare(strict_types = 1);

namespace MailPoet\Test\Statistics\Track;

use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tag;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\Automation\Engine\Data\Subject;
use MailPoet\Automation\Integrations\WooCommerce\Subjects\OrderSubject;
use MailPoet\Config\SubscriberChangesNotifier;
use MailPoet\EmailEditor\Integrations\MailPoet\PersonalizationTags\PersonalizationTagLinkResolver;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\NewsletterLinkEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\StatisticsClickEntity;
use MailPoet\Entities\StatisticsNewsletterEntity;
use MailPoet\Entities\StatisticsOpenEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\UserAgentEntity;
use MailPoet\Newsletter\Shortcodes\Categories\Link as LinkShortcodeCategory;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Statistics\GATracking;
use MailPoet\Statistics\StatisticsClicksRepository;
use MailPoet\Statistics\StatisticsNewslettersRepository;
use MailPoet\Statistics\StatisticsOpensRepository;
use MailPoet\Statistics\Track\Clicks;
use MailPoet\Statistics\Track\Opens;
use MailPoet\Statistics\Track\SubscriberCookie;
use MailPoet\Statistics\UserAgentsRepository;
use MailPoet\Subscribers\LinkTokens;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\TrackingConsentController;
use MailPoet\Test\DataFactories\AutomationRun as AutomationRunFactory;
use MailPoet\Test\DataFactories\StatisticsNewsletters as StatisticsNewslettersFactory;
use MailPoet\Util\Cookies;
use MailPoet\Util\Request;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class ClicksTest extends \MailPoetTest {
  /** @var \stdClass */
  public $trackData;

  /** @var NewsletterLinkEntity */
  public $link;

  /** @var SendingQueueEntity */
  public $queue;

  /** @var SubscriberEntity */
  public $subscriber;

  /** @var NewsletterEntity */
  public $newsletter;

  /** @var Clicks */
  private $clicks;

  /** @var StatisticsClicksRepository */
  private $statisticsClicksRepository;

  /** @var StatisticsOpensRepository */
  private $statisticsOpensRepository;

  public function _before() {
    parent::_before();
    // create newsletter
    $newsletter = new NewsletterEntity();
    $newsletter->setType('type');
    $newsletter->setSubject('Subject');
    $this->newsletter = $newsletter;
    $this->entityManager->persist($newsletter);
    // create subscriber
    $subscriber = new SubscriberEntity();
    $subscriber->setEmail('test@example.com');
    $subscriber->setFirstName('First');
    $subscriber->setLastName('Last');
    $this->subscriber = $subscriber;
    $this->entityManager->persist($subscriber);
    // create queue
    $task = new ScheduledTaskEntity();
    $task->setType('sending');
    $this->entityManager->persist($task);
    $queue = new SendingQueueEntity();
    $queue->setTask($task);
    $queue->setNewsletter($newsletter);
    $this->queue = $queue;
    $this->entityManager->persist($queue);

    // create link
    $link = new NewsletterLinkEntity($newsletter, $queue, 'url', 'hash');
    $this->link = $link;
    $this->entityManager->persist($link);
    $this->entityManager->flush();
    $linkTokens = $this->diContainer->get(LinkTokens::class);
    // build track data
    $this->trackData = (object)[
      'queue' => $queue,
      'subscriber' => $subscriber,
      'newsletter' => $newsletter,
      'subscriber_token' => $linkTokens->getToken($subscriber),
      'link' => $link,
      'preview' => false,
    ];

    $this->clicks = new Clicks(
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class)
    );

    $this->statisticsClicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $this->statisticsOpensRepository = $this->diContainer->get(StatisticsOpensRepository::class);
  }

  public function testItAbortsWhenTrackDataIsEmptyOrMissingLink() {
    // abort function should be called twice:
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'abort' => Expected::exactly(2),
    ], $this);
    $data = $this->trackData;
    // 1. when tracking data does not exist
    $clicks->track(null);
    // 2. when link model object is missing
    unset($data->link);
    $clicks->track($data);
  }

  public function testItDoesNotTrackEventsFromWpUserWhenPreviewIsEnabled() {
    $data = $this->trackData;
    $this->subscriber->setWpUserId(99);
    $this->entityManager->flush();
    $data->preview = true;
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);

    verify($this->statisticsClicksRepository->findAll())->empty();
    verify($this->statisticsOpensRepository->findAll())->empty();
  }

  public function testItTracksClickAndOpenEvent() {
    $data = $this->trackData;
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);

    verify($this->statisticsClicksRepository->findAll())->notEmpty();
    verify($this->statisticsOpensRepository->findAll())->notEmpty();
  }

  public function testRecordingAClickMarksThatRecipientsSentRowAsTracked() {
    $row = (new StatisticsNewslettersFactory($this->newsletter, $this->subscriber))
      ->withQueue($this->queue)
      ->withSentWithTracking(false)
      ->create();
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);

    $clicks->track($this->trackData);

    $table = $this->entityManager->getClassMetadata(StatisticsNewsletterEntity::class)->getTableName();
    $value = $this->entityManager->getConnection()->fetchOne("SELECT sent_with_tracking FROM `{$table}` WHERE id = ?", [$row->getId()]);
    verify($this->statisticsClicksRepository->findAll())->notEmpty();
    verify($value)->equals('1');
  }

  public function testItTracksUserAgent() {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = 'User Agent';
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals('User Agent');
  }

  public function testItKeepsHumanUserAgentOnRepeatedClicks(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = 'User Agent';
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals('User Agent');
    $data->userAgent = 'User Agent 2';
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals('User Agent');
    $uaRepository = $this->diContainer->get(UserAgentsRepository::class);
    verify($uaRepository->findAll())->arrayCount(1);
  }

  public function testItDoesNotStoreMachineUserAgentsOnRepeatedClicks(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = 'User Agent';
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $data->userAgent = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $clicks->track($data);
    $uaRepository = $this->diContainer->get(UserAgentsRepository::class);
    verify($uaRepository->findBy(['userAgent' => UserAgentEntity::MACHINE_USER_AGENTS[0]]))->arrayCount(0);
  }

  public function testItDoesNotOverrideHumanUserAgentWithMachine(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    // Track Human User Agent
    $data = $this->trackData;
    $humanUserAgentName = 'Human user Agent';
    $data->userAgent = $humanUserAgentName;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals($humanUserAgentName);
    verify($userAgent->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    // Track Machine User Agent
    $machineUserAgentName = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $data->userAgent = $machineUserAgentName;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals($humanUserAgentName);
    verify($userAgent->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
  }

  public function testItOverridesMachineUserAgentWithHuman(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    // Track Machine User Agent
    $data = $this->trackData;
    $machineUserAgentName = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $data->userAgent = $machineUserAgentName;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals($machineUserAgentName);
    verify($userAgent->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_MACHINE);
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_MACHINE);
    // Track Human User Agent
    $humanUserAgentName = 'Human user Agent';
    $data->userAgent = $humanUserAgentName;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    $userAgent = $click->getUserAgent();
    $this->assertInstanceOf(UserAgentEntity::class, $userAgent);
    verify($userAgent->getUserAgent())->equals($humanUserAgentName);
    verify($userAgent->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
  }

  public function testItDoesNotOverrideUnknownUserAgentWithMachine(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $data = $this->trackData;
    // Track Unknown User Agent
    $data->userAgent = null;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    verify($click->getUserAgent())->null();
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    // Track Machine User Agent
    $machineUserAgentName = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $data->userAgent = $machineUserAgentName;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    verify($click->getUserAgent())->null();
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
  }

  public function testItDoesNotOverrideUnknownUserAgentWithHuman(): void {
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $data = $this->trackData;
    // Track Unknown User Agent
    $data->userAgent = null;
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    verify($click->getUserAgent())->null();
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    // Track Human User Agent
    $data->userAgent = 'User Agent';
    $clicks->track($data);
    $trackedClicks = $clicksRepository->findAll();
    verify($trackedClicks)->arrayCount(1);
    $click = $trackedClicks[0];
    verify($click->getUserAgent())->null();
    verify($click->getUserAgentType())->equals(UserAgentEntity::USER_AGENT_TYPE_HUMAN);
    $uaRepository = $this->diContainer->get(UserAgentsRepository::class);
    verify($uaRepository->findAll())->arrayCount(0);
  }

  public function testItRedirectsToUrlAfterTracking() {
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => Expected::exactly(1),
    ], $this);
    $clicks->track($this->trackData);
  }

  public function testItDoesNotTrackClickWithoutConsentButStillRedirects() {
    $this->subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FOOTER_LINK
    );
    $this->entityManager->flush();
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => Expected::exactly(1),
    ], $this);
    $clicks->track($this->trackData);
    $this->assertCount(0, $this->entityManager->getRepository(StatisticsClickEntity::class)->findAll());
    $this->assertCount(0, $this->entityManager->getRepository(StatisticsOpenEntity::class)->findAll());
    $this->assertNull($this->subscriber->getLastClickAt());
  }

  public function testClickingTheOptOutLinkIsNotRecordedButStillRedirects() {
    // The one link whose whole purpose is to stop tracking must never be the
    // thing that records a click. The subscriber here is fully trackable, so
    // the only reason nothing is recorded is the link itself.
    $optOutLink = new NewsletterLinkEntity(
      $this->newsletter,
      $this->queue,
      Clicks::TRACKING_OPT_OUT_SHORTCODE,
      'opt-out-hash'
    );
    $this->entityManager->persist($optOutLink);
    $this->entityManager->flush();
    $trackData = clone $this->trackData;
    $trackData->link = $optOutLink;
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      // The redirect still happens: this is about not recording, not about
      // breaking the link.
      'redirectToUrl' => Expected::exactly(1),
    ], $this);
    $clicks->track($trackData);
    $this->assertCount(0, $this->entityManager->getRepository(StatisticsClickEntity::class)->findAll());
    $this->assertNull($this->subscriber->getLastClickAt());
  }

  public function testItIncrementsClickEventCount() {
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($this->trackData);

    verify($this->statisticsClicksRepository->findAll()[0]->getCount())->equals(1);
    $clicks->track($this->trackData);
    verify($this->statisticsClicksRepository->findAll()[0]->getCount())->equals(2);
  }

  public function testItConvertsShortcodesToUrl() {
    $link = $this->clicks->processUrl(
      '[link:newsletter_view_in_browser_url]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->stringContainsString('&endpoint=view_in_browser');
  }

  public function testItAddsMethodForPostRequestsToShortCodes() {
    $requestMock = $this->createMock(Request::class);
    $requestMock->method('isPost')->willReturn(true);
    $this->clicks = $this->getServiceWithOverrides(Clicks::class, ['request' => $requestMock]);
    $link = $this->clicks->processUrl(
      '[link:newsletter_view_in_browser_url]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->stringContainsString('&request_method=POST');
  }

  public function testItFailsToConvertsInvalidShortcodeToUrl() {
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'abort' => Expected::exactly(1),
    ], $this);
    // should call abort() method if shortcode action does not exist
    $link = $clicks->processUrl(
      '[link:]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
  }

  public function testItResolvesPersonalizationTagTokenUrls() {
    $link = $this->clicks->processUrl(
      '[mailpoet/subscription-unsubscribe-url]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->stringContainsString('action=confirm_unsubscribe');
  }

  /**
   * @group woo
   */
  public function testItResolvesOrderContextTokenUrlsRegisteredForTheAutomationRun() {
    $order = $this->tester->createWooCommerceOrder();
    $run = (new AutomationRunFactory())
      ->withSubject(new Subject(OrderSubject::KEY, ['order_id' => $order->get_id()]))
      ->create();
    $this->queue->setMeta(['automation' => ['run_id' => $run->getId()]]);
    $this->entityManager->flush();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $wp = WPFunctions::get();
    // Mirrors how the order review URL tag is registered: only once the run's subjects are known
    $wp->addAction('mailpoet_automation_email_extend_personalization_tags_for_sending', function () use ($registry) {
      $registry->register(new Personalization_Tag('Order URL', 'acme/order-url', 'Order', function (array $context): string {
        return 'https://example.com/order/' . $context['order']->get_id();
      }));
    });
    $allowExampleCom = $this->allowRedirectsTo('example.com');

    try {
      $link = $this->clicks->processUrl(
        '[acme/order-url]',
        $this->newsletter,
        $this->subscriber,
        $this->queue,
        $preview = false
      );
    } finally {
      $wp->removeAllActions('mailpoet_automation_email_extend_personalization_tags_for_sending');
      $wp->removeFilter('allowed_redirect_hosts', $allowExampleCom);
      $registry->unregister('[acme/order-url]');
      $this->tester->deleteTestWooOrder($order->get_id());
    }

    verify($link)->equals('https://example.com/order/' . $order->get_id());
  }

  public function testItAddsGAParamsToInternalPersonalizationTagTokenUrls() {
    $this->newsletter->setGaCampaign('SpringEmail');
    $this->entityManager->flush();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $registry->register(new Personalization_Tag('Review URL', 'acme/review-url', 'Test', function (): string {
      return home_url('/review/?key=wc_order_abc');
    }));

    try {
      $link = $this->clicks->processUrl(
        '[acme/review-url]',
        $this->newsletter,
        $this->subscriber,
        $this->queue,
        $preview = false
      );
    } finally {
      $registry->unregister('[acme/review-url]');
    }

    verify($link)->equals(home_url('/review/?key=wc_order_abc&utm_source=mailpoet&utm_medium=email&utm_source_platform=mailpoet&utm_campaign=SpringEmail'));
  }

  public function testItDoesNotAddGAParamsToPersonalizationTagTokenUrlsPointingToMailPoet() {
    $this->newsletter->setGaCampaign('SpringEmail');
    $this->entityManager->flush();

    $link = $this->clicks->processUrl(
      '[mailpoet/subscription-unsubscribe-url]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );

    verify($link)->stringContainsString('action=confirm_unsubscribe');
    verify($link)->stringNotContainsString('utm_');
  }

  public function testItAddsMethodForPostRequestsToPersonalizationTagTokenUrls() {
    $requestMock = $this->createMock(Request::class);
    $requestMock->method('isPost')->willReturn(true);
    $this->clicks = $this->getServiceWithOverrides(Clicks::class, ['request' => $requestMock]);
    $link = $this->clicks->processUrl(
      '[mailpoet/subscription-unsubscribe-url]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->stringContainsString('&request_method=POST');
  }

  public function testItAppendsMethodForPostRequestsBeforeTheFragment() {
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $registry->register(new Personalization_Tag('Anchor URL', 'acme/anchor-url', 'Test', function (): string {
      return 'https://example.com/page?a=1#section';
    }));
    $requestMock = $this->createMock(Request::class);
    $requestMock->method('isPost')->willReturn(true);
    $this->clicks = $this->getServiceWithOverrides(Clicks::class, ['request' => $requestMock]);
    $allowExampleCom = $this->allowRedirectsTo('example.com');

    try {
      $link = $this->clicks->processUrl(
        '[acme/anchor-url]',
        $this->newsletter,
        $this->subscriber,
        $this->queue,
        $preview = false
      );
    } finally {
      WPFunctions::get()->removeFilter('allowed_redirect_hosts', $allowExampleCom);
      $registry->unregister('[acme/anchor-url]');
    }

    verify($link)->equals('https://example.com/page?a=1&request_method=POST#section');
  }

  public function testItRecordsClickAndAbortsWhenPersonalizationTagTokenUrlCannotBeResolved() {
    $link = new NewsletterLinkEntity($this->newsletter, $this->queue, '[acme/dead-url]', 'tokenhash');
    $this->entityManager->persist($link);
    $this->entityManager->flush();
    $this->trackData->link = $link;
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $this->diContainer->get(StatisticsClicksRepository::class),
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'abort' => Expected::exactly(1),
      'redirectToUrl' => null,
    ], $this);
    try {
      $registry->register(new Personalization_Tag('Dead URL', 'acme/dead-url', 'Test', function (): string {
        return '';
      }));
      $clicks->track($this->trackData);
    } finally {
      $registry->unregister('[acme/dead-url]');
    }

    // the click is recorded before the redirect is attempted
    verify($this->statisticsClicksRepository->findAll())->arrayCount(1);
  }

  public function testItPassesArgumentsToCustomShortcodesInUrls() {
    // This test verifies the full integration: Clicks::processUrl() -> Link::processShortcodeAction()
    // with arguments being properly passed through to the filter
    remove_all_filters('mailpoet_newsletter_shortcode_link');
    $argumentsReceived = null;
    add_filter('mailpoet_newsletter_shortcode_link', function($shortcode, $newsletter, $subscriber, $queue, $arguments, $wpUserPreview) use (&$argumentsReceived) {
      $argumentsReceived = $arguments;
      if ($shortcode === '[link:custom_login]') {
        // Use the arguments to build a dynamic URL
        $token = $arguments['token'] ?? 'default';
        $expires = $arguments['expires'] ?? '30days';
        return "https://example.com/login?token={$token}&expires={$expires}";
      }
      return $shortcode;
    }, 10, 6);

    // Test with WordPress-style arguments (multiple arguments)
    $url = $this->clicks->processUrl(
      '[link:custom_login token="abc123" expires="7days"]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      false
    );

    // Verify arguments were received and processed correctly
    verify($argumentsReceived)->isArray();
    verify($argumentsReceived)->arrayHasKey('token');
    verify($argumentsReceived['token'])->equals('abc123');
    verify($argumentsReceived)->arrayHasKey('expires');
    verify($argumentsReceived['expires'])->equals('7days');
    verify($url)->equals('https://example.com/login?token=abc123&expires=7days');
  }

  public function testItDoesNotConvertNonexistentShortcodeToUrl() {
    $link = $this->clicks->processUrl(
      '[link:unknown_shortcode]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('[link:unknown_shortcode]');
  }

  public function testItDoesNotConvertRegularUrls() {
    $link = $this->clicks->processUrl(
      'http://example.com',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('http://example.com');
  }

  public function testItProcessesShortcodesInRegularUrls() {
    $link = $this->clicks->processUrl(
      'http://example.com/?email=[subscriber:email]&newsletter_subject=[newsletter:subject]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('http://example.com/?email=test@example.com&newsletter_subject=Subject');
  }

  public function testItKeepsShortcodeValuesInUrlsAsTheyAre() {
    $this->newsletter->setSubject("Don't & miss");
    $link = $this->clicks->processUrl(
      'http://example.com/?newsletter_subject=[newsletter:subject]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals("http://example.com/?newsletter_subject=Don't & miss");
  }

  public function testItRedirectsToUrlsStoredWithHtmlEncodedAmpersands() {
    // links sent before they were stored with plain ampersands keep "&amp;", as written in the HTML
    $this->subscriber->setFirstName('Tom &amp; Jerry');
    $urls = [
      'https://example.com/page?a=1&amp;b=2' => 'https://example.com/page?a=1&b=2',
      'https://example.com/page?a=1&#038;b=2&#38;c=3' => 'https://example.com/page?a=1&b=2&c=3',
      'https://example.com/page?q=&amp;amp;' => 'https://example.com/page?q=&amp;',
      // shortcode values are kept as they are
      'https://example.com/page?a=1&amp;name=[subscriber:firstname]' => 'https://example.com/page?a=1&name=Tom &amp; Jerry',
    ];
    foreach ($urls as $url => $expected) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals($expected);
    }
  }

  public function testItRedirectsToHomeWhenShortcodesSetTheDestinationHost() {
    $this->subscriber->setFirstName('https://example.org/?x=');
    $this->subscriber->setLastName('');
    $urls = [
      '[subscriber:firstname]',
      'https://[subscriber:firstname]',
      'https://user:[subscriber:firstname]@example.com/',
      '//[subscriber:firstname]',
      'https://example.com[subscriber:firstname]',
      'ftp://[subscriber:firstname]',
      '[subscriber:lastname | default:https://example.org/]',
    ];
    foreach ($urls as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItRedirectsToHomeWhenShortcodesFollowTheSchemeDirectly() {
    $this->subscriber->setFirstName('//example.org/');
    foreach (['ftp:[subscriber:firstname]', 'intent:[subscriber:firstname]'] as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItRedirectsToHomeWhenPersonalizationTagTokensSetAnotherHost() {
    $this->subscriber->setFirstName('https://example.org/?x=');
    $this->entityManager->flush();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $registry->register(new Personalization_Tag('Partner URL', 'acme/partner-url', 'Test', function (): string {
      return 'https://example.org/partner';
    }));

    try {
      foreach (['[mailpoet/subscriber-firstname]', '[acme/partner-url]'] as $url) {
        $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
        verify($link)->equals(home_url());
      }
    } finally {
      $registry->unregister('[acme/partner-url]');
    }
  }

  public function testItKeepsShortcodesInUrlsWithAFixedDestination() {
    $this->subscriber->setFirstName('https://example.org/?x=');
    $urls = [
      'https://example.com/[subscriber:firstname]' => 'https://example.com/https://example.org/?x=',
      'http://example.com?name=[subscriber:firstname]' => 'http://example.com?name=https://example.org/?x=',
      '//example.com/#[subscriber:firstname]' => '//example.com/#https://example.org/?x=',
      'mailto:info@example.com?subject=[subscriber:firstname]' => 'mailto:info@example.com?subject=https://example.org/?x=',
      'whatsapp://send?text=[subscriber:firstname]' => 'whatsapp://send?text=https://example.org/?x=',
      'tel:+15550100;ext=[subscriber:firstname]' => 'tel:+15550100;ext=https://example.org/?x=',
      'mailto:[subscriber:firstname]' => 'mailto:https://example.org/?x=',
      'tel:[subscriber:firstname]' => 'tel:https://example.org/?x=',
      'sms:[subscriber:firstname]' => 'sms:https://example.org/?x=',
      'sms:+15550100?body=[subscriber:firstname]' => 'sms:+15550100?body=https://example.org/?x=',
    ];
    foreach ($urls as $url => $expected) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals($expected);
    }
  }

  public function testItRedirectsToHomeWhenGAParamsChangeATokenUrlToAnotherHost() {
    $this->newsletter->setGaCampaign('SpringEmail');
    $this->entityManager->flush();
    $registry = Email_Editor_Container::container()->get(Personalization_Tags_Registry::class);
    $registry->register(new Personalization_Tag('Review URL', 'acme/review-url', 'Test', function (): string {
      return home_url('/review/');
    }));
    $toOtherHost = function (): string {
      return 'https://example.org/review/';
    };
    WPFunctions::get()->addFilter('mailpoet_ga_tracking_link', $toOtherHost);

    try {
      $link = $this->clicks->processUrl('[acme/review-url]', $this->newsletter, $this->subscriber, $this->queue, false);
    } finally {
      WPFunctions::get()->removeFilter('mailpoet_ga_tracking_link', $toOtherHost);
      $registry->unregister('[acme/review-url]');
    }

    verify($link)->equals(home_url());
  }

  public function testItAllowsShortcodesToSetTheSiteHost() {
    $this->subscriber->setFirstName(home_url('/page/'));
    $link = $this->clicks->processUrl('[subscriber:firstname]', $this->newsletter, $this->subscriber, $this->queue, false);
    verify($link)->equals(home_url('/page/'));
  }

  public function testItResolvesPersonalizationTagsEmbeddedInRegularUrls() {
    // the URL keeps the stored scheme and host, so the values only fill the query, as for shortcodes
    $link = $this->clicks->processUrl(
      'https://example.com/?email=[mailpoet/subscriber-email]&name=[subscriber:firstname]',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('https://example.com/?email=test@example.com&name=First');

    // an unregistered tag stays literal and the URL is not touched
    $url = 'https://example.com/?x=[acme/not-registered]';
    verify($this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false))->equals($url);
  }

  public function testItResolvesAnEncodedPersonalizationTagInARegularUrl() {
    // the renderer stores a tag in a link URL-encoded
    $link = $this->clicks->processUrl(
      'https://example.com/?email=%5Bmailpoet/subscriber-email%5D',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('https://example.com/?email=test@example.com');

    // the resolver rebuilds such a URL from its decoded form, so the stored destination counts in that form too
    $link = $this->clicks->processUrl(
      'https://ex%41mple.com/?email=%5Bmailpoet/subscriber-email%5D',
      $this->newsletter,
      $this->subscriber,
      $this->queue,
      $preview = false
    );
    verify($link)->equals('https://exAmple.com/?email=test@example.com');
  }

  public function testItRedirectsToHomeWhenEmbeddedPersonalizationTagsSetTheDestinationHost() {
    $this->subscriber->setFirstName('https://example.org/?x=');
    $this->entityManager->flush();
    // a tag at the host position, and the scheme the editor forces in front of a leading tag
    foreach (['https://[mailpoet/subscriber-firstname]/path', 'http://[mailpoet/subscriber-firstname]?utm=1'] as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItDoesNotTreatAnEncodedSlashAsAFixedDestination() {
    // "https://example.com%2F" is not a host followed by a path; decoded it would look like one,
    // while the redirect sends the raw URL, whose host is then set by the value after "@"
    $this->subscriber->setFirstName('@example.org');
    $this->entityManager->flush();
    foreach (['https://example.com%2F[subscriber:firstname]', 'https://example.com%2F[mailpoet/subscriber-firstname]'] as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItRedirectsToHomeWhenAnEncodedTagSetsTheDestinationHost() {
    $this->subscriber->setFirstName('https://example.org/?x=');
    $this->entityManager->flush();
    // the forms in which the resolver finds a tag: URL-encoded, an HTML entity, a percent-encoded entity
    $urls = [
      'https://%5Bmailpoet/subscriber-firstname%5D/path',
      'https://&#091;mailpoet/subscriber-firstname&#093;/path',
      'https://&#x05b;mailpoet/subscriber-firstname&#x05d;/path',
      'https://%26%2391%3Bmailpoet/subscriber-firstname%26%2393%3B/path',
    ];
    foreach ($urls as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItRedirectsToHomeWhenAShortcodeValueCompletesAnEntityThatSetsTheHost() {
    // "&#" in the stored URL and "64;" from the value decode to "@" when the resolver rebuilds the
    // URL from its decoded form, so the host would come from the value
    $this->subscriber->setFirstName('64;example.org');
    $this->entityManager->flush();
    $filter = function ($shortcode) {
      return $shortcode === '[custom:value]' ? '64;example.org/%5Bmailpoet/subscriber-email%5D' : $shortcode;
    };
    add_filter('mailpoet_newsletter_shortcode', $filter);
    $urls = [
      'https://example.com&#[subscriber:firstname]/p?e=%5Bmailpoet/subscriber-email%5D',
      'https://example.com&#[custom:value]',
    ];
    try {
      foreach ($urls as $url) {
        $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
        verify($link)->equals(home_url());
      }
    } finally {
      remove_filter('mailpoet_newsletter_shortcode', $filter);
    }
  }

  public function testItKeepsTheStoredHostWhenASubscriberValueHasATag() {
    $this->subscriber->setFirstName('64;example.org/%5Bmailpoet/subscriber-email%5D');
    $this->entityManager->flush();
    $link = $this->clicks->processUrl('https://example.com&#[subscriber:firstname]', $this->newsletter, $this->subscriber, $this->queue, false);
    verify($link)->equals('https://example.com&#64;example.org/%5B%E2%81%A0mailpoet/subscriber-email%5D');
    verify(wp_parse_url($link, PHP_URL_HOST))->equals('example.com&');
  }

  public function testItRedirectsToHomeWhenTheStoredHostIsWhitespace() {
    // browsers drop tabs and line breaks before they parse a URL, so the value after such a host becomes the host
    $this->subscriber->setFirstName('example.org');
    $this->entityManager->flush();
    $urls = [
      'https://%09/%5Bmailpoet/subscriber-firstname%5D',
      'https://&#9;/%5Bmailpoet/subscriber-firstname%5D',
      "https://\t/[subscriber:firstname]",
    ];
    foreach ($urls as $url) {
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItRedirectsToHomeWhenAValueAfterAnotherSchemeSetsTheHost() {
    // browsers read "\" as "/" and drop a tab, so the value after them would become the host of the link
    $cases = [
      ['ftp:%09%5Bmailpoet/subscriber-firstname%5D', '//example.org/path'],
      ['ftp:\\[subscriber:firstname]', '\\example.org/path'],
    ];
    foreach ($cases as [$url, $firstName]) {
      $this->subscriber->setFirstName($firstName);
      $this->entityManager->flush();
      $link = $this->clicks->processUrl($url, $this->newsletter, $this->subscriber, $this->queue, false);
      verify($link)->equals(home_url());
    }
  }

  public function testItUpdatesSubscriberTimestampsForHumanAgent() {
    $now = Carbon::now();
    $wpMock = $this->createMock(WPFunctions::class);
    $wpMock->expects($this->any())
      ->method('currentTime')
      ->willReturn($now->getTimestamp());

    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = 'User Agent';
    $subscribersRepository = $this->getServiceWithOverrides(
      SubscribersRepository::class,
      [
        'changesNotifier' => new SubscriberChangesNotifier($wpMock),
        'wp' => $wpMock,
      ]
    );
    $statisticsOpensRepository = $this->diContainer->get(StatisticsOpensRepository::class);
    $opens = new Opens(
      $statisticsOpensRepository,
      $this->diContainer->get(StatisticsNewslettersRepository::class),
      $this->diContainer->get(UserAgentsRepository::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConsentController::class)
    );
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $opens,
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $savedEngagementTime = $this->subscriber->getLastEngagementAt();
    $savedClickTime = $this->subscriber->getLastClickAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $savedEngagementTime);
    $this->assertInstanceOf(\DateTimeInterface::class, $savedClickTime);
    $this->assertEqualsWithDelta($savedEngagementTime->getTimestamp(), $now->getTimestamp(), 1);
    $this->assertEqualsWithDelta($savedClickTime->getTimestamp(), $now->getTimestamp(), 1);
  }

  public function testItUpdatesSubscriberEngagementForUnknownAgent() {
    $now = Carbon::now();
    $wpMock = $this->createMock(WPFunctions::class);
    $wpMock->expects($this->any())
      ->method('currentTime')
      ->willReturn($now->getTimestamp());
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = null;
    $subscribersRepository = $this->getServiceWithOverrides(
      SubscribersRepository::class,
      [
        'changesNotifier' => new SubscriberChangesNotifier($wpMock),
        'wp' => $wpMock,
      ]
    );
    $statisticsOpensRepository = $this->diContainer->get(StatisticsOpensRepository::class);
    $opens = new Opens(
      $statisticsOpensRepository,
      $this->diContainer->get(StatisticsNewslettersRepository::class),
      $this->diContainer->get(UserAgentsRepository::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConsentController::class)
    );
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $opens,
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $savedEngagementTime = $this->subscriber->getLastEngagementAt();
    $savedClickTime = $this->subscriber->getLastClickAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $savedEngagementTime);
    $this->assertInstanceOf(\DateTimeInterface::class, $savedClickTime);
    $this->assertEqualsWithDelta($savedEngagementTime->getTimestamp(), $now->getTimestamp(), 1);
    $this->assertEqualsWithDelta($savedClickTime->getTimestamp(), $now->getTimestamp(), 1);
  }

  public function testItUpdatesSubscriberEngagementForMachineAgent() {
    $now = Carbon::now();
    $wpMock = $this->createMock(WPFunctions::class);
    $wpMock->expects($this->any())
      ->method('currentTime')
      ->willReturn($now->getTimestamp());
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $data = $this->trackData;
    $data->userAgent = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $subscribersRepository = $this->getServiceWithOverrides(
      SubscribersRepository::class,
      [
        'changesNotifier' => new SubscriberChangesNotifier($wpMock),
        'wp' => $wpMock,
      ]
    );
    $statisticsOpensRepository = $this->diContainer->get(StatisticsOpensRepository::class);
    $opens = new Opens(
      $statisticsOpensRepository,
      $this->diContainer->get(StatisticsNewslettersRepository::class),
      $this->diContainer->get(UserAgentsRepository::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConsentController::class)
    );
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $opens,
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $subscribersRepository,
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    $savedEngagementTime = $this->subscriber->getLastEngagementAt();
    $savedClickTime = $this->subscriber->getLastClickAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $savedEngagementTime);
    $this->assertInstanceOf(\DateTimeInterface::class, $savedClickTime);
    $this->assertEqualsWithDelta($savedEngagementTime->getTimestamp(), $now->getTimestamp(), 1);
    $this->assertEqualsWithDelta($savedClickTime->getTimestamp(), $now->getTimestamp(), 1);
  }

  public function testItWontUpdateSubscriberThatWasRecentlyUpdated() {
    $lastClickTime = Carbon::now()->subSeconds(10);
    $clicksRepository = $this->diContainer->get(StatisticsClicksRepository::class);
    $this->subscriber->setLastClickAt($lastClickTime);
    $data = $this->trackData;
    $data->userAgent = UserAgentEntity::MACHINE_USER_AGENTS[0];
    $clicks = Stub::construct($this->clicks, [
      $this->diContainer->get(Cookies::class),
      $this->diContainer->get(SubscriberCookie::class),
      $this->diContainer->get(Shortcodes::class),
      $this->diContainer->get(Opens::class),
      $clicksRepository,
      $this->diContainer->get(LinkShortcodeCategory::class),
      $this->diContainer->get(SubscribersRepository::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(Request::class),
      $this->diContainer->get(TrackingConsentController::class),
      $this->diContainer->get(PersonalizationTagLinkResolver::class),
      $this->diContainer->get(GATracking::class),
    ], [
      'redirectToUrl' => null,
    ], $this);
    $clicks->track($data);
    verify($this->subscriber->getLastClickAt())->equals($lastClickTime);
  }

  private function allowRedirectsTo(string $host): callable {
    $filter = function (array $hosts) use ($host): array {
      $hosts[] = $host;
      return $hosts;
    };
    WPFunctions::get()->addFilter('allowed_redirect_hosts', $filter);
    return $filter;
  }
}
