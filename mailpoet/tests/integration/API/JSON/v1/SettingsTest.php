<?php declare(strict_types = 1);

namespace MailPoet\Test\API\JSON\v1;

use Codeception\Stub\Expected;
use Codeception\Util\Fixtures;
use MailPoet\API\JSON\Error as APIError;
use MailPoet\API\JSON\ErrorResponse;
use MailPoet\API\JSON\Response as APIResponse;
use MailPoet\API\JSON\SuccessResponse;
use MailPoet\API\JSON\v1\Settings;
use MailPoet\Config\ServicesChecker;
use MailPoet\Cron\Workers\InactiveSubscribersMaintenance;
use MailPoet\Cron\Workers\UnconfirmedSubscribersCleanup;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\ScheduledTaskEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Form\FormMessageController;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\MailerLog;
use MailPoet\Mailer\SendingEnvironment;
use MailPoet\Mailer\SuperSendingController;
use MailPoet\Newsletter\NewslettersRepository;
use MailPoet\Newsletter\Sending\ScheduledTasksRepository;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Services\Bridge;
use MailPoet\Services\Bridge\API;
use MailPoet\Services\SenderAuthorization;
use MailPoet\Services\SubscribersCountReporter;
use MailPoet\Settings\SettingsChangeHandler;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\SettingsRepository;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Statistics\StatisticsOpensRepository;
use MailPoet\Subscribers\ConfirmationEmailCustomizer;
use MailPoet\Subscribers\SubscribersCountsController;
use MailPoet\Test\DataFactories\Settings as SettingsFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\Util\License\Features\Subscribers as SubscribersFeature;
use MailPoet\WooCommerce\TransactionalEmails;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;
use MailPoetVendor\Doctrine\ORM\EntityManager;

class SettingsTest extends \MailPoetTest {

  /** @var Settings */
  private $endpoint;

  /** @var SettingsController */
  private $settings;

  /* @var NewslettersRepository */
  private $newsletterRepository;

  /** @var ScheduledTasksRepository */
  private $scheduledTasksRepository;

