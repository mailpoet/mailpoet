<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Form\Block;

use MailPoet\Form\BlockStylesRenderer;
use MailPoet\Form\BlockWrapperRenderer;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Carbon\CarbonImmutable;

class Date {
  private const DATE_FORMATS = [
    'year_month_day' => ['MM/DD/YYYY', 'DD/MM/YYYY', 'YYYY/MM/DD'],
    'year_month' => ['MM/YYYY', 'YYYY/MM'],
    'year' => ['YYYY'],
    'month' => ['MM'],
  ];

  private const POSTED_DATE_PARTS = [
    'DD' => 'day',
    'MM' => 'month',
    'YYYY' => 'year',
  ];

  /** @var BlockRendererHelper */
  private $rendererHelper;

  /** @var BlockWrapperRenderer */
  private $wrapper;

  /** @var BlockStylesRenderer */
  private $blockStylesRenderer;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    BlockRendererHelper $rendererHelper,
    BlockStylesRenderer $blockStylesRenderer,
    BlockWrapperRenderer $wrapper,
    WPFunctions $wp
  ) {
    $this->rendererHelper = $rendererHelper;
    $this->wrapper = $wrapper;
    $this->blockStylesRenderer = $blockStylesRenderer;
    $this->wp = $wp;
  }

  public function render(array $block, array $formSettings, ?int $formId = null): string {
    $html = '';
    $html .= $this->rendererHelper->renderLabel($block, $formSettings);
    $html .= $this->renderDateSelect($formId, $block, $formSettings);
    return $this->wrapper->render($block, $html);
  }

  private function renderDateSelect(?int $formId, array $block = [], $formSettings = []): string {
    $html = '';

    $fieldName = 'data[' . $this->rendererHelper->getFieldName($block) . ']';

    foreach (self::getDateSelectors(is_array($block['params'] ?? null) ? $block['params'] : []) as $dateSelector) {
      if ($dateSelector === 'DD') {
        $html .= '<select class="mailpoet_date_day" ';
        $html .= ' style="' . $this->wp->escAttr($this->blockStylesRenderer->renderForSelect([], $formSettings)) . '"';
        $html .= $this->rendererHelper->getInputValidation($block, [
          'required-message' => $this->wp->escAttr(__('Please select a day', 'mailpoet')),
        ], $formId);
        $html .= 'name="' . $fieldName . '[day]" placeholder="' . $this->wp->escAttr(__('Day', 'mailpoet')) . '">';
        $html .= $this->getDays($block);
        $html .= '</select>';
      } else if ($dateSelector === 'MM') {
        $html .= '<select class="mailpoet_select mailpoet_date_month" data-automation-id="form_date_month" ';
        $html .= ' style="' . $this->wp->escAttr($this->blockStylesRenderer->renderForSelect([], $formSettings)) . '"';
        $html .= $this->rendererHelper->getInputValidation($block, [
          'required-message' => $this->wp->escAttr(__('Please select a month', 'mailpoet')),
        ], $formId);
        $html .= 'name="' . $fieldName . '[month]" placeholder="' . $this->wp->escAttr(__('Month', 'mailpoet')) . '">';
        $html .= $this->getMonths($block);
        $html .= '</select>';
      } else if ($dateSelector === 'YYYY') {
        $html .= '<select class="mailpoet_date_year" data-automation-id="form_date_year" ';
        $html .= ' style="' . $this->wp->escAttr($this->blockStylesRenderer->renderForSelect([], $formSettings)) . '"';
        $html .= $this->rendererHelper->getInputValidation($block, [
          'required-message' => $this->wp->escAttr(__('Please select a year', 'mailpoet')),
        ], $formId);
        $html .= 'name="' . $fieldName . '[year]" placeholder="' . $this->wp->escAttr(__('Year', 'mailpoet')) . '">';
        $html .= $this->getYears($block);
        $html .= '</select>';
      }
    }

    $html .= $this->rendererHelper->renderErrorsContainer($block, $formId);

    return $html;
  }

  public function getDateTypes(): array {
    return [
      'year_month_day' => $this->wp->escHtml(__('Year, month, day', 'mailpoet')),
      'year_month' => $this->wp->escHtml(__('Year, month', 'mailpoet')),
      'month' => $this->wp->escHtml(__('Month (January, February,...)', 'mailpoet')),
      'year' => $this->wp->escHtml(__('Year', 'mailpoet')),
    ];
  }

  public function getDateFormats(): array {
    return self::DATE_FORMATS;
  }

  /**
   * The parts a date block posts, named as the form posts them: day, month and year.
   *
   * @return string[]
   */
  public static function getPostedDateParts(array $params): array {
    $parts = [];
    foreach (self::getDateSelectors($params) as $dateSelector) {
      if (isset(self::POSTED_DATE_PARTS[$dateSelector])) {
        $parts[] = self::POSTED_DATE_PARTS[$dateSelector];
      }
    }
    // A selector shown twice posts one value under its name.
    return array_values(array_unique($parts));
  }

  /**
   * The selectors in the block's date format, or in the first format of its date type.
   *
   * @return string[]
   */
  private static function getDateSelectors(array $params): array {
    $dateType = $params['date_type'] ?? null;
    $dateFormat = is_string($dateType) ? (self::DATE_FORMATS[$dateType][0] ?? '') : '';
    if (isset($params['date_format']) && is_string($params['date_format']) && strlen(trim($params['date_format'])) > 0) {
      $dateFormat = $params['date_format'];
    }
    return explode('/', $dateFormat);
  }

  public function getMonthNames(): array {
    return [__('January', 'mailpoet'), __('February', 'mailpoet'), __('March', 'mailpoet'), __('April', 'mailpoet'),
      __('May', 'mailpoet'), __('June', 'mailpoet'), __('July', 'mailpoet'), __('August', 'mailpoet'), __('September', 'mailpoet'),
      __('October', 'mailpoet'), __('November', 'mailpoet'), __('December', 'mailpoet'),
    ];
  }

  private function getMonths(array $block = []): string {
    $defaults = [
      'selected' => null,
    ];

    if (!empty($block['params']['value'])) {
      $date = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $block['params']['value']);
      if ($date instanceof CarbonImmutable) {
        $defaults['selected'] = (int)$date->format('m');
      }
    } elseif (!empty($block['params']['is_default_today'])) {
      // is default today
      $defaults['selected'] = (int)gmdate('m');
    }
    // merge block with defaults
    $block = array_merge($defaults, $block);

    $monthNames = $this->getMonthNames();

    $html = '';

    // empty value label
    $html .= '<option value="">' . $this->wp->escHtml(__('Month', 'mailpoet')) . '</option>';

    for ($i = 1; $i < 13; $i++) {
      $isSelected = ($i === $block['selected']) ? 'selected="selected"' : '';
      $html .= '<option value="' . $i . '" ' . $isSelected . '>';
      $html .= $this->wp->escHtml($monthNames[$i - 1]);
      $html .= '</option>';
    }

    return $html;
  }

  private function getYears(array $block = []): string {
    $defaults = [
      'selected' => null,
      'from' => (int)gmdate('Y') - 100,
      'to' => (int)gmdate('Y'),
    ];

    if (!empty($block['params']['value'])) {
      $date = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $block['params']['value']);
      if ($date instanceof CarbonImmutable) {
        $defaults['selected'] = (int)$date->format('Y');
      }
    } elseif (!empty($block['params']['is_default_today'])) {
      // is default today
      $defaults['selected'] = (int)gmdate('Y');
    }

    // merge block with defaults
    $block = array_merge($defaults, $block);

    $html = '';

    // empty value label
    $html .= '<option value="">' . $this->wp->escHtml(__('Year', 'mailpoet')) . '</option>';

    // return years as an array
    for ($i = (int)$block['to']; $i > (int)($block['from'] - 1); $i--) {
      $isSelected = ($i === $block['selected']) ? 'selected="selected"' : '';
      $html .= '<option value="' . $i . '" ' . $isSelected . '>' . $i . '</option>';
    }

    return $html;
  }

  private function getDays(array $block = []): string {
    $defaults = [
      'selected' => null,
    ];
    if (!empty($block['params']['value'])) {
      $date = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $block['params']['value']);
      if ($date instanceof CarbonImmutable) {
        $defaults['selected'] = (int)$date->format('d');
      }
    } elseif (!empty($block['params']['is_default_today'])) {
      // is default today
      $defaults['selected'] = (int)gmdate('d');
    }

    // merge block with defaults
    $block = array_merge($defaults, $block);

    $html = '';

    // empty value label
    $html .= '<option value="">' . $this->wp->escHtml(__('Day', 'mailpoet')) . '</option>';

    // return days as an array
    for ($i = 1; $i < 32; $i++) {
      $isSelected = ($i === $block['selected']) ? 'selected="selected"' : '';
      $html .= '<option value="' . $i . '" ' . $isSelected . '>' . $i . '</option>';
    }

    return $html;
  }
}
