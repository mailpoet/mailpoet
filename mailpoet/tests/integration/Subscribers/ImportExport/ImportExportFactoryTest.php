<?php declare(strict_types = 1);

namespace MailPoet\Test\Subscribers\ImportExport;

use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Subscribers\ImportExport\ImportExportFactory;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Test\DataFactories\CustomField as CustomFieldFactory;
use MailPoet\Test\DataFactories\Segment as SegmentFactory;
use MailPoet\Test\DataFactories\StoredObject;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;
use MailPoetVendor\Carbon\Carbon;

class ImportExportFactoryTest extends \MailPoetTest {
  /** @var ImportExportFactory */
  public $exportFactory;
  /** @var ImportExportFactory */
  public $importFactory;

  /** @var SubscribersRepository */
  private $subscribersRepository;

  public function _before() {
    parent::_before();

    $segmentFactory = new SegmentFactory();
    $subscriberFactory = new SubscriberFactory();
    $customFieldFactory = new CustomFieldFactory();

    $segment1 = $segmentFactory->withName('Unconfirmed Segment')->create();
    $segment2 = $segmentFactory->withName('Confirmed Segment')->create();
    $segment3 = $segmentFactory->withName('WordPress Users')->withType(SegmentEntity::TYPE_WP_USERS)->create();
    $segment4 = $segmentFactory->withName('WooCommerce Customers')->withType(SegmentEntity::TYPE_WC_USERS)->create();

    $subscriberFactory
      ->withFirstName('John')
      ->withLastName('Mailer')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->withEmail('john@mailpoet.com')
      ->withSegments([$segment1])
      ->create();

    $subscriberFactory
      ->withFirstName('Mike')
      ->withLastName('Smith')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withEmail('mike@mailpoet.com')
      ->withSegments([$segment2])
      ->create();

    $subscriberFactory
      ->withFirstName('John')
      ->withLastName('Doe')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withEmail('john@doe.com')
      ->withSegments([$segment3])
      ->create();

    $subscriberFactory
      ->withFirstName('Jane')
      ->withLastName('Doe')
      ->withStatus(SubscriberEntity::STATUS_SUBSCRIBED)
      ->withEmail('jane@doe.com')
      ->withSegments([$segment4])
      ->create();

    $customFieldFactory
      ->withName('Birthday')
      ->withType(CustomFieldEntity::TYPE_DATE)
      ->create();

    $this->importFactory = new ImportExportFactory('import');
    $this->exportFactory = new ImportExportFactory('export');
    $this->subscribersRepository = $this->diContainer->get(SubscribersRepository::class);

    $this->cleanup();
  }

  public function testItCanGetSegmentsWithSubscriberCount() {
    $segments = $this->importFactory->getSegments();
    verify(count($segments))->equals(2);
    verify($segments[0]['name'])->equals('Confirmed Segment');
    verify($segments[0]['count'])->equals(1);
    verify($segments[1]['name'])->equals('Unconfirmed Segment');
    verify($segments[1]['count'])->equals(0);
  }