  public function _before() {
    parent::_before();
    $this->newsletterRepository = $this->diContainer->get(NewslettersRepository::class);
    $this->scheduledTasksRepository = $this->diContainer->get(ScheduledTasksRepository::class);
    $this->settings = SettingsController::getInstance();
    $this->settings->set('some.setting.key', true);
    $this->endpoint = new Settings(
      $this->settings,
      new Bridge,
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => null]),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->diContainer->get(SettingsChangeHandler::class),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );
  }

  public function testItCanGetSettings() {
    $response = $this->endpoint->get();
    verify($response->status)->equals(APIResponse::STATUS_OK);

    verify($response->data)->notEmpty();
    verify($response->data['some']['setting']['key'])->true();

    $this->diContainer->get(SettingsRepository::class)->truncate();
    $this->settings->resetCache();
    $response = $this->endpoint->get();
    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify($response->data)->equals($this->settings->getAllDefaults());
  }

  public function testSavingAllowSendingStampsTheSiteAddress() {
    $response = $this->endpoint->set([SendingEnvironment::SETTING_ALLOW_SENDING => '1']);

    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify($this->settings->get(SendingEnvironment::SETTING_ALLOW_SENDING_SITE_URL))
      ->same(preg_replace('#^https?://#', '', rtrim(strtolower(home_url()), '/')));
  }

  public function testSavingAllowSendingOffClearsTheSiteAddress() {
    $this->endpoint->set([SendingEnvironment::SETTING_ALLOW_SENDING => '1']);
    verify($this->settings->get(SendingEnvironment::SETTING_ALLOW_SENDING_SITE_URL))->notNull();

    $this->endpoint->set([SendingEnvironment::SETTING_ALLOW_SENDING => '']);

    verify($this->settings->get(SendingEnvironment::SETTING_ALLOW_SENDING_SITE_URL))->null();
  }

  public function testSavingOtherSettingsLeavesTheSiteAddressAlone() {
    $this->settings->set(SendingEnvironment::SETTING_ALLOW_SENDING_SITE_URL, 'old.example.com');

    $this->endpoint->set(['some.setting.key' => false]);

    verify($this->settings->get(SendingEnvironment::SETTING_ALLOW_SENDING_SITE_URL))->same('old.example.com');
  }

  public function testTurningSuperSendingOnRecordsAManualChange() {
    $this->endpoint->set([SuperSendingController::SETTING_NAME => ['enabled' => '1']]);

    verify($this->settings->get(SuperSendingController::SETTING_NAME))->same([
      'enabled' => '1',
      'source' => SuperSendingController::SOURCE_MANUAL,
    ]);
  }

  public function testTurningSuperSendingOffRecordsAManualChange() {
    $this->settings->set(SuperSendingController::SETTING_NAME, ['enabled' => '1', 'source' => 'new_install']);

    $this->endpoint->set([SuperSendingController::SETTING_NAME => ['enabled' => '']]);

    verify($this->settings->get(SuperSendingController::SETTING_NAME))->same([
      'enabled' => '',
      'source' => SuperSendingController::SOURCE_MANUAL,
    ]);
  }

  public function testSavingUnchangedSuperSendingKeepsItsSource() {
    $this->settings->set(SuperSendingController::SETTING_NAME, ['enabled' => '1', 'source' => 'new_install']);

    $this->endpoint->set([SuperSendingController::SETTING_NAME => ['enabled' => '1']]);

    verify($this->settings->get(SuperSendingController::SETTING_NAME))->same([
      'enabled' => '1',
      'source' => 'new_install',
    ]);
  }

  public function testTurningSuperSendingOnWithADottedKeyRecordsAManualChange() {
    $this->endpoint->set([SuperSendingController::SETTING_NAME . '.enabled' => '1']);

    verify($this->settings->get(SuperSendingController::SETTING_NAME))->same([
      'enabled' => '1',
      'source' => SuperSendingController::SOURCE_MANUAL,
    ]);
  }

  public function testDottedSendingMethodKeysReachTheKeyAndAuthorizedEmailChecks() {
    $this->settings->set('mta_group', 'smtp');
    $this->settings->set('mta', ['method' => Mailer::METHOD_SMTP, 'host' => 'smtp.example.com']);
    $checkedSettings = [];
    $this->endpoint = new Settings(
      $this->settings,
      new Bridge,
      $this->make(AuthorizedEmailsController::class, [
        'clearCache' => null,
        'onSettingsSave' => Expected::once(function ($settings) use (&$checkedSettings) {
          $checkedSettings['authorizedEmails'] = $settings;
          return null;
        }),
      ]),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->make(SettingsChangeHandler::class, [
        'onMSSActivate' => null,
        'updateApiKeyState' => Expected::once(function ($settings) use (&$checkedSettings) {
          $checkedSettings['apiKey'] = $settings;
        }),
      ]),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $this->endpoint->set([
      'mta_group' => 'mailpoet',
      'mta.method' => Mailer::METHOD_MAILPOET,
      'mta.mailpoet_api_key' => 'new-key',
    ]);

    verify($checkedSettings['authorizedEmails']['mta']['method'])->same(Mailer::METHOD_MAILPOET);
    verify($checkedSettings['apiKey']['mta']['mailpoet_api_key'])->same('new-key');
    verify($this->settings->get('mta.host'))->same('smtp.example.com');
  }

  public function testItCanSetSettings() {
    $newSettings = [
      'some' => [
        'setting' => [
          'new_key' => true,
        ],
        'new_setting' => true,
      ],
    ];

    $this->endpoint = new Settings(
      $this->settings,
      $this->diContainer->get(Bridge::class),
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => Expected::once()]),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->make(SettingsChangeHandler::class, ['updateBridge' => Expected::once()]),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $response = $this->endpoint->set(/* missing data */);
    verify($response->errors[0]['error'])->equals(APIError::BAD_REQUEST);
    verify($response->status)->equals(APIResponse::STATUS_BAD_REQUEST);

    $response = $this->endpoint->set($newSettings);
    verify($response->status)->equals(APIResponse::STATUS_OK);

    $response = $this->endpoint->get();
    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify($response->data['some']['setting'])->arrayHasNotKey('key');
    verify($response->data['some']['setting']['new_key'])->true();
    verify($response->data['some']['new_setting'])->true();
  }

  public function testItSetsAuthorizedFromAddressAndResumesSending() {
    $bridgeMock = $this->make(Bridge::class, ['getAuthorizedEmailAddresses' => Expected::once(['authorized' => ['authorized@email.com']])]);
    $senderDomainController = $this->diContainer->get(AuthorizedSenderDomainController::class);
    $wp = $this->diContainer->get(WPFunctions::class);
    $this->endpoint = new Settings(
      $this->settings,
      $bridgeMock,
      new AuthorizedEmailsController($this->settings, $bridgeMock, $this->diContainer->get(NewslettersRepository::class), $senderDomainController, $wp),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->diContainer->get(SettingsChangeHandler::class),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    MailerLog::pauseSending(MailerLog::getMailerLog());
    $this->settings->set('sender.address', '');
    $response = $this->endpoint->setAuthorizedFromAddress(['address' => 'authorized@email.com']);
    verify($response->status)->same(200);
    verify($this->settings->get('sender.address'))->same('authorized@email.com');
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItResumesSendingPausedForPendingApprovalWhenSavingAnotherSendingMethodAfterApproval() {
    $key = 'key';
    $this->settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => $key]);
    $this->settings->set('mta_group', 'mailpoet');
    $this->settings->set(Bridge::API_KEY_STATE_SETTING_NAME, ['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]]);
    (new SettingsFactory())->withSendingError('pending approval', MailerError::OPERATION_PENDING_APPROVAL);
    verify(MailerLog::isSendingPaused())->true();

    $bridge = $this->make(Bridge::class, [
      'settings' => $this->settings,
      'checkMSSKey' => ['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => true]],
    ]);
    $this->endpoint = new Settings(
      $this->settings,
      $bridge,
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => null]),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->diContainer->get(ServicesChecker::class),
      $this->diContainer->get(SegmentsRepository::class),
      $this->getServiceWithOverrides(SettingsChangeHandler::class, [
        'bridge' => $bridge,
        'subscribersCountReporter' => $this->make(SubscribersCountReporter::class, ['report' => true]),
      ]),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $response = $this->endpoint->set([
      'mta_group' => 'smtp',
      Mailer::MAILER_CONFIG_SETTING_NAME => ['method' => Mailer::METHOD_SMTP, 'mailpoet_api_key' => $key],
    ]);
    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify($this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME . '.data.is_approved'))->true();
    verify(MailerLog::isSendingPaused())->false();

    $response = $this->endpoint->set([
      'mta_group' => 'mailpoet',
      Mailer::MAILER_CONFIG_SETTING_NAME => ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => $key],
    ]);
    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItResumesSendingPausedForPendingApprovalWhenSwitchingToAnotherSendingMethodWhileStillPending() {
    $key = 'key';
    $this->settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => $key]);
    $this->settings->set('mta_group', 'mailpoet');
    $this->settings->set(Bridge::API_KEY_STATE_SETTING_NAME, ['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]]);
    (new SettingsFactory())->withSendingError('pending approval', MailerError::OPERATION_PENDING_APPROVAL);
    verify(MailerLog::isSendingPaused())->true();

    $bridge = $this->make(Bridge::class, [
      'settings' => $this->settings,
      'getApi' => $this->makeEmpty(API::class),
      'checkMSSKey' => ['state' => Bridge::KEY_VALID, 'data' => ['is_approved' => false]],
    ]);
    $this->endpoint = new Settings(
      $this->settings,
      $bridge,
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => null]),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->diContainer->get(ServicesChecker::class),
      $this->diContainer->get(SegmentsRepository::class),
      $this->getServiceWithOverrides(SettingsChangeHandler::class, [
        'bridge' => $bridge,
        'subscribersCountReporter' => $this->make(SubscribersCountReporter::class, ['report' => true]),
      ]),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $response = $this->endpoint->set([
      'mta_group' => 'smtp',
      Mailer::MAILER_CONFIG_SETTING_NAME => ['method' => Mailer::METHOD_SMTP, 'mailpoet_api_key' => $key],
    ]);
    verify($response->status)->equals(APIResponse::STATUS_OK);
    verify($this->settings->get(Bridge::API_KEY_STATE_SETTING_NAME . '.data.is_approved'))->false();
    verify(MailerLog::isSendingPaused())->false();
  }

  public function testItSaveUnauthorizedAddressAndReturnsMeta() {
    $this->settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET]);
    $bridgeMock = $this->make(Bridge::class, ['getAuthorizedEmailAddresses' => Expected::once(['authorized' => ['authorized@email.com']])]);
    $senderDomainController = $this->diContainer->get(AuthorizedSenderDomainController::class);
    $wp = $this->diContainer->get(WPFunctions::class);
    $this->endpoint = new Settings(
      $this->settings,
      $bridgeMock,
      new AuthorizedEmailsController($this->settings, $bridgeMock, $this->diContainer->get(NewslettersRepository::class), $senderDomainController, $wp),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->diContainer->get(SettingsChangeHandler::class),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $response = $this->endpoint->set([
      'sender' => ['address' => 'invalid@email.com'],
    ]);
    verify($response->status)->same(200);
    verify($this->settings->get('sender.address'))->same('invalid@email.com');
    verify($response->meta['invalid_sender_address'])->same('invalid@email.com');
    verify($response->meta['showNotice'])->false();
  }

  public function testItRejectsUnauthorizedFromAddress() {
    $bridgeMock = $this->make(Bridge::class, ['getAuthorizedEmailAddresses' => Expected::once(['authorized' => ['authorized@email.com']])]);
    $senderDomainController = $this->diContainer->get(AuthorizedSenderDomainController::class);
    $wp = $this->diContainer->get(WPFunctions::class);
    $this->endpoint = new Settings(
      $this->settings,
      $bridgeMock,
      new AuthorizedEmailsController($this->settings, $bridgeMock, $this->diContainer->get(NewslettersRepository::class), $senderDomainController, $wp),
      $this->diContainer->get(AuthorizedSenderDomainController::class),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class),
      $this->diContainer->get(SegmentsRepository::class),
      $this->diContainer->get(SettingsChangeHandler::class),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    $this->settings->set('sender.address', '');
    $response = $this->endpoint->setAuthorizedFromAddress(['address' => 'invalid@email.com']);
    verify($response->status)->same(400);
    verify($response->getData()['errors'][0])->same([
      'error' => 'unauthorized',
      'message' => 'Can’t use this email yet! Please authorize it first.',
    ]);
    verify($this->settings->get('sender.address'))->same('');
  }

  public function testItSchedulesInactiveSubscribersCheckIfIntervalSettingChanges() {
    $this->settings->set('deactivate_subscriber_after_inactive_days', 30);
    $settings = ['deactivate_subscriber_after_inactive_days' => 30];
    $this->endpoint->set($settings);
    $task = $this->scheduledTasksRepository->findOneBy(
      [
        'type' => InactiveSubscribersMaintenance::TASK_TYPE,
        'status' => ScheduledTaskEntity::STATUS_SCHEDULED,
      ]
    );
    verify($task)->null();

    $settings = ['deactivate_subscriber_after_inactive_days' => 0];
    $this->endpoint->set($settings);
    $task = $this->scheduledTasksRepository->findOneBy(
      [
        'type' => InactiveSubscribersMaintenance::TASK_TYPE,
        'status' => ScheduledTaskEntity::STATUS_SCHEDULED,
      ]
    );
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    verify($task->getScheduledAt())->lessThan(Carbon::now());
  }

  public function testItReturnsDefaultDeleteUnconfirmedSubscribersSetting(): void {
    $response = $this->endpoint->get();

    verify($response->getData()['data']['delete_unconfirmed_subscribers_after_days'])->same('');
  }

  public function testItRejectsInvalidDeleteUnconfirmedSubscribersSettingWithoutPartialSave(): void {
    $this->settings->set('some.setting.key', true);

    $response = $this->endpoint->set([
      'delete_unconfirmed_subscribers_after_days' => '7',
      'some.setting.key' => false,
    ]);

    verify($response->status)->same(400);
    verify($this->settings->get('delete_unconfirmed_subscribers_after_days'))->same('');
    verify($this->settings->get('some.setting.key'))->true();
  }

  public function testItRejectsInvalidDottedDeleteUnconfirmedSubscribersSetting(): void {
    $response = $this->endpoint->set([
      'delete_unconfirmed_subscribers_after_days.value' => '7',
    ]);

    verify($response->status)->same(400);
    verify($this->settings->get('delete_unconfirmed_subscribers_after_days'))->same('');
  }

  public function testItSchedulesUnconfirmedSubscribersCleanupWhenEnabled(): void {
    $this->settings->set('delete_unconfirmed_subscribers_after_days', '');

    $this->endpoint->set(['delete_unconfirmed_subscribers_after_days' => '30']);

    $task = $this->scheduledTasksRepository->findOneBy([
      'type' => UnconfirmedSubscribersCleanup::TASK_TYPE,
      'status' => ScheduledTaskEntity::STATUS_SCHEDULED,
    ]);
    $this->assertInstanceOf(ScheduledTaskEntity::class, $task);
    $this->assertLessThanOrEqual(Carbon::now(), $task->getScheduledAt());

    $this->endpoint->set(['delete_unconfirmed_subscribers_after_days' => '30']);
    verify($this->scheduledTasksRepository->findBy([
      'type' => UnconfirmedSubscribersCleanup::TASK_TYPE,
      'status' => ScheduledTaskEntity::STATUS_SCHEDULED,
    ]))->arrayCount(1);
  }

  public function testItMovesFutureUnconfirmedSubscribersCleanupTaskToNowWhenEnabled(): void {
    $this->settings->set('delete_unconfirmed_subscribers_after_days', '');
    $task = new ScheduledTaskEntity();
    $task->setType(UnconfirmedSubscribersCleanup::TASK_TYPE);
    $task->setStatus(ScheduledTaskEntity::STATUS_SCHEDULED);
    $task->setScheduledAt(Carbon::now()->addYear());
    $this->entityManager->persist($task);
    $this->entityManager->flush();

    $this->endpoint->set(['delete_unconfirmed_subscribers_after_days' => '30']);
    $this->entityManager->refresh($task);

    $this->assertLessThanOrEqual(Carbon::now(), $task->getScheduledAt());
    verify($this->scheduledTasksRepository->findBy([
      'type' => UnconfirmedSubscribersCleanup::TASK_TYPE,
      'status' => ScheduledTaskEntity::STATUS_SCHEDULED,
    ]))->arrayCount(1);
  }

  public function testItRemovesFreeAddressOverrideOnMSSActivation() {
    $_SERVER['HTTP_HOST'] = 'www.mailpoet.com';

    $this->settings->set('sender', ['address' => 'wordpress@mailpoet.com']);
    $this->settings->set('reply_to', ['address' => 'johndoeexampletestnonexistinghopefullyfreemail@gmail.com']);
    $this->settings->set('mta_group', 'non-mss-sending-method');


    $newSettings = ['mta_group' => 'mailpoet'];
    $this->endpoint->set($newSettings);

    $this->settings->resetCache();
    verify($this->settings->get('sender')['address'])->equals('johndoeexampletestnonexistinghopefullyfreemail@gmail.com');
    verify($this->settings->get('reply_to'))->empty();
  }

  public function testItListsTheSettingsItChanged() {
    $_SERVER['HTTP_HOST'] = 'www.mailpoet.com';
    $this->settings->set('sender', ['name' => '', 'address' => 'wordpress@mailpoet.com']);
    $this->settings->set('reply_to', ['name' => '', 'address' => 'johndoe@gmail.com']);
    $this->settings->set('mta_group', 'smtp');

    $response = $this->endpoint->set(['mta_group' => 'mailpoet']);

    $changed = $response->meta['changed_settings'];
    verify($changed)->arrayContains('mta_group');
    // Activating MSS replaces a wordpress@ sender with the reply-to address
    verify($changed)->arrayContains('sender.address');
    verify($changed)->arrayContains('reply_to');
    verify($changed)->arrayNotContains('sender.name');
    verify($changed)->arrayNotContains('some.setting');
  }

  public function testItDeactivatesReEngagementEmailsIfTrackingDisabled(): void {
    $this->createNewsletter(NewsletterEntity::TYPE_RE_ENGAGEMENT, NewsletterEntity::STATUS_ACTIVE);
    $this->settings->set('tracking', ['level' => TrackingConfig::LEVEL_PARTIAL]);
    $response = $this->endpoint->set(['tracking' => ['level' => TrackingConfig::LEVEL_BASIC]]);
    verify($response->meta['showNotice'])->equals(true);
    verify($response->meta['action'])->equals('deactivate');
    verify($this->newsletterRepository->findActiveByTypes([NewsletterEntity::TYPE_RE_ENGAGEMENT]))->equals([]);
  }

  public function testItFlagsNoticeToReactivateReEngagementEmailsIfTrackingEnabled(): void {
    $this->createNewsletter(NewsletterEntity::TYPE_RE_ENGAGEMENT);
    $this->settings->set('tracking', ['level' => TrackingConfig::LEVEL_BASIC]);
    $response = $this->endpoint->set(['tracking' => ['level' => TrackingConfig::LEVEL_PARTIAL]]);
    verify($response->meta['showNotice'])->equals(true);
    verify($response->meta['action'])->equals('reactivate');
  }

  public function testNoNoticeWhenTrackingChangesIfNoReEngagementEmails(): void {
    $this->createNewsletter(NewsletterEntity::TYPE_STANDARD, NewsletterEntity::STATUS_ACTIVE);
    $this->settings->set('tracking', ['level' => TrackingConfig::LEVEL_BASIC]);
    $response = $this->endpoint->set(['tracking' => ['level' => TrackingConfig::LEVEL_PARTIAL]]);
    verify($response->meta['showNotice'])->equals(false);
    $response = $this->endpoint->set(['tracking' => ['level' => TrackingConfig::LEVEL_BASIC]]);
    verify($response->meta['showNotice'])->equals(false);
  }

  public function testItCanDeleteSetting() {
    $this->settings->set('setting_to_be_deleted', true);
    $response = $this->endpoint->delete('setting_to_be_deleted');
    verify($response)->instanceOf(SuccessResponse::class);
    verify($this->settings->get('setting_to_be_deleted'))->null();
  }

  public function testDeleteReturnErrorForEmptySettingName() {
    verify($this->endpoint->delete(''))->instanceOf(ErrorResponse::class);
  }

  public function testDeleteReturnErrorIfSettingDoesntExist() {
    verify($this->endpoint->delete('unexistent_setting'))->instanceOf(ErrorResponse::class);
  }

  public function testItSetsUpMSSWithProvidedKey() {
    $newKey = 'some-new-key';
    $this->endpoint = new Settings(
      $this->settings,
      $this->make(Bridge::class, ['onSettingsSave' => Expected::once()]),
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => Expected::once(), 'clearCache' => Expected::once()]),
      $this->make(AuthorizedSenderDomainController::class, ['clearCache' => Expected::once()]),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => false]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->diContainer->get(SettingsChangeHandler::class),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );

    verify($this->endpoint->setKeyAndSetupMss($newKey))->instanceOf(SuccessResponse::class);
    verify($this->settings->get('mta.mailpoet_api_key'))->equals($newKey);
    verify($this->settings->get('mta_group'))->equals('mailpoet');
    verify($this->settings->get('mta.method'))->equals('MailPoet');
    verify($this->settings->get('signup_confirmation.enabled'))->equals(1);
    verify($this->settings->get('premium.premium_key'))->equals($newKey);
  }

  public function testItClearsSenderCachesWhenApiKeyChanges() {
    $this->settings->set('mta', ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'old-key']);
    $endpoint = $this->createEndpointWithCacheExpectations(Expected::once(), Expected::once());
    $endpoint->set(['mta' => ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'new-key']]);
    verify($this->settings->get('mta.mailpoet_api_key'))->same('new-key');
  }

  public function testItKeepsSenderCachesWhenApiKeyIsUnchanged() {
    $this->settings->set('mta', ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'same-key']);
    $endpoint = $this->createEndpointWithCacheExpectations(Expected::never(), Expected::never());
    $endpoint->set(['mta' => ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'same-key']]);
  }

  public function testItKeepsSenderCachesWhenSavedSettingsOmitApiKey() {
    $this->settings->set('mta', ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'same-key']);
    $endpoint = $this->createEndpointWithCacheExpectations(Expected::never(), Expected::never());
    $endpoint->set(['some.setting.key' => false]);
    verify($this->settings->get('mta.mailpoet_api_key'))->same('same-key');
  }

  public function testItClearsSenderCachesWhenApiKeyChangesWhilePendingApproval() {
    $this->settings->set('mta', ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'old-key']);
    $endpoint = $this->createEndpointWithCacheExpectations(Expected::once(), Expected::once(), true);
    $endpoint->set(['mta' => ['method' => Mailer::METHOD_MAILPOET, 'mailpoet_api_key' => 'new-key']]);
  }

  private function createEndpointWithCacheExpectations($senderDomainClearCache, $emailsClearCache, bool $pendingApproval = false): Settings {
    return new Settings(
      $this->settings,
      new Bridge,
      $this->make(AuthorizedEmailsController::class, ['onSettingsSave' => null, 'clearCache' => $emailsClearCache]),
      $this->make(AuthorizedSenderDomainController::class, ['clearCache' => $senderDomainClearCache]),
      $this->make(TransactionalEmails::class),
      $this->diContainer->get(EntityManager::class),
      $this->diContainer->get(NewslettersRepository::class),
      $this->diContainer->get(StatisticsOpensRepository::class),
      $this->diContainer->get(ScheduledTasksRepository::class),
      $this->diContainer->get(FormMessageController::class),
      $this->make(ServicesChecker::class, ['isMailPoetAPIKeyPendingApproval' => $pendingApproval]),
      $this->diContainer->get(SegmentsRepository::class),
      $this->make(SettingsChangeHandler::class, ['updateApiKeyState' => null]),
      $this->diContainer->get(SubscribersCountsController::class),
      $this->diContainer->get(TrackingConfig::class),
      $this->diContainer->get(ConfirmationEmailCustomizer::class),
      $this->diContainer->get(SendingEnvironment::class),
      $this->diContainer->get(SuperSendingController::class),
      $this->diContainer->get(SenderAuthorization::class)
    );
  }

  public function testRecalculatingSubscribersCountsCacheRebuildsTheGlobalStatusCounts() {
    $counts = $this->getServiceWithOverrides(SubscribersCountsController::class, [
      'subscribersFeature' => $this->make(SubscribersFeature::class, ['isSubscribersCountEnoughForCache' => true]),
    ]);
    $counts->recalculateGlobalStatusStatisticsCache();
    (new SubscriberFactory())->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)->create();
    $endpoint = $this->getServiceWithOverrides(Settings::class, ['subscribersCountsController' => $counts]);

    $endpoint->recalculateSubscribersCountsCache();

    verify($counts->getGlobalStatusStatisticsCount()['all'])->equals(1);
  }

  private function createNewsletter(string $type, string $status = NewsletterEntity::STATUS_DRAFT, $parent = null): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setType($type);
    $newsletter->setSubject('My Standard Newsletter');
    $newsletter->setBody(Fixtures::get('newsletter_body_template'));
    $newsletter->setStatus($status);
    $newsletter->setParent($parent);
    $this->entityManager->persist($newsletter);
    $this->entityManager->flush();
    return $newsletter;
  }
}
