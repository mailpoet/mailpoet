<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Services\Bridge;

use MailPoet\Config\Env;
use MailPoet\Logging\LoggerFactory;
use MailPoet\Mailer\MailerError;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;
use MailPoetVendor\Monolog\Logger;
use WP_Error;

class API {
  const RESPONSE_STATUS_OK = 'ok';
  const RESPONSE_STATUS_ERROR = 'error';
  const SENDING_STATUS_CONNECTION_ERROR = 'connection_error';
  const SENDING_STATUS_SEND_ERROR = 'send_error';

  const REQUEST_TIMEOUT = 10; // seconds
  // One templated request sends a whole batch, so the service may need more time to process it.
  // The value is the same as the cron daemon's execution limit (CronHelper::DAEMON_EXECUTION_LIMIT):
  // a request that needs more time would not fit into one cron run anyway. When it times out, the
  // connection error halves the batch size for the next attempt.
  const TEMPLATE_BATCH_REQUEST_TIMEOUT = 20; // seconds

  // Wire-format identifier of the templated batch payload, expected by the template-messages endpoint.
  public const SENDING_FORMAT_TEMPLATE_BATCH = 'template_batch_v1';

  // ISO 8601 in UTC, e.g. 2026-06-15T23:59:59Z. The bounces report endpoint
  // parses the `from`/`to` parameters with `new DateTime($value, UTC)`.
  const BOUNCES_REPORT_DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

  const RESPONSE_CODE_KEY_INVALID = 401;
  const RESPONSE_CODE_STATS_SAVED = 204;
  const RESPONSE_CODE_CREATED = 201;
  const RESPONSE_CODE_INTERNAL_SERVER_ERROR = 500;
  const RESPONSE_CODE_BAD_GATEWAY = 502;
  const RESPONSE_CODE_TEMPORARY_UNAVAILABLE = 503;
  const RESPONSE_CODE_GATEWAY_TIMEOUT = 504;
  const RESPONSE_CODE_NOT_ARRAY = 422;
  const RESPONSE_CODE_PAYLOAD_TOO_BIG = 413;
  const RESPONSE_CODE_PAYLOAD_ERROR = 400;
  const RESPONSE_CODE_CAN_NOT_SEND = 403;

  // Bridge messages from https://github.com/mailpoet/services-bridge/blob/master/api/messages.rb
  public const ERROR_MESSAGE_BANNED = 'Key is valid, but the action is forbidden';
  public const ERROR_MESSAGE_INVALID_FROM = 'The email address is not authorized';
  public const ERROR_MESSAGE_PENDING_APPROVAL = 'Key is valid, but not approved yet; you can send only to authorized email addresses at the moment';
  public const ERROR_MESSAGE_DMRAC = "Email violates Sender Domain's DMARC policy. Please set up sender authentication.";
  public const ERROR_MESSAGE_BULK_EMAIL_FORBIDDEN = 'Please update the plugin and add/update your sender domain (refer to https://account.mailpoet.com/sender_domains)';
  // Bridge message from https://github.com/mailpoet/services-bridge/blob/master/extensions/authentication/basic_strategy.rb
  public const ERROR_MESSAGE_UNAUTHORIZED = 'No valid API key provided';
  public const ERROR_MESSAGE_INSUFFICIENT_PRIVILEGES = 'Insufficient privileges';
  public const ERROR_MESSAGE_EMAIL_VOLUME_LIMIT_REACHED = 'Email volume limit reached';
  public const ERROR_MESSAGE_SUBSCRIBERS_LIMIT_REACHED = 'Subscribers limit reached';
  // Proxy request `authorized_email_address` from shop https://github.com/mailpoet/shop/blob/master/routes/hooks/sending/v1/index.js#L65
  public const ERROR_MESSAGE_AUTHORIZED_EMAIL_NO_FREE = 'You cannot use a free email address. Please use an address from your website’s domain, for example.';
  public const ERROR_MESSAGE_AUTHORIZED_EMAIL_INVALID = 'Invalid email.';
  public const ERROR_MESSAGE_AUTHORIZED_EMAIL_ALREADY_ADDED = 'This email was already added to the list.';
  // Proxy request `sender_domain_verify` from shop https://github.com/mailpoet/shop/blob/master/routes/hooks/sending/v1/index.js#L137
  public const ERROR_MESSAGE_AUTHORIZED_DOMAIN_VERIFY_NOT_FOUND = 'Domain not found';
  public const ERROR_MESSAGE_AUTHORIZED_DOMAIN_VERIFY_FAILED = 'Some DNS records were not set up correctly. Please check the records again. You may need to wait up to 24 hours for DNS changes to propagate.';
  // Proxy request `sender_domain` from shop https://github.com/mailpoet/shop/blob/master/routes/hooks/sending/v1/index.js#L65
  public const ERROR_MESSAGE_SENDER_DOMAIN_INVALID = 'Invalid domain. Please enter a valid domain name.';
  public const ERROR_MESSAGE_SENDER_DOMAIN_ALREADY_ADDED = 'This domain was already added to the list.';

