<?php declare(strict_types = 1);

namespace MailPoet\Test\Subscribers;

use MailPoet\Subscribers\BillingCountryTimeZoneResolver;

class BillingCountryTimeZoneResolverTest extends \MailPoetUnitTest {
  /**
   * @dataProvider dataForCountries
   */
  public function testItResolvesOnlyCountriesWithOneLocalTime(string $country, ?string $expected): void {
    $this->assertSame($expected, BillingCountryTimeZoneResolver::getTimeZoneForCountry($country));
  }

  public static function dataForCountries(): array {
    return [
      'one time zone' => ['CZ', 'Europe/Prague'],
      'several names for the same local time' => ['DE', 'Europe/Berlin'],
      'China, with a second zone listed' => ['CN', 'Asia/Shanghai'],
      'Ukraine, with a second zone listed' => ['UA', in_array('Europe/Kyiv', \DateTimeZone::listIdentifiers(), true) ? 'Europe/Kyiv' : 'Europe/Kiev'],
      'several local times' => ['US', null],
      'islands with another local time' => ['ES', null],
      'unknown country' => ['XX', null],
      'not a country code' => ['Germany', null],
    ];
  }
}
