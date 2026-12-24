<?php declare(strict_types = 1);

namespace MailPoet\Homepage;

use Codeception\Stub;
use MailPoet\Automation\Engine\Data\Automation as AutomationData;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\StatisticsUnsubscribeEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Mailer\Mailer;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Services\Bridge;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Automation;
use MailPoet\Test\DataFactories\Form;
use MailPoet\Test\DataFactories\Newsletter;
use MailPoet\Test\DataFactories\Segment;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoetVendor\Carbon\Carbon;

class HomepageDataControllerTest extends \MailPoetTest {
  /** @var HomepageDataController */
  private $homepageDataController;

  public function _before() {
    parent::_before();
    $this->homepageDataController = $this->diContainer->get(HomepageDataController::class);
    $this->cleanup();
  }

  public function testItFetchesBasicData(): void {
    $data = $this->homepageDataController->getPageData();
    verify($data)->notEmpty();
    verify($data['taskListDismissed'])->false();
    verify($data['productDiscoveryDismissed'])->false();
    verify($data['taskListStatus'])->isArray();
    verify($data['taskListStatus'])->notEmpty();
    verify($data['productDiscoveryStatus'])->isArray();
    verify($data['productDiscoveryStatus'])->notEmpty();
    verify($data['wooCustomersCount'])->isInt();
    verify($data['subscribersCount'])->isInt();
    verify($data['subscribersStats'])->isArray();
    verify($data['taskListStatus'])->notEmpty();
    verify($data['isNewUserForSenderDomainAuth'])->isBool();
    verify($data['isFreeMailUser'])->isBool();
  }

  public function testItFetchesSenderTaskListStatus(): void {
    $settings = $this->diContainer->get(SettingsController::class);

    $settings->set('sender', null);
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['senderSet'])->false();

