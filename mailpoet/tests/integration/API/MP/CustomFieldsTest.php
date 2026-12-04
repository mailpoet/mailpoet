<?php declare(strict_types = 1);

namespace MailPoet\Test\API\MP;

use MailPoet\API\MP\v1\API;
use MailPoet\API\MP\v1\APIException;
use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\Entities\CustomFieldEntity;

class CustomFieldsTest extends \MailPoetTest {
  /** @var API */
  private $api;

  /** @var  CustomFieldsRepository */
  private $customFieldRepository;

  public function _before(): void {
    parent::_before();
    $this->customFieldRepository = $this->diContainer->get(CustomFieldsRepository::class);
    $this->api = $this->diContainer->get(API::class);
  }

  public function testItReturnsDefaultSubscriberFields() {
    $response = $this->api->getSubscriberFields();

    verify($response)->arrayContains([
      'id' => 'email',
      'name' => __('Email', 'mailpoet'),
      'type' => 'text',
      'params' => [
        'required' => '1',
      ],
    ]);
    verify($response)->arrayContains([
      'id' => 'first_name',
      'name' => __('First name', 'mailpoet'),
      'type' => 'text',
      'params' => [
        'required' => '',
      ],
    ]);
    verify($response)->arrayContains([
      'id' => 'last_name',
      'name' => __('Last name', 'mailpoet'),
      'type' => 'text',
      'params' => [
        'required' => '',
      ],
    ]);
  }

  public function testItReturnsCustomFields() {
    $customField1 = $this->customFieldRepository->createOrUpdate([
      'name' => 'text custom field',
      'type' => CustomFieldEntity::TYPE_TEXT,
      'params' => ['required' => '1', 'date_type' => 'year_month_day'],
    ]);
    $customField2 = $this->customFieldRepository->createOrUpdate([
      'name' => 'checkbox custom field',
      'type' => CustomFieldEntity::TYPE_CHECKBOX,
      'params' => ['required' => ''],
    ]);
    $response = $this->api->getSubscriberFields();
    verify($response)->arrayContains([
      'id' => 'cf_' . $customField1->getId(),
      'name' => 'text custom field',
      'type' => 'text',
      'params' => [
        'required' => '1',
        'date_type' => 'year_month_day',
        'label' => 'text custom field',
      ],
    ]);
    verify($response)->arrayContains([
      'id' => 'cf_' . $customField2->getId(),
      'name' => 'checkbox custom field',
      'type' => 'checkbox',
      'params' => [
        'required' => '',
        'label' => 'checkbox custom field',
      ],
    ]);
  }

  public function testItCreateNewCustomField() {
    $response = $this->api->addSubscriberField([
      'name' => 'text custom field',
      'type' => 'text',
      'params' => [
        'required' => '1',
        'label' => 'text custom field',
        'date_type' => 'year_month_day',
      ],
    ]);
    verify($response)->isArray();
    verify($response)->arrayHasKey('id');
    verify($response)->arrayHasKey('name');
    verify($response)->arrayHasKey('type');
    verify($response)->arrayHasKey('params');
    verify($response['params'])->isArray();
  }

  public function testItSanitizesCheckboxValueButKeepsAllowedHtml(): void {
    $response = $this->api->addSubscriberField([
      'name' => 'Consent',
      'type' => 'checkbox',
      'params' => [
        'values' => [['value' => 'I agree to the <a href="https://example.com/terms">terms</a><img src=x onerror="alert(1)">']],
      ],
    ]);

    verify($response['params']['values'][0]['value'])->same('I agree to the <a href="https://example.com/terms">terms</a><img src="x">');
  }

  public function testItKeepsTextFieldLabelAsSent(): void {
    $response = $this->api->addSubscriberField([
      'name' => 'Company',
      'type' => 'text',
      'params' => ['label' => 'A & B'],
    ]);

    verify($response['params']['label'])->same('A & B');
  }

  public function testItFailsToCreateNewCustomField() {
    $this->expectException(APIException::class);
    $this->api->addSubscriberField([
      'type' => 'text',
      'params' => [
        'required' => '1',
        'label' => 'text custom field',
        'date_type' => 'year_month_day',
      ],
    ]);
  }
}