  public const KEY_CHECK_TYPE_PREMIUM = 'premium';
  public const KEY_CHECK_TYPE_MSS = 'mss';

  // Server-advertised ceiling on messages per request, returned by the
  // template-messages endpoint. Persisted so the sending worker can cap batches.
  public const SETTING_KEY_MAX_MESSAGES_PER_REQUEST = 'sending_service_max_messages_per_request';

  private $apiKey;
  private $wp;
  /** @var SettingsController */
  private $settings;
  /** @var LoggerFactory */
  private $loggerFactory;
  /** @var mixed|null It is an instance of \CurlHandle in PHP8 and above but a resource in PHP7 */
  private $curlHandle = null;

  // Endpoints registered directly on the WPCOM mailpoet-bridge plugin and called
  // there, not proxied through bridge.mailpoet.com like the v0 and v1 ones. They
  // accept the same `Basic api:<key>` header that auth() produces.
  private const API_BASE_URL_V2 = 'https://public-api.wordpress.com/wpcom/v2/mailpoet-bridge/v2';

  public $urlMe = 'https://bridge.mailpoet.com/api/v0/me';
  public $urlPremium = 'https://bridge.mailpoet.com/api/v0/premium';
  public $urlMessages = 'https://bridge.mailpoet.com/api/v0/messages';
  // The two endpoints called directly on WPCOM, see API_BASE_URL_V2. Templated batch
  // sending is sendTemplateMessages(); urlMessages stays on bridge.mailpoet.com and
  // still serves the transactional/test/non-bulk sends that post fully rendered messages.
  public $urlTemplateMessages = self::API_BASE_URL_V2 . '/template-messages';
  // Bounced recipients report, see getBouncesReport().
  public $urlBouncesReport = self::API_BASE_URL_V2 . '/bounces/report';
  // Where the review of a plan that is not approved yet stands, see getReviewStatus().
  public $urlReviewStatus = self::API_BASE_URL_V2 . '/review_status';
  public $urlStats = 'https://bridge.mailpoet.com/api/v0/stats';
  public $urlAuthorizedEmailAddresses = 'https://bridge.mailpoet.com/api/v1/authorized_email_address';
  public $urlAuthorizedSenderDomains = 'https://bridge.mailpoet.com/api/v1/sender_domain';
  public $urlAuthorizedSenderDomainVerification = 'https://bridge.mailpoet.com/api/v1/sender_domain_verify';

  public function __construct(
    $apiKey,
    $wp = null,
    ?SettingsController $settings = null
  ) {
    $this->setKey($apiKey);
    if (is_null($wp)) {
      $this->wp = new WPFunctions();
    } else {
      $this->wp = $wp;
    }
    $this->settings = $settings ?? SettingsController::getInstance();
    $this->loggerFactory = LoggerFactory::getInstance();
  }

