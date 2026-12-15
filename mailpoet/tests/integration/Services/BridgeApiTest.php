<?php declare(strict_types = 1);

namespace MailPoet\Services\Bridge;

use MailPoet\Entities\LogEntity;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Logging\LogRepository;
use MailPoet\Mailer\MailerError;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Monolog\Logger;
use PHPUnit\Framework\MockObject\MockObject;
use WP_Error;

require_once('BridgeTestMockAPI.php');

class BridgeApiTest extends \MailPoetTest {

  /** @var API */
  private $api;

  /** @var WPFunctions & MockObject */
  private $wpMock;

  /** @var LogRepository */
  private $logRepository;

  public function _before() {
    parent::_before();
    $this->wpMock = $this->createMock(WPFunctions::class);
    // This is to ensure that the logger is recreated with the new logging level
    LoggerFactory::getInstance()->clearLoggerInstances();
    (SettingsController::getInstance())->set('logging', 'everything');
    $this->api = new API('test-api-key', $this->wpMock);
    $this->logRepository = $this->diContainer->get(LogRepository::class);
  }

  public function _after() {
    parent::_after();
    // Clear the logger instances for next tests
    LoggerFactory::getInstance()->clearLoggerInstances();
    (SettingsController::getInstance())->set('logging', 'errors');
  }

