<?php declare(strict_types = 1);

namespace MailPoet\Subscribers\ImportExport\Import;

use Codeception\Stub;
use MailPoet\Config\SubscriberChangesNotifier;
use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Entities\SubscriberSegmentEntity;
use MailPoet\Entities\SubscriberTagEntity;
use MailPoet\Entities\TagEntity;
use MailPoet\Newsletter\Options\NewsletterOptionsRepository;
use MailPoet\Segments\DynamicSegments\FilterHandler;
use MailPoet\Segments\SegmentsRepository;
use MailPoet\Segments\WP;
use MailPoet\Services\Validator;
use MailPoet\Subscribers\ImportExport\ImportExportRepository;
use MailPoet\Subscribers\SubscriberCustomFieldRepository;
use MailPoet\Subscribers\SubscriberSegmentRepository;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscribers\SubscriberTagRepository;
use MailPoet\Tags\TagRepository;
use MailPoet\Test\DataFactories\Tag;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\Carbon;

class ImportTest extends \MailPoetTest {
  /** @var array */
  public $subscribersCustomFields;
  /** @var array */
  public $subscribersData;
  /** @var Import */
  public $import;
  /** @var array */
  public $subscribersFields;
  /** @var array */
  public $testData;
  /** @var SegmentEntity */
  public $segment1;
  /** @var SegmentEntity */
  public $segment2;
  /** @var TagEntity */
  private $tag1;

  /** @var WP */
  private $wpSegment;

  /** @var CustomFieldsRepository */
  private $customFieldsRepository;

  /** @var ImportExportRepository */
  private $importExportRepository;

  /** @var NewsletterOptionsRepository */
  private $newsletterOptionsRepository;

  /** @var SegmentsRepository */
  private $segmentsRepository;

  /** @var SubscriberCustomFieldRepository */
  private $subscriberCustomFieldRepository;

  /** @var SubscribersRepository */
  private $subscriberRepository;

  /** @var SubscriberSegmentRepository */
  private $subscriberSegmentRepository;

  /** @var TagRepository */
  private $tagRepository;

  /** @var SubscriberTagRepository */
  private $subscribersTagRepository;

  /** @var Validator */
  private $validator;

  public function _before(): void {
    $this->wpSegment = $this->diContainer->get(WP::class);
    $this->customFieldsRepository = $this->diContainer->get(CustomFieldsRepository::class);
    $this->importExportRepository = $this->diContainer->get(ImportExportRepository::class);
    $this->newsletterOptionsRepository = $this->diContainer->get(NewsletterOptionsRepository::class);
    $this->segmentsRepository = $this->diContainer->get(SegmentsRepository::class);
    $this->subscriberCustomFieldRepository = $this->diContainer->get(SubscriberCustomFieldRepository::class);
    $this->subscriberRepository = $this->diContainer->get(SubscribersRepository::class);
    $this->subscriberSegmentRepository = $this->diContainer->get(SubscriberSegmentRepository::class);
    $this->tagRepository = $this->diContainer->get(TagRepository::class);
    $this->validator = $this->diContainer->get(Validator::class);
    $this->subscribersTagRepository = $this->diContainer->get(SubscriberTagRepository::class);
    $customField = $this->customFieldsRepository->createOrUpdate([
      'name' => 'country',
      'type' => CustomFieldEntity::TYPE_TEXT,
    ]);
    $this->assertInstanceOf(CustomFieldEntity::class, $customField);
    $this->subscribersCustomFields = [$customField->getId()];
    $this->segment1 = $this->segmentsRepository->createOrUpdate('Segment 1');
    $this->segment2 = $this->segmentsRepository->createOrUpdate('Segment 2');
    $this->tag1 = (new Tag())->withName('Tag 1')->create();
    $this->testData = [
      'subscribers' => [
        [
          'Adam',
          'Smith',
          'Adam@smith.com', // capitalized to test normalization
          'France',
          '2014-05-31 18:42:35',
          '192.168.1.2',
          '2014-01-06 11:42:35',
          '192.168.2.2',
        ],
        [
          'Mary',
          'Jane',
          'mary@jane.com',
          'Brazil',
          '2014-05-31 18:42:35',
          '2001:0db8:0000:0000:0000:ff00:0042:8329',
          '2014-01-06 11:42:35',
          '2001:0db8:0000:0000:ff00:ff00:0042:8329',
        ],
      ],
      'columns' => [
        'first_name' => ['index' => 0],
        'last_name' => ['index' => 1],
        'email' => ['index' => 2],
        $customField->getId() => ['index' => 3],
        'created_at' => ['index' => 4],
        'subscribed_ip' => ['index' => 5],
        'confirmed_at' => ['index' => 6],
        'confirmed_ip' => ['index' => 7],
      ],
      'segments' => [
        $this->segment1->getId(),
      ],
      'tags' => [],
      'timestamp' => time(),
      'newSubscribersStatus' => SubscriberEntity::STATUS_SUBSCRIBED,
      'existingSubscribersStatus' => Import::STATUS_DONT_UPDATE,
      'updateSubscribers' => true,
    ];
    $this->subscribersFields = [
      'first_name',
      'last_name',
      'email',
      'created_at',
      'subscribed_ip',
      'confirmed_at',
      'confirmed_ip',
    ];
    $this->import = $this->createImportInstance($this->testData);
    $this->subscribersData = $this->import->transformSubscribersData(
      $this->testData['subscribers'],
      $this->testData['columns']
    );
  }

  public function testItConstructs(): void {
    verify(is_array($this->import->subscribersData))->true();
    verify($this->import->segmentsIds)->equals($this->testData['segments']);
    verify(is_array($this->import->subscribersFields))->true();
    verify(is_array($this->import->subscribersCustomFields))->true();
    verify($this->import->subscribersCount)->equals(2);
    verify($this->import->createdAt)->notEmpty();
    verify($this->import->updatedAt)->notEmpty();
  }

