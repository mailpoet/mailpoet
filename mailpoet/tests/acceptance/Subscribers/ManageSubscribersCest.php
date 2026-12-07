<?php declare(strict_types = 1);

namespace MailPoet\Test\Acceptance;

use Codeception\Util\Locator;
use MailPoet\Entities\SegmentEntity;
use MailPoet\Test\DataFactories\Segment;
use MailPoet\Test\DataFactories\Subscriber;
use MailPoetVendor\Carbon\Carbon;

class ManageSubscribersCest {

  const ACTIVE_SUBSCRIBERS_COUNT = 3;
  const INACTIVE_SUBSCRIBERS_COUNT = 4;
  const INACTIVE_LIST_NAME = 'Inactivity';
  const SINGLE_SEGMENT_NAME = 'Subscriber Management Test List';
  const MULTIPLE_SEGMENT_NAME_COOKING = 'Cooking';
  const MULTIPLE_SEGMENT_NAME_CAMPING = 'Camping';
  const SUBSCRIBER_UPDATED_NOTICE = 'Subscriber was updated successfully!';

  /** @var SegmentEntity */
  private $segment;

  public function _before() {
    $segmentFactory = new Segment();
    $this->segment = $segmentFactory->withName(self::SINGLE_SEGMENT_NAME)->create();
  }

  private function generateWPUsersList(\AcceptanceTester $i) {
    $i->wantTo('Create some subscribers');

    $i->cli(['user', 'import-csv', '/wp-core/wp-content/plugins/mailpoet/tests/_data/users.csv']);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->seeNoJSErrors();
  }

  private function generateSingleSubscriber($newSubscriberEmail, $subscriberFirstName, $subscriberLastName, $segment) {
    $subscriberFactory = new Subscriber();
    return $subscriberFactory
      ->withCreatedAt(new Carbon('2024-09-01 06:00:00'))
      ->withEmail($newSubscriberEmail)
      ->withFirstName($subscriberFirstName)
      ->withLastName($subscriberLastName)
      ->withSegments([$segment])
      ->create();
  }

  private function generateMultipleLists() {
    $segmentFactory1 = new Segment();
    $segmentFactory1->withName(self::MULTIPLE_SEGMENT_NAME_COOKING)->create();
    $segmentFactory2 = new Segment();
    $segmentFactory2->withName(self::MULTIPLE_SEGMENT_NAME_CAMPING)->create();
  }

  private function prepareInactiveSubscribersData() {
    $segment = (new Segment())->withName(self::INACTIVE_LIST_NAME)->create();
    for ($i = 0; $i < self::ACTIVE_SUBSCRIBERS_COUNT; $i++) {
      (new Subscriber())->withSegments([$segment])->create();
    }
    for ($i = 0; $i < self::INACTIVE_SUBSCRIBERS_COUNT; $i++) {
      (new Subscriber())->withStatus('inactive')->withSegments([$segment])->create();
    }
  }

  public function viewSubscriberList(\AcceptanceTester $i) {
    $i->wantTo('View list of subscribers');

    $this->generateWPUsersList($i);

    $i->searchFor('Alec Saunders');
    $i->waitForText('Alec Saunders');
    $i->seeNoJSErrors();

    $i->wantTo('see subscribed date changed upon switching timezone');
    $subscriberFirstName = 'John';
    $subscriberLastName = 'TimezoneCheck';
    $subscriberEmail = 'timezonecheck@fakemail.fake';
    $this->generateSingleSubscriber($subscriberEmail, $subscriberFirstName, $subscriberLastName, $this->segment);
    $i->amOnMailPoetPage('Subscribers');
    $i->applyDataViewsFilter('Status', ['Subscribed']);
    $i->waitForText($subscriberFirstName . ' ' . $subscriberLastName);
    $i->waitForText('6:00 am');
    $i->cli(['option', 'update', 'timezone_string', 'Etc/GMT+10']);
    $i->reloadPage();
    $i->waitForText($subscriberFirstName . ' ' . $subscriberLastName);
    $i->waitForText('8:00 pm');
  }

  public function addGlobalSubscriber(\AcceptanceTester $i) {
    $i->wantTo('Add a user to global subscribers list');

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->click('[data-automation-id="add-new-subscribers-button"]');
    $i->fillField(['name' => 'email'], 'newglobaluser99@fakemail.fake');
    $i->fillField(['name' => 'first_name'], 'New');
    $i->fillField(['name' => 'last_name'], 'GlobalUser');
    $i->selectOptionInSelect2($this->segment->getName());
    $i->click('Save');
    $i->amOnMailPoetPage('Subscribers');
    $i->searchFor('newglobaluser99@fakemail.fake');
    $i->waitForText('newglobaluser99@fakemail.fake');
    $i->seeNoJSErrors();
  }

