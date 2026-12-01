<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Form;

use MailPoet\CustomFields\CustomFieldsRepository;
use MailPoet\WP\Functions as WPFunctions;

class ApiDataSanitizer {
  /** @var FormHtmlSanitizer */
  private $htmlSanitizer;

  /** @var CustomFieldsRepository */
  private $customFieldsRepository;

  /** @var WPFunctions */
  private $wp;

  /**
   * List of blocks and their parameters that will be sanitized
   * @var string[][]
   */
  private $htmlSanitizeConfig = [
    'paragraph' => [
      'content',
    ],
    'heading' => [
      'content',
    ],
    'image' => [
      'caption',
    ],
    'checkbox' => [
      'values',
    ],
  ];

  public function __construct(
    FormHtmlSanitizer $htmlSanitizer,
    CustomFieldsRepository $customFieldsRepository,
    WPFunctions $wp
  ) {
    $this->htmlSanitizer = $htmlSanitizer;
    $this->customFieldsRepository = $customFieldsRepository;
    $this->wp = $wp;
  }

  public function sanitizeBody(array $body): array {
    foreach ($body as $key => $block) {
      $sanitizedBlock = $this->sanitizeBlock($this->applyCustomFieldType($block));
      if (isset($sanitizedBlock['body']) && is_array($sanitizedBlock['body']) && !empty($sanitizedBlock['body'])) {
        $sanitizedBlock['body'] = $this->sanitizeBody($sanitizedBlock['body']);
      }
      $body[$key] = $sanitizedBlock;
    }
    return $body;
  }

  public function sanitizeBlock(array $block): array {
    if (isset($block['id'])) {
      $block['id'] = is_scalar($block['id']) ? $this->wp->sanitizeKey((string)$block['id']) : '';
    }
    $type = $block['type'] ?? null;
    if (!is_string($type) || !isset($this->htmlSanitizeConfig[$type])) {
      return $block;
    }
    $params = $block['params'] ?? [];
    foreach ($this->htmlSanitizeConfig[$type] as $parameter) {
      if (!isset($params[$parameter])) continue;

      if ($parameter === 'values' && is_array($params[$parameter])) {
        $params[$parameter] = $this->sanitizeValues($params[$parameter]);
      } else {
        $params[$parameter] = $this->htmlSanitizer->sanitize($params[$parameter]);
      }

    }
    $block['params'] = $params;
    return $block;
  }

  /**
   * The form editor shows a block whose id starts with digits as the custom field with that id
   * (it reads the id with parseInt), whatever the block's type says. Give the block the field's
   * type so it is sanitized and saved as what the editor shows.
   */
  private function applyCustomFieldType(array $block): array {
    $type = $block['type'] ?? null;
    if (in_array($type, ['column', 'columns'], true) || !isset($block['id']) || !is_scalar($block['id'])) {
      return $block;
    }
    $id = $this->wp->sanitizeKey((string)$block['id']);
    $leadingDigits = substr($id, 0, strspn($id, '0123456789'));
    if ($leadingDigits === '') {
      return $block;
    }
    $customField = $this->customFieldsRepository->findOneById((int)$leadingDigits);
    if ($customField) {
      $block['type'] = $customField->getType();
    }
    return $block;
  }

  private function sanitizeValues(array $values) {
    foreach ($values as $key => $value) {
      if (!isset($value['value'])) continue;
      $values[$key]['value'] = $this->htmlSanitizer->sanitize($value['value']);
    }
    return $values;
  }
}