  public function testItChecksForRequiredDataFields(): void {
    $data = $this->testData;
    // exception should be thrown when one or more fields do not exist
    unset($data['timestamp']);
    try {
      $this->import->validateImportData($data);
      self::fail('Missing or invalid data exception not thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('Missing or invalid import data.');
    }
    // exception should not be thrown when all fields exist
    $this->import->validateImportData($this->testData);
  }

  public function testItValidatesColumnNames(): void {
    $data = $this->testData;
    $data['columns']['test) values ((ExtractValue(1,CONCAT(0x5c, (SELECT version())))))%23'] = true;
    try {
      $this->import->validateImportData($data);
      self::fail('Missing or invalid data exception not thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('Missing or invalid import data.');
    }
  }

  public function testItValidatesSubscribersEmail(): void {
    // invalid email is removed from data object
    $data['email'] = [
      'àdam@smîth.com',
      'jane@doe.com',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['email'])->arrayCount(1);
    verify($result['email'][0])->equals('jane@doe.com');

    // valid email passes validation
    $data['email'] = [
      'adam@smith.com',
      'jane@doe.com',
    ];
    $result = $this->import->validateSubscribersData($data);
    verify($result)->equals($data);
  }

  public function testItValidatesSubscribersConfirmedAt(): void {
    // required email column
    $data['email'] = [
      'adam@smith.com',
      'jane@doe.com',
    ];
    // invalid confirmed_at is removed from data object
    $data['confirmed_at'] = [
      '2014-35-31 18:42:35',
      '2019-05-31 18:42:35',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_at'])->arrayCount(1);
    verify($result['confirmed_at'][0])->equals('2019-05-31 18:42:35');

    // normalize confirmed_at
    $data['confirmed_at'] = [
      '2020-09-17T11:11:11Z',
      '2015-10-13T16:19:20-04:00',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_at'])->equals([
      '2020-09-17 11:11:11',
      '2015-10-13 16:19:20',
    ]);
  }

  public function testItValidatesSubscribersConfirmedIP(): void {
    // required email column
    $data['email'] = [
      'adam@smith.com',
      'jane@doe.com',
    ];
    // invalid confirmed_ip is empty in data object
    $data['confirmed_ip'] = [
      '2019-05-31 18:42:35',
      '192.68.69.32',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_ip'])->arrayCount(2);
    verify($result['confirmed_ip'][0])->empty();
    verify($result['confirmed_ip'][1])->equals('192.68.69.32');

    // invalid IPv4 confirmed_ip is empty in the data object
    $data['confirmed_ip'] = [
      '392.68.69.32',
      '192.68.69.32',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_ip'])->arrayCount(2);
    verify($result['confirmed_ip'][0])->empty();
    verify($result['confirmed_ip'][1])->equals('192.68.69.32');

    // Empty confirmed_ip is empty in the data object
    $data['confirmed_ip'] = [
      '',
      '192.68.69.32',
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_ip'])->arrayCount(2);
    verify($result['confirmed_ip'][0])->empty();
    verify($result['confirmed_ip'][1])->equals('192.68.69.32');

    // normalize confirmed_at
    $data['confirmed_ip'] = [
      '192.68.69.32', // IPv4
      '2001:0db8:85a3:08d3:1319:8a2e:0370:7334', //IPv6
    ];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['confirmed_ip'])->equals($data['confirmed_ip']);
  }

  public function testItClampsTrackingConsent(): void {
    $data['email'] = ['adam@smith.com', 'jane@doe.com', 'blank@example.com', 'spaced@example.com'];
    $data['tracking_consent'] = ['granted', 'not-a-real-value', '', '  denied  '];
    $result = $this->import->validateSubscribersData($data);
    $this->assertIsArray($result);
    verify($result['tracking_consent'][0])->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    // an unreadable value is blanked, so it leaves the stored answer alone
    verify($result['tracking_consent'][1])->equals('');
    // blank stays blank so the import paths can leave the stored value alone
    verify($result['tracking_consent'][2])->equals('');
    verify($result['tracking_consent'][3])->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
  }

  public function testItThrowsErrorWhenNoValidSubscribersAreFoundDuringImport(): void {
    $data = [
      'subscribers' => [
        [
          'Adam',
          'Smith',
          'àdam@smîth.com',
          'France',
        ],
      ],
      'columns' => [
        'first_name' => ['index' => 0],
        'last_name' => ['index' => 1],
        'email' => ['index' => 2],
      ],
      'segments' => [],
      'tags' => [],
      'timestamp' => time(),
      'newSubscribersStatus' => SubscriberEntity::STATUS_SUBSCRIBED,
      'existingSubscribersStatus' => Import::STATUS_DONT_UPDATE,
      'updateSubscribers' => true,
    ];
    $import = $this->createImportInstance($data);
    try {
      $import->process();
      self::fail('No valid subscribers found exception not thrown.');
    } catch (\Exception $e) {
      verify($e->getMessage())->equals('No valid subscribers were found.');
    }
  }

  public function testItTransformsSubscribers(): void {
    $customField = $this->subscribersCustomFields[0];
    verify($this->import->subscribersData['first_name'][0])
      ->equals($this->testData['subscribers'][0][0]);
    verify($this->import->subscribersData['last_name'][0])
      ->equals($this->testData['subscribers'][0][1]);
    verify($this->import->subscribersData['email'][0])
      ->equals($this->testData['subscribers'][0][2]);
    verify($this->import->subscribersData[$customField][0])
      ->equals($this->testData['subscribers'][0][3]);
  }

  public function testItSplitsSubscribers(): void {
    $subscribersData = $this->subscribersData;
    $subscribersDataExisting = [
      [
        'first_name' => 'Johnny',
        'last_name' => 'Walker',
        'email' => 'johnny@WaLker.com',
        'wp_user_id' => 13579,
        'created_at' => '2020-01-01 16:32:48',
        'subscribed_ip' => '127.0.0.1',
        'confirmed_at' => '2020-12-31 16:32:48',
        'confirmed_ip' => '127.1.1.1',
      ], [
        'first_name' => 'Steve',
        'last_name' => 'Sorrow',
        'email' => 'sTeve.sorrow@exaMple.com',
        'created_at' => '2020-01-01 16:32:48',
        'subscribed_ip' => '127.0.0.1',
        'confirmed_at' => '2020-12-31 16:32:48',
        'confirmed_ip' => '127.1.1.1',
      ],
    ];
    foreach ($subscribersDataExisting as $i => $existingSubscriber) {
      $this->createSubscriber(
        $existingSubscriber['first_name'],
        $existingSubscriber['last_name'],
        $existingSubscriber['email'],
        null,
        null,
        $existingSubscriber['wp_user_id'] ?? null,
        Carbon::createFromFormat('Y-m-d H:i:s', $existingSubscriber['created_at']) ?: null,
        $existingSubscriber['subscribed_ip'],
        Carbon::createFromFormat('Y-m-d H:i:s', $existingSubscriber['confirmed_at']) ?: null,
        $existingSubscriber['confirmed_ip']
      );
      $subscribersData['first_name'][] = $existingSubscriber['first_name'];
      $subscribersData['last_name'][] = $existingSubscriber['last_name'];
      $subscribersData['email'][] = strtolower($existingSubscriber['email']); // import emails are always lowercase
      $subscribersData[$this->subscribersCustomFields[0]][] = 'custom_field_' . $i;
      $subscribersData['created_at'][] = $existingSubscriber['created_at'];
      $subscribersData['subscribed_ip'][] = $existingSubscriber['subscribed_ip'];
      $subscribersData['confirmed_at'][] = $existingSubscriber['confirmed_at'];
      $subscribersData['confirmed_ip'][] = $existingSubscriber['confirmed_ip'];
    }
    list($existingSubscribers, $newSubscribers, $wpUsers, ) = $this->import->splitSubscribersData(
      $subscribersData
    );
    $this->assertIsArray($existingSubscribers);
    verify($existingSubscribers['email'][0])->equals($subscribersData['email'][2]);
    verify($existingSubscribers['email'][1])->equals($subscribersData['email'][3]);
    foreach ($newSubscribers as $field => $value) {
      verify($value[0])->equals($subscribersData[$field][0]);
    }
    verify($wpUsers)->equals([$subscribersDataExisting[0]['wp_user_id']]);
  }

  public function testItAddsMissingRequiredFieldsToSubscribersObject(): void {
    $data = [
      'subscribers' => [
        [
          'adam@smith.com',
        ],
        [
          'mary@jane.com',
        ],
      ],
      'columns' => [
        'email' => ['index' => 0],
      ],
      'segments' => [1],
      'tags' => [],
      'timestamp' => time(),
      'newSubscribersStatus' => SubscriberEntity::STATUS_SUBSCRIBED,
      'existingSubscribersStatus' => Import::STATUS_DONT_UPDATE,
      'updateSubscribers' => true,
    ];
    $import = $this->createImportInstance($data);
    $subscribersData = [
      'data' => $import->subscribersData,
      'fields' => $import->subscribersFields,
    ];
    $result = $import->addMissingRequiredFields(
      $subscribersData
    );
    // "created_at", "status", "first_name" and "last_name" fields are added and populated with default values
    verify(in_array('status', $result['fields']))->true();
    verify(count($result['data']['status']))->equals($import->subscribersCount);
    verify($result['data']['status'][0])->equals($import->requiredSubscribersFields['status']);
    verify(in_array('first_name', $result['fields']))->true();
    verify(count($result['data']['first_name']))->equals($import->subscribersCount);
    verify($result['data']['first_name'][0])->equals($import->requiredSubscribersFields['first_name']);
    verify(in_array('last_name', $result['fields']))->true();
    verify(count($result['data']['last_name']))->equals($import->subscribersCount);
    verify($result['data']['last_name'][0])->equals($import->requiredSubscribersFields['last_name']);
    verify(in_array('created_at', $result['fields']))->true();
    verify(count($result['data']['created_at']))->equals($import->subscribersCount);
    verify($result['data']['created_at'][0])->equals($import->createdAt);
  }

  public function testItGetsSubscriberFields(): void {
    $data = [
      'one',
      'two',
      39,
    ];
    $fields = $this->import->getSubscribersFields($data);
    verify($fields)->equals(
      [
        'one',
        'two',
      ]
    );
  }

  public function testItGetsCustomSubscribersFields(): void {
    $data = [
      'one',
      'two',
      39,
    ];
    $fields = $this->import->getCustomSubscribersFields($data);
    verify($fields)->equals([39]);
  }

  public function testItAddsOrUpdatesSubscribers(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData
    );
    $subscribers = $this->subscriberRepository->findAll();
    verify(count($subscribers))->equals(2);
    verify($subscribers[0]->getEmail())
      ->equals($subscribersData['data']['email'][0]);
    $subscribersData['data']['first_name'][1] = 'MaryJane';
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_UPDATE,
      $subscribersData
    );
    $this->entityManager->clear();
    $subscribers = $this->subscriberRepository->findAll();
    verify($subscribers[1]->getFirstName())
      ->equals($subscribersData['data']['first_name'][1]);
  }

  public function testItDeletesTrashedSubscribers(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $subscribersData['data']['deleted_at'] = [
      null,
      date('Y-m-d H:i:s'),
    ];
    $subscribersData['fields'][] = 'deleted_at';
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData
    );
    $dbSubscribers = array_map(function (SubscriberEntity $subscriber): int {
      return (int)$subscriber->getId();
    }, $this->subscriberRepository->findAll());
    verify(count($dbSubscribers))->equals(2);
    $this->import->addSubscribersToSegments(
      $dbSubscribers,
      [$this->segment1->getId(), $this->segment2->getId()]
    );
    $subscribersSegments = $this->subscriberSegmentRepository->findAll();
    verify(count($subscribersSegments))->equals(4);
    $this->import->deleteExistingTrashedSubscribers(
      $subscribersData['data']
    );
    $subscribersSegments = $this->subscriberSegmentRepository->findAll();
    $dbSubscribers = $this->subscriberRepository->findAll();
    verify(count($subscribersSegments))->equals(2);
    verify(count($dbSubscribers))->equals(1);
  }

  public function testItCreatesOrUpdatesCustomFields(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $customField = $this->subscribersCustomFields[0];
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData,
      $this->subscribersFields
    );
    $dbSubscribers = array_map(function (SubscriberEntity $subscriber): array {
      return [
        'id' => $subscriber->getId(),
        'email' => $subscriber->getEmail(),
      ];
    }, $this->subscriberRepository->findAll());
    $this->import->createOrUpdateCustomFields(
      Import::ACTION_CREATE,
      $dbSubscribers,
      $subscribersData,
      $this->subscribersCustomFields
    );
    $subscribersCustomFields = $this->subscriberCustomFieldRepository->findAll();
    verify(count($subscribersCustomFields))->equals(2);
    verify($subscribersCustomFields[0]->getValue())
      ->equals($subscribersData['data'][$customField][0]);
    $subscribersData[$customField][1] = 'Rio';
    $this->import->createOrUpdateCustomFields(
      Import::ACTION_UPDATE,
      $dbSubscribers,
      $subscribersData,
      $this->subscribersCustomFields
    );
    $subscribersCustomFields = $this->subscriberCustomFieldRepository->findAll();
    verify($subscribersCustomFields[1]->getValue())
      ->equals($subscribersData['data'][$customField][1]);
  }