  public function testItCanGetPublicSegmentsForImport() {
    $segments = $this->importFactory->getSegments();
    verify($segments[0]['count'])->equals(1);
    verify($segments[1]['count'])->equals(0);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'mike@mailpoet.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    verify($subscriber->getDeletedAt())->null();

    $this->subscribersRepository->bulkTrash([$subscriber->getId()]);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'mike@mailpoet.com', 'deletedAt' => null]);
    verify($subscriber)->null();

    $this->clearSubscribersCountCache();
    $segments = $this->importFactory->getSegments();
    verify($segments[0]['count'])->equals(0);
    verify($segments[1]['count'])->equals(0);
  }

  public function testItCanGetPublicSegmentsForExport() {
    $segments = $this->exportFactory->getSegments();
    verify(count($segments))->equals(4);

    $subscriber = $this->subscribersRepository->findOneBy(['email' => 'john@mailpoet.com']);
    $this->assertInstanceOf(SubscriberEntity::class, $subscriber);
    $subscriber->setDeletedAt(new Carbon());
    $this->subscribersRepository->persist($subscriber);
    $this->subscribersRepository->flush();

    $this->clearSubscribersCountCache();
    $segments = $this->exportFactory->getSegments();
    verify(count($segments))->equals(3);
  }

  public function testItCanGetSegmentsForExport() {
    $segments = $this->exportFactory->getSegments();
    verify(count($segments))->equals(4);

    verify($segments[0]['name'])->equals('Confirmed Segment');
    verify($segments[0]['count'])->equals(1);
    verify($segments[1]['name'])->equals('Unconfirmed Segment');
    verify($segments[1]['count'])->equals(1);
    verify($segments[2]['name'])->equals('WooCommerce Customers');
    verify($segments[2]['count'])->equals(1);
    verify($segments[3]['name'])->equals('WordPress Users');
    verify($segments[3]['count'])->equals(1);
  }

  public function testItCanGetSubscriberFields() {
    $subsriberFields = $this->importFactory->getSubscriberFields();
    $fields = [
      'email',
      'first_name',
      'last_name',
      'tracking_consent',
      'tracking_consent_method',
      'tracking_consent_copy',
    ];
    foreach ($fields as $field) {
      verify(in_array($field, array_keys($subsriberFields)))->true();
    }
    // tracking_consent_updated_at is export-only: it is always stamped by the plugin, never imported
    verify(in_array('tracking_consent_updated_at', array_keys($subsriberFields)))->false();
    // source is export-only: import always stamps it as imported
    verify(in_array('source', array_keys($subsriberFields)))->false();
    // export fields contain extra data
    $this->importFactory->action = 'export';
    $subsriberFields = $this->importFactory->getSubscriberFields();
    $exportFields = [
      'email',
      'first_name',
      'last_name',
      'list_status',
      'global_status',
      'subscribed_ip',
      'last_subscribed_at',
      'tracking_consent',
      'tracking_consent_updated_at',
      'tracking_consent_method',
      'tracking_consent_copy',
      'source',
    ];
    foreach ($exportFields as $field) {
      verify(in_array($field, array_keys($subsriberFields)))->true();
    }
  }

  public function testItCanFormatSubscriberFields() {
    $formattedSubscriberFields =
      $this->importFactory->formatSubscriberFields(
        $this->importFactory->getSubscriberFields()
      );
    $fields = [
      'id',
      'name',
      'type',
      'custom',
    ];
    foreach ($fields as $field) {
      verify(in_array($field, array_keys($formattedSubscriberFields[0])))
        ->true();
    }
    verify($formattedSubscriberFields[0]['custom'])->false();
    $this->importFactory->action = 'export';
    $formattedSubscriberFields = $this->importFactory->formatSubscriberFields(
      $this->importFactory->getSubscriberFields()
    );
    $dateFields = ['last_subscribed_at', 'tracking_consent_updated_at'];
    $foundDateFields = [];
    foreach ($formattedSubscriberFields as $field) {
      if (in_array($field['id'], $dateFields, true)) {
        verify($field['type'])->equals('date');
        $foundDateFields[] = $field['id'];
      }
    }
    sort($foundDateFields);
    sort($dateFields);
    verify($foundDateFields)->equals($dateFields);
  }

  public function testItCanGetSubscriberCustomFields() {
    $subscriberCustomFields =
      $this->importFactory
        ->getSubscriberCustomFields();
    verify($subscriberCustomFields[0]['type'])
      ->equals('date');
  }

  public function testItCanFormatSubscriberCustomFields() {
    $formattedSubscriberCustomFields =
      $this->importFactory->formatSubscriberCustomFields(
        $this->importFactory->getSubscriberCustomFields()
      );
    $fields = [
      'id',
      'name',
      'type',
      'custom',
    ];
    foreach ($fields as $field) {
      verify(in_array($field, array_keys($formattedSubscriberCustomFields[0])))
        ->true();
    }
    verify($formattedSubscriberCustomFields[0]['custom'])->true();
  }

  public function testItFormatsCustomFieldParamsAsPlainData() {
    StoredObject::$restoredCount = 0;

    $formatted = $this->importFactory->formatSubscriberCustomFields([
      [
        'id' => 1,
        'name' => 'Stored',
        'type' => CustomFieldEntity::TYPE_TEXT,
        'params' => serialize(['label' => 'Kept', 'item' => new StoredObject()]),
      ],
    ]);

    verify($formatted[0]['params']['label'])->same('Kept');
    verify(StoredObject::$restoredCount)->same(0);
  }

  public function testItCanFormatFieldsForSelect2Import() {
    $importExportFactory = clone($this->importFactory);
    $select2FieldsWithoutCustomFields = [
      [
        'name' => 'Actions',
        'text' => 'Actions',
        'children' => [
          [
            'id' => 'ignore',
            'name' => 'Ignore field...',
            'text' => 'Ignore field...',
          ],
          [
            'id' => 'create',
            'name' => 'Create new field...',
            'text' => 'Create new field...',
          ],
        ],
      ],
      [
        'name' => 'System fields',
        'text' => 'System fields',
        'children' => $importExportFactory->formatSubscriberFields(
          $importExportFactory->getSubscriberFields()
        ),
      ],
    ];
    $select2FieldsWithCustomFields = array_merge(
      $select2FieldsWithoutCustomFields,
      [
        [
          'name' => 'User fields',
          'text' => 'User fields',
          'children' => $importExportFactory->formatSubscriberCustomFields(
            $importExportFactory->getSubscriberCustomFields()
          ),
        ],
      ]
    );
    $formattedFieldsForSelect2 = $importExportFactory->formatFieldsForSelect2(
      $importExportFactory->getSubscriberFields(),
      $importExportFactory->getSubscriberCustomFields()
    );
    verify($formattedFieldsForSelect2)->equals($select2FieldsWithCustomFields);
    $formattedFieldsForSelect2 = $importExportFactory->formatFieldsForSelect2(
      $importExportFactory->getSubscriberFields(),
      []
    );
    verify($formattedFieldsForSelect2)->equals($select2FieldsWithoutCustomFields);
  }

  public function testItCanFormatFieldsForSelect2Export() {
    $importExportFactory = clone($this->exportFactory);
    $select2FieldsWithoutCustomFields = [
      [
        'name' => 'Actions',
        'text' => 'Actions',
        'children' => [
          [
            'id' => 'select',
            'name' => 'Select all...',
            'text' => 'Select all...',
          ],
          [
            'id' => 'deselect',
            'name' => 'Deselect all...',
            'text' => 'Deselect all...',
          ],
        ],
      ],
      [
        'name' => 'System fields',
        'text' => 'System fields',
        'children' => $importExportFactory->formatSubscriberFields(
          $importExportFactory->getSubscriberFields()
        ),
      ],
    ];
    $select2FieldsWithCustomFields = array_merge(
      $select2FieldsWithoutCustomFields,
      [
        [
          'name' => 'User fields',
          'text' => 'User fields',
          'children' => $importExportFactory->formatSubscriberCustomFields(
            $importExportFactory->getSubscriberCustomFields()
          ),
        ],
      ]
    );
    $formattedFieldsForSelect2 = $importExportFactory->formatFieldsForSelect2(
      $importExportFactory->getSubscriberFields(),
      $importExportFactory->getSubscriberCustomFields()
    );
    verify($formattedFieldsForSelect2)->equals($select2FieldsWithCustomFields);
    $formattedFieldsForSelect2 = $importExportFactory->formatFieldsForSelect2(
      $importExportFactory->getSubscriberFields(),
      []
    );
    verify($formattedFieldsForSelect2)->equals($select2FieldsWithoutCustomFields);
  }

  public function testItCanBootStrapImport() {
    $import = clone($this->importFactory);
    $importMenu = $import->bootstrap();
    verify(count((array)json_decode($importMenu['segments'], true)))
      ->equals(2);
    // email, first_name, last_name, subscribed_ip, created_at, confirmed_ip, confirmed_at,
    // tracking_consent, tracking_consent_method, tracking_consent_copy + 1 custom field
    verify(count((array)json_decode($importMenu['subscriberFields'], true)))
      ->equals(11);
    // action, system fields, user fields
    verify(count((array)json_decode($importMenu['subscriberFieldsSelect2'], true)))
      ->equals(3);
    verify($importMenu['maxPostSize'])->equals(ini_get('post_max_size'));
    verify($importMenu['maxPostSizeBytes'])->equals(
      (int)ini_get('post_max_size') * 1048576
    );
  }

  public function testItCanBootStrapExport() {
    $export = clone($this->importFactory);
    $exportMenu = $export->bootstrap();
    verify(count((array)json_decode($exportMenu['segments'], true)))
      ->equals(2);
    // action, system fields, user fields
    verify(count((array)json_decode($exportMenu['subscriberFieldsSelect2'], true)))
      ->equals(3);
  }

  private function cleanup() {
    $this->clearSubscribersCountCache();
  }
}
