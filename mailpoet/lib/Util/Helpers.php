<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Util;

class Helpers {
  const DIVIDER = '***MailPoet***';
  const LINK_TAG = 'link';
  // Fixed width on purpose: a mask that follows the input's length leaks it.
  const EMAIL_MASK = '***';

  public static function isJson($string) {
    if (!is_string($string)) return false;
    json_decode($string);
    return json_last_error() == JSON_ERROR_NONE;
  }

  public static function replaceLinkTags(
    string $source,
    string $link,
    array $attributes = [],
    string $linkTag = self::LINK_TAG
  ) {
    if (empty($link)) return $source;

    $attributes = array_map(function($key) use ($attributes) {
      return sprintf('%s="%s"', $key, $attributes[$key]);
    }, array_keys($attributes));
    $source = str_replace(
      '[' . $linkTag . ']',
      sprintf(
        '<a %s href="%s">',
        join(' ', $attributes),
        $link
      ),
      $source
    );
    $source = str_replace('[/' . $linkTag . ']', '</a>', $source);
    return preg_replace('/\s+/', ' ', $source);
  }

  /**
   * Prints square brackets as entities. Browsers show and submit them as the
   * original characters.
   */
  public static function encodeSquareBrackets(string $value): string {
    return str_replace(['[', ']'], ['&#91;', '&#93;'], $value);
  }

  public static function getMaxPostSize($bytes = false) {
    $maxPostSize = ini_get('post_max_size');
    if (!$bytes) return $maxPostSize;
    if ($maxPostSize === false) {
      return 0;
    }
    switch (substr($maxPostSize, -1)) {
      case 'M':
      case 'm':
        return (int)$maxPostSize * 1048576;
      case 'K':
      case 'k':
        return (int)$maxPostSize * 1024;
      case 'G':
      case 'g':
        return (int)$maxPostSize * 1073741824;
      default:
        return $maxPostSize;
    }
  }

  public static function flattenArray($array) {
    if (!$array) return;
    $flattenedArray = [];
    array_walk_recursive($array, function ($a) use (&$flattenedArray) {
      $flattenedArray[] = $a;
    });
    return $flattenedArray;
  }

  public static function underscoreToCamelCase($str, $capitaliseFirstChar = false) {
    if ($capitaliseFirstChar) {
      $str[0] = strtoupper($str[0]);
    }
    return preg_replace_callback('/_([a-z])/', function ($c) {
      return strtoupper($c[1]);
    }, $str);
  }

  public static function camelCaseToUnderscore($str) {
    $str[0] = strtolower($str[0]);
    return preg_replace_callback('/([A-Z])/', function ($c) {
      return "_" . strtolower($c[1]);
    }, $str);
  }

  public static function camelCaseToKebabCase($str) {
    $str[0] = strtolower($str[0]);
    return preg_replace_callback('/([A-Z])/', function ($c) {
      return "-" . strtolower($c[1]);
    }, $str);
  }

  /**
   * Returns a new separator for one joinObject()/splitObject() round trip.
   */
  public static function createDivider(): string {
    return '***MailPoet' . bin2hex(random_bytes(16)) . '***';
  }

  public static function joinObject($object = [], string $divider = self::DIVIDER) {
    return implode($divider, $object);
  }

  public static function splitObject($object = [], string $divider = self::DIVIDER) {
    return explode($divider, $object);
  }

  public static function getIP() {
    return (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']))
      ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
      : null;
  }

  public static function recursiveTrim($value) {
    if (is_array($value))
      return array_map([__CLASS__, 'recursiveTrim'], $value);
    if (is_string($value))
      return trim($value);
    return $value;
  }

  public static function escapeSearch(string $search): string {
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search)); // escape for 'LIKE'
  }

  public static function extractEmailDomain(string $email = ''): string {
    $arrayOfItems = explode('@', trim($email));
    return strtolower(array_pop($arrayOfItems));
  }

  /**
   * Shortens an email address to its first letter, domain initial and top level domain,
   * e.g. john.doe@example.com becomes j***@e***.com.
   */
  public static function maskEmail(string $email = ''): string {
    $email = trim($email);
    if ($email === '') {
      return '';
    }

    $atPosition = strrpos($email, '@');
    if ($atPosition === false || $atPosition === 0) {
      return self::EMAIL_MASK;
    }

    $domain = substr($email, $atPosition + 1);
    if ($domain === '') {
      return self::EMAIL_MASK;
    }

    return substr($email, 0, 1) . self::EMAIL_MASK . '@' . self::maskEmailDomain($domain);
  }

  /**
   * Masks every email address in a text, such as an error message, with maskEmail().
   * An address is a run of characters that don't separate words in such messages
   * (whitespace, brackets, quotes, commas, colons, semicolons), an "@", and another such run.
   */
  public static function maskEmailsInText(string $text): string {
    return (string)preg_replace_callback('/[^\s<>()\[\]"\',;:]+@[^\s<>()\[\]"\',;:]+/', function (array $matches): string {
      return self::maskEmail($matches[0]);
    }, $text);
  }

  private static function maskEmailDomain(string $domain): string {
    $masked = substr($domain, 0, 1) . self::EMAIL_MASK;
    $dotPosition = strrpos($domain, '.');
    if ($dotPosition === false || $dotPosition === 0) {
      return $masked;
    }
    return $masked . substr($domain, $dotPosition);
  }

  public static function mySqlGoneAwayExceptionHandler(\Throwable $err): string {
    $errorMessage = $err->getMessage() ? $err->getMessage() : '';
    $mySqlGoneAwayCheck = strpos(strtolower($errorMessage), 'mysql server has gone away') !== false;

    if ($mySqlGoneAwayCheck) {
      $customErrorMessage = sprintf(
        // translators: the %1$s is the link, the %2$s is the error message.
        __('Please see %1$s for more information. %2$s.', 'mailpoet'),
        'https://kb.mailpoet.com/article/307-how-to-fix-general-error-2006-mysql-server-has-gone-away',
        $errorMessage
      );
      // logging to the php log
      if (function_exists('error_log')) {
        // phpcs:disable QITStandard.PHP.DebugCode.DebugFunctionFound
        error_log($customErrorMessage); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
        // phpcs:enable QITStandard.PHP.DebugCode.DebugFunctionFound
      }

      return $customErrorMessage;
    }

    return '';
  }
}