  public function testItAddsSubscribersToSegments(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData,
      $this->subscribersFields
    );
    $dbSubscribers = array_map(function (SubscriberEntity $subscriber): int {
      return (int)$subscriber->getId();
    }, $this->subscriberRepository->findAll());
    $this->import->addSubscribersToSegments(
      $dbSubscribers,
      [$this->segment1->getId(), $this->segment2->getId()]
    );
    // 2 subscribers * 2 segments
    foreach ($dbSubscribers as $dbSubscriber) {
      $subscriberSegment1 = $this->subscriberSegmentRepository->findOneBy([
        'subscriber' => $dbSubscriber,
        'segment' => $this->segment1->getId(),
      ]);
      verify($subscriberSegment1)->instanceOf(SubscriberSegmentEntity::class);
      $subscriberSegment2 = $this->subscriberSegmentRepository->findOneBy([
        'subscriber' => $dbSubscriber,
        'segment' => $this->segment2->getId(),
      ]);
      verify($subscriberSegment2)->instanceOf(SubscriberSegmentEntity::class);
    }
  }

  public function testItAddsTagsToSubscribers(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData,
      $this->subscribersFields
    );
    $dbSubscribers = array_map(function (SubscriberEntity $subscriber): int {
      return (int)$subscriber->getId();
    }, $this->subscriberRepository->findAll());
    // tagging
    $this->import->addTagsToSubscribers(
      $dbSubscribers,
      [$this->tag1->getName(), 'Tag 2'] // one tag is existing and second should be created
    );
    $tag2 = $this->tagRepository->findOneBy(['name' => 'Tag 2']);
    $this->assertInstanceOf(TagEntity::class, $tag2);
    // check added tags
    foreach ($dbSubscribers as $dbSubscriber) {
      $subscriberTag = $this->subscribersTagRepository->findOneBy([
        'subscriber' => $dbSubscriber,
        'tag' => $this->tag1,
      ]);
      verify($subscriberTag)->instanceOf(SubscriberTagEntity::class);
      $subscriberTag = $this->subscribersTagRepository->findOneBy([
        'subscriber' => $dbSubscriber,
        'tag' => $tag2,
      ]);
      verify($subscriberTag)->instanceOf(SubscriberTagEntity::class);
    }
  }

  public function testItDeletesExistingTrashedSubscribers(): void {
    $subscribersData = [
      'data' => $this->subscribersData,
      'fields' => $this->subscribersFields,
    ];
    $subscribersData['fields'][] = 'deleted_at';
    $subscribersData['data']['deleted_at'] = [
      null,
      date('Y-m-d H:i:s'),
    ];
    $this->import->createOrUpdateSubscribers(
      Import::ACTION_CREATE,
      $subscribersData
    );
  }

  public function testItUpdatesSubscribers(): void {
    $result = $this->import->process();
    verify($result['updated'])->equals(0);
    $result = $this->import->process();
    verify($result['updated'])->equals(2);
    $this->import->updateSubscribers = false;
    $result = $this->import->process();
    verify($result['updated'])->equals(0);
  }

  public function testItDoesNotUpdateExistingSubscribersStatusWhenStatusColumnIsNotPresent(): void {
    $subscriber = $this->createSubscriber(
      'Adam',
      'Smith',
      'Adam@Smith.com',
      SubscriberEntity::STATUS_UNSUBSCRIBED
    );
    $this->import->process();

    $updatedSubscriber = $this->subscriberRepository->findOneBy(['email' => $subscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItImportsNewsSubscribersWithAllAdditionalParameters(): void {
    $data = $this->testData;
    $data['columns']['status'] = ['index' => 4];
    $data['subscribers'][0][] = 'unsubscribed';
    $data['subscribers'][1][] = 'unsubscribed';
    $import = $this->createImportInstance($data);
    $result = $import->process();
    /** @var SubscriberEntity[] $newSubscribers */
    $newSubscribers = $this->subscriberRepository->findBy(['email' => [
      $data['subscribers'][0][2],
      $data['subscribers'][1][2],
    ]]);
    verify($newSubscribers)->arrayCount(2);
    verify($newSubscribers[0]->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($newSubscribers[1]->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($newSubscribers[0]->getSource())->equals('imported');
    verify($newSubscribers[1]->getSource())->equals('imported');
    verify(strlen((string)$newSubscribers[0]->getLinkToken()))->equals(SubscriberEntity::LINK_TOKEN_LENGTH);
    verify(strlen((string)$newSubscribers[1]->getLinkToken()))->equals(SubscriberEntity::LINK_TOKEN_LENGTH);
    $lastSubscribed1 = $newSubscribers[0]->getLastSubscribedAt();
    $lastSubscribed2 = $newSubscribers[1]->getLastSubscribedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $lastSubscribed1);
    $this->assertInstanceOf(\DateTimeInterface::class, $lastSubscribed2);
    verify($lastSubscribed1->getTimestamp())->equalsWithDelta($this->testData['timestamp'], 1);
    verify($lastSubscribed2->getTimestamp())->equalsWithDelta($this->testData['timestamp'], 1);
  }

  public function testItStampsTrackingConsentEvidenceOnNewSubscribersWhenTheCellIsNonBlank(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['columns']['tracking_consent_copy'] = ['index' => 9];
    $data['subscribers'][0][] = 'granted';
    $data['subscribers'][0][] = 'Allow tracking of email opens and link clicks';
    // blank cell: this subscriber stays at the column defaults
    $data['subscribers'][1][] = '';
    $data['subscribers'][1][] = '';
    $import = $this->createImportInstance($data);
    $import->process();

    $withConsent = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $withConsent);
    verify($withConsent->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($withConsent->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_IMPORT);
    verify($withConsent->getTrackingConsentCopy())->equals('Allow tracking of email opens and link clicks');
    $this->assertInstanceOf(\DateTimeInterface::class, $withConsent->getTrackingConsentUpdatedAt());

    $blankCell = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $blankCell);
    verify($blankCell->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($blankCell->getTrackingConsentMethod())->null();
    verify($blankCell->getTrackingConsentCopy())->null();
    verify($blankCell->getTrackingConsentUpdatedAt())->null();
  }

  public function testItDropsConsentEvidenceWhenTheCsvHasNoConsentColumn(): void {
    // A CSV mapping only the method or wording column carries no answer, so storing that
    // evidence against the default `unknown` would invent a proof record nobody gave.
    $data = $this->testData;
    $data['columns']['tracking_consent_method'] = ['index' => 8];
    $data['columns']['tracking_consent_copy'] = ['index' => 9];
    $data['subscribers'][0][] = 'legacy_crm';
    $data['subscribers'][0][] = 'Wording with no consent behind it';
    $data['subscribers'][1][] = 'legacy_crm';
    $data['subscribers'][1][] = 'Wording with no consent behind it';

    $import = $this->createImportInstance($data);
    $import->process();

    $subscriber = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($subscriber->getTrackingConsentMethod())->null();
    verify($subscriber->getTrackingConsentCopy())->null();
    verify($subscriber->getTrackingConsentUpdatedAt())->null();
  }

  public function testItImportsTheSuppliedTrackingConsentMethodForNewSubscribers(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['columns']['tracking_consent_method'] = ['index' => 9];
    $data['subscribers'][0][] = 'denied';
    $data['subscribers'][0][] = 'legacy_crm_export';
    $data['subscribers'][1][] = 'granted';
    $data['subscribers'][1][] = '';
    $import = $this->createImportInstance($data);
    $import->process();

    $withMethod = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $withMethod);
    verify($withMethod->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
    verify($withMethod->getTrackingConsentMethod())->equals('legacy_crm_export');

    $withoutMethod = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $withoutMethod);
    verify($withoutMethod->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($withoutMethod->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_IMPORT);
  }

  public function testItDoesNotUpdateExistingSubscribersLastSubscribedAtWhenItIsPresent(): void {
    $data = $this->testData;
    $data['columns']['last_subscribed_at'] = ['index' => 4];
    $data['subscribers'][0][] = '2018-12-12 12:12:00';
    $data['subscribers'][1][] = '2018-12-12 12:12:00';
    $lastSubscribedAt = Carbon::createFromFormat('Y-m-d H:i:s', '2017-12-12 12:12:00');
    $this->assertInstanceOf(Carbon::class, $lastSubscribedAt);
    $import = $this->createImportInstance($data);
    $existingSubscriber = $this->createSubscriber(
      'Adam',
      'Smith',
      'Adam@Smith.com',
      null,
      $lastSubscribedAt
    );
    $import->process();

    $updatedSubscriber = $this->subscriberRepository->findOneBy(['email' => $existingSubscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getLastSubscribedAt())->equals(Carbon::createFromFormat('Y-m-d H:i:s', '2017-12-12 12:12:00'));
  }

  public function testItLeavesTrackingConsentUntouchedWhenTheImportedCellIsBlank(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = ''; // blank: must not overwrite the stored grant below
    $data['subscribers'][1][] = 'denied';

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->subscriberRepository->flush();
    $storedUpdatedAt = $existing->getTrackingConsentUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $storedUpdatedAt);

    $import = $this->createImportInstance($data);
    $import->process();
    $this->entityManager->clear();

    $updated = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_FORM);
    verify($updated->getTrackingConsentCopy())->equals('Original wording');
    $currentUpdatedAt = $updated->getTrackingConsentUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $currentUpdatedAt);
    verify($currentUpdatedAt->getTimestamp())->equals($storedUpdatedAt->getTimestamp());
  }

  public function testItLeavesTrackingConsentUntouchedWhenTheCsvHasNoConsentColumn(): void {
    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_MANAGE_PAGE,
      'Manage page wording'
    );
    $this->subscriberRepository->flush();

    $import = $this->createImportInstance($this->testData);
    $import->process();
    $this->entityManager->clear();

    $updated = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_MANAGE_PAGE);
    verify($updated->getTrackingConsentCopy())->equals('Manage page wording');
  }

  public function testItAppliesTrackingConsentWhenTheImportedCellIsNonBlank(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'denied';
    $data['subscribers'][1][] = '';

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->subscriberRepository->flush();

    $import = $this->createImportInstance($data);
    $import->process();
    $this->entityManager->clear();

    $updated = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_IMPORT);
    // the previous wording belongs to the previous answer, so it is cleared with it
    verify($updated->getTrackingConsentCopy())->null();
    $this->assertInstanceOf(\DateTimeInterface::class, $updated->getTrackingConsentUpdatedAt());
  }

  public function testAMistypedConsentCellLeavesTheStoredAnswerAlone(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'grnated'; // a plausible typo in one cell of a long list
    $data['subscribers'][1][] = '';

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->subscriberRepository->flush();

    $this->createImportInstance($data)->process();
    $this->entityManager->clear();

    $updated = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_FORM);
    verify($updated->getTrackingConsentCopy())->equals('Original wording');
  }

  public function testReimportingAnUnchangedStateKeepsTheOriginalEvidence(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'granted'; // same state the subscriber already holds
    $data['subscribers'][1][] = '';

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->subscriberRepository->flush();
    $storedUpdatedAt = $existing->getTrackingConsentUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $storedUpdatedAt);

    $this->createImportInstance($data)->process();
    $this->entityManager->clear();

    $updated = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $updated);
    verify($updated->getTrackingConsentMethod())->equals(SubscriberEntity::TRACKING_CONSENT_METHOD_FORM);
    verify($updated->getTrackingConsentCopy())->equals('Original wording');
    $currentUpdatedAt = $updated->getTrackingConsentUpdatedAt();
    $this->assertInstanceOf(\DateTimeInterface::class, $currentUpdatedAt);
    verify($currentUpdatedAt->getTimestamp())->equals($storedUpdatedAt->getTimestamp());
  }

  public function testUpdatingConsentByImportAnnouncesTheChange(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'denied';
    $data['subscribers'][1][] = '';

    $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $this->subscriberRepository->flush();

    $fired = $this->captureTrackingConsentChanges(function () use ($data): void {
      $this->createImportInstance($data)->process();
    });

    verify(count($fired))->equals(1);
    verify($fired[0][1])->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($fired[0][2])->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
  }

  public function testImportingAConsentDecisionForANewSubscriberAnnouncesTheChange(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'denied';
    $data['subscribers'][1][] = '';

    $fired = $this->captureTrackingConsentChanges(function () use ($data): void {
      $this->createImportInstance($data)->process();
    });

    verify(count($fired))->equals(1);
    verify($fired[0][1])->equals(SubscriberEntity::TRACKING_CONSENT_UNKNOWN);
    verify($fired[0][2])->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
  }

  public function testAnUnchangedConsentCellAnnouncesNothing(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'granted';
    $data['subscribers'][1][] = '';

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_GRANTED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_FORM,
      'Original wording'
    );
    $this->subscriberRepository->flush();

    $fired = $this->captureTrackingConsentChanges(function () use ($data): void {
      $this->createImportInstance($data)->process();
    });

    verify($fired)->empty();
  }

  public function testARepeatedEmailAnnouncesTheConsentStoredForAnExistingSubscriber(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'granted';
    $data['subscribers'][1][] = '';
    $repeatedRow = $data['subscribers'][0];
    $repeatedRow[8] = 'denied';
    $data['subscribers'][] = $repeatedRow;

    $existing = $this->createSubscriber('Adam', 'Smith', 'Adam@Smith.com');
    $existing->setTrackingConsent(
      SubscriberEntity::TRACKING_CONSENT_DENIED,
      SubscriberEntity::TRACKING_CONSENT_METHOD_MANAGE_PAGE,
      'Original wording'
    );
    $this->subscriberRepository->flush();

    $fired = $this->captureTrackingConsentChanges(function () use ($data): void {
      $this->createImportInstance($data)->process();
    });
    $this->entityManager->clear();

    $stored = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $stored);
    verify($stored->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_GRANTED);
    verify($fired)->equals([
      [$stored->getId(), SubscriberEntity::TRACKING_CONSENT_DENIED, SubscriberEntity::TRACKING_CONSENT_GRANTED],
    ]);
  }

  public function testARepeatedEmailAnnouncesTheConsentStoredForANewSubscriber(): void {
    $data = $this->testData;
    $data['columns']['tracking_consent'] = ['index' => 8];
    $data['subscribers'][0][] = 'denied';
    $data['subscribers'][1][] = '';
    $repeatedRow = $data['subscribers'][0];
    $repeatedRow[8] = 'granted';
    $data['subscribers'][] = $repeatedRow;

    $fired = $this->captureTrackingConsentChanges(function () use ($data): void {
      $this->createImportInstance($data)->process();
    });
    $this->entityManager->clear();

    $stored = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $stored);
    verify($stored->getTrackingConsent())->equals(SubscriberEntity::TRACKING_CONSENT_DENIED);
    verify($fired)->equals([
      [$stored->getId(), SubscriberEntity::TRACKING_CONSENT_UNKNOWN, SubscriberEntity::TRACKING_CONSENT_DENIED],
    ]);
  }

  /**
   * The notifier collects changes during the request and fires them together on
   * shutdown, so the hook is only observable once notify() has run. The
   * container inlines the notifier, hence the hand-built repository here: it is
   * the only way to hold the same instance the import reports to.
   *
   * @return array<int, array{0: int, 1: string, 2: string}>
   */
  private function captureTrackingConsentChanges(callable $work): array {
    $notifier = new SubscriberChangesNotifier(WPFunctions::get());
    $previousRepository = $this->importExportRepository;
    $this->importExportRepository = new ImportExportRepository(
      $this->entityManager,
      $notifier,
      $this->diContainer->get(FilterHandler::class),
      $this->subscriberRepository,
      $this->subscriberCustomFieldRepository
    );

    $fired = [];
    $listener = function ($subscriberId, $oldConsent, $newConsent) use (&$fired): void {
      $fired[] = [$subscriberId, $oldConsent, $newConsent];
    };
    $hook = SubscriberEntity::HOOK_SUBSCRIBER_TRACKING_CONSENT_CHANGED;
    add_action($hook, $listener, 10, 3);
    try {
      $work();
      $notifier->notify();
    } finally {
      remove_action($hook, $listener, 10);
      $this->importExportRepository = $previousRepository;
    }
    return $fired;
  }

  public function testItSynchronizesWpUsers(): void {
    // An account an admin creates doesn't need to confirm its address
    wp_set_current_user(1);
    $this->tester->createWordPressUser('mary@jane.com', 'editor');
    $beforeImport = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $beforeImport);
    $data = $this->testData;
    $import = $this->createImportInstance($data);
    $import->process();

    $imported = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $imported);
    verify($imported->getFirstName())->equals($beforeImport->getFirstName()); // Subscriber name was synchronized from WP
    verify($imported->getFirstName())->notEquals('Mary');
    $this->tester->deleteWordPressUser('mary@jane.com');
  }

  public function testItDoesUpdateStatusExistingSubscriberWhenExistingSubscribersStatusIsSet(): void {
    $data = $this->testData;
    $data['existingSubscribersStatus'] = SubscriberEntity::STATUS_SUBSCRIBED;
    $lastSubscribedAt = Carbon::createFromFormat('Y-m-d H:i:s', '2020-08-08 08:08:00');
    $this->assertInstanceOf(Carbon::class, $lastSubscribedAt);
    $existingSubscriber = $this->createSubscriber(
      'Adam0', // test first_name updating
      'Smith0', // test last_name updating
      'Adam@Smith.com',
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      $lastSubscribedAt
    );
    $import = $this->createImportInstance($data);
    $import->process();

    $this->entityManager->clear();
    $updatedSubscriber = $this->subscriberRepository->findOneBy(['email' => $existingSubscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($updatedSubscriber->getFirstName())->equals('Adam');
    verify($updatedSubscriber->getLastName())->equals('Smith');
  }

  public function testItDoesUpdateStatusExistingSubscriberWhenExistingSubscribersStatusIsSetAndUpdateSubscribersIsDisabled(): void {
    $data = $this->testData;
    $data['updateSubscribers'] = false;
    $data['existingSubscribersStatus'] = SubscriberEntity::STATUS_SUBSCRIBED;
    $lastSubscribedAt = Carbon::createFromFormat('Y-m-d H:i:s', '2020-08-08 08:08:00');
    $this->assertInstanceOf(Carbon::class, $lastSubscribedAt);
    $existingSubscriber = $this->createSubscriber(
      'Adam0', // test first_name updating is disabled
      'Smith0', // test last_name updating is disabled
      'Adam@Smith.com',
      SubscriberEntity::STATUS_UNSUBSCRIBED,
      $lastSubscribedAt
    );
    $import = $this->createImportInstance($data);
    $import->process();

    $this->entityManager->clear();
    $updatedSubscriber = $this->subscriberRepository->findOneBy(['email' => $existingSubscriber->getEmail()]);
    $this->assertInstanceOf(SubscriberEntity::class, $updatedSubscriber);
    verify($updatedSubscriber->getStatus())->equals(SubscriberEntity::STATUS_SUBSCRIBED);
    verify($updatedSubscriber->getFirstName())->equals('Adam0');
    verify($updatedSubscriber->getLastName())->equals('Smith0');
  }

  public function testItDoesStatusNewSubscriberWhenNewSubscribersStatusIsSet(): void {
    $data = $this->testData;
    $data['newSubscribersStatus'] = SubscriberEntity::STATUS_UNSUBSCRIBED;
    $import = $this->createImportInstance($data);
    $import->process();
    $newSubscriber = $this->subscriberRepository->findOneBy(['email' => 'Adam@Smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $newSubscriber);
    verify($newSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
    $newSubscriber = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $newSubscriber);
    verify($newSubscriber->getStatus())->equals(SubscriberEntity::STATUS_UNSUBSCRIBED);
  }

  public function testItRunsImport(): void {
    $result = $this->import->process();
    verify($result['created'])->equals(2);
    $subscriber = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->subscriberRepository->remove($subscriber);
    $this->subscriberRepository->flush();
    $this->import->createdAt = Carbon::now()->millisecond(0);
    $this->import->updatedAt = Carbon::createFromTimestamp(WPFunctions::get()->currentTime('timestamp', true) + 1);
    $this->import->requiredSubscribersFields['created_at'] = $this->import->createdAt;
    $result = $this->import->process();
    verify($result['created'])->equals(1);
    $dbSubscribers = array_map(function (SubscriberEntity $subscriber): int {
      return (int)$subscriber->getId();
    }, $this->subscriberRepository->findAll());
    // subscribers must be added to segments
    foreach ($dbSubscribers as $dbSubscriber) {
      $subscriberSegment = $this->subscriberSegmentRepository->findOneBy([
        'subscriber' => $dbSubscriber,
        'segment' => $this->testData['segments'][0],
      ]);
      verify($subscriberSegment)->instanceOf(SubscriberSegmentEntity::class);
    }
  }

  public function testItImportsNewSubscribersWithBlankDates(): void {
    $data = $this->testData;
    $data['subscribers'][0][4] = '';
    $data['subscribers'][0][6] = '';
    $import = $this->createImportInstance($data);
    $import->process();

    $subscriber = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $this->assertInstanceOf(\DateTimeInterface::class, $subscriber->getCreatedAt());
    verify($subscriber->getCreatedAt()->format('Y-m-d H:i:s'))->same($import->createdAt->format('Y-m-d H:i:s'));
    verify($subscriber->getConfirmedAt())->null();
  }

  public function testItKeepsStoredConfirmationTimeWhenTheImportedCellIsBlank(): void {
    $confirmedAt = Carbon::createFromFormat('Y-m-d H:i:s', '2020-12-31 16:32:48') ?: null;
    $this->createSubscriber('Adam', 'Smith', 'adam@smith.com', null, null, null, null, null, $confirmedAt);
    $this->createSubscriber('Mary', 'Jane', 'mary@jane.com', null, null, null, null, null, $confirmedAt);
    $data = $this->testData;
    $data['subscribers'][0][6] = '';
    $data['subscribers'][1][6] = '2021-01-02 03:04:05';
    $this->createImportInstance($data)->process();

    $this->entityManager->clear();
    $adam = $this->subscriberRepository->findOneBy(['email' => 'adam@smith.com']);
    $mary = $this->subscriberRepository->findOneBy(['email' => 'mary@jane.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $adam);
    $this->assertInstanceOf(SubscriberEntity::class, $mary);
    $this->assertInstanceOf(\DateTimeInterface::class, $adam->getConfirmedAt());
    $this->assertInstanceOf(\DateTimeInterface::class, $mary->getConfirmedAt());
    verify($adam->getConfirmedAt()->format('Y-m-d H:i:s'))->same('2020-12-31 16:32:48');
    verify($mary->getConfirmedAt()->format('Y-m-d H:i:s'))->same('2021-01-02 03:04:05');
  }

  public function testItImportsSubscribersWithCustomFormat(): void {
    WPFunctions::set(Stub::make(new WPFunctions, [
      'getOption' => 'd/m/Y',
    ]));

    $data = $this->testData;

    $data['subscribers'][0][4] = '31/08/2021 10:33'; // valid only with d/m/Y
    $data['subscribers'][0][6] = '03/08/2021';
    $data['subscribers'][0][2] = 'europeandateformat@yopmail.com';

    $data['subscribers'][1][4] = '12/08/2021 11:33';
    $data['subscribers'][1][6] = '04/08/2021';
    $data['subscribers'][1][2] = 'europeandateformat2@yopmail.com';
    $import = $this->createImportInstance($data);
    $import->process();
    /** @var SubscriberEntity[] $newSubscribers */
    $newSubscribers = $this->subscriberRepository->findBy(['email' => [
      $data['subscribers'][0][2],
      $data['subscribers'][1][2],
    ]]);
    verify($newSubscribers)->arrayCount(2);
  }

  public function testItOnlyAppliesCustomFormatToSitesWithCustomFormat(): void {
    WPFunctions::set(Stub::make(new WPFunctions, [
      'getOption' => 'm/d/Y',
    ]));

    $data = $this->testData;

    $data['subscribers'][0][4] = '31/08/2021 10:33'; // valid only with d/m/Y
    $data['subscribers'][0][6] = '03/08/2021';
    $data['subscribers'][0][2] = 'wrongdateformat@yopmail.com';

    $data['subscribers'][1][4] = '12/08/2021 11:33';
    $data['subscribers'][1][6] = '04/08/2021';
    $data['subscribers'][1][2] = 'correctdateformat2@yopmail.com';
    $import = $this->createImportInstance($data);
    $import->process();
    /** @var SubscriberEntity[] $newSubscribers */
    $newSubscribers = $this->subscriberRepository->findBy(['email' => [
      $data['subscribers'][0][2],
      $data['subscribers'][1][2],
    ]]);
    verify($newSubscribers)->arrayCount(1);
    verify($newSubscribers[0]->getEmail())->equals('correctdateformat2@yopmail.com');
  }

  private function createImportInstance(array $data): Import {
    return new Import(
      $this->wpSegment,
      $this->customFieldsRepository,
      $this->importExportRepository,
      $this->newsletterOptionsRepository,
      $this->subscriberRepository,
      $this->tagRepository,
      $this->validator,
      $data
    );
  }

  private function createSubscriber(
    string $firstName,
    string $lastName,
    string $email,
    ?string $status = null,
    ?Carbon $lastSubscribedAt = null,
    ?int $wpUserid = null,
    ?Carbon $createdAt = null,
    ?string $subscribedIp = null,
    ?Carbon $confirmedAt = null,
    ?string $confirmedIp = null
  ): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setFirstName($firstName);
    $subscriber->setLastName($lastName);
    $subscriber->setEmail($email);
    if ($status) {
      $subscriber->setStatus($status);
    }
    if ($lastSubscribedAt) {
      $subscriber->setLastSubscribedAt($lastSubscribedAt);
    }
    if ($createdAt) {
      $subscriber->setCreatedAt($createdAt);
    }
    if ($subscribedIp) {
      $subscriber->setSubscribedIp($subscribedIp);
    }
    if ($confirmedAt) {
      $subscriber->setConfirmedAt($confirmedAt);
    }
    if ($confirmedIp) {
      $subscriber->setConfirmedIp($confirmedIp);
    }
    $subscriber->setWpUserId($wpUserid);
    $this->subscriberRepository->persist($subscriber);
    $this->subscriberRepository->flush();
    return $subscriber;
  }
}
