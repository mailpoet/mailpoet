<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\HexColorConverter;

class HexColorConverterTest extends \MailPoetUnitTest {
  /** @dataProvider colorProvider */
  public function testItConvertsAColorToTheHexValueAnEmailCanUse(string $color, string $backdrop, string $expected): void {
    verify((new HexColorConverter())->fromColor($color, $backdrop))->same($expected);
  }

  public static function colorProvider(): array {
    return [
      'plain hex stays as it is' => ['#FAF8F4', '#ffffff', '#FAF8F4'],
      'opaque hex with an alpha digit' => ['#123f', '#ffffff', '#112233'],
      'transparency blends with the backdrop' => ['#00000080', '#ff0000', '#7f0000'],
      'rgb' => ['rgb(184, 74, 39)', '#ffffff', '#b84a27'],
      'rgba with percentages' => ['rgb(0% 0% 0% / 50%)', '#ffffff', '#808080'],
      'color that cannot be computed' => ['color-mix(in srgb, #b84a27 20%, transparent)', '#ffffff', ''],
    ];
  }

  public function testItTakesTheFirstColorOfAGradient(): void {
    $converter = new HexColorConverter();

    verify($converter->fromGradient('linear-gradient(135deg,rgb(184,74,39) 0%,#e08a4f 100%)', '#ffffff'))->same('#b84a27');
    verify($converter->fromGradient('transparent none', '#ffffff'))->same('');
  }
}