  public function checkMSSKey() {
    return $this->checkKey(self::KEY_CHECK_TYPE_MSS);
  }

  public function checkPremiumKey() {
    return $this->checkKey(self::KEY_CHECK_TYPE_PREMIUM);
  }

  private function checkKey(string $keyCheckType): array {
    if ($keyCheckType === self::KEY_CHECK_TYPE_PREMIUM) {
      $apiUrl = $this->urlPremium;
    } else {
      $apiUrl = $this->urlMe;
    }
    $result = $this->request(
      $apiUrl,
      ['site' => strtolower(WPFunctions::get()->homeUrl())]
    );

    $errorMessage = null;
    $code = $this->wp->wpRemoteRetrieveResponseCode($result);
    switch ($code) {
      case 200:
        $body = $this->wp->wpRemoteRetrieveBody($result);
        if ($body) {
          $body = json_decode($body, true);
        }
        break;
      default:
        $body = null;
        $errorMessage = $this->wp->wpRemoteRetrieveBody($result);
        $reason = $this->wp->isWpError($result) ? $result->get_error_message() : $errorMessage;
        $this->logKeyCheckError((int)$code, $keyCheckType, mb_substr((string)$reason, 0, 500));
        break;
    }

    return ['code' => $code, 'data' => $body, 'error_message' => $errorMessage];
  }