  public function deleteGlobalSubscriberToTrash(\AcceptanceTester $i) {
    $i->wantTo('Delete a user from global subscribers list');

    $newSubscriberEmail = 'deleteglobaluser99@fakemail.fake';

    $this->generateSingleSubscriber('deleteglobaluser99@fakemail.fake', 'Delete', 'ThisGlobalUser', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Move to trash');
    $i->changeGroupInListingFilter('trash');
    $i->waitForText($newSubscriberEmail);
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Restore');
    $i->amOnMailpoetPage('Subscribers');
    $i->waitForText($newSubscriberEmail, 20);
    $i->seeNoJSErrors();
  }

  public function deleteGlobalSubscriberForever(\AcceptanceTester $i) {
    $i->wantTo('Delete a subscriber forever');

    $newSubscriberEmail = 'deletesubscriberforever@fakemail.fake';
    $newSubscriberEmail2 = 'deletesubscriberforever2@fakemail.fake';

    $this->generateSingleSubscriber($newSubscriberEmail, 'Delete', 'ThisGlobalUser', $this->segment);
    $this->generateSingleSubscriber($newSubscriberEmail2, 'Keep', 'ThisSubscriber', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Move to trash');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail2, 'Move to trash');
    $i->waitForListingItemsToLoad();
    $i->changeGroupInListingFilter('trash');
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail);
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Delete permanently');
    $i->waitForText('1 subscriber was permanently deleted.');
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail2, 20);
    $i->dontSee($newSubscriberEmail);

    $i->seeNoJSErrors();
  }

  public function emptyTrash(\AcceptanceTester $i) {
    $i->wantTo('Delete a subscriber forever');

    $newSubscriberEmail = 'deletesubscriberforever@fakemail.fake';
    $newSubscriberEmail2 = 'deletesubscriberforever2@fakemail.fake';

    $this->generateSingleSubscriber($newSubscriberEmail, 'Delete', 'ThisGlobalUser', $this->segment);
    $this->generateSingleSubscriber($newSubscriberEmail2, 'Keep', 'ThisSubscriber', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Move to trash');

    $i->changeGroupInListingFilter('trash');
    $i->waitForText($newSubscriberEmail, 20);

    $i->click('[data-automation-id="empty_trash"]');

    $i->waitForText('1 subscriber was permanently deleted.');
    $i->waitForElementNotVisible(['xpath' => "//tbody//tr[contains(., '{$newSubscriberEmail}')]"]);
    $i->changeGroupInListingFilter('all');

    $i->waitForText($newSubscriberEmail2, 20);
    $i->seeNoJSErrors();
  }

  public function addSubscriberToList(\AcceptanceTester $i) {
    $i->wantTo('Add a subscriber to a list');

    $newSubscriberEmail = 'addtolistuser99@fakemail.fake';

    $this->generateMultipleLists();
    $this->generateSingleSubscriber('addtolistuser99@fakemail.fake', 'Add', 'ToAList', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->selectOptionInSelect2(self::MULTIPLE_SEGMENT_NAME_COOKING);
    $i->seeNoJSErrors();
    $i->click('Save');
    $i->waitForText(self::SUBSCRIBER_UPDATED_NOTICE);
    $i->waitForText($newSubscriberEmail);
    $i->see(self::MULTIPLE_SEGMENT_NAME_COOKING);

    $i->wantTo('Add a subscriber to a list from the listing page');
    $i->checkWooTableCheckboxForItemName($newSubscriberEmail);
    $i->selectListingBulkAction('Add to list');
    $triggerAutomationsCheckbox = '[data-automation-id="bulk-trigger-automations-checkbox"]';
    $i->waitForElementVisible($triggerAutomationsCheckbox);
    $i->see('Trigger automations', $triggerAutomationsCheckbox);
    $i->see('Matching automations may send emails', $triggerAutomationsCheckbox);
    $i->dontSeeCheckboxIsChecked($triggerAutomationsCheckbox . ' input');
    $i->checkOption($triggerAutomationsCheckbox . ' input');
    $i->seeCheckboxIsChecked($triggerAutomationsCheckbox . ' input');
    // The picker modal wraps a Select2 widget. Selenium's `selectOption` works
    // by clicking the option, but Select2 hides the underlying <select> and
    // the click on the hidden option doesn't reliably propagate the change up
    // through React's onValueChange. Drive value + jQuery change directly so
    // Select2's bound `on('change')` handler runs and React's `setValue` flushes.
    $this->setPickerModalSegment($i, 'add_to_segment', self::MULTIPLE_SEGMENT_NAME_CAMPING);
    $i->waitForText('1 subscribers were added to list ' . self::MULTIPLE_SEGMENT_NAME_CAMPING . '.');
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail);
    $i->see(self::MULTIPLE_SEGMENT_NAME_CAMPING);

    $i->wantTo('Check subscriber edit page and the attached lists');
    $i->waitForText('Subscriber');
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->seeSelectedInSelect2(self::MULTIPLE_SEGMENT_NAME_COOKING);
    $i->seeSelectedInSelect2(self::MULTIPLE_SEGMENT_NAME_CAMPING);
  }

  public function deleteSubscriberFromList(\AcceptanceTester $i) {
    $i->wantTo('Delete a subscriber from a list');

    $newSubscriberEmail = 'deletefromlistuser99@fakemail.fake';

    $this->generateMultipleLists();
    $this->generateSingleSubscriber('deletefromlistuser99@fakemail.fake', 'Delete', 'FromAList', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->waitForText(self::SINGLE_SEGMENT_NAME);
    $i->click('.select2-selection__choice__remove');
    $i->seeSelectedInSelect2('');
    $i->click('Save');
    $i->waitForText(self::SUBSCRIBER_UPDATED_NOTICE);
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail);
    $i->dontSee(self::SINGLE_SEGMENT_NAME, '.mailpoet-tags');

    $i->wantTo('Remove subscriber from list from the listing page');
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->selectOptionInSelect2(self::SINGLE_SEGMENT_NAME);
    $i->click('Save');
    $i->waitForText(self::SUBSCRIBER_UPDATED_NOTICE);
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail);
    $i->checkWooTableCheckboxForItemName($newSubscriberEmail);
    $i->selectListingBulkAction('Remove from list');
    $i->waitForElement('#remove_from_segment');
    $i->dontSeeElement('[data-automation-id="bulk-trigger-automations-checkbox"]');
    $this->setPickerModalSegment($i, 'remove_from_segment', self::SINGLE_SEGMENT_NAME);
    $i->waitForNoticeAndClose('1 subscribers were removed from list ' . self::SINGLE_SEGMENT_NAME);
    $i->waitForListingItemsToLoad();
    $i->waitForText($newSubscriberEmail);
    $i->dontSee(self::SINGLE_SEGMENT_NAME, '.mailpoet-tags');
  }

