<?php declare(strict_types = 1);

namespace MailPoet\Abilities;

if (!defined('ABSPATH')) exit;

/**
 * Converts the hex and rgb() colors that the Site Editor saves to the opaque hex colors
 * that newsletter drafts accept.
 */
class HexColorConverter {
  /** @return string An empty string for a color that can't be converted, such as a keyword or a CSS variable. */
  public function fromColor(string $color, string $backdrop): string {
    $rgba = $this->parse($color);
    if (!$rgba) {
      return '';
    }
    if ($rgba[3] >= 1 && $color[0] === '#' && in_array(strlen($color), [4, 7], true)) {
      return $color;
    }
    $base = $this->parse($backdrop) ?: [255, 255, 255, 1];
    $hex = '#';
    for ($i = 0; $i < 3; $i++) {
      $hex .= sprintf('%02x', (int)round($rgba[$i] * $rgba[3] + $base[$i] * (1 - $rgba[3])));
    }
    return $hex;
  }

  /** An email can't show the gradient, so the first color that can be converted stands for it. */
  public function fromGradient(string $gradient, string $backdrop): string {
    // The first hex color or rgb()/rgba() function anywhere in the gradient.
    if (!preg_match('/#[0-9a-f]{3,8}\b|rgba?\([^()]*\)/i', $gradient, $match)) {
      return '';
    }
    return $this->fromColor($match[0], $backdrop);
  }

  /** @return array{float, float, float, float}|null Red, green and blue from 0 to 255, alpha from 0 to 1. */
  private function parse(string $color): ?array {
    if ($color !== '' && $color[0] === '#') {
      $hex = substr($color, 1);
      if (!ctype_xdigit($hex) || !in_array(strlen($hex), [3, 4, 6, 8], true)) {
        return null;
      }
      $parts = strlen($hex) <= 4
        ? array_map(function (string $digit): string {
          return $digit . $digit;
        }, str_split($hex))
        : str_split($hex, 2);
      return [
        (float)hexdec($parts[0]),
        (float)hexdec($parts[1]),
        (float)hexdec($parts[2]),
        isset($parts[3]) ? hexdec($parts[3]) / 255 : 1.0,
      ];
    }
    // Only plain numbers and percentages separated by spaces, commas or a slash, e.g. rgb(1, 2, 3) or rgb(1 2 3 / 50%).
    if (!preg_match('/^rgba?\(([\d.%\s,\/]+)\)\z/i', $color, $match)) {
      return null;
    }
    $parts = preg_split('/[\s,\/]+/', trim($match[1])) ?: [];
    if (count($parts) !== 3 && count($parts) !== 4) {
      return null;
    }
    return [
      $this->parseNumber($parts[0], 255),
      $this->parseNumber($parts[1], 255),
      $this->parseNumber($parts[2], 255),
      isset($parts[3]) ? $this->parseNumber($parts[3], 1) : 1.0,
    ];
  }

  private function parseNumber(string $number, int $max): float {
    $value = substr($number, -1) === '%' ? (float)$number / 100 * $max : (float)$number;
    return min($value, (float)$max);
  }
}
