<?php declare(strict_types = 1);

namespace MailPoet\Test\API\MP;

use Codeception\Stub;
use Codeception\Stub\Expected;
use MailPoet\API\JSON\ResponseBuilders\SubscribersResponseBuilder;
use MailPoet\API\MP\v1\API;
use MailPoet\API\MP\v1\APIException;
use MailPoet\API\MP\v1\CustomFields;
use MailPoet\API\MP\v1\Segments;
use MailPoet\API\MP\v1\Subscribers;
use MailPoet\API\MP\v1\Tags;
use MailPoet\Config\Changelog;
use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberCustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Scheduler\WelcomeScheduler;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Settings\SettingsController;
use MailPoet\Subscribers\ApiSourcePluginResolver;
use MailPoet\Subscribers\ConfirmationEmailMailer;
use MailPoet\Subscribers\ConfirmationEmailResolver;
use MailPoet\Subscribers\NewSubscriberNotificationMailer;
use MailPoet\Subscribers\RequiredCustomFieldValidator;
use MailPoet\Subscribers\SubscriberSaveController;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\DynamicSegment as DynamicSegmentFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class SubscribersTest extends \MailPoetTest {


  /**  @var SubscriberFactory */
  private $subscriberFactory;

  /** @var SegmentsRepository */
  private $segmentRepository;

  /** @var CustomFieldsRepository */
  private $customFieldRepository;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  public function _before() {
    parent::_before();
    $settings = SettingsController::getInstance();
    $settings->set('signup_confirmation.enabled', true);
    $this->subscriberFactory = new SubscriberFactory();
    $this->segmentRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->customFieldRepository = $this->diContainer->get(CustomFieldsRepository::class);
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
  }

  private function getSubscribers() {
    return $this->getServiceWithOverrides(
      Subscribers::class,
      [
        'confirmationEmailMailer' => Stub::makeEmpty(ConfirmationEmailMailer::class, ['sendConfirmationEmail' => true]),
        'newSubscriberNotificationMailer' => Stub::makeEmpty(NewSubscriberNotificationMailer::class, ['send' => true]),
        'welcomeScheduler' => Stub::makeEmpty(WelcomeScheduler::class),
      ]
    );
  }

  private function getApi($subscriberActions = null) {
    if (!$subscriberActions) {
      $subscriberActions = $this->getSubscribers();
    }
    return new API(
      $this->diContainer->get(CustomFields::class),
      $this->diContainer->get(Segments::class),
      $subscriberActions,
      $this->diContainer->get(Tags::class),
      $this->diContainer->get(Changelog::class)
    );
  }

  private function getSegment($name = 'Default', $type = SegmentEntity::TYPE_DEFAULT) {
    $segment = $this->segmentRepository->createOrUpdate($name);
    $segment->setType($type);
    $this->segmentRepository->flush();
    return $segment;
  }

  public function testItDoesNotSubscribeMissingSubscriberToLists() {
    try {
      $this->getApi()->subscribeToLists(false, [1, 2, 3]);
      $this->fail('Subscriber does not exist exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('A subscriber is required.');
    }
  }

  public function testItDoesNotSubscribeSubscriberToMissingLists() {
    $subscriber = $this->subscriberFactory->create();
    // multiple lists error message
    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [1, 2, 3]);
      $this->fail('Missing segments exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('These lists do not exist.');
    }
    // single list error message
    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [1]);
      $this->fail('Missing segments exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This list does not exist.');
    }
  }

  public function testItDoesNotSubscribeSubscriberToWPUsersList() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment('WordPress', SegmentEntity::TYPE_WP_USERS);

    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId()]);
      $this->fail('WP Users segment exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Can't subscribe to a WordPress Users list with ID '{$segment->getId()}'.");
    }
  }

  public function testItDoesNotSubscribeSubscriberToWooCommerceCustomersList() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment('WooCommerce', SegmentEntity::TYPE_WC_USERS);

    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId()]);
      $this->fail('WooCommerce Customers segment exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Can't subscribe to a WooCommerce Customers list with ID '{$segment->getId()}'.");
    }
  }

  public function testItDoesNotSubscribeSubscriberToListsWhenOneOrMoreListsAreMissing() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();
    $missingId = $segment->getId() + 1000;
    $otherMissingId = $segment->getId() + 2000;

    // multiple lists error message
    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId(), $missingId, $otherMissingId]);
      $this->fail('Missing segments with IDs exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Lists with IDs '$missingId, $otherMissingId' do not exist.");
    }
    // single list error message
    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId(), $missingId]);
      $this->fail('Missing segments with IDs exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("List with ID '$missingId' does not exist.");
    }
  }

  public function testItSubscribesSubscriberToMultipleLists() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();

    // test if segments are specified
    try {
      $this->getApi()->subscribeToLists($subscriber->getId(), []);
      $this->fail('Segments are required exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('At least one segment ID is required.');
    }

    $result = $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId()]);
    verify($result['id'])->equals($subscriber->getId());
    verify($result['subscriptions'][0]['segment_id'])->equals($segment->getId());
  }

  public function testItSendsConfirmationEmailToASubscriberWhenBeingAddedToList() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();
    $segment = $this->getSegment();
    $segments = [$segment->getId()];

    $sent = false;
    $subscribers = $this->makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_sendConfirmationEmail' => function () use (&$sent) {
          $sent = true;
        },
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ]
    );

    $API = $this->getApi($subscribers);

    $API->subscribeToLists($subscriber->getEmail(), $segments, ['send_confirmation_email' => false, 'skip_subscriber_notification' => true]);
    verify($sent)->equals(false);
    // should send
    $API->subscribeToLists($subscriber->getEmail(), $segments, ['skip_subscriber_notification' => true]);
    verify($sent)->equals(true);
  }

  public function testItDoesNotSendConfirmationEmailToAlreadySubscribedSubscriberWhenBeingAddedToList() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $subscriberWithExplicitConfirmation = (new SubscriberFactory())
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $segment = $this->getSegment('Already Subscribed Default');
    $segmentWithExplicitConfirmation = $this->getSegment('Already Subscribed Explicit');

    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_sendConfirmationEmail' => Expected::never(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );
    $API = $this->getApi($subscribers);

    $result = $API->subscribeToLists($subscriber->getId(), [$segment->getId()], [
      'schedule_welcome_email' => false,
      'skip_subscriber_notification' => true,
    ]);
    verify($result['id'])->equals($subscriber->getId());
    verify($result['subscriptions'][0]['segment_id'])->equals($segment->getId());

    $result = $API->subscribeToLists($subscriberWithExplicitConfirmation->getId(), [$segmentWithExplicitConfirmation->getId()], [
      'send_confirmation_email' => true,
      'schedule_welcome_email' => false,
      'skip_subscriber_notification' => true,
    ]);
    verify($result['id'])->equals($subscriberWithExplicitConfirmation->getId());
    verify($result['subscriptions'][0]['segment_id'])->equals($segmentWithExplicitConfirmation->getId());
  }

  public function testItSendsNotificationEmailWhenBeingAddedToList() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $segment = $this->getSegment();
    $segments = [$segment->getId()];

    $subscriberActions = Stub::copy($this->getSubscribers(), [
      '$newSubscriberNotificationMailer' => $this->make(NewSubscriberNotificationMailer::class, ['send' => Expected::never()]),
    ]);
    $API = $this->getApi($subscriberActions);

    $API->subscribeToLists($subscriber->getEmail(), $segments, ['send_confirmation_email' => false, 'skip_subscriber_notification' => true]);

    // should send
    $subscribers = Stub::copy($this->getSubscribers(), [
      'newSubscriberNotificationMailer' => $this->make(NewSubscriberNotificationMailer::class, ['send' => Expected::once()]),
    ]);
    $API = $this->getApi($subscribers);

    $API->subscribeToLists($subscriber->getEmail(), $segments, ['send_confirmation_email' => false, 'skip_subscriber_notification' => false]);
  }

  public function testItSubscribesSubscriberWithEmailIdentifier() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();

    $result = $this->getApi()->subscribeToList($subscriber->getEmail(), $segment->getId());
    verify($result['id'])->equals($subscriber->getId());
    verify($result['subscriptions'])->notEmpty();
    verify($result['subscriptions'][0]['segment_id'])->equals($segment->getId());
  }

  public function testItSubscribesSubscriberAndRestoreTrashedSubscribers() {
    $subscriber = $this->subscriberFactory
      ->withDeletedAt(new Carbon())
      ->create();
    $segment = $this->getSegment();

    $result = $this->getApi()->subscribeToList($subscriber->getEmail(), $segment->getId());
    verify($result['id'])->equals($subscriber->getId());
    verify($result['deleted_at'])->null();
  }

  public function testItSchedulesWelcomeNotificationByDefaultAfterSubscriberSubscriberToLists() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $segment = $this->getSegment();

    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_scheduleWelcomeNotification' => Expected::once(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );
    $API = $this->getApi($subscribers);

    $API->subscribeToLists($subscriber->getId(), [$segment->getId()], ['skip_subscriber_notification' => true]);
  }

  public function testItDoesNotScheduleWelcomeNotificationAfterSubscribingSubscriberToListsWhenDisabledByOption() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $segment = $this->getSegment();
    $options = ['schedule_welcome_email' => false, 'skip_subscriber_notification' => true];

    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_scheduleWelcomeNotification' => Expected::never(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );
    $API = $this->getApi($subscribers);


    $API->subscribeToLists($subscriber->getId(), [$segment->getId()], $options);
  }

  public function testUnsubscribeRaisesExceptionWhenSubscriberIdIsNotPassed() {
    try {
      $this->getApi()->unsubscribe(false);
      $this->fail('Subscriber does not exist exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('A subscriber is required.');
    }
  }

  public function testUnsubscribeRaisesExceptionWhenSubscriberDoesNotExist() {
    try {
      $this->getApi()->unsubscribe('asdf');
      $this->fail('Subscriber does not exist exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This subscriber does not exist.');
    }
  }

  public function testUnsubscribeRaisesExceptionIfSubscriberAlreadyUnsubscribed() {
    $subscriber = $this->subscriberFactory
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();

    try {
      $this->getApi()->unsubscribe($subscriber->getId());
      $this->fail('Subscriber already unsubscribed exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This subscriber is already unsubscribed.');
    }
  }

  public function testUnsubscribesSubscriberFromAllListsAndChangesItsStatus() {
    $subscriber = $this->subscriberFactory->create();
    $segment1 = $this->getSegment('Segment 1');
    $segment2 = $this->getSegment('Segment 2');
    $this->getApi()->subscribeToLists($subscriber->getId(), [$segment1->getId(), $segment2->getId()]);
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());

    $result = $this->getApi()->unsubscribe($subscriber->getId());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriber->getStatus());

    foreach ($subscriber->getSubscriberSegments() as $subscriberSegment) {
      $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriberSegment->getStatus());
    }

    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['status']);
    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['subscriptions'][0]['status']);
    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['subscriptions'][1]['status']);
  }

  public function testUnsubscribesSubscriberFromAllListsAndChangesItsStatusUsingEmailInsteadOfId() {
    $subscriber = $this->subscriberFactory->create();
    $segment1 = $this->getSegment('Segment 1');
    $segment2 = $this->getSegment('Segment 2');
    $this->getApi()->subscribeToLists($subscriber->getId(), [$segment1->getId(), $segment2->getId()]);
    $this->assertSame(SubscriberEntity::STATUS_SUBSCRIBED, $subscriber->getStatus());

    $result = $this->getApi()->unsubscribe($subscriber->getEmail());
    $this->assertSame(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriber->getStatus());

    foreach ($subscriber->getSubscriberSegments() as $subscriberSegment) {
      $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $subscriberSegment->getStatus());
    }

    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['status']);
    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['subscriptions'][0]['status']);
    $this->assertEquals(SubscriberEntity::STATUS_UNSUBSCRIBED, $result['subscriptions'][1]['status']);
  }

  public function testItDoesNotUnsubscribeWhenSubscriberIdNotPassedFromLists() {
    try {
      $this->getApi()->unsubscribeFromLists(false, [1, 2, 3]);
      $this->fail('Subscriber does not exist exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('A subscriber is required.');
    }
  }

  public function testItDoesNotUnsubscribeMissingSubscriberFromLists() {
    try {
      $this->getApi()->unsubscribeFromLists('asdf', [1, 2, 3]);
      $this->fail('Subscriber does not exist exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This subscriber does not exist.');
    }
  }

  public function testItDoesNotUnsubscribeSubscriberFromMissingLists() {
    $subscriber = $this->subscriberFactory->create();
    // multiple lists error message
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [1, 2, 3]);
      $this->fail('Missing segments exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('These lists do not exist.');
    }
    // single list error message
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [1]);
      $this->fail('Missing segments exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This list does not exist.');
    }
  }

  public function testItDoesNotUnsubscribeSubscriberFromListsWhenOneOrMoreListsAreMissing() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();
    $missingId = $segment->getId() + 1000;
    $otherMissingId = $segment->getId() + 2000;
    // multiple lists error message
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [$segment->getId(), $missingId, $otherMissingId]);
      $this->fail('Missing segments with IDs exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Lists with IDs '$missingId, $otherMissingId' do not exist.");
    }
    // single list error message
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [$segment->getId(), $missingId]);
      $this->fail('Missing segments with IDs exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("List with ID '$missingId' does not exist.");
    }
  }

  public function testItDoesNotUnsubscribeSubscriberFromWPUsersList() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment('WordPress', SegmentEntity::TYPE_WP_USERS);
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [$segment->getId()]);
      $this->fail('WP Users segment exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Can't unsubscribe from a WordPress Users list with ID '{$segment->getId()}'.");
    }
  }

  public function testItDoesNotUnsubscribeSubscriberFromWooCommerceCustomersList() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment('Default', SegmentEntity::TYPE_WC_USERS);

    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), [$segment->getId()]);
      $this->fail('WooCommerce Customers segment exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals("Can't unsubscribe from a WooCommerce Customers list with ID '{$segment->getId()}'.");
    }
  }

  public function testItUnsubscribesSubscriberFromMultipleLists() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();

    // test if segments are specified
    try {
      $this->getApi()->unsubscribeFromLists($subscriber->getId(), []);
      $this->fail('Segments are required exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('At least one segment ID is required.');
    }

    $result = $this->getApi()->subscribeToLists($subscriber->getId(), [$segment->getId()]);
    verify($result['subscriptions'][0]['status'])->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    $result = $this->getApi()->unsubscribeFromLists($subscriber->getId(), [$segment->getId()]);
    verify($result['subscriptions'][0]['status'])->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItChecksEmptyParamsInCorrectOrder() {
    // test if segments are specified
    try {
      $this->getApi()->unsubscribeFromLists(null, []);
      $this->fail('Segments are required exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('At least one segment ID is required.');
    }

    // test if segments are specified
    try {
      $this->getApi()->unsubscribeFromLists(null, [1]);
      $this->fail('Subscriber is required exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('A subscriber is required.');
    }
  }

  public function testItRequiresEmailAddressToAddSubscriber() {
    try {
      $this->getApi()->addSubscriber([]);
      $this->fail('Subscriber email address required exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('Subscriber email address is required.');
    }
  }

  public function testItOnlyAcceptsWhitelistedProperties() {
    $subscriber = [
      'email' => 'test-ignore-status@example.com',
      'first_name' => '',
      'last_name' => '',
      'status' => 'bounced',
    ];

    $result = $this->getApi()->addSubscriber($subscriber);
    verify($result['status'])->equals('unconfirmed');
  }

  public function testItDoesNotAddExistingSubscriber() {
    $subscriber = $this->subscriberFactory->create();
    try {
      $this->getApi()->addSubscriber(['email' => $subscriber->getEmail()]);
      $this->fail('Subscriber exists exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('This subscriber already exists.');
    }
  }

  public function testItThrowsExceptionWhenSubscriberCannotBeAdded() {
    $subscriber = [
      'email' => 'test', // invalid email
    ];
    try {
      $this->getApi()->addSubscriber($subscriber);
      $this->fail('Failed to add subscriber exception should have been thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->stringContainsString('Failed to add subscriber:');
      // error message (converted to lowercase) returned by the model
      verify($e->getMessage())->stringContainsString('value is not a valid email address.');
    }
  }

  public function testItAddsSubscriber() {
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'test custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
    ]);

    $subscriber = [
      'email' => 'test@example.com',
      'cf_' . $customField->getId() => 'test',
    ];

    $expectedRemoteAddr = '127.0.0.1';
    $_SERVER['REMOTE_ADDR'] = $expectedRemoteAddr;
    $result = $this->getApi()->addSubscriber($subscriber);
    verify($result['id'])->greaterThan(0);
    verify($result['email'])->equals($subscriber['email']);
    verify($result['cf_' . $customField->getId()])->equals('test');
    verify($result['source'])->equals('api');
    verify($result['subscribed_ip'])->equals($expectedRemoteAddr);
    verify(strlen($result['unsubscribe_token']))->equals(15);
  }

  public function testItAllowsToOverrideSubscriberIPAddress() {
    $subscriber = [
      'email' => 'test-ip-2@example.com',
      'subscribed_ip' => '1.2.3.4',
    ];

    $result = $this->getApi()->addSubscriber($subscriber);
    verify($result['subscribed_ip'])->equals($subscriber['subscribed_ip']);
  }

  public function testItChecksForMandatoryCustomFields() {
    $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $subscriber = [
      'email' => 'test@example.com',
    ];

    $this->expectException(APIException::class);
    $this->expectExceptionCode(APIException::CUSTOM_FIELD_VALUE_REQUIRED);
    $this->expectExceptionMessage('Missing value for custom field "custom field');
    $this->getApi()->addSubscriber($subscriber);
  }

  public function testItSkipsUnsentMandatoryCustomFieldsWhenAddingSubscriber() {
    $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $result = $this->getApi()->addSubscriber(
      ['email' => 'test@example.com'],
      [],
      ['skip_unsent_required_custom_fields' => true]
    );
    verify($result['email'])->equals('test@example.com');
  }

  public function testItChecksSentEmptyMandatoryCustomFieldsWhenSkippingUnsentOnAdd() {
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $this->expectException(APIException::class);
    $this->expectExceptionCode(APIException::CUSTOM_FIELD_VALUE_REQUIRED);
    $this->expectExceptionMessage('Missing value for custom field "custom field');
    $this->getApi()->addSubscriber(
      ['email' => 'test@example.com', 'cf_' . $customField->getId() => ''],
      [],
      ['skip_unsent_required_custom_fields' => true]
    );
  }

  public function testItAcceptsNullMandatoryCustomFieldsOnAdd() {
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $result = $this->getApi()->addSubscriber(
      ['email' => 'test@example.com', 'cf_' . $customField->getId() => null]
    );
    verify($result['email'])->equals('test@example.com');
  }

  public function testItAcceptsNullMandatoryCustomFieldsWhenSkippingUnsentOnAdd() {
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $result = $this->getApi()->addSubscriber(
      ['email' => 'test@example.com', 'cf_' . $customField->getId() => null],
      [],
      ['skip_unsent_required_custom_fields' => true]
    );
    verify($result['email'])->equals('test@example.com');
  }

  public function testItSubscribesToSegmentsWhenAddingSubscriber() {
    $segment = $this->getSegment();
    $subscriber = [
      'email' => 'test@example.com',
    ];

    $result = $this->getApi()->addSubscriber($subscriber, [$segment->getId()]);
    verify($result['id'])->greaterThan(0);
    verify($result['email'])->equals($subscriber['email']);
    verify($result['subscriptions'][0]['segment_id'])->equals($segment->getId());
  }

  public function testItSchedulesWelcomeNotificationByDefaultAfterAddingSubscriber() {
    $segment = $this->getSegment();
    $settings = SettingsController::getInstance();
    $settings->set('signup_confirmation.enabled', false);

    $subscriberActions = Stub::make(
      Subscribers::class,
      [
        '_scheduleWelcomeNotification' => Expected::once(),
        'newSubscriberNotificationMailer' => Stub::makeEmpty(NewSubscriberNotificationMailer::class, ['send' => true]),
        'confirmationEmailMailer' => Stub::makeEmpty(ConfirmationEmailMailer::class),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscriberSaveController' => $this->diContainer->get(SubscriberSaveController::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => $settings,
        'requiredCustomFieldsValidator' => Stub::makeEmpty(RequiredCustomFieldValidator::class, ['validate' => true]),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );

    $API = Stub::make(
      API::class,
      [
        'subscribers' => $subscriberActions,
      ],
      $this
    );

    $subscriber = [
      'email' => 'test@example.com',
    ];
    $segments = [$segment->getId()];
    $API->addSubscriber($subscriber, $segments);
  }

  public function testItThrowsIfWelcomeEmailFails() {
    $settings = SettingsController::getInstance();
    $settings->set('signup_confirmation.enabled', false);
    $segment = $this->getSegment();

    $subscribers = Stub::copy($this->getSubscribers(), [
      'welcomeScheduler' => $this->make('MailPoet\Newsletter\Scheduler\WelcomeScheduler', [
        'scheduleSubscriberWelcomeNotification' => function () {
          throw new \Exception();
        },
      ]),
    ]);
    $API = $this->getApi($subscribers);

    $subscriber = [
      'email' => 'test@example.com',
    ];
    $segments = [$segment->getId()];
    $this->expectException('\Exception');
    $API->addSubscriber($subscriber, $segments, ['schedule_welcome_email' => true, 'send_confirmation_email' => false]);
  }

  public function testItDoesNotScheduleWelcomeNotificationAfterAddingSubscriberIfStatusIsNotSubscribed() {
    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_scheduleWelcomeNotification' => Expected::never(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );
    $API = Stub::makeEmptyExcept(
      API::class,
      'addSubscriber',
      [
        'subscribers' => $subscribers,
        'requiredCustomFieldValidator' => Stub::makeEmpty(RequiredCustomFieldValidator::class, ['validate' => true]),
      ],
      $this
    );
    $subscriber = [
      'email' => 'test@example.com',
    ];
    $segments = [1];
    $API->addSubscriber($subscriber, $segments);
  }

  public function testItDoesNotScheduleWelcomeNotificationAfterAddingSubscriberWhenDisabledByOption() {
    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_scheduleWelcomeNotification' => Expected::never(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
        'confirmationEmailResolver' => $this->diContainer->get(ConfirmationEmailResolver::class),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
      ],
      $this
    );
    $API = Stub::makeEmptyExcept(
      API::class,
      'addSubscriber',
      [
        'subscribers' => $subscribers,
        'requiredCustomFieldValidator' => Stub::makeEmpty(RequiredCustomFieldValidator::class, ['validate' => true]),
      ],
      $this
    );
    $subscriber = [
      'email' => 'test@example.com',
      'status' => SubscriberEntity::STATUS_SUBSCRIBED,
    ];
    $segments = [1];
    $options = ['schedule_welcome_email' => false];
    $API->addSubscriber($subscriber, $segments, $options);
  }

  public function testByDefaultItSendsConfirmationEmailAfterAddingSubscriber() {
    $subscriberActions = Stub::make(
      Subscribers::class,
      [
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscriberSaveController' => $this->diContainer->get(SubscriberSaveController::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => $this->diContainer->get(SettingsController::class),
        'requiredCustomFieldsValidator' => Stub::makeEmpty(RequiredCustomFieldValidator::class, ['validate' => true]),
        'apiSourcePluginResolver' => new ApiSourcePluginResolver(new WPFunctions()),
        'subscribeToLists' => Expected::once(function ($subscriberId, $segmentsIds, $options) {
          verify($options)->arrayHasKey('send_confirmation_email');
          verify($options['send_confirmation_email'])->equals(1);
          return [];
        }),
      ],
      $this
    );
    $API = $this->makeEmptyExcept(
      API::class,
      'addSubscriber',
      [
        'subscribers' => $subscriberActions,
      ]
    );
    $subscriber = [
      'email' => 'test@example.com',
    ];
    $segments = [1];
    $API->addSubscriber($subscriber, $segments);
  }

  public function testItThrowsWhenConfirmationEmailFailsToSend() {
    $confirmationMailer = $this->createMock(ConfirmationEmailMailer::class);
    $confirmationMailer->expects($this->once())
      ->method('sendConfirmationEmailOnce')
      ->willThrowException(new \Exception('Something went wrong with your subscription. Please contact the website owner.'));

    $subscribers = Stub::copy($this->getSubscribers(), [
      'confirmationEmailMailer' => $confirmationMailer,
    ]);
    $API = $this->getApi($subscribers);

    $segment = $this->getSegment();

    $subscriber = [
      'email' => 'test@example.com',
    ];
    $this->expectException('\Exception');
    $this->expectExceptionMessage('Subscriber added to lists, but confirmation email failed to send: something went wrong with your subscription. please contact the website owner.');
    $API->addSubscriber($subscriber, [$segment->getId()], ['send_confirmation_email' => true]);
  }

  public function testItDoesNotSendConfirmationEmailAfterAddingSubscriberWhenOptionIsSet() {
    $subscribers = Stub::makeEmptyExcept(
      Subscribers::class,
      'subscribeToLists',
      [
        '_sendConfirmationEmail' => Expected::never(),
        'segmentsRepository' => $this->diContainer->get(SegmentsRepository::class),
        'subscribersRepository' => $this->diContainer->get(SubscribersRepository::class),
        'subscribersSegmentRepository' => $this->diContainer->get(SubscriberSegmentRepository::class),
        'subscribersResponseBuilder' => $this->diContainer->get(SubscribersResponseBuilder::class),
        'settings' => SettingsController::getInstance(),
      ],
      $this
    );
    $API = Stub::makeEmptyExcept(
      API::class,
      'addSubscriber',
      [
        'subscribers' => $subscribers,
        'requiredCustomFieldValidator' => Stub::makeEmpty(RequiredCustomFieldValidator::class, ['validate' => true]),
      ],
      $this
    );

    $subscriber = [
      'email' => 'test@example.com',
    ];
    $segments = [1];
    $options = ['send_confirmation_email' => false];
    $API->addSubscriber($subscriber, $segments, $options);
  }

  public function testUpdateSubscriber() {
    $subscriber = $this->subscriberFactory->create();
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'test custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
    ]);
    $scfe = new SubscriberCustomFieldEntity($subscriber, $customField, 'value');
    $subscriber->getSubscriberCustomFields()->add($scfe);
    $this->entityManager->persist($scfe);
    $this->entityManager->flush();

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'email' => 'newemail@example.com',
      'cf_' . $customField->getId() => 'new value',
      'first_name' => 'New Name',
    ]);

    $this->assertEquals('newemail@example.com', $result['email']);
    $this->assertEquals('New Name', $result['first_name']);
    $this->assertEquals('new value', $result['cf_' . $customField->getId()]);
  }

  public function testUpdateSubscriberWordPressUser() {
    $subscriber = $this->subscriberFactory->create();
    $subscriber->setWpUserId(4);
    $this->entityManager->flush();

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'email' => 'newemail@example.com',
      'first_name' => 'New Name',
    ]);

    $this->assertEquals($subscriber->getEmail(), $result['email']);
    $this->assertEquals($subscriber->getFirstName(), $result['first_name']);
  }

  public function testUpdateSubscriberFailsForNonExisting() {
    $this->expectException(APIException::class);
    $this->expectExceptionMessage('This subscriber does not exist.');

    $this->getApi()->updateSubscriber('non existing', [
      'email' => 'newemail@example.com',
      'first_name' => 'New Name',
    ]);
  }

  public function testUpdateSubscriberChecksForMandatoryCustomFields() {
    $subscriber = $this->subscriberFactory->create();
    $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $this->expectException(APIException::class);
    $this->expectExceptionCode(APIException::CUSTOM_FIELD_VALUE_REQUIRED);
    $this->expectExceptionMessage('Missing value for custom field "custom field');
    $this->getApi()->updateSubscriber($subscriber->getId(), ['first_name' => 'New Name']);
  }

  public function testUpdateSubscriberSkipsUnsentMandatoryCustomFields() {
    $subscriber = $this->subscriberFactory->create();
    $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $result = $this->getApi()->updateSubscriber(
      $subscriber->getId(),
      ['first_name' => 'New Name'],
      ['skip_unsent_required_custom_fields' => true]
    );
    verify($result['first_name'])->equals('New Name');
  }

  public function testUpdateSubscriberChecksSentEmptyMandatoryCustomFieldsWhenSkippingUnsent() {
    $subscriber = $this->subscriberFactory->create();
    $customField = $this->customFieldRepository->createOrUpdate([
      'name' => 'custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1'],
    ]);

    $this->expectException(APIException::class);
    $this->expectExceptionCode(APIException::CUSTOM_FIELD_VALUE_REQUIRED);
    $this->expectExceptionMessage('Missing value for custom field "custom field');
    $this->getApi()->updateSubscriber(
      $subscriber->getId(),
      ['cf_' . $customField->getId() => ''],
      ['skip_unsent_required_custom_fields' => true]
    );
  }

  public function testItGetsSubscriber() {
    $subscriber = $this->subscriberFactory->create();
    $segment = $this->getSegment();
    $this->getApi()->subscribeToList($subscriber->getId(), $segment->getId());

    $result = $this->getApi()->getSubscriber($subscriber->getEmail());
    verify($result['email'])->equals($subscriber->getEmail());
    verify($result['subscriptions'][0]['segment_id'])->equals($segment->getId());
  }

  public function testGetSubscriberThrowsWhenSubscriberDoesntExist() {
    $this->expectException(APIException::class);
    $this->expectExceptionMessage('This subscriber does not exist.');
    $this->getApi()->getSubscriber('some_fake_email');
  }

  public function testItGetsSubscribersWithLimitAndOffset(): void {
    $subscriber1 = $this->subscriberFactory->withEmail('subscriber1@test.com')->create();
    $subscriber2 = $this->subscriberFactory->withEmail('subscriber2@test.com')->create();

    $subscribers = $this->getApi()->getSubscribers([], 1, 0);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber1->getEmail(), $subscribers[0]['email']);

    $subscribers = $this->getApi()->getSubscribers([], 1, 1);
    $this->assertEquals($subscriber2->getEmail(), $subscribers[0]['email']);
  }

  public function testItFiltersSubscribersByMinimalUpdatedAt(): void {
    $subscriber1 = $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withUpdatedAt(new Carbon('2022-10-10 14:00:00'))
      ->create();
    $subscriber2 = $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withUpdatedAt(new Carbon('2022-10-10 16:00:00'))
      ->create();

    $minUpdatedAt = new Carbon('2022-10-10 15:00:00');
    // test timestamp support
    $subscribers = $this->getApi()->getSubscribers(['minUpdatedAt' => $minUpdatedAt->getTimestamp()]);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber2->getEmail(), $subscribers[0]['email']);
    // test DateTime support
    $subscribers = $this->getApi()->getSubscribers(['minUpdatedAt' => $minUpdatedAt]);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber2->getEmail(), $subscribers[0]['email']);
  }

  public function testItFiltersSubscribersByStatus(): void {
    $subscriber1 = $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();
    $subscriber2 = $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();
    $subscriber3 = $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();

    $subscribers = $this->getApi()->getSubscribers(['status' => SubscriberEntity::STATUS_SUBSCRIBED]);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber3->getEmail(), $subscribers[0]['email']);
  }

  public function testItFiltersSubscribersByListId(): void {
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $subscriber1 = $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withSegments([$segment1])
      ->create();
    $subscriber2 = $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withSegments([$segment1, $segment2])
      ->create();
    $subscriber3 = $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withSegments([$segment2])
      ->create();
    $subscriber4 = $this->subscriberFactory
      ->withEmail('subscriber4@test.com')
      ->withSegments([])
      ->create();

    $subscribers = $this->getApi()->getSubscribers(['listId' => $segment2->getId()]);
    $this->assertCount(2, $subscribers);
    $this->assertEquals($subscriber2->getEmail(), $subscribers[0]['email']);
    $this->assertEquals($subscriber3->getEmail(), $subscribers[1]['email']);
  }

  public function testItFiltersSubscribersByListIdAndMinUpdatedAt(): void {
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $subscriber1 = $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withSegments([$segment1])
      ->withUpdatedAt(new Carbon('2022-10-10 13:00:00'))
      ->create();
    $subscriber2 = $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withSegments([$segment1, $segment2])
      ->withUpdatedAt(new Carbon('2022-10-10 13:00:00'))
      ->create();
    $subscriber3 = $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withSegments([$segment2])
      ->withUpdatedAt(new Carbon('2022-10-11 13:00:00'))
      ->create();
    $subscriber4 = $this->subscriberFactory
      ->withEmail('subscriber4@test.com')
      ->withUpdatedAt(new Carbon('2022-10-10 13:00:00'))
      ->withSegments([])
      ->create();

    $subscribers = $this->getApi()->getSubscribers([
      'listId' => $segment2->getId(),
      'minUpdatedAt' => new Carbon('2022-10-11 12:00:00'),
    ]);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber3->getEmail(), $subscribers[0]['email']);
  }

  public function testItFiltersSubscribersByListIdAndStatus(): void {
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $subscriber1 = $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withSegments([$segment1])
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();
    $subscriber2 = $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withSegments([$segment1, $segment2])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $subscriber3 = $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withSegments([$segment2])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $subscriber4 = $this->subscriberFactory
      ->withEmail('subscriber4@test.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([])
      ->create();

    $subscribers = $this->getApi()->getSubscribers([
      'listId' => $segment1->getId(),
      'status' => SubscriberEntity::STATUS_UNSUBSCRIBED,
    ]);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($subscriber1->getEmail(), $subscribers[0]['email']);
  }

  public function testItFiltersSubscribersByListIdStatusAndMinUpdatedAt(): void {
    $segment = (new SegmentFactory())->create();
    $this->subscriberFactory
      ->withEmail('old-subscribed@test.com')
      ->withSegments([$segment])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withUpdatedAt(new Carbon('2022-10-10 13:00:00'))
      ->create();
    $match = $this->subscriberFactory
      ->withEmail('new-subscribed@test.com')
      ->withSegments([$segment])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withUpdatedAt(new Carbon('2022-10-11 13:00:00'))
      ->create();
    $this->subscriberFactory
      ->withEmail('new-unconfirmed@test.com')
      ->withSegments([$segment])
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withUpdatedAt(new Carbon('2022-10-11 13:00:00'))
      ->create();

    $filter = [
      'listId' => $segment->getId(),
      'status' => SubscriberEntity::STATUS_SUBSCRIBED,
      'minUpdatedAt' => new Carbon('2022-10-11 12:00:00'),
    ];
    $subscribers = $this->getApi()->getSubscribers($filter);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($match->getEmail(), $subscribers[0]['email']);
    $this->assertEquals(1, $this->getApi()->getSubscribersCount($filter));
  }

  public function testItIncludesTrashedSubscribersWhenStatusIsOmitted(): void {
    $active = $this->subscriberFactory->withEmail('active@test.com')->create();
    $trashed = $this->subscriberFactory
      ->withEmail('trashed@test.com')
      ->withDeletedAt(new Carbon('2022-10-10 13:00:00'))
      ->create();

    $subscribers = $this->getApi()->getSubscribers([]);
    $emails = array_column($subscribers, 'email');
    sort($emails);
    $this->assertEquals([$active->getEmail(), $trashed->getEmail()], $emails);
    $this->assertEquals(2, $this->getApi()->getSubscribersCount([]));
  }

  public function testItReturnsAllSubscribersForNonexistentListId(): void {
    $this->subscriberFactory->withEmail('one@test.com')->create();
    $this->subscriberFactory->withEmail('two@test.com')->create();

    $filter = ['listId' => 999999];
    $this->assertCount(2, $this->getApi()->getSubscribers($filter));
    $this->assertEquals(2, $this->getApi()->getSubscribersCount($filter));
  }

  public function testItAppliesMinUpdatedAtForDynamicSegmentListId(): void {
    $segment = (new DynamicSegmentFactory())->withEngagementScoreFilter(40, 'higherThan')->create();
    $this->subscriberFactory
      ->withEmail('old@test.com')
      ->withEngagementScore(80)
      ->withUpdatedAt(new Carbon('2022-10-10 13:00:00'))
      ->create();
    $recent = $this->subscriberFactory
      ->withEmail('recent@test.com')
      ->withEngagementScore(90)
      ->withUpdatedAt(new Carbon('2022-10-12 14:00:00'))
      ->create();
    $this->subscriberFactory
      ->withEmail('low@test.com')
      ->withEngagementScore(10)
      ->withUpdatedAt(new Carbon('2022-10-12 13:00:00'))
      ->create();

    $filter = [
      'listId' => $segment->getId(),
      'minUpdatedAt' => new Carbon('2022-10-11 12:00:00'),
    ];
    $subscribers = $this->getApi()->getSubscribers($filter);
    $this->assertCount(1, $subscribers);
    $this->assertEquals($recent->getEmail(), $subscribers[0]['email']);
    $this->assertEquals(1, $this->getApi()->getSubscribersCount($filter));
  }

  public function testItGetsSubscribersCount(): void {
    $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();

    $count = $this->getApi()->getSubscribersCount([]);
    $this->assertEquals(2, $count);
  }

  public function testItGetsSubscribersCountByMinimalUpdatedAt(): void {
    $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withUpdatedAt(new Carbon('2022-10-10 14:00:00'))
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withUpdatedAt(new Carbon('2022-10-10 16:00:00'))
      ->create();

    $minUpdatedAt = new Carbon('2022-10-10 15:00:00');
    // test timestamp support
    $count = $this->getApi()->getSubscribersCount(['minUpdatedAt' => $minUpdatedAt->getTimestamp()]);
    $this->assertEquals(1, $count);
    // test DateTime support
    $count = $this->getApi()->getSubscribersCount(['minUpdatedAt' => $minUpdatedAt]);
    $this->assertEquals(1, $count);
  }

  public function testItGetsSubscribersCountByStatus(): void {
    $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();

    $this->assertEquals(1, $this->getApi()->getSubscribersCount(['status' => SubscriberEntity::STATUS_UNCONFIRMED]));
    $this->assertEquals(0, $this->getApi()->getSubscribersCount(['status' => SubscriberEntity::STATUS_UNSUBSCRIBED]));
    $this->assertEquals(2, $this->getApi()->getSubscribersCount(['status' => SubscriberEntity::STATUS_SUBSCRIBED]));
  }

  public function testItGetsSubscribersCountByListId(): void {
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withSegments([$segment1])
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withSegments([$segment1, $segment2])
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withSegments([])
      ->create();

    $this->assertEquals(2, $this->getApi()->getSubscribersCount(['listId' => $segment1->getId()]));
    $this->assertEquals(1, $this->getApi()->getSubscribersCount(['listId' => $segment2->getId()]));
  }

  public function testItGetsSubscribersCountByListIdAndStatus(): void {
    $segment1 = (new SegmentFactory())->create();
    $segment2 = (new SegmentFactory())->create();
    $this->subscriberFactory
      ->withEmail('subscriber1@test.com')
      ->withSegments([$segment1])
      ->withStatus(SubscriberEntity::STATUS_UNSUBSCRIBED)
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber2@test.com')
      ->withSegments([$segment1, $segment2])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber3@test.com')
      ->withSegments([$segment2])
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->create();
    $this->subscriberFactory
      ->withEmail('subscriber4@test.com')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withSegments([])
      ->create();

    $count = $this->getApi()->getSubscribersCount([
      'listId' => $segment1->getId(),
      'status' => SubscriberEntity::STATUS_UNSUBSCRIBED,
    ]);
    $this->assertEquals(1, $count);
  }

  public function testItTagsSubscriberByTagId(): void {
    $subscriber = $this->subscriberFactory->create();
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('VIP')->create();

    $wp = new \MailPoet\WP\Functions();
    $wp->removeAllActions('mailpoet_subscriber_tag_added');
    $firedTimes = 0;
    $wp->addAction('mailpoet_subscriber_tag_added', function () use (&$firedTimes) {
      $firedTimes++;
    });

    $result = $this->getApi()->tagSubscriber($subscriber->getId(), $tag->getId());

    verify($result['tags'])->arrayCount(1);
    verify($result['tags'][0]['tag_id'])->equals((string)$tag->getId());
    verify($result['tags'][0]['name'])->equals('VIP');
    verify($firedTimes)->equals(1);
    $wp->removeAllActions('mailpoet_subscriber_tag_added');
  }

  public function testItTagsSubscriberByNameAndAutoCreatesTag(): void {
    $subscriber = $this->subscriberFactory->create();

    $result = $this->getApi()->tagSubscriber($subscriber->getId(), 'AutoCreated');

    verify($result['tags'])->arrayCount(1);
    verify($result['tags'][0]['name'])->equals('AutoCreated');
  }

  public function testTagSubscriberIsIdempotent(): void {
    $subscriber = $this->subscriberFactory->create();
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('Dup')->create();

    $this->getApi()->tagSubscriber($subscriber->getId(), $tag->getId());

    $wp = new \MailPoet\WP\Functions();
    $wp->removeAllActions('mailpoet_subscriber_tag_added');
    $firedTimes = 0;
    $wp->addAction('mailpoet_subscriber_tag_added', function () use (&$firedTimes) {
      $firedTimes++;
    });

    $result = $this->getApi()->tagSubscriber($subscriber->getId(), $tag->getId());

    verify($result['tags'])->arrayCount(1);
    verify($firedTimes)->equals(0);
    $wp->removeAllActions('mailpoet_subscriber_tag_added');
  }

  public function testItThrowsWhenTaggingByMissingId(): void {
    $subscriber = $this->subscriberFactory->create();

    try {
      $this->getApi()->tagSubscriber($subscriber->getId(), 999999);
      $this->fail('Tag not exists exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NOT_EXISTS);
    }
  }

  public function testItThrowsWhenTaggingByNameThatSanitizesToEmpty(): void {
    $subscriber = $this->subscriberFactory->create();

    try {
      $this->getApi()->tagSubscriber($subscriber->getId(), '<script>');
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }
  }

  public function testItUntagsSubscriber(): void {
    $subscriber = $this->subscriberFactory->create();
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('ToRemove')->create();
    $this->getApi()->tagSubscriber($subscriber->getId(), $tag->getId());

    $wp = new \MailPoet\WP\Functions();
    $wp->removeAllActions('mailpoet_subscriber_tag_removed');
    $firedTimes = 0;
    $wp->addAction('mailpoet_subscriber_tag_removed', function () use (&$firedTimes) {
      $firedTimes++;
    });

    $result = $this->getApi()->untagSubscriber($subscriber->getId(), $tag->getId());

    verify($result['tags'])->arrayCount(0);
    verify($firedTimes)->equals(1);
    $wp->removeAllActions('mailpoet_subscriber_tag_removed');
  }

  public function testUntagSubscriberIsIdempotent(): void {
    $subscriber = $this->subscriberFactory->create();
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('Never')->create();

    $wp = new \MailPoet\WP\Functions();
    $wp->removeAllActions('mailpoet_subscriber_tag_removed');
    $firedTimes = 0;
    $wp->addAction('mailpoet_subscriber_tag_removed', function () use (&$firedTimes) {
      $firedTimes++;
    });

    $result = $this->getApi()->untagSubscriber($subscriber->getId(), $tag->getId());

    verify($result['tags'])->arrayCount(0);
    verify($firedTimes)->equals(0);
    $wp->removeAllActions('mailpoet_subscriber_tag_removed');
  }

  public function testItRecordsTrackingConsentOnAddSubscriberWithTheApplicationDefaultCopy() {
    $subscriber = [
      'email' => 'consent-default@example.com',
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_DENIED,
    ];
    $this->getApi()->addSubscriber($subscriber);

    $saved = $this->subscribersRepository->findOneBy(['email' => $subscriber['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
    verify($saved->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_API);
    verify($saved->getTrackingConsentCopy())->equals('Allow tracking of email opens and link clicks');
    $this->assertInstanceOf(\DateTimeInterface::class, $saved->getTrackingConsentUpdatedAt());
  }

  public function testItStoresTheCallersOwnCopyWhenSupplied() {
    $subscriber = [
      'email' => 'consent-own-copy@example.com',
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_GRANTED,
      'tracking_consent_copy' => 'Our own checkout consent wording',
    ];
    $this->getApi()->addSubscriber($subscriber);

    $saved = $this->subscribersRepository->findOneBy(['email' => $subscriber['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($saved->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_API);
    verify($saved->getTrackingConsentCopy())->equals('Our own checkout consent wording');
  }

  public function testItIgnoresACallerSuppliedTrackingConsentMethod() {
    // The API is itself the collection point, so the method is never the caller's to choose.
    $subscriber = [
      'email' => 'consent-forged-method@example.com',
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_GRANTED,
      'tracking_consent_method' => SubscriberEntity::TRACKING_CONSENT_METHOD_MANAGE_PAGE,
    ];
    $this->getApi()->addSubscriber($subscriber);

    $saved = $this->subscribersRepository->findOneBy(['email' => $subscriber['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_API);
  }

  public function testItIgnoresAnInvalidTrackingConsentValueOnAdd() {
    $subscriber = [
      'email' => 'consent-invalid@example.com',
      'tracking_consent' => 'not-a-real-state',
      'tracking_consent_copy' => 'Wording that must not be stored on its own',
    ];
    $this->getApi()->addSubscriber($subscriber);

    $saved = $this->subscribersRepository->findOneBy(['email' => $subscriber['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($saved->getTrackingConsentMethod())->null();
    verify($saved->getTrackingConsentCopy())->null();
  }

  public function testItIgnoresNonStringConsentValuesWithoutThrowing() {
    // Casting an object to string throws an \Error, which is not an \Exception and so
    // would escape the callers' catch. The contract is that invalid input is ignored.
    foreach ([['obj', new \stdClass()], ['arr', ['granted']]] as $index => $case) {
      [$label, $value] = $case;
      $email = "consent-nonstring-{$label}@example.com";
      $this->getApi()->addSubscriber([
        'email' => $email,
        'tracking_consent' => $value,
      ]);

      $saved = $this->subscribersRepository->findOneBy(['email' => $email]);
      $this->assertInstanceOf(SubscriberEntity::class, $saved);
      verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
      verify($saved->getTrackingConsentMethod())->null();
    }
  }

  public function testItIgnoresANonStringCopyAndFallsBackToTheDefaultWording() {
    $this->getApi()->addSubscriber([
      'email' => 'consent-nonstring-copy@example.com',
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_GRANTED,
      'tracking_consent_copy' => new \stdClass(),
    ]);

    $saved = $this->subscribersRepository->findOneBy(['email' => 'consent-nonstring-copy@example.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($saved->getTrackingConsentCopy())->equals('Allow tracking of email opens and link clicks');
  }

  public function testItLeavesStoredConsentUntouchedWhenAnUpdateSendsANonStringValue() {
    $subscriber = $this->subscriberFactory->create();
    $subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->entityManager->flush();

    $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tracking_consent' => new \stdClass(),
    ]);

    $this->subscribersRepository->refreshAll();
    $updated = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($updated->getTrackingConsentCopy())->equals('Original wording');
  }

  public function testItDoesNotTouchConsentWhenTheCallSendsNoConsentField() {
    $subscriber = [
      'email' => 'consent-absent@example.com',
      'tracking_consent_copy' => 'Wording with no state alongside it',
    ];
    $this->getApi()->addSubscriber($subscriber);

    $saved = $this->subscribersRepository->findOneBy(['email' => $subscriber['email']]);
    $this->assertInstanceOf(SubscriberEntity::class, $saved);
    verify($saved->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($saved->getTrackingConsentCopy())->null();
  }

  public function testItLetsTheCallerGrantOrDeclineOnUpdateSubscriber() {
    $subscriber = $this->subscriberFactory->create();

    $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_GRANTED,
    ]);
    $this->subscribersRepository->refreshAll();
    $granted = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $granted);
    verify($granted->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($granted->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_API);

    $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tracking_consent' => SubscriberEntity::TRACKING_CONSENT_DENIED,
    ]);
    $this->subscribersRepository->refreshAll();
    $denied = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $denied);
    verify($denied->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
  }

  public function testItLeavesStoredConsentUntouchedWhenAnUpdateSendsAnInvalidValue() {
    $subscriber = $this->subscriberFactory->create();
    $subscriber->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->entityManager->flush();

    $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tracking_consent' => 'not-a-real-state',
    ]);

    $this->subscribersRepository->refreshAll();
    $updated = $this->subscribersRepository->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_FORM);
    verify($updated->getTrackingConsentCopy())->equals('Original wording');
  }

  public function testItThrowsWhenUntaggingByMissingName(): void {
    $subscriber = $this->subscriberFactory->create();

    try {
      $this->getApi()->untagSubscriber($subscriber->getId(), 'DoesNotExist');
      $this->fail('Tag not exists exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NOT_EXISTS);
    }
  }

  public function testAddSubscriberAppliesTags(): void {
    $result = $this->getApi()->addSubscriber([
      'email' => 'with-tags@test.com',
      'tags' => ['T1', ['name' => 'T2']],
    ]);

    $tagNames = array_column($result['tags'], 'name');
    sort($tagNames);
    verify($tagNames)->equals(['T1', 'T2']);
  }

  public function testUpdateSubscriberReplacesTagsWhenKeyPresent(): void {
    $subscriber = $this->subscriberFactory->create();
    $this->getApi()->tagSubscriber($subscriber->getId(), 'Keep');
    $this->getApi()->tagSubscriber($subscriber->getId(), 'Drop');

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tags' => ['Keep', 'NewOne'],
    ]);

    $tagNames = array_column($result['tags'], 'name');
    sort($tagNames);
    verify($tagNames)->equals(['Keep', 'NewOne']);
  }

  public function testUpdateSubscriberLeavesTagsUntouchedWhenKeyAbsent(): void {
    $subscriber = $this->subscriberFactory->create();
    $this->getApi()->tagSubscriber($subscriber->getId(), 'Stay');

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'first_name' => 'Renamed',
    ]);

    $tagNames = array_column($result['tags'], 'name');
    verify($tagNames)->equals(['Stay']);
  }

  public function testAddSubscriberResolvesBareIntegerTagIds(): void {
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('ById')->create();

    $result = $this->getApi()->addSubscriber([
      'email' => 'bare-int-id@test.com',
      'tags' => [$tag->getId()],
    ]);

    $tagNames = array_column($result['tags'], 'name');
    verify($tagNames)->equals(['ById']);
  }

  public function testAddSubscriberResolvesNumericStringTagIds(): void {
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('ByNumericString')->create();

    $result = $this->getApi()->addSubscriber([
      'email' => 'numeric-string-id@test.com',
      'tags' => [(string)$tag->getId()],
    ]);

    $tagNames = array_column($result['tags'], 'name');
    verify($tagNames)->equals(['ByNumericString']);
  }

  public function testAddSubscriberThrowsWhenTagIdDoesNotExist(): void {
    try {
      $this->getApi()->addSubscriber([
        'email' => 'missing-tag-id@test.com',
        'tags' => [999999],
      ]);
      $this->fail('Tag not exists exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NOT_EXISTS);
    }
  }

  public function testAddSubscriberThrowsWhenTagNameIsEmpty(): void {
    try {
      $this->getApi()->addSubscriber([
        'email' => 'empty-tag-name@test.com',
        'tags' => [''],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }

    $subscriber = $this->diContainer->get(SubscribersRepository::class)->findOneBy([
      'email' => 'empty-tag-name@test.com',
    ]);
    verify($subscriber)->null();
  }

  public function testUpdateSubscriberResolvesBareIntegerTagIds(): void {
    $subscriber = $this->subscriberFactory->create();
    $tag = (new \MailPoet\Test\DataFactories\Tag())->withName('UpdateById')->create();

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tags' => [$tag->getId()],
    ]);

    $tagNames = array_column($result['tags'], 'name');
    verify($tagNames)->equals(['UpdateById']);
  }

  public function testUpdateSubscriberThrowsWhenTagNameIsEmptyWithoutSavingChanges(): void {
    $subscriber = $this->subscriberFactory
      ->withFirstName('Original')
      ->create();

    try {
      $this->getApi()->updateSubscriber($subscriber->getId(), [
        'first_name' => 'Renamed',
        'tags' => [''],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }

    $this->entityManager->clear();
    $reloadedSubscriber = $this->diContainer->get(SubscribersRepository::class)->findOneById($subscriber->getId());
    $this->assertInstanceOf(SubscriberEntity::class, $reloadedSubscriber);
    verify($reloadedSubscriber->getFirstName())->equals('Original');
  }

  public function testAddSubscriberSanitizesTagNames(): void {
    $result = $this->getApi()->addSubscriber([
      'email' => 'sanitize-tags@test.com',
      'tags' => ['My <b>Tag</b>', ['name' => 'Other <i>X</i>']],
    ]);

    // both scalar names and array-entry names must be sanitized to match the
    // behaviour of tagSubscriber so the same input produces the same tag
    $tagNames = array_column($result['tags'], 'name');
    sort($tagNames);
    verify($tagNames)->equals(['My Tag', 'Other X']);
  }

  public function testAddSubscriberThrowsOnMalformedTagArrayEntry(): void {
    try {
      $this->getApi()->addSubscriber([
        'email' => 'malformed-tag@test.com',
        'tags' => [['typo' => 'VIP']],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }

    $subscriber = $this->diContainer->get(SubscribersRepository::class)->findOneBy([
      'email' => 'malformed-tag@test.com',
    ]);
    verify($subscriber)->null();
  }

  public function testAddSubscriberThrowsOnNullTagEntry(): void {
    try {
      $this->getApi()->addSubscriber([
        'email' => 'null-tag@test.com',
        'tags' => [null],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }
  }

  public function testAddSubscriberThrowsOnTagArrayWithEmptyName(): void {
    try {
      $this->getApi()->addSubscriber([
        'email' => 'empty-name-array@test.com',
        'tags' => [['name' => '']],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }
  }

  public function testUpdateSubscriberDoesNotClearTagsOnMalformedEntry(): void {
    $subscriber = $this->subscriberFactory->create();
    $this->getApi()->tagSubscriber($subscriber->getId(), 'Stay');

    try {
      $this->getApi()->updateSubscriber($subscriber->getId(), [
        'tags' => [['typo' => 'VIP']],
      ]);
      $this->fail('Tag name required exception should have been thrown.');
    } catch (APIException $e) {
      verify($e->getCode())->equals(APIException::TAG_NAME_REQUIRED);
    }

    // existing tag must be preserved - a malformed entry must not silently
    // clear the subscriber's tags via updateTags' replace-all behaviour
    $reloaded = $this->getApi()->getSubscriber($subscriber->getId());
    verify(array_column($reloaded['tags'], 'name'))->equals(['Stay']);
  }

  public function testUpdateSubscriberClearsTagsWhenEmptyArrayProvided(): void {
    $subscriber = $this->subscriberFactory->create();
    $this->getApi()->tagSubscriber($subscriber->getId(), 'Bye');

    $result = $this->getApi()->updateSubscriber($subscriber->getId(), [
      'tags' => [],
    ]);

    verify($result['tags'])->arrayCount(0);
  }

  public function testItStoresUnknownSourcePluginWhenNoneIsIdentified(): void {
    $result = $this->getApiWithResolvedSourcePlugin(ApiSourcePluginResolver::UNKNOWN)
      ->addSubscriber(['email' => 'unknown-plugin@example.com'], [], ['skip_subscriber_notification' => true]);

    $subscriber = $this->subscribersRepository->findOneById($result['id']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSourcePlugin())->equals('unknown');
  }

  public function testItKeepsKnownSourcePluginWhenUpdateCannotIdentifyOne(): void {
    $result = $this->getApiWithResolvedSourcePlugin('some-form-plugin')
      ->addSubscriber(['email' => 'known-plugin@example.com'], [], ['skip_subscriber_notification' => true]);

    $this->getApiWithResolvedSourcePlugin(ApiSourcePluginResolver::UNKNOWN)
      ->updateSubscriber($result['id'], ['first_name' => 'Jane']);

    $subscriber = $this->subscribersRepository->findOneById($result['id']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getSourcePlugin())->equals('some-form-plugin');
  }

  private function getApiWithResolvedSourcePlugin(string $sourcePlugin): API {
    $subscribers = $this->getServiceWithOverrides(
      Subscribers::class,
      [
        'apiSourcePluginResolver' => Stub::make(ApiSourcePluginResolver::class, ['resolve' => $sourcePlugin]),
      ]
    );
    return $this->getApi($subscribers);
  }
}
