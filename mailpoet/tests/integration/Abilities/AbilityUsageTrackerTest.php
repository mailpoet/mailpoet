<?php declare(strict_types = 1);

namespace MailPoet\Test\Abilities;

use MailPoet\Abilities\AbilityUsageTracker;
use MailPoet\Analytics\Analytics;
use MailPoet\Settings\SettingsController;

require_once __DIR__ . '/AbilitiesTestHelper.php';

class AbilityUsageTrackerTest extends \MailPoetTest {
  private const TRACKS_URL = 'https://public-api.wordpress.com/rest/v1.1/tracks/record';

  /** @var AbilityUsageTracker */
  private $tracker;

  /** @var array<int, array{url: string, args: array}> */
  private $requests = [];

  public function _before(): void {
    parent::_before();
    $this->tracker = $this->diContainer->get(AbilityUsageTracker::class);
    $this->diContainer->get(SettingsController::class)->set('analytics', ['enabled' => '1']);
    AbilitiesTestHelper::enableDraftAbilities();
    add_filter('pre_http_request', [$this, 'captureRequest'], 10, 3);
  }

  public function _after(): void {
    // Events left in the queue go to the capture, not to Tracks.
    $this->tracker->flush();
    // The tracker is a shared DI service.
    $this->tracker->reset();
    remove_filter('pre_http_request', [$this, 'captureRequest'], 10);
    AbilitiesTestHelper::disableDraftAbilities();
    wp_set_current_user(0);
    parent::_after();
  }

  /** @return mixed */
  public function captureRequest($pre, $args, $url) {
    if ($url !== self::TRACKS_URL) {
      return $pre;
    }
    $this->requests[] = ['url' => $url, 'args' => $args];
    return ['headers' => [], 'body' => '', 'response' => ['code' => 202, 'message' => 'Accepted'], 'cookies' => [], 'filename' => null];
  }

  public function testItSendsAnEventForASuccessfulCall(): void {
    $this->loginAsAdmin();
    // An earlier flush must not keep the next one from being scheduled. The harness restores
    // the hooks between tests, but the tracker is a shared DI service.
    $this->getAbility('mailpoet/get-sending-status')->execute();
    $this->tracker->flush();
    remove_action('shutdown', [$this->tracker, 'flush']);
    $this->clearRequests();
    $result = $this->getAbility('mailpoet/get-sending-status')->execute();
    $this->assertIsArray($result);
    // Abilities of other plugins are not recorded.
    do_action('wp_after_execute_ability', 'core/get-site-info', null, []);
    verify(has_action('shutdown', [$this->tracker, 'flush']))->notFalse();
    $this->tracker->flush();

    verify($this->requests)->arrayCount(1);
    $args = $this->requests[0]['args'];
    verify($args['blocking'])->false();
    $publicId = $this->diContainer->get(Analytics::class)->getPublicId();
    verify(json_decode($args['body'], true))->equals([
      'commonProps' => [
        'public_id' => $publicId,
        'ability_name' => 'mailpoet__get-sending-status',
        'outcome' => 'success',
        'error_code' => 'none',
        'channel' => 'other',
        'is_test' => wp_get_environment_type() === 'production' ? 'false' : 'true',
      ],
      'events' => [[
        '_ut' => 'anon',
        '_ui' => $publicId,
        '_en' => 'mailpoet_ability_called',
      ]],
    ]);
  }

  public function testItSendsTheErrorCodeAnAbilityReturns(): void {
    $this->loginAsAdmin();
    $request = new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/mailpoet/get-newsletter-draft/run');
    $request->set_query_params(['input' => ['id' => 999999]]);
    $response = rest_do_request($request);
    verify($response->get_status())->equals(404);
    $this->tracker->flush();

    verify($this->getSentProps())->equals([[
      'ability_name' => 'mailpoet__get-newsletter-draft',
      'outcome' => 'error',
      'error_code' => 'mailpoet_draft_not_found',
      'channel' => 'rest',
    ]]);
  }