  public function testItDoesntLogsWhenPremiumKeyCheckPass() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn('');
    $this->api->checkPremiumKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(0);
  }

  public function testItLogsWhenPremiumKeyCheckFails() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(401);
    $this->wpMock
      ->expects($this->once())
      ->method('homeUrl')
      ->willReturn('www.home-example.com');
    $this->api->checkPremiumKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::INFO);
    verify($errorLog->getMessage())->stringContainsString('premium.INFO:');
    verify($errorLog->getMessage())->stringContainsString('www.home-example.com');
    verify($errorLog->getMessage())->stringContainsString('The server answered with HTTP code 401 (key-validation.failed).');
    verify($errorLog->getMessage())->stringContainsString('"key_type":"premium"');
  }

  public function testItDoesntLogsWhenMssKeyCheckPass() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn('');
    $this->api->checkMSSKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(0);
  }

  public function testItLogsWhenMssKeyCheckFails() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(401);
    $this->wpMock
      ->expects($this->once())
      ->method('homeUrl')
      ->willReturn('www.home-example.com');
    $this->api->checkMSSKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::INFO);
    verify($errorLog->getMessage())->stringContainsString('mss.INFO:');
    verify($errorLog->getMessage())->stringContainsString('www.home-example.com');
    verify($errorLog->getMessage())->stringContainsString('The server answered with HTTP code 401 (key-validation.failed).');
    verify($errorLog->getMessage())->stringContainsString('"key_type":"mss"');
  }

  public function testItLogsAKeyCheckWithAServerErrorAsAnError() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(503);
    $this->api->checkMSSKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('The server answered with HTTP code 503 (key-validation.failed).');
  }

  public function testItLogsTheReasonWhenAKeyCheckGetsNoAnswer() {
    $this->wpMock->method('wpRemotePost')->willReturn(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
    $this->wpMock->method('isWpError')->willReturn(true);
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn('');
    $this->api->checkMSSKey();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('cURL error 28: Operation timed out');
  }

  public function testItCanGetSenderDomains() {
    $domainResult = BridgeTestMockAPI::VERIFIED_DOMAIN_RESPONSE;
    $domainResult['domain'] = 'mailpoet.com';
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn(json_encode([$domainResult]));
    $result = $this->api->getAuthorizedSenderDomains();
    verify($result)->equals([$domainResult]);
  }

  public function testItReturnsNullIfCantGetSenderDomains() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(400);
    $result = $this->api->getAuthorizedSenderDomains();
    verify($result)->null();
  }

  public function testGetDomainsLogsErrorWhenResponseHasUnexpectedFormat() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn('trololo');
    $this->api->getAuthorizedSenderDomains();
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('getAuthorizedSenderDomains API response was not in expected format. MailPoet could not read it.');
    verify($errorLog->getMessage())->stringContainsString('trololo');
  }

  public function testItCanCreateSenderDomain() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(201);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn(json_encode(BridgeTestMockAPI::VERIFIED_DOMAIN_RESPONSE));
    $result = $this->api->createAuthorizedSenderDomain('mailpoet.com');
    verify($result)->equals(BridgeTestMockAPI::VERIFIED_DOMAIN_RESPONSE);
  }

  public function testCreateDomainLogsErrorWhenResponseHasUnexpectedFormat() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(201);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn('trololo');
    $result = $this->api->createAuthorizedSenderDomain('mailpoet.com');
    verify($result)->equals([]);
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('createAuthorizedSenderDomain API response was not in expected format. MailPoet could not read it.');
    verify($errorLog->getMessage())->stringContainsString('trololo');
  }

  public function testCantCreateSenderDomainWhichExists() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(403);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn(json_encode(['error' => 'This domain was already added to the list.']));
    $result = $this->api->createAuthorizedSenderDomain('existing.com');
    verify($result['status'])->equals(API::RESPONSE_STATUS_ERROR);
    verify($result['error'])->equals('This domain was already added to the list.');
  }

  public function testItFetchesBouncesReportWithIsoUtcRange() {
    $from = new \DateTimeImmutable('2026-06-15 23:59:59', new \DateTimeZone('UTC'));
    $to = new \DateTimeImmutable('2026-06-16 23:59:59', new \DateTimeZone('UTC'));
    // The endpoint returns recipients as {email, type} objects; getBouncesReport
    // flattens them to plain email addresses.
    $wireReport = ['recipients' => [['email' => 'bob@example.com', 'type' => 'hard']], 'page' => 2, 'has_more' => false];
    $flattenedReport = ['recipients' => ['bob@example.com'], 'page' => 2, 'has_more' => false];
    $this->wpMock
      ->expects($this->once())
      ->method('addQueryArg')
      ->with(
        [
          'from' => '2026-06-15T23:59:59Z',
          'to' => '2026-06-16T23:59:59Z',
          'p' => 2,
        ],
        $this->api->urlBouncesReport
      )
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn((string)json_encode($wireReport));
    verify($this->api->getBouncesReport($from, $to, 2))->equals($flattenedReport);
  }

  public function testItConvertsBouncesReportRangeToUtc() {
    $from = new \DateTimeImmutable('2026-06-16 01:59:59', new \DateTimeZone('+02:00'));
    $to = new \DateTimeImmutable('2026-06-17 01:59:59', new \DateTimeZone('+02:00'));
    $this->wpMock
      ->expects($this->once())
      ->method('addQueryArg')
      ->with(
        [
          'from' => '2026-06-15T23:59:59Z',
          'to' => '2026-06-16T23:59:59Z',
          'p' => 1,
        ],
        $this->api->urlBouncesReport
      )
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->method('wpRemoteRetrieveBody')
      ->willReturn((string)json_encode(['recipients' => [], 'page' => 1, 'has_more' => false]));
    $this->api->getBouncesReport($from, $to);
  }

  public function testItThrowsWithTheResponseCodeWhenBouncesReportRequestFails() {
    $from = new \DateTimeImmutable('2026-06-15 23:59:59', new \DateTimeZone('UTC'));
    $to = new \DateTimeImmutable('2026-06-16 23:59:59', new \DateTimeZone('UTC'));
    $this->wpMock
      ->method('addQueryArg')
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(500);

    $this->expectException(BouncesReportException::class);
    $this->expectExceptionCode(500);
    $this->api->getBouncesReport($from, $to);
  }

  public function testItCarriesTheKeyRejectionCodeOnTheBouncesReportException() {
    $from = new \DateTimeImmutable('2026-06-15 23:59:59', new \DateTimeZone('UTC'));
    $to = new \DateTimeImmutable('2026-06-16 23:59:59', new \DateTimeZone('UTC'));
    $this->wpMock
      ->method('addQueryArg')
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(API::RESPONSE_CODE_KEY_INVALID);
    $this->wpMock
      ->method('wpRemoteRetrieveBody')
      ->willReturn('No valid API key provided');

    // The caller can only tell a dead key from a transient outage if the status
    // survives; a deleted key must not read as a retryable failure.
    try {
      $this->api->getBouncesReport($from, $to);
      $this->fail('Expected a BouncesReportException.');
    } catch (BouncesReportException $e) {
      verify($e->getCode())->equals(API::RESPONSE_CODE_KEY_INVALID);
    }

    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('getBouncesReport API call failed. MailPoet did not get the bounces report from the MailPoet Sending Service.');
  }

  public function testItThrowsWithoutACodeWhenBouncesReportPayloadIsMalformed() {
    $from = new \DateTimeImmutable('2026-06-15 23:59:59', new \DateTimeZone('UTC'));
    $to = new \DateTimeImmutable('2026-06-16 23:59:59', new \DateTimeZone('UTC'));
    $this->wpMock
      ->method('addQueryArg')
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    // Valid JSON, but missing has_more: a 200 must not be treated as a complete
    // empty page that advances the report window.
    $this->wpMock
      ->method('wpRemoteRetrieveBody')
      ->willReturn((string)json_encode(['recipients' => [['email' => 'bob@example.com', 'type' => 'hard']], 'page' => 1]));

    // A malformed body is not a key problem, so it carries no status: the caller
    // must treat it as transient and retry the same window.
    try {
      $this->api->getBouncesReport($from, $to);
      $this->fail('Expected a BouncesReportException.');
    } catch (BouncesReportException $e) {
      verify($e->getCode())->equals(0);
    }

    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('getBouncesReport API response was not in expected format. MailPoet could not read it.');
  }

  public function testItRejectsBouncesReportRecipientsWithoutAnEmail() {
    $from = new \DateTimeImmutable('2026-06-15 23:59:59', new \DateTimeZone('UTC'));
    $to = new \DateTimeImmutable('2026-06-16 23:59:59', new \DateTimeZone('UTC'));
    $this->wpMock
      ->method('addQueryArg')
      ->willReturn('https://bridge.example/report');
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    // A recipient missing the email key (e.g. the pre-{email,type} string shape)
    // must be rejected rather than silently dropped.
    $this->wpMock
      ->method('wpRemoteRetrieveBody')
      ->willReturn((string)json_encode(['recipients' => ['bob@example.com'], 'page' => 1, 'has_more' => false]));

    $this->expectException(BouncesReportException::class);
    $this->api->getBouncesReport($from, $to);
  }

  public function testVerifyDomainLogsErrorWhenResponseHasUnexpectedFormat() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(200);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemoteRetrieveBody')
      ->willReturn('trololo');
    $result = $this->api->verifyAuthorizedSenderDomain('mailpoet.com');
    verify($result)->equals([]);
    $logs = $this->logRepository->findAll();
    verify($logs)->arrayCount(1);
    $errorLog = $logs[0];
    $this->assertInstanceOf(LogEntity::class, $errorLog);
    verify($errorLog->getLevel())->equals(Logger::ERROR);
    verify($errorLog->getMessage())->stringContainsString('verifyAuthorizedSenderDomain API response was not in expected format. MailPoet could not read it.');
    verify($errorLog->getMessage())->stringContainsString('trololo');
  }

  public function testItSendsRenderedMessagesToTheMessagesEndpoint() {
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemotePost')
      ->with($this->equalTo($this->api->urlMessages))
      ->willReturn([]);
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(201);

    $result = $this->api->sendMessages([
      ['to' => ['address' => 'john@example.com', 'name' => 'John'], 'subject' => 'Hello'],
    ]);
    verify($result['status'])->equals(API::RESPONSE_STATUS_OK);
  }

  public function testItSendsTemplateBatchesToTheTemplateMessagesEndpoint() {
    $this->wpMock->method('applyFilters')->willReturnArgument(1);
    $this->wpMock
      ->expects($this->once())
      ->method('wpRemotePost')
      ->with(
        $this->equalTo($this->api->urlTemplateMessages),
        $this->callback(function (array $params): bool {
          return $params['timeout'] === API::TEMPLATE_BATCH_REQUEST_TIMEOUT;
        })
      )
      ->willReturn([]);
    $this->wpMock
      ->method('wpRemoteRetrieveResponseCode')
      ->willReturn(201);

    $result = $this->api->sendTemplateMessages([
      'format' => API::SENDING_FORMAT_TEMPLATE_BATCH,
      'template' => ['subject' => 'Hello {{mailpoet_mss_1}}'],
      'messages' => [
        [
          'to' => ['address' => 'john@example.com', 'name' => 'John'],
          'substitutions' => [
            'subject' => ['{{mailpoet_mss_1}}' => 'John'],
            'html' => [],
            'text' => [],
          ],
        ],
      ],
    ]);
    verify($result['status'])->equals(API::RESPONSE_STATUS_OK);
  }

  public function testItReportsATimeoutAsTheErrorType() {
    $this->wpMock->method('wpRemotePost')->willReturn(new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received'));
    $this->wpMock->method('isWpError')->willReturn(true);

    $result = $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);

    verify($result['status'])->equals(API::SENDING_STATUS_CONNECTION_ERROR);
    verify($result['error_type'] ?? null)->equals(MailerError::ERROR_TYPE_TIMEOUT);
  }

  public function testItReportsOtherFailedRequestsAsConnectionErrors() {
    $this->wpMock->method('wpRemotePost')->willReturn(new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host: public-api.wordpress.com'));
    $this->wpMock->method('isWpError')->willReturn(true);

    $result = $this->api->sendMessages([['to' => ['address' => 'test@example.com']]]);

    verify($result['status'])->equals(API::SENDING_STATUS_CONNECTION_ERROR);
    verify($result['error_type'] ?? null)->equals(MailerError::ERROR_TYPE_CONNECTION);
  }

  public function testItReportsTheHttpStatusClassAsTheErrorType() {
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturnOnConsecutiveCalls(413, 503);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn('error');

    $result = $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);
    verify($result['status'])->equals(API::SENDING_STATUS_SEND_ERROR);
    verify($result['error_type'] ?? null)->equals(MailerError::ERROR_TYPE_HTTP_4XX);

    $result = $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);
    verify($result['status'])->equals(API::SENDING_STATUS_SEND_ERROR);
    verify($result['error_type'] ?? null)->equals(MailerError::ERROR_TYPE_HTTP_5XX);
  }

  public function testItStoresMaxMessagesPerRequestFromSuccessResponse() {
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(201);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn((string)json_encode([
      'message' => 'Messages queued successfully',
      'max_messages_per_request' => 250,
    ]));

    $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);

    verify((int)SettingsController::getInstance()->get(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST))->equals(250);
  }

  public function testItStoresMaxMessagesPerRequestFromErrorResponse() {
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(400);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn((string)json_encode([
      'code' => 'validation_error',
      'message' => 'nope',
      'max_messages_per_request' => 175,
      'data' => ['status' => 400],
    ]));

    $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);

    verify((int)SettingsController::getInstance()->get(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST))->equals(175);
  }

  public function testItKeepsStoredMaxMessagesPerRequestWhenTheResponseIsUnusable() {
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(201);
    $unusableBodies = ['not json', '{}', '{"max_messages_per_request":0}', '{"max_messages_per_request":"soon"}', ''];
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturnOnConsecutiveCalls(...$unusableBodies);
    SettingsController::getInstance()->set(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST, 250);

    foreach ($unusableBodies as $body) {
      $this->api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);
      verify((int)SettingsController::getInstance()->get(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST))->equals(250);
    }
  }

  public function testItIgnoresMaxMessagesPerRequestForNonTemplatedSends() {
    $settings = $this->createMock(SettingsController::class);
    $settings->expects($this->never())->method('set');
    $api = new API('test-api-key', $this->wpMock, $settings);
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(201);
    // The limit advertised by the plain /messages endpoint must not be
    // persisted, it would wrongly cap templated batch sizes.
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn((string)json_encode(['max_messages_per_request' => 50]));

    $api->sendMessages([['to' => ['address' => 'test@example.com']]]);
  }

  public function testItDoesNotRewriteMaxMessagesPerRequestWhenUnchanged() {
    $settings = $this->createMock(SettingsController::class);
    $settings->method('get')->with(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST)->willReturn(250);
    $settings->expects($this->never())->method('set');
    $api = new API('test-api-key', $this->wpMock, $settings);
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(201);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn((string)json_encode(['max_messages_per_request' => 250]));

    $api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);
  }

  public function testItUpdatesMaxMessagesPerRequestWhenChanged() {
    $settings = $this->createMock(SettingsController::class);
    $settings->method('get')->with(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST)->willReturn(250);
    $settings->expects($this->once())->method('set')->with(API::SETTING_KEY_MAX_MESSAGES_PER_REQUEST, 300);
    $api = new API('test-api-key', $this->wpMock, $settings);
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(201);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn((string)json_encode(['max_messages_per_request' => 300]));

    $api->sendTemplateMessages(['format' => API::SENDING_FORMAT_TEMPLATE_BATCH, 'messages' => []]);
  }

  public function testItReturnsTheReviewStatusFromTheBridge() {
    $this->wpMock->expects($this->once())
      ->method('wpRemotePost')
      ->with(
        'https://public-api.wordpress.com/wpcom/v2/mailpoet-bridge/v2/review_status',
        $this->callback(function (array $params): bool {
          return $params['method'] === 'GET' && $params['headers']['Authorization'] === 'Basic ' . base64_encode('api:test-api-key');
        })
      )
      ->willReturn(['response']);
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn(200);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn('{"review":{"status":"question","reason":null,"since":"2026-11-20T10:00:00.000Z"}}');

    $review = $this->api->getReviewStatus();
    $this->assertInstanceOf(ReviewStatus::class, $review);
    $this->assertSame('question', $review->getStatus());
  }

  /**
   * @dataProvider unusableReviewStatusAnswers
   */
  public function testItReturnsNoReviewStatusWithoutAUsableAnswer(int $code, string $body) {
    $this->wpMock->method('wpRemoteRetrieveResponseCode')->willReturn($code);
    $this->wpMock->method('wpRemoteRetrieveBody')->willReturn($body);
    $this->assertNull($this->api->getReviewStatus());
  }

  public static function unusableReviewStatusAnswers(): array {
    return [
      'route not released yet' => [404, '{"code":"rest_no_route"}'],
      'error with a review-like body' => [500, '{"review":{"status":"reviewing","reason":null,"since":null}}'],
      'not JSON' => [200, '<html>'],
      'not in review' => [200, '{"review":null}'],
    ];
  }
}