  public function editSubscriber(\AcceptanceTester $i) {
    $i->wantTo('Edit a subscriber');

    $newSubscriberEmail = 'editglobaluser99@fakemail.fake';
    $unsubscribedMessage = ['xpath' => '//*[@class="description"]'];

    $this->generateMultipleLists();
    $this->generateSingleSubscriber('editglobaluser99@fakemail.fake', 'Edit', 'ThisGlobalUser', $this->segment);

    $i->login();
    $i->amOnMailPoetPage('Subscribers');
    $i->waitForListingItemsToLoad();
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->fillField(['name' => 'first_name'], 'EditedNew');
    $i->fillField(['name' => 'last_name'], 'EditedGlobalUser');
    $i->selectOption('[data-automation-id="subscriber-status"]', 'Unsubscribed');
    // we cannot use data-automation attribute because this input is based on guttenberg component
    $i->fillField('.mailpoet-form-field-tags input[type="text"]', 'My tag 1,'); // the comma separates the tag
    $i->fillField('.mailpoet-form-field-tags input[type="text"]', 'My tag 2,');
    $i->fillField('.mailpoet-form-field-tags input[type="text"]', 'My tag 3,');
    $i->selectOption('[data-automation-id="subscriber-status"]', 'Unsubscribed');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->click('Save');
    $i->waitForElementVisible('[data-automation-id="listing_item_1"]');
    $i->waitForNoticeAndClose(self::SUBSCRIBER_UPDATED_NOTICE);
    $i->see('My tag 1');
    $i->see('My tag 2');
    $i->see('My tag 3');
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->seeOptionIsSelected('[data-automation-id="subscriber-status"]', 'Unsubscribed');
    $i->see('Unsubscribed at', $unsubscribedMessage);
    // tags are visible
    $i->see('My tag 1');
    $i->see('My tag 2');
    $i->see('My tag 3');
    $i->selectOptionInSelect2(self::MULTIPLE_SEGMENT_NAME_COOKING);
    $i->selectOptionInSelect2(self::MULTIPLE_SEGMENT_NAME_CAMPING);
    $i->waitForElementClickable('[data-automation-id="subscriber-status"]');
    $i->selectOption('[data-automation-id="subscriber-status"]', 'Subscribed');
    // remove the first tag
    $i->click(Locator::firstElement('.mailpoet-form-field-tags button[aria-label="Remove item"]'));
    $i->click('Save');
    $i->waitForElementVisible('[data-automation-id="listing_item_1"]');
    $i->waitForNoticeAndClose(self::SUBSCRIBER_UPDATED_NOTICE);
    $i->see(self::MULTIPLE_SEGMENT_NAME_COOKING);
    $i->see(self::MULTIPLE_SEGMENT_NAME_CAMPING);
    $i->clickItemRowActionByItemName($newSubscriberEmail, 'Edit');
    $i->waitForText('Edit subscriber');
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->seeSelectedInSelect2(self::MULTIPLE_SEGMENT_NAME_COOKING);
    $i->seeSelectedInSelect2(self::MULTIPLE_SEGMENT_NAME_CAMPING);
    $i->seeOptionIsSelected('[data-automation-id="subscriber-status"]', 'Subscribed');
    // check that tags are present and one is removed by looking in the hidden data input inside input field
    $i->dontSee('My tag 1');
    $i->see('My tag 2 (1 of 2)');
    $i->see('My tag 3 (2 of 2)');
  }