  public function testItSendsOneEventForInvalidInputOverRest(): void {
    $this->loginAsAdmin();
    $response = rest_do_request(new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/mailpoet/get-newsletter-draft/run'));
    verify($response->get_status())->equals(400);
    $this->tracker->flush();

    // WordPress before 7.1 has no hook for input that fails validation.
    $expected = version_compare(get_bloginfo('version'), '7.1', '>=') ? [[
      'ability_name' => 'mailpoet__get-newsletter-draft',
      'outcome' => 'error',
      'error_code' => 'ability_invalid_input',
      'channel' => 'rest',
    ]] : [];
    verify($this->getSentProps())->equals($expected);
  }

  public function testItRecordsInvalidInputOnceAndOnlyForCallersWithPermission(): void {
    // Called directly, because WordPress before 7.1 doesn't apply the filter.
    $error = new \WP_Error('ability_invalid_input');
    // The REST API validates the input before it checks permissions.
    $result = $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    verify($result)->same($error);
    $this->tracker->flush();
    verify($this->requests)->arrayCount(0);

    // Outside the abilities run route, e.g. in the MCP adapter's STDIO server, each validation is a separate call,
    // also after other REST requests (WooCommerce sends some in every WP-CLI process). Under WP-CLI each event is
    // flushed right away.
    $this->loginAsAdmin();
    apply_filters('rest_pre_dispatch', null, rest_get_server(), new \WP_REST_Request('GET', '/wc-analytics/reports/performance-indicators'));
    $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    $this->tracker->flush();
    $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    $this->tracker->flush();
    verify($this->requests)->arrayCount(2);

    // The run route validates the input of one call more than once. The next run request is recorded again.
    $runRequest = new \WP_REST_Request('GET', '/wp-abilities/v1/abilities/mailpoet/get-newsletter-draft/run');
    apply_filters('rest_pre_dispatch', null, rest_get_server(), $runRequest);
    $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    $this->tracker->flush();
    $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    apply_filters('rest_pre_dispatch', null, rest_get_server(), $runRequest);
    $this->tracker->recordInvalidInput($error, 'abc', 'mailpoet/get-newsletter-draft');
    $this->tracker->flush();
    $event = [
      'ability_name' => 'mailpoet__get-newsletter-draft',
      'outcome' => 'error',
      'error_code' => 'ability_invalid_input',
      'channel' => 'other',
    ];
    $restEvent = array_merge($event, ['channel' => 'rest']);
    verify($this->getSentProps())->equals([$event, $event, $restEvent, $restEvent]);
  }

  public function testItRecordsAnExceptionAndRethrowsIt(): void {
    $callback = $this->tracker->wrapExecuteCallback('mailpoet/test-ability', function () {
      throw new \RuntimeException('Failed');
    });
    try {
      $callback();
      $this->fail('The exception was not rethrown.');
    } catch (\RuntimeException $e) {
      verify($e->getMessage())->equals('Failed');
    }
    $error = $this->tracker->wrapExecuteCallback('mailpoet/test-ability', function () {
      return new \WP_Error('not a code');
    });
    $error();
    $this->tracker->flush();

    verify($this->getSentProps())->equals([
      ['ability_name' => 'mailpoet__test-ability', 'outcome' => 'error', 'error_code' => 'exception', 'channel' => 'other'],
      ['ability_name' => 'mailpoet__test-ability', 'outcome' => 'error', 'error_code' => 'other', 'channel' => 'other'],
    ]);
  }

  public function testItRecordsOutputThatFailsValidation(): void {
    // Called directly, because WordPress before 7.1 doesn't apply the filter.
    $error = new \WP_Error('ability_invalid_output');
    verify($this->tracker->recordInvalidOutput($error, [], 'mailpoet/get-sending-status'))->same($error);
    $this->tracker->recordInvalidOutput(false, [], 'mailpoet/get-sending-status');
    $this->tracker->recordInvalidOutput(new \WP_Error(), [], 'mailpoet/get-sending-status');
    $this->tracker->recordInvalidOutput(true, [], 'mailpoet/get-sending-status');
    $this->tracker->flush();

    $event = [
      'ability_name' => 'mailpoet__get-sending-status',
      'outcome' => 'error',
      'error_code' => 'ability_invalid_output',
      'channel' => 'other',
    ];
    verify($this->getSentProps())->equals([$event, $event]);
  }

  public function testItSendsTheChannelOfMcpCronAndRestCalls(): void {
    $callback = $this->tracker->wrapExecuteCallback('mailpoet/test-ability', function () {
      return new \WP_Error('mailpoet_test_error');
    });
    $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] = '2025-06-18';
    try {
      $callback();
    } finally {
      unset($_SERVER['HTTP_MCP_PROTOCOL_VERSION']);
    }
    add_filter('wp_doing_cron', '__return_true');
    $callback();
    remove_filter('wp_doing_cron', '__return_true');
    // WordPress matches REST routes case-insensitively, so this route runs the ability too.
    apply_filters('rest_pre_dispatch', null, rest_get_server(), new \WP_REST_Request('GET', '/WP-Abilities/v1/abilities/mailpoet/test-ability/RUN'));
    $callback();
    // The MCP adapter's STDIO server sends no MCP headers.
    verify(apply_filters('mcp_adapter_pre_tool_call', ['id' => 1]))->equals(['id' => 1]);
    $callback();
    $this->tracker->flush();

    verify(array_column($this->getSentProps(), 'channel'))->equals(['mcp', 'cron', 'rest', 'mcp']);
  }

