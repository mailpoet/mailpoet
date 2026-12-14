<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter\Shortcodes;

use Codeception\Stub;
use MailPoet\Newsletter\Sending\Placeholders\PlaceholderCollector;
use MailPoet\Newsletter\Shortcodes\Shortcodes;

class ShortcodesPlaceholdersTest extends \MailPoetUnitTest {
  public function testItRecordsNoHtmlSubstitutionForAShortcodeUsedOnlyInsideATag() {
    $shortcodes = Stub::make(Shortcodes::class, ['process' => ['Tom']]);
    $collector = new PlaceholderCollector('ns');

    $html = $shortcodes->replaceWithPlaceholders(
      '<img alt="[subscriber:firstname]">',
      null,
      $collector,
      PlaceholderCollector::PART_HTML
    );

    // The sending service rejects a batch with a substitution that its template does not use.
    verify($html)->same('<img alt="{{mailpoet_mss_ns_1}}">');
    verify($collector->getValues()['html'])->same(['{{mailpoet_mss_ns_1}}' => 'Tom']);
  }
}
