<?php declare(strict_types = 1);

namespace MailPoet\Analytics;

use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;

/**
 * Sends events to Tracks when the site opted in to analytics. Events are anonymous:
 * the site's public ID stands in for the user, as in the JS events from analytics-event.js.
 */
class TracksEventSender {
  private const URL = 'https://public-api.wordpress.com/rest/v1.1/tracks/record';
  private const TIMEOUT = 30; // seconds
  // Non-blocking cURL requests still wait until they finish or time out, and WordPress raises any timeout below one second to one second.
  private const NON_BLOCKING_TIMEOUT = 1; // seconds

  private SettingsController $settings;

  private WPFunctions $wp;

  public function __construct(
    SettingsController $settings,
    WPFunctions $wp
  ) {
    $this->settings = $settings;
    $this->wp = $wp;
  }

  /**
   * Does not read the response, so a failed request is lost silently.
   */
  public function send(string $eventName, array $properties = []): void {
    $publicId = $this->getPublicId();
    if ($publicId === null) {
      return;
    }
    $this->post($publicId, $eventName, $properties, false);
  }

  /**
   * @return bool Whether Tracks accepted the event
   */
  public function sendAndWait(string $eventName, array $properties = []): bool {
    $publicId = $this->getPublicId();
    if ($publicId === null) {
      return false;
    }
    $response = $this->post($publicId, $eventName, $properties, true);
    if ($response === null || $this->wp->isWpError($response)) {
      return false;
    }
    $statusCode = (int)$this->wp->wpRemoteRetrieveResponseCode($response);
    return $statusCode >= 200 && $statusCode < 300;
  }

  private function getPublicId(): ?string {
    // Not through Analytics: it depends on Reporter and all its repositories.
    if (empty($this->settings->get('analytics.enabled'))) {
      return null;
    }
    $publicId = (string)$this->settings->get('public_id', '');
    return $publicId !== '' ? $publicId : null;
  }

  /**
   * @return array|\WP_Error|null Null when the payload cannot be encoded
   */
  private function post(string $publicId, string $eventName, array $properties, bool $blocking) {
    $body = json_encode([
      'commonProps' => array_merge($properties, [
        'public_id' => $publicId,
        'mailpoet_free_version' => MAILPOET_VERSION,
        'mailpoet_premium_version' => defined('MAILPOET_PREMIUM_VERSION') ? MAILPOET_PREMIUM_VERSION : 'N/A',
      ]),
      'events' => [[
        '_ut' => 'anon',
        '_ui' => $publicId,
        '_en' => $eventName,
      ]],
    ]);
    if ($body === false) {
      return null;
    }
    return $this->wp->wpRemotePost(self::URL, [
      'headers' => [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json',
        'User-Agent' => 'MailPoet Plugin',
      ],
      'body' => $body,
      'blocking' => $blocking,
      'timeout' => $blocking ? self::TIMEOUT : self::NON_BLOCKING_TIMEOUT,
    ]);
  }
}
