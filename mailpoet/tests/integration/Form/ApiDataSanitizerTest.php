<?php declare(strict_types = 1);

namespace MailPoet\Form;

use MailPoet\Test\DataFactories\CustomField as CustomFieldFactory;

class ApiDataSanitizerTest extends \MailPoetTest {
  private const LABEL_WITH_HANDLER = '<strong>Agree</strong><img src=x onerror="alert(1)">';

  /** @var ApiDataSanitizer */
  private $sanitizer;

  private $body = [
    [
      'type' => 'paragraph',
      'id' => 'paragraph"><invalid',
      'params' => [
        'content' => '<script>alert(1);</script>Paragraph',
        'align' => 'left',
        'font_size' => '',
      ],
    ],
    [
      'type' => 'column',
      'body' => [
        [
          'type' => 'heading',
          'id' => 'heading"><invalid',
          'params' => [
            'content' => '<script>alert(2);</script>Heading',
            'align' => 'right',
            'font_size' => '',
          ],
        ],
        [
          'type' => 'checkbox',
          'params' => [
            'label' => 'Label',
            'values' => [
              ['value' => '<script>alert(3);</script>Checkbox'],
            ],
          ],
        ],
      ],
    ],
  ];

  public function _before() {
    parent::_before();
    $this->sanitizer = $this->diContainer->get(ApiDataSanitizer::class);
  }

  public function testItSanitizesBody() {
    $result = $this->sanitizer->sanitizeBody($this->body);
    $paragraph = $result[0];
    $nestedHeading = $result[1]['body'][0];
    $nestedCheckbox = $result[1]['body'][1];
    $this->assertScriptRemoved('alert(1);', 'Paragraph', $paragraph['params']['content']);
    verify($paragraph['params']['align'])->equals('left');
    verify($paragraph['id'])->equals('paragraphinvalid');
    $this->assertScriptRemoved('alert(2);', 'Heading', $nestedHeading['params']['content']);
    verify($nestedHeading['params']['align'])->equals('right');
    verify($nestedHeading['id'])->equals('headinginvalid');
    $this->assertScriptRemoved('alert(3);', 'Checkbox', $nestedCheckbox['params']['values'][0]['value']);
    verify($nestedCheckbox['params']['label'])->equals('Label');
  }

  /**
   * @dataProvider customFieldIdSuffixes
   */
  public function testItSanitizesCustomFieldBlockAsTheFieldType(string $idSuffix): void {
    $customField = (new CustomFieldFactory())->withType('checkbox')->create();
    $block = [
      'type' => 'unknown',
      'id' => $customField->getId() . $idSuffix,
      'params' => ['values' => [['value' => self::LABEL_WITH_HANDLER]]],
    ];

    $result = $this->sanitizer->sanitizeBody([$block])[0];

    verify($result['type'])->same('checkbox');
    verify($result['params']['values'][0]['value'])->same('<strong>Agree</strong><img src="x">');
  }

  public static function customFieldIdSuffixes(): array {
    return [
      'numeric id' => [''],
      'id followed by letters' => ['abc'],
    ];
  }

  public function testItKeepsBlockTypeWhenNoCustomFieldHasTheId(): void {
    $block = [
      'type' => 'unknown',
      'id' => '999999',
      'params' => ['values' => [['value' => self::LABEL_WITH_HANDLER]]],
    ];

    $result = $this->sanitizer->sanitizeBody([$block])[0];

    verify($result['type'])->same('unknown');
    verify($result['params']['values'][0]['value'])->same(self::LABEL_WITH_HANDLER);
  }

  /**
   * WordPress 7.2 drops the text inside a removed script element; older versions keep it as text.
   */
  private function assertScriptRemoved(string $scriptText, string $expectedText, string $sanitized): void {
    $this->assertContains($sanitized, [$expectedText, $scriptText . $expectedText]);
  }
}