    $settings->set('sender.address', 'test@email.com');
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['senderSet'])->false();

    $settings->set('sender.name', 'John Doe');
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['senderSet'])->true();
  }

  /**
   * @dataProvider mssConnectedTaskListStatusProvider
   */
  public function testItFetchesMssConnectedTaskListStatus(string $sendingMethod, array $keyState, bool $expected): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, [
      'method' => $sendingMethod,
      'mailpoet_api_key' => 'stored-key',
      'mailpoet_api_key_state' => $keyState,
    ]);

    $data = $this->homepageDataController->getPageData();

    verify($data['taskListStatus']['mssConnected'])->same($expected);
  }

  public static function mssConnectedTaskListStatusProvider(): array {
    return [
      'own sending method, key failed the check' => [Mailer::METHOD_PHPMAIL, ['state' => Bridge::KEY_ALREADY_USED], false],
      'own sending method, working key' => [Mailer::METHOD_PHPMAIL, ['state' => Bridge::KEY_VALID], false],
      'sending service, key no longer valid' => [Mailer::METHOD_MAILPOET, ['state' => Bridge::KEY_INVALID], false],
      'sending service, key over its plan limit' => [Mailer::METHOD_MAILPOET, ['state' => Bridge::KEY_VALID_UNDERPRIVILEGED, 'access_restriction' => Bridge::KEY_ACCESS_SUBSCRIBERS_LIMIT], false],
      'sending service, working key' => [Mailer::METHOD_MAILPOET, ['state' => Bridge::KEY_VALID], true],
      'sending service, expiring key' => [Mailer::METHOD_MAILPOET, ['state' => Bridge::KEY_EXPIRING], true],
      'sending service, key waiting for approval' => [Mailer::METHOD_MAILPOET, ['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]], true],
    ];
  }

  public function testItDoesntFetchTaskListStatusWhenTaskListDismissed(): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('homepage.task_list_dismissed', true);
    $data = $this->homepageDataController->getPageData();
    verify($data['taskListStatus'])->null();
  }

  public function testItFetchesSubscribersAddedTaskListStatus(): void {
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['subscribersAdded'])->false();

    $form = (new Form())->create();
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['subscribersAdded'])->true();
    $this->entityManager->remove($form);
    $this->entityManager->flush($form);

    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['subscribersAdded'])->false();

    for ($x = 0; $x <= 11; $x++) {
      (new Subscriber())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    }
    $data = $this->homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['subscribersAdded'])->true();
  }

  public function testItFetchesSenderDomainAuthenticatedTaskListStatus(): void {
    $senderDomainControllerStub = $this->createStub(AuthorizedSenderDomainController::class);
    $senderDomainControllerStub->method('getFullyVerifiedSenderDomains')
      ->willReturnOnConsecutiveCalls([], ['example.com']);

    $homepageDataController = Stub::copy($this->homepageDataController, [
      'senderDomainController' => $senderDomainControllerStub,
    ]);

    $data = $homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['senderDomainAuthenticated'])->false();

    $data = $homepageDataController->getPageData();
    $taskListStatus = $data['taskListStatus'];
    verify($taskListStatus['senderDomainAuthenticated'])->true();
  }

  public function testItFetchesProductDiscoveryStatusForWelcomeCampaign(): void {
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpWelcomeCampaign'])->false();

    // Not done when welcome newsletter is activated
    $newsletter = (new Newsletter())
      ->withType(NewsletterEntity::TYPE_WELCOME)
      ->withStatus(NewsletterEntity::STATUS_DRAFT)
      ->create();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpWelcomeCampaign'])->false();

    // Done when welcome newsletter is active
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpWelcomeCampaign'])->true();
  }

  public function testItFetchesWelcomeCampaignDraftAutomationId(): void {
    verify($this->homepageDataController->getPageData()['welcomeCampaignDraftAutomationId'])->null();

    $email = (new Newsletter())->withAutomationType()->create();
    $draft = (new Automation())
      ->withSomeoneSubscribesTrigger()
      ->withSendEmailStep($email)
      ->withStatus(AutomationData::STATUS_DRAFT)
      ->create();
    verify($this->homepageDataController->getPageData()['welcomeCampaignDraftAutomationId'])->equals($draft->getId());

    // No draft link once a welcome campaign is active
    $activeWelcomeEmail = (new Newsletter())
      ->withType(NewsletterEntity::TYPE_WELCOME)
      ->withStatus(NewsletterEntity::STATUS_ACTIVE)
      ->create();
    verify($this->homepageDataController->getPageData()['welcomeCampaignDraftAutomationId'])->null();

    $this->entityManager->remove($activeWelcomeEmail);
    $this->entityManager->flush();
    (new Automation())
      ->withSomeoneSubscribesTrigger()
      ->withSendEmailStep($email)
      ->withStatusActive()
      ->create();
    verify($this->homepageDataController->getPageData()['welcomeCampaignDraftAutomationId'])->null();
  }

  public function testItDoesntFetchWelcomeCampaignDraftWhenProductDiscoveryDismissed(): void {
    $email = (new Newsletter())->withAutomationType()->create();
    (new Automation())
      ->withSomeoneSubscribesTrigger()
      ->withSendEmailStep($email)
      ->withStatus(AutomationData::STATUS_DRAFT)
      ->create();
    $this->diContainer->get(SettingsController::class)->set('homepage.product_discovery_dismissed', true);
    verify($this->homepageDataController->getPageData()['welcomeCampaignDraftAutomationId'])->null();
  }

  public function testItFetchesProductDiscoveryStatusSentNewsletters(): void {
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->false();

    // Not done when standard newsletter is draft
    $newsletter = (new Newsletter())
      ->withType(NewsletterEntity::TYPE_STANDARD)
      ->withStatus(NewsletterEntity::STATUS_DRAFT)
      ->create();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->false();

    // Done when standard newsletter is scheduled
    $newsletter->setStatus(NewsletterEntity::STATUS_SCHEDULED);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->true();

    // Done when standard newsletter is sent
    $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->true();

    // Not done when post notification is draft
    $newsletter->setStatus(NewsletterEntity::STATUS_DRAFT);
    $newsletter->setType(NewsletterEntity::TYPE_NOTIFICATION);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->false();

    // Done when post notification is active
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->true();

    // Done when automatic email active
    $newsletter->setType(NewsletterEntity::TYPE_AUTOMATIC);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['sendFirstNewsletter'])->true();
  }

  public function testItFetchesProductDiscoveryStatusSetUpAbandonedCartEmail(): void {
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->false();

    $newsletter = (new Newsletter())
      ->withAutomationTransactionalTypeWooCommerceAbandonedCart()
      ->withStatus(NewsletterEntity::STATUS_DRAFT)
      ->create();

    // Not done when abandoned cart email is draft
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->false();

    // Done when abandoned cart email is active
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->true();
  }

  /**
   * Some customers can have abandoned cart emails with legacy type `automatic`
   */
  public function testItFetchesProductDiscoveryStatusSetUpAbandonedCartEmailWithLegacyType(): void {
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->false();

    $newsletter = (new Newsletter())
      ->withAutomaticTypeWooCommerceAbandonedCart()
      ->withStatus(NewsletterEntity::STATUS_DRAFT)
      ->create();

    // Not done when abandoned cart email is draft
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->false();

    // Done when abandoned cart email is active
    $newsletter->setStatus(NewsletterEntity::STATUS_ACTIVE);
    $this->entityManager->flush();
    $productDiscoveryStatus = $this->homepageDataController->getPageData()['productDiscoveryStatus'];
    verify($productDiscoveryStatus['setUpAbandonedCartEmail'])->true();
  }

  public function testItFetchesSubscriberStatsForZeroSubscribers(): void {
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['subscribed'])->equals(0);
    verify($subscribersStats['global']['unsubscribed'])->equals(0);
  }

  public function testItFetchesCorrectGlobalSubscriberStats(): void {
    $thirtyOneDaysAgo = Carbon::now()->subDays(31);
    $twentyNineDaysAgo = Carbon::now()->subDays(29);
    // Old subscribed
    (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->create();
    // New subscribed
    (new Subscriber())->withLastSubscribedAt($twentyNineDaysAgo)->create();
    // Unsubscribed long time ago
    $oldUnsubscribed = (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->create();
    $oldUnsubscribedStats = new StatisticsUnsubscribeEntity(null, null, $oldUnsubscribed);
    $oldUnsubscribedStats->setCreatedAt($thirtyOneDaysAgo);
    $this->entityManager->persist($oldUnsubscribedStats);
    $this->entityManager->flush();
    // Freshly unsubscribed (but subscribed before the period)
    $newUnsubscribed = (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->create();
    $newUnsubscribedStats = new StatisticsUnsubscribeEntity(null, null, $newUnsubscribed);
    $newUnsubscribedStats->setCreatedAt($twentyNineDaysAgo);
    $this->entityManager->persist($newUnsubscribedStats);
    $this->entityManager->flush();

    // Subscriber who subscribed and unsubscribed in the period
    $subscribedAndUnsubscribed = (new Subscriber())->withLastSubscribedAt($twentyNineDaysAgo)->create();
    // Freshly unsubscribed (but created before the period)
    $subscribedAndUnsubscribed = new StatisticsUnsubscribeEntity(null, null, $subscribedAndUnsubscribed);
    $subscribedAndUnsubscribed->setCreatedAt($twentyNineDaysAgo);
    $this->entityManager->persist($subscribedAndUnsubscribed);
    $this->entityManager->flush();

    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['subscribed'])->equals(2);
    verify($subscribersStats['global']['unsubscribed'])->equals(2);
  }

  public function testCountMultipleGlobalUnsubscribesOfTheSameSubscriberOnlyOnce(): void {
    $thirtyOneDaysAgo = Carbon::now()->subDays(31);
    $twentyNineDaysAgo = Carbon::now()->subDays(29);
    // Freshly unsubscribed (but created before the period)
    $newUnsubscribed = (new Subscriber())->withCreatedAt($thirtyOneDaysAgo)->create();
    $newUnsubscribedStats = new StatisticsUnsubscribeEntity(null, null, $newUnsubscribed);
    $newUnsubscribedStats->setCreatedAt($twentyNineDaysAgo);
    $this->entityManager->persist($newUnsubscribedStats);
    $newUnsubscribedStats = new StatisticsUnsubscribeEntity(null, null, $newUnsubscribed);
    $newUnsubscribedStats->setCreatedAt($twentyNineDaysAgo);
    $this->entityManager->persist($newUnsubscribedStats);
    $this->entityManager->flush();

    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['unsubscribed'])->equals(1);
  }

  public function testItFetchesCorrectGlobalSubscriberChange(): void {
    $thirtyOneDaysAgo = Carbon::now()->subDays(31);

    // 10 New Subscribers
    for ($i = 0; $i < 10; $i++) {
      (new Subscriber())->create();
    }
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['changePercent'])->equals(1000);

    // 10 New Subscribers + 6 Old Subscribers
    for ($i = 0; $i < 6; $i++) {
      (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->create();
    }
    $this->clearSubscribersCountCache();
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['changePercent'])->equals(166.7);

    // 10 New Subscribers + 6 Old Subscribers + 10 New Unsubscribed
    for ($i = 0; $i < 10; $i++) {
      $unsubscribed = (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)->create();
      $this->entityManager->persist(new StatisticsUnsubscribeEntity(null, null, $unsubscribed));
      $this->entityManager->flush();
    }
    $this->clearSubscribersCountCache();
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['changePercent'])->equals(0);

    // 10 New Subscribers + 6 Old Subscribers + 11 New Unsubscribed
    $unsubscribed = (new Subscriber())->withLastSubscribedAt($thirtyOneDaysAgo)->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)->create();
    $this->entityManager->persist(new StatisticsUnsubscribeEntity(null, null, $unsubscribed));
    $this->entityManager->flush();
    $this->clearSubscribersCountCache();
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['global']['changePercent'])->equals(-5.9);
  }

  public function testItFetchesCorrectListLevelSubscribedStats(): void {
    $thirtyOneDaysAgo = Carbon::now()->subDays(31);
    $twentyNineDaysAgo = Carbon::now()->subDays(29);
    $segment = (new Segment())->withName('Segment')->create();
    $segment->setAverageEngagementScore(0.5);
    // Subscribed 29 days ago - only this one counts as subscribed on list level
    $newSubscribed = (new Subscriber())
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$segment])
      ->create();
    $subscriberSegment = $newSubscribed->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $subscriberSegment->setCreatedAt($twentyNineDaysAgo);
    // Old subscribed - ignored because subscribed too far in the past
    $oldSubscribed = (new Subscriber())
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([$segment])
      ->create();
    $subscriberSegment = $oldSubscribed->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $this->setUpdatedAtForEntity($subscriberSegment, $thirtyOneDaysAgo);
    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['lists'][0]['id'])->equals($segment->getId());
    verify($subscribersStats['lists'][0]['name'])->equals($segment->getName());
    verify($subscribersStats['lists'][0]['subscribed'])->equals(1);
    verify($subscribersStats['lists'][0]['unsubscribed'])->equals(0);
    verify($subscribersStats['lists'][0]['averageEngagementScore'])->equals(0.5);
  }

  public function testItFetchesCorrectListLevelUnsubscribedStats(): void {
    $thirtyOneDaysAgo = Carbon::now()->subDays(31);
    $twentyNineDaysAgo = Carbon::now()->subDays(29);
    $segment = (new Segment())->withName('Segment')->create();
    // Unsubscribed 29 days ago - only this one counts as unsubscribed on list level
    $newUnsubscribed = (new Subscriber())
      ->withCreatedAt($thirtyOneDaysAgo)
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withSegments([$segment])
      ->create();
    $subscriberSegment = $newUnsubscribed->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $subscriberSegment->setCreatedAt($thirtyOneDaysAgo);
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();
    $this->setUpdatedAtForEntity($subscriberSegment, $twentyNineDaysAgo);
    // Unsubscribed 31 days ago - ignored because unsubscribed too far in the past
    $oldUnsubscribed = (new Subscriber())
      ->withCreatedAt($thirtyOneDaysAgo)
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->withSegments([$segment])
      ->create();
    $subscriberSegment = $oldUnsubscribed->getSubscriberSegments()->first();
    $this->assertInstanceOf(SubscriberSegmentEntity::class, $subscriberSegment);
    $subscriberSegment->setCreatedAt($thirtyOneDaysAgo);
    $subscriberSegment->setStatus(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $this->entityManager->flush();
    $this->setUpdatedAtForEntity($subscriberSegment, $thirtyOneDaysAgo);

    $subscribersStats = $this->homepageDataController->getPageData()['subscribersStats'];
    verify($subscribersStats['lists'][0]['id'])->equals($segment->getId());
    verify($subscribersStats['lists'][0]['name'])->equals($segment->getName());
    verify($subscribersStats['lists'][0]['unsubscribed'])->equals(1);
    verify($subscribersStats['lists'][0]['subscribed'])->equals(0);
  }

  private function cleanup() {
    $this->clearSubscribersCountCache();
  }
}
