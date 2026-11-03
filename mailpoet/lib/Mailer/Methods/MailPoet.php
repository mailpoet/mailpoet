<?php // phpcs:ignore SlevomatCodingStandard.TypeHints.DeclareStrictTypes.DeclareStrictTypesMissing

namespace MailPoet\Mailer\Methods;

use MailPoet\Config\ServicesChecker;
use MailPoet\InvalidStateException;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\Methods\Common\BlacklistCheck;
use MailPoet\Mailer\Methods\ErrorMappers\MailPoetMapper;
use MailPoet\Newsletter\Sending\TemplateBatch;
use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Services\Bridge;
use MailPoet\Services\Bridge\API;
use MailPoet\Util\Url;

class MailPoet implements MailerMethod {
  public $api;
  public $sender;
  public $replyTo;
  public $servicesChecker;

  /** @var AuthorizedEmailsController */
  private $authorizedEmailsController;

  /** @var MailPoetMapper */
  private $errorMapper;

  /** @var BlacklistCheck */
  private $blacklist;

  /*** @var Url */
  private $url;

  /** @var Bridge */
  private $bridge;

  public function __construct(
    $apiKey,
    $sender,
    $replyTo,
    MailPoetMapper $errorMapper,
    AuthorizedEmailsController $authorizedEmailsController,
    Bridge $bridge,
    Url $url
  ) {
    $this->api = new API($apiKey);
    $this->sender = $sender;
    $this->replyTo = $replyTo;
    $this->servicesChecker = new ServicesChecker();
    $this->errorMapper = $errorMapper;
    $this->bridge = $bridge;
    $this->authorizedEmailsController = $authorizedEmailsController;
    $this->blacklist = new BlacklistCheck();
    $this->url = $url;
  }

  public function send($newsletter, $subscriber, $extraParams = []): array {
    if ($this->servicesChecker->isMailPoetAPIKeyValid() === false) {
      return Mailer::formatMailerErrorResult($this->errorMapper->getInvalidApiKeyError());
    }

    $subscribersForBlacklistCheck = is_array($subscriber) ? $subscriber : [$subscriber];
    // Additional To, CC and BCC recipients must pass the same check as the main recipient.
    foreach (['to', 'cc', 'bcc'] as $field) {
      foreach ($extraParams['recipients'][$field] ?? [] as $recipient) {
        $subscribersForBlacklistCheck[] = $recipient['address'];
      }
    }
    foreach ($subscribersForBlacklistCheck as $sub) {
      if ($this->blacklist->isBlacklisted($sub)) {
        $error = $this->errorMapper->getBlacklistError($sub);
        return Mailer::formatMailerErrorResult($error);
      }
    }

    $messageBody = $this->getBody($newsletter, $subscriber, $extraParams);
    $result = $newsletter instanceof TemplateBatch
      ? $this->api->sendTemplateMessages($messageBody)
      : $this->api->sendMessages($messageBody);

    switch ($result['status']) {
      case API::SENDING_STATUS_CONNECTION_ERROR:
        $error = $this->errorMapper->getConnectionError($result['message'], $result['error_type'] ?? null);
        return Mailer::formatMailerErrorResult($error);
      case API::SENDING_STATUS_SEND_ERROR:
        $error = $this->processSendError($result, $subscriber, $newsletter);
        return Mailer::formatMailerErrorResult($error);
      case API::RESPONSE_STATUS_OK:
      default:
        return Mailer::formatMailerSendSuccessResult();
    }
  }

  public function processSendError($result, $subscriber, $newsletter) {
    if (empty($result['code'])) {
      return $this->errorMapper->getErrorForResult($result, $subscriber, $this->sender, $newsletter);
    }

    switch ($result['code']) {
      case API::RESPONSE_CODE_KEY_INVALID:
        $this->bridge->invalidateMssKey();
        break;

      case API::RESPONSE_CODE_CAN_NOT_SEND:
        if ($result['error'] === API::ERROR_MESSAGE_INVALID_FROM) {
          $this->authorizedEmailsController->checkAuthorizedEmailAddresses();
        }
        break;

      case API::RESPONSE_CODE_PAYLOAD_ERROR:
        if (!empty($result['error']) && $result['error'] === API::ERROR_MESSAGE_BULK_EMAIL_FORBIDDEN) {
          $this->authorizedEmailsController->checkAuthorizedEmailAddresses();
        }
        break;
    }

    return $this->errorMapper->getErrorForResult($result, $subscriber, $this->sender, $newsletter);
  }

  public function processSubscriber($subscriber) {
    // Matches "Name <email>"
    preg_match('!^(?P<name>.*)\s<(?P<email>[^<>]+)>\z!s', $subscriber, $subscriberData);
    if (!isset($subscriberData['email'])) {
      $subscriberData = [
        'email' => $subscriber,
      ];
    }
    return [
      'email' => $subscriberData['email'],
      'name' => (isset($subscriberData['name'])) ? $subscriberData['name'] : '',
    ];
  }

