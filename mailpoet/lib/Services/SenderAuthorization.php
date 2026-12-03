<?php declare(strict_types = 1);

namespace MailPoet\Services;

/**
 * The addresses and domains MailPoet Sending Service lets the site send
 * from, as the Settings page shows them.
 */
class SenderAuthorization {
  /** @var Bridge */
  private $bridge;

  /** @var AuthorizedEmailsController */
  private $authorizedEmailsController;

  /** @var AuthorizedSenderDomainController */
  private $senderDomainController;

  public function __construct(
    Bridge $bridge,
    AuthorizedEmailsController $authorizedEmailsController,
    AuthorizedSenderDomainController $senderDomainController
  ) {
    $this->bridge = $bridge;
    $this->authorizedEmailsController = $authorizedEmailsController;
    $this->senderDomainController = $senderDomainController;
  }

  public function getData(): array {
    if (!$this->bridge->isMailpoetSendingServiceEnabled()) {
      return [
        'authorized_emails' => [],
        'verified_sender_domains' => [],
        'partially_verified_sender_domains' => [],
        'all_sender_domains' => [],
        'sender_restrictions' => [],
      ];
    }
    return [
      'authorized_emails' => $this->authorizedEmailsController->getAuthorizedEmailAddresses(),
      'verified_sender_domains' => $this->senderDomainController->getFullyVerifiedSenderDomains(true),
      'partially_verified_sender_domains' => $this->senderDomainController->getPartiallyVerifiedSenderDomains(true),
      'all_sender_domains' => $this->senderDomainController->getAllSenderDomains(),
      'sender_restrictions' => [
        'lowerLimit' => AuthorizedSenderDomainController::LOWER_LIMIT,
        'skipAuthorization' => $this->senderDomainController->shouldSkipAuthorization(),
      ],
    ];
  }
}