  /**
   * This method logs data from 'requests-curl.after_request' hook.
   * The hook is mostly called with two parameters but sometimes only with one.
   */
  public function logCurlInformation($headers, $info = null) {
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_MSS)->info(
      'A request to the MailPoet Sending Service finished (requests-curl.after_request).',
      ['headers' => $headers, 'curl_info' => $info]
    );
  }

  public function setCurlHandle($handle) {
    $this->curlHandle = $handle;
  }

  public function sendMessages($messageBody) {
    return $this->postMessages($this->urlMessages, $messageBody, self::REQUEST_TIMEOUT);
  }

  /**
   * One shared template plus a substitution map per recipient, in the SENDING_FORMAT_TEMPLATE_BATCH
   * shape composed by the MailPoet mailer method. Only this endpoint advertises the per-request
   * ceiling, so only its responses feed the persisted maximum.
   *
   * @param array<string, mixed> $batchBody
   */
  public function sendTemplateMessages(array $batchBody) {
    return $this->postMessages($this->urlTemplateMessages, $batchBody, self::TEMPLATE_BATCH_REQUEST_TIMEOUT, true);
  }

  /**
   * @param mixed $messageBody
   * @return array{status: string, message?: string, code?: int, error?: mixed, error_type?: string}
   */
  private function postMessages(string $url, $messageBody, int $timeout, bool $advertisesMaxMessagesPerRequest = false): array {
    $this->curlHandle = null;
    add_action('requests-curl.before_request', [$this, 'setCurlHandle'], 10, 1);
    add_action('requests-curl.after_request', [$this, 'logCurlInformation'], 10, 2);
    $result = $this->request($url, $messageBody, 'POST', $timeout);
    remove_action('requests-curl.after_request', [$this, 'logCurlInformation']);
    remove_action('requests-curl.before_request', [$this, 'setCurlHandle']);
    if ($this->wp->isWpError($result)) {
      $this->logCurlError($result);
      return [
        'status' => self::SENDING_STATUS_CONNECTION_ERROR,
        'message' => $result->get_error_message(),
        'error_type' => $this->isTimeout($result) ? MailerError::ERROR_TYPE_TIMEOUT : MailerError::ERROR_TYPE_CONNECTION,
      ];
    }

    $responseCode = $this->wp->wpRemoteRetrieveResponseCode($result);
    $responseBody = $this->wp->wpRemoteRetrieveBody($result);
    if ($advertisesMaxMessagesPerRequest) {
      $this->storeMaxMessagesPerRequest($responseBody);
    }
    if ($responseCode !== 201) {
      $response = $responseBody ?: $this->wp->wpRemoteRetrieveResponseMessage($result);
      $statusCode = (int)$responseCode;
      $errorResponse = $this->createErrorResponse($statusCode, $response, self::SENDING_STATUS_SEND_ERROR);
      if ($statusCode >= 500) {
        $errorResponse['error_type'] = MailerError::ERROR_TYPE_HTTP_5XX;
      } elseif ($statusCode >= 400) {
        $errorResponse['error_type'] = MailerError::ERROR_TYPE_HTTP_4XX;
      }
      return $errorResponse;
    }
    return ['status' => self::RESPONSE_STATUS_OK];
  }

  private function isTimeout(WP_Error $error): bool {
    // WordPress reports cURL failures as "cURL error <number>: <description>"; 28 is CURLE_OPERATION_TIMEDOUT.
    return strpos($error->get_error_message(), 'cURL error 28:') === 0;
  }

  /**
   * The template-messages endpoint advertises its current per-request ceiling in
   * its responses. Persist it whenever it changes so the sending worker can stay
   * within the server-imposed limit.
   *
   * @param mixed $responseBody
   */
  private function storeMaxMessagesPerRequest($responseBody): void {
    if (!is_string($responseBody) || $responseBody === '') {
      return;
    }
    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded) || !isset($decoded['max_messages_per_request'])) {
      return;
    }
    $advertised = $decoded['max_messages_per_request'];
    if (!is_numeric($advertised) || (int)$advertised <= 0) {
      return;
    }
    $max = (int)$advertised;
    $current = $this->settings->get(self::SETTING_KEY_MAX_MESSAGES_PER_REQUEST);
    if (is_numeric($current) && (int)$current === $max) {
      return;
    }
    $this->settings->set(self::SETTING_KEY_MAX_MESSAGES_PER_REQUEST, $max);
  }

  /**
   * Fetch a single page of bounced recipients reported between $from and $to.
   *
   * Mirrors the WordPress-registered `GET bounces/report` endpoint: required
   * `from`/`to` datetime range, 1-based `p` pagination, and a response of the
   * shape `{ recipients: array<{email: string, type: string}>, page: int,
   * has_more: bool }`. The returned `recipients` are flattened to their email
   * addresses so callers receive a plain list of strings.
   *
   * @return array{recipients: string[], page: int, has_more: bool}
   * @throws BouncesReportException The response status is carried on the
   *   exception code so callers can distinguish a rejected key (401/403), which
   *   no amount of retrying will fix, from a transient failure.
   */
  public function getBouncesReport(\DateTimeInterface $from, \DateTimeInterface $to, int $page = 1): array {
    $utc = new \DateTimeZone('UTC');
    $fromUtc = (new \DateTimeImmutable('@' . $from->getTimestamp()))->setTimezone($utc);
    $toUtc = (new \DateTimeImmutable('@' . $to->getTimestamp()))->setTimezone($utc);

    $url = $this->wp->addQueryArg(
      [
        'from' => $fromUtc->format(self::BOUNCES_REPORT_DATE_FORMAT),
        'to' => $toUtc->format(self::BOUNCES_REPORT_DATE_FORMAT),
        'p' => $page,
      ],
      $this->urlBouncesReport
    );

    $result = $this->request($url, null, 'GET');
    $responseCode = (int)$this->wp->wpRemoteRetrieveResponseCode($result);
    if ($responseCode !== 200) {
      $isWpError = $this->wp->isWpError($result);
      $logData = [
        'code' => $responseCode,
        'error' => $isWpError ? $result->get_error_message() : $this->wp->wpRemoteRetrieveBody($result),
      ];
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error('getBouncesReport API call failed. MailPoet did not get the bounces report from the MailPoet Sending Service.', $logData);
      // The request never reached the service, so there is no status to report:
      // say so rather than describing it as "response code 0". The code stays 0
      // either way, which is what marks the failure as transient for callers.
      $message = $isWpError
        ? __('The bounces report request failed without a response', 'mailpoet')
        // translators: %d is the HTTP response code.
        : sprintf(__('The bounces report request failed with response code %d', 'mailpoet'), $responseCode);
      throw BouncesReportException::create()
        ->withCode($responseCode)
        ->withMessage($message);
    }
    $body = $this->wp->wpRemoteRetrieveBody($result);
    $data = json_decode($body, true);
    if (!$this->isValidBouncesReport($data)) {
      // A 200 with a malformed payload must not be treated as a successful empty
      // page: that would advance the report window and silently skip bounces.
      $this->logInvalidDataFormat('getBouncesReport', is_string($body) ? $body : null);
      throw BouncesReportException::create()
        ->withMessage(__('The bounces report response was not in the expected format', 'mailpoet'));
    }
    $data['recipients'] = array_map(
      function (array $recipient): string {
        return $recipient['email'];
      },
      $data['recipients']
    );
    return $data;
  }

  /**
   * @param mixed $data
   * @phpstan-assert-if-true array{recipients: array<array{email: string}>, page: int, has_more: bool} $data
   */
  private function isValidBouncesReport($data): bool {
    if (
      !is_array($data)
      || !isset($data['recipients'], $data['page'], $data['has_more'])
      || !is_array($data['recipients'])
      || !is_int($data['page'])
      || !is_bool($data['has_more'])
    ) {
      return false;
    }
    foreach ($data['recipients'] as $recipient) {
      if (!is_array($recipient) || !isset($recipient['email']) || !is_string($recipient['email'])) {
        return false;
      }
    }
    return true;
  }

  public function updateSubscriberCount($count): bool {
    $result = $this->request(
      $this->urlStats,
      ['subscriber_count' => (int)$count],
      'PUT'
    );
    $code = $this->wp->wpRemoteRetrieveResponseCode($result);
    $isSuccess = $code === self::RESPONSE_CODE_STATS_SAVED;
    if (!$isSuccess) {
      $logData = [
        'code' => $code,
        'error' => $this->wp->isWpError($result) ? $result->get_error_message() : null,
      ];
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error('Stats API call failed. The statistics request to the MailPoet Sending Service did not succeed.', $logData);
    }
    return $isSuccess;
  }

  /**
   * Returns null when the plan is not in review or the answer can't be used.
   */
  public function getReviewStatus(): ?ReviewStatus {
    $result = $this->request($this->urlReviewStatus, null, 'GET');
    if ($this->wp->wpRemoteRetrieveResponseCode($result) !== 200) {
      return null;
    }
    $data = json_decode($this->wp->wpRemoteRetrieveBody($result), true);
    return is_array($data) ? ReviewStatus::fromArray($data['review'] ?? null) : null;
  }

  public function getAuthorizedEmailAddresses(): ?array {
    $result = $this->request(
      $this->urlAuthorizedEmailAddresses,
      null,
      'GET'
    );
    if ($this->wp->wpRemoteRetrieveResponseCode($result) !== 200) {
      return null;
    }
    $data = json_decode($this->wp->wpRemoteRetrieveBody($result), true);
    return is_array($data) ? $data : null;
  }

  /**
   * Create Authorized Email Address
   *
   * @param string $emailAddress
   * @return array{status: string, code?: int, error?: string, message?: string}
   */
  public function createAuthorizedEmailAddress(string $emailAddress): array {
    $body = ['email' => $emailAddress];
    $result = $this->request(
      $this->urlAuthorizedEmailAddresses,
      $body
    );

    $responseCode = $this->wp->wpRemoteRetrieveResponseCode($result);

    if ($responseCode !== self::RESPONSE_CODE_CREATED) {
      $errorBody = $this->wp->wpRemoteRetrieveBody($result);
      $logData = [
        'code' => $responseCode,
        'error' => $this->wp->isWpError($result) ? $result->get_error_message() : $errorBody,
      ];
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error('CreateAuthorizedEmailAddress API call failed. MailPoet could not authorize the email address with the MailPoet Sending Service.', $logData);

      $errorResponseData = json_decode($errorBody, true);
      // translators: %d is the error code.
      $fallbackError = sprintf(__('An error has happened while performing a request, the server has responded with response code %d', 'mailpoet'), $responseCode);

      $error = is_array($errorResponseData) && isset($errorResponseData['error']) && is_string($errorResponseData['error'])
        ? $errorResponseData['error']
        : $fallbackError;
      return $this->createErrorResponse((int)$responseCode, $error);
    }

    return ['status' => self::RESPONSE_STATUS_OK];
  }

  /**
   * Get a list of sender domains
   * Fetched from API
   * @see https://github.com/mailpoet/services-bridge#sender-domains
   */
  public function getAuthorizedSenderDomains(): ?array {
    $result = $this->request(
      $this->urlAuthorizedSenderDomains,
      null,
      'GET'
    );
    if ($this->wp->wpRemoteRetrieveResponseCode($result) !== 200) {
      return null;
    }
    $rawData = $this->wp->wpRemoteRetrieveBody($result);
    $data = json_decode($rawData, true);
    if (!is_array($data)) {
      $this->logInvalidDataFormat('getAuthorizedSenderDomains', $rawData);
      return null;
    }
    return $data;
  }

  /**
   * Create Sender domain record
   * Done via API
   * Returns same response se sender_domain_verify @see https://github.com/mailpoet/services-bridge#verify-a-sender-domain
   */
  public function createAuthorizedSenderDomain(string $domain): array {
    $body = ['domain' => strtolower($domain)];
    $result = $this->request(
      $this->urlAuthorizedSenderDomains,
      $body
    );

    $responseCode = $this->wp->wpRemoteRetrieveResponseCode($result);
    $rawResponseBody = $this->wp->wpRemoteRetrieveBody($result);

    $responseBody = json_decode($rawResponseBody, true);

    if ($responseCode !== self::RESPONSE_CODE_CREATED) {
      $logData = [
        'code' => $responseCode,
        'error' => is_wp_error($result) ? $result->get_error_message() : $rawResponseBody,
      ];
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error('createAuthorizedSenderDomain API call failed. MailPoet could not add the sender domain to the MailPoet Sending Service.', $logData);

      // translators: %d will be replaced by an error code
      $fallbackError = sprintf(__('An error has happened while performing a request, the server has responded with response code %d', 'mailpoet'), $responseCode);

      $error = is_array($responseBody) && isset($responseBody['error']) && is_string($responseBody['error'])
        ? $responseBody['error']
        : $fallbackError;
      return $this->createErrorResponse((int)$responseCode, $error);
    }

    if (!is_array($responseBody)) {
      $this->logInvalidDataFormat('createAuthorizedSenderDomain', $rawResponseBody);
      return [];
    }

    $responseBody['status'] = self::RESPONSE_STATUS_OK;
    return $responseBody;
  }

  /**
   * Verify Sender Domain records
   * returns an Array of DNS response or an array of error
   * @see https://github.com/mailpoet/services-bridge#verify-a-sender-domain
   */
  public function verifyAuthorizedSenderDomain(string $domain): array {
    $url = $this->urlAuthorizedSenderDomainVerification . '/' . urlencode(strtolower($domain));
    $result = $this->request(
      $url,
      null
    );

    $responseCode = $this->wp->wpRemoteRetrieveResponseCode($result);
    $rawResponseBody = $this->wp->wpRemoteRetrieveBody($result);

    $responseBody = json_decode($rawResponseBody, true);
    if ($responseCode !== 200) {
      if ($responseCode === 400) {
        // we need to return the body as it is, but for consistency we add status and translated error message
        $response = is_array($responseBody) ? $responseBody : [];
        $response['status'] = self::RESPONSE_STATUS_ERROR;
        $errorMessage = isset($response['error']) && is_string($response['error']) ? $response['error'] : '';
        $response['message'] = $this->getTranslatedErrorMessage($errorMessage);
        return $response;
      }
      $logData = [
        'code' => $responseCode,
        'error' => $this->wp->isWpError($result) ? $result->get_error_message() : $rawResponseBody,
      ];
      $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error('verifyAuthorizedSenderDomain API call failed. MailPoet could not verify the sender domain with the MailPoet Sending Service.', $logData);

      // translators: %d will be replaced by an error code
      $fallbackError = sprintf(__('An error has happened while performing a request, the server has responded with response code %d', 'mailpoet'), $responseCode);

      $error = is_array($responseBody) && isset($responseBody['error']) && is_string($responseBody['error'])
        ? $responseBody['error']
        : $fallbackError;
      return $this->createErrorResponse((int)$responseCode, $error);
    }

    if (!is_array($responseBody)) {
      $this->logInvalidDataFormat('verifyAuthorizedSenderDomain', $rawResponseBody);
      return [];
    }

    $responseBody['status'] = self::RESPONSE_STATUS_OK;
    return $responseBody;
  }

  public function setKey($apiKey) {
    $this->apiKey = $apiKey;
  }

  public function getKey() {
    return $this->apiKey;
  }

  public function getTranslatedErrorMessage(string $errorMessage): string {
    switch ($errorMessage) {
      case self::ERROR_MESSAGE_BANNED:
        return __('Key is valid, but the action is forbidden.', 'mailpoet');
      case self::ERROR_MESSAGE_INVALID_FROM:
        return __('The email address is not authorized.', 'mailpoet');
      case self::ERROR_MESSAGE_PENDING_APPROVAL:
        return __('Key is valid, but not approved yet; you can send only to authorized email addresses at the moment.', 'mailpoet');
      case self::ERROR_MESSAGE_DMRAC:
        return __("Email violates Sender Domain's DMARC policy. Please set up sender authentication.", 'mailpoet');
      case self::ERROR_MESSAGE_BULK_EMAIL_FORBIDDEN:
        return __('Email violates Sender Domain requirements. Please authenticate the sender domain.', 'mailpoet');
      case self::ERROR_MESSAGE_UNAUTHORIZED:
        return __('No valid API key provided.', 'mailpoet');
      case self::ERROR_MESSAGE_INSUFFICIENT_PRIVILEGES:
        return __('Insufficient privileges.', 'mailpoet');
      case self::ERROR_MESSAGE_EMAIL_VOLUME_LIMIT_REACHED:
        return __('Email volume limit reached.', 'mailpoet');
      case self::ERROR_MESSAGE_SUBSCRIBERS_LIMIT_REACHED:
        return __('Subscribers limit reached.', 'mailpoet');
      case self::ERROR_MESSAGE_AUTHORIZED_EMAIL_NO_FREE:
        return __('You cannot use a free email address. Please use an address from your website’s domain, for example.', 'mailpoet');
      case self::ERROR_MESSAGE_AUTHORIZED_EMAIL_INVALID:
        return __('Invalid email.', 'mailpoet');
      case self::ERROR_MESSAGE_AUTHORIZED_EMAIL_ALREADY_ADDED:
        return __('This email was already added to the list.', 'mailpoet');
      case self::ERROR_MESSAGE_AUTHORIZED_DOMAIN_VERIFY_NOT_FOUND:
        return __('Domain not found.', 'mailpoet');
      case self::ERROR_MESSAGE_AUTHORIZED_DOMAIN_VERIFY_FAILED:
        return __('Some DNS records were not set up correctly. Please check the records again. You may need to wait up to 24 hours for DNS changes to propagate.', 'mailpoet');
      case self::ERROR_MESSAGE_SENDER_DOMAIN_INVALID:
        return __('Invalid domain. Please enter a valid domain name.', 'mailpoet');
      case self::ERROR_MESSAGE_SENDER_DOMAIN_ALREADY_ADDED:
        return __('This domain was already added to the list.', 'mailpoet');
      // when we don't match translation we return the origin
      default:
        return $errorMessage;
    }
  }

  private function auth() {
    return 'Basic ' . base64_encode('api:' . $this->apiKey);
  }

  private function request($url, $body, $method = 'POST', int $timeout = self::REQUEST_TIMEOUT) {
    $params = [
      'timeout' => $this->wp->applyFilters('mailpoet_bridge_api_request_timeout', $timeout),
      'httpversion' => '1.0',
      'method' => $method,
      'headers' => [
        'Content-Type' => 'application/json',
        'Authorization' => $this->auth(),
        'X-MailPoet-Plugin-Version' => (string)Env::$version,
      ],
      'body' => $body !== null ? json_encode($body) : null,
    ];
    return $this->wp->wpRemotePost($url, $params);
  }

  private function logCurlError(WP_Error $error) {
    // $this->curlHandle is set by setCurlHandle() from a WP Requests action; type is
    // \CurlHandle on PHP 8+ and resource on PHP 7.4. PHPStan stubs (min PHP 7.4) only
    // declare `resource` for curl_*(), so the PHP 8 path needs inline ignores.
    /** @phpstan-ignore-next-line argument.type */
    $errno = $this->curlHandle ? curl_errno($this->curlHandle) : 'n/a'; // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Reads the handle WordPress used for this request, for the error log.
    /** @phpstan-ignore-next-line argument.type */
    $errMsg = $this->curlHandle ? curl_error($this->curlHandle) : $error->get_error_message(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Reads the handle WordPress used for this request, for the error log.
    /** @phpstan-ignore-next-line argument.type */
    $info = $this->curlHandle ? curl_getinfo($this->curlHandle) : 'n/a'; // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Reads the handle WordPress used for this request, for the error log.
    $logData = [
      'curl_errno' => $errno,
      'curl_error' => $errMsg,
      'curl_info' => $info,
    ];
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_MSS)->error('MailPoet did not get an answer from the MailPoet Sending Service (requests-curl.failed).', $logData);
  }

  private function logKeyCheckError(int $code, string $keyType, string $reason): void {
    $topic = LoggerFactory::TOPIC_MSS;
    if ($keyType === self::KEY_CHECK_TYPE_PREMIUM) {
      $topic = LoggerFactory::TOPIC_PREMIUM;
    }

    $logData = [
      'http_code' => $code,
      'home_url' => $this->wp->homeUrl(),
      'key_type' => $keyType,
    ];
    // 401, 402 and 403 are answers about the key, which the stored key state already shows.
    // No answer or any other code means the check itself failed.
    $level = in_array($code, [401, 402, 403], true) ? Logger::INFO : Logger::ERROR;
    $this->loggerFactory->getLogger($topic)->log($level, "MailPoet could not validate the {$keyType} key. " . ($code > 0 ? "The server answered with HTTP code {$code}" : 'MailPoet got no response from the server') . ' (key-validation.failed).' . ($reason !== '' ? " Reason: {$reason}" : ''), $logData);
  }

  private function logInvalidDataFormat(string $method, ?string $response = null): void {
    $logData = [
      'code' => json_last_error(),
      'response' => $response,
    ];
    $this->loggerFactory->getLogger(LoggerFactory::TOPIC_BRIDGE)->error($method . ' API response was not in expected format. MailPoet could not read it.', $logData);
  }

  /**
   * @return array{status: string, code: int, error: string, message: string}
   */
  private function createErrorResponse(int $responseCode, string $error, string $errorStatus = self::RESPONSE_STATUS_ERROR): array {
    return [
      'status' => $errorStatus,
      'code' => $responseCode,
      'error' => $error,
      'message' => $this->getTranslatedErrorMessage($error),
    ];
  }
}