  public function inactiveSubscribers(\AcceptanceTester $i) {
    $i->wantTo('Check inactive subscribers');

    $this->prepareInactiveSubscribersData();

    $i->login();
    $i->amOnMailPoetPage('Subscribers');

    // Filter inactive subscribers
    $i->applyDataViewsFilter('Status', ['Inactive']);
    $i->seeNumberOfElements('[data-automation-id^="listing_item_"]', self::INACTIVE_SUBSCRIBERS_COUNT);

    // Check inactive status in subscriber detail. The listing re-renders
    // between Selenium's element lookup and click (router navigation flush,
    // DataViews row reorder), which produced a stale-element reference even
    // after `waitForElementClickable`. Find and click in a single JS step.
    $i->waitForElement(['css' => '.mailpoet-listing-title']);
    $i->executeJS(
      'var link = document.querySelector(".mailpoet-listing-title");'
      . 'if (link) {'
      . '  link.scrollIntoView({ block: "center" });'
      . '  link.click();'
      . '}'
    );
    $i->waitForElementNotVisible('.mailpoet_form_loading');
    $i->seeOptionIsSelected('[data-automation-id="subscriber-status"]', 'Inactive');

    // Check correct list counts; Inactive is not a default column
    $i->haveDataViewsPreferences([
      'dataviews-mailpoet-static-segments-default' => ['fields' => ['subscribed', 'inactive']],
    ]);
    $i->amOnMailpoetPage('Lists');
    $i->waitForListingItemsToLoad();
    $i->waitForText(self::INACTIVE_LIST_NAME);
    $this->seeListCountByStatus($i, self::INACTIVE_SUBSCRIBERS_COUNT, self::INACTIVE_LIST_NAME, 'Inactive');
    $this->seeListCountByStatus($i, self::ACTIVE_SUBSCRIBERS_COUNT, self::INACTIVE_LIST_NAME, 'Subscribed');
  }

  private function seeListCountByStatus(\AcceptanceTester $i, $count, $listName, $status) {
    $status = strtolower($status);
    $i->see(
      $count,
      "//*[@class='mailpoet-listing-title'][contains(text(), '$listName')]/ancestor::tr//*[@data-automation-id and contains(@data-automation-id, '_{$status}_count')]"
    );
  }

  /**
   * Picks an option in the Add to list / Remove from list bulk-action modal
   * by driving the underlying <select> + jQuery change directly. Selenium's
   * `selectOption` clicks the option element, but Select2 hides that node
   * (`select2-hidden-accessible`), so the click doesn't fire reliably and
   * the modal's Apply button stays disabled.
   */
  private function setPickerModalSegment(\AcceptanceTester $i, string $selectId, string $segmentName): void {
    $i->waitForElement(['css' => '#' . $selectId]);
    $i->executeJS(
      'var select = document.getElementById(' . json_encode($selectId) . ');'
      . 'if (!select) return;'
      . 'var name = ' . json_encode($segmentName) . ';'
      . 'var option = Array.from(select.options).find(function(o) { return o.textContent.trim() === name; });'
      . 'if (!option) return;'
      . 'if (window.jQuery) {'
      . '  window.jQuery(select).val(option.value).trigger("change");'
      . '} else {'
      . '  select.value = option.value;'
      . '  select.dispatchEvent(new Event("change", { bubbles: true }));'
      . '}'
    );
    $applyButton = ['xpath' => '//div[contains(@class, "mailpoet-modal-content")]//button[normalize-space(.)="Apply" and not(contains(@class, "mailpoet-button-disabled"))]'];
    $i->waitForElementClickable($applyButton);
    $i->click($applyButton);
  }
}