  public function testItSendsNothingWithoutAnalyticsConsent(): void {
    $this->diContainer->get(SettingsController::class)->set('analytics', ['enabled' => '']);
    $this->loginAsAdmin();
    $this->getAbility('mailpoet/get-sending-status')->execute();
    $this->getAbility('mailpoet/get-newsletter-draft')->execute(['id' => 999999]);
    // Invalid input doesn't run the permission check (a capability check) again either.
    $permissionChecks = 0;
    $countPermissionChecks = function ($result) use (&$permissionChecks) {
      $permissionChecks++;
      return $result;
    };
    add_filter('user_has_cap', $countPermissionChecks);
    $this->tracker->recordInvalidInput(new \WP_Error('ability_invalid_input'), 'abc', 'mailpoet/get-newsletter-draft');
    remove_filter('user_has_cap', $countPermissionChecks);
    $this->tracker->flush();

    verify($permissionChecks)->equals(0);
    verify($this->requests)->arrayCount(0);
  }

  public function testItSendsAtMost25EventsPerRequest(): void {
    $callback = $this->tracker->wrapExecuteCallback('mailpoet/test-ability', function () {
      return new \WP_Error('mailpoet_test_error');
    });
    for ($i = 0; $i < 26; $i++) {
      $callback();
    }
    $this->tracker->flush();

    verify($this->requests)->arrayCount(25);
  }

  private function clearRequests(): void {
    $this->requests = [];
  }

  private function getAbility(string $name): \WP_Ability {
    $ability = wp_get_ability($name);
    $this->assertInstanceOf(\WP_Ability::class, $ability, $name);
    return $ability;
  }

  private function loginAsAdmin(): void {
    $userId = $this->tester->createWordPressUser('ability-tracking-admin@example.com', 'administrator');
    wp_set_current_user($userId);
  }

  private function getSentProps(): array {
    return array_map(function (array $request): array {
      $body = json_decode($request['args']['body'], true);
      $this->assertIsArray($body);
      $this->assertIsArray($body['commonProps']);
      $props = $body['commonProps'];
      // Checked in full in testItSendsAnEventForASuccessfulCall.
      unset($props['public_id'], $props['is_test']);
      return $props;
    }, $this->requests);
  }
}