  /**
   * @param array<string, mixed>|array<int, array<string, mixed>>|TemplateBatch $newsletter A rendered email, one per recipient for bulk, or one template for the batch
   * @param array<string, mixed>|string|array<int, mixed> $subscriber
   */
  public function getBody($newsletter, $subscriber, $extraParams = []) {
    if ($newsletter instanceof TemplateBatch && is_array($subscriber)) {
      return $this->composeTemplateBatchBody($newsletter, $subscriber, $extraParams);
    }

    if (is_array($newsletter) && is_array($subscriber)) {
      $body = [];
      for ($record = 0; $record < count($newsletter); $record++) {
        $body[] = $this->composeBody(
          $newsletter[$record],
          $this->processSubscriber($subscriber[$record]),
          (!empty($extraParams['unsubscribe_url'][$record])) ? $extraParams['unsubscribe_url'][$record] : false,
          (!empty($extraParams['one_click_unsubscribe'][$record])) ? $extraParams['one_click_unsubscribe'][$record] : false,
          (!empty($extraParams['meta'][$record])) ? $extraParams['meta'][$record] : false
        );
      }
    } else {
      $body[] = $this->composeBody(
        $newsletter,
        $this->processSubscriber($subscriber),
        (!empty($extraParams['unsubscribe_url'])) ? $extraParams['unsubscribe_url'] : false,
        (!empty($extraParams['one_click_unsubscribe'])) ? $extraParams['one_click_unsubscribe'] : false,
        (!empty($extraParams['meta'])) ? $extraParams['meta'] : false,
        (!empty($extraParams['recipients']) && is_array($extraParams['recipients'])) ? $extraParams['recipients'] : []
      );
    }
    return $body;
  }

  private function composeTemplateBatchBody(TemplateBatch $batch, array $subscribers, array $extraParams): array {
    $template = $batch->getTemplate();
    $body = [
      'format' => API::SENDING_FORMAT_TEMPLATE_BATCH,
      'from' => ([
        'address' => $this->sender['from_email'],
        'name' => $this->sender['from_name'],
      ]),
      'reply_to' => ([
        'address' => $this->replyTo['reply_to_email'],
      ]),
      'template' => [
        'subject' => $template['subject'],
      ],
      'messages' => [],
    ];
    if (!empty($this->replyTo['reply_to_name'])) {
      $body['reply_to']['name'] = $this->replyTo['reply_to_name'];
    }
    if (!empty($template['body']['html'])) {
      $body['template']['html'] = $template['body']['html'];
    }
    if (!empty($template['body']['text'])) {
      $body['template']['text'] = $template['body']['text'];
    }

    $substitutions = $batch->getSubstitutions();
    // The template is shared, so every recipient must have its own substitution
    // map. A mismatch would ship raw {{mailpoet_mss_*}} placeholders, so fail loudly.
    if (count($substitutions) !== count($subscribers)) {
      throw new InvalidStateException('Templated batch substitution count does not match the number of recipients.');
    }
    for ($record = 0; $record < count($subscribers); $record++) {
      $processedSubscriber = $this->processSubscriber($subscribers[$record]);
      $message = [
        'to' => ([
          'address' => $processedSubscriber['email'],
          'name' => $processedSubscriber['name'],
        ]),
        // The sending service replaces these once and does not expand values again.
        'substitutions' => $substitutions[$record],
      ];
      $unsubscribeUrl = (!empty($extraParams['unsubscribe_url'][$record])) ? $extraParams['unsubscribe_url'][$record] : false;
      $oneClickUnsubscribeUrl = (!empty($extraParams['one_click_unsubscribe'][$record])) ? $extraParams['one_click_unsubscribe'][$record] : false;
      if ($unsubscribeUrl) {
        $isHttps = $this->url->isUsingHttps($unsubscribeUrl);
        $message['unsubscribe'] = [
          'url' => $isHttps && $oneClickUnsubscribeUrl ? $oneClickUnsubscribeUrl : $unsubscribeUrl,
          'post' => $isHttps,
        ];
      }
      if (!empty($extraParams['meta'][$record])) {
        $message['meta'] = $extraParams['meta'][$record];
      }
      $body['messages'][] = $message;
    }
    return $body;
  }

  private function composeBody($newsletter, $subscriber, $unsubscribeUrl, $oneClickUnsubscribeUrl, $meta, array $recipients = []): array {
    $to = [
      'address' => $subscriber['email'],
      'name' => $subscriber['name'],
    ];
    $body = [
      // A list is sent only when there are more To addresses, otherwise we keep the single address shape.
      'to' => !empty($recipients['to']) ? array_merge([$to], $recipients['to']) : $to,
      'from' => ([
        'address' => $this->sender['from_email'],
        'name' => $this->sender['from_name'],
      ]),
      'reply_to' => ([
        'address' => $this->replyTo['reply_to_email'],
      ]),
      'subject' => $newsletter['subject'],
    ];
    if (!empty($this->replyTo['reply_to_name'])) {
      $body['reply_to']['name'] = $this->replyTo['reply_to_name'];
    }
    if (!empty($newsletter['body']['html'])) {
      $body['html'] = $newsletter['body']['html'];
    }
    if (!empty($newsletter['body']['text'])) {
      $body['text'] = $newsletter['body']['text'];
    }
    if ($unsubscribeUrl) {
      $isHttps = $this->url->isUsingHttps($unsubscribeUrl);
      $body['unsubscribe'] = [
        'url' => $isHttps && $oneClickUnsubscribeUrl ? $oneClickUnsubscribeUrl : $unsubscribeUrl,
        'post' => $isHttps,
      ];
    }
    foreach (['cc', 'bcc'] as $field) {
      if (!empty($recipients[$field])) {
        $body[$field] = $recipients[$field];
      }
    }
    if ($meta) {
      $body['meta'] = $meta;
    }
    return $body;
  }
}
