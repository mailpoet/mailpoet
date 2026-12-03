<?php declare(strict_types = 1);

namespace MailPoet\Services;

use MailPoet\Config\ServicesChecker;

/**
 * The addresses and domains MailPoet Sending Service lets the site send
 * from, as the Settings page shows them. They also load for a valid key
 * while another method sends, so a page can switch to the Sending Service.
 */
class SenderAuthorization {
  /** @var Bridge */
  private $bridge;

  /** @var ServicesChecker */
  private $servicesChecker;

  /** @var AuthorizedEmailsController */
  private $authorizedEmailsController;

  /** @var AuthorizedSenderDomainController */
  private $senderDomainController;

  public function __construct(
    Bridge $bridge,
    ServicesChecker $servicesChecker,
    AuthorizedEmailsController $authorizedEmailsController,
    AuthorizedSenderDomainController $senderDomainController
  ) {
    $this->bridge = $bridge;
    $this->servicesChecker = $servicesChecker;
    $this->authorizedEmailsController = $authorizedEmailsController;
    $this->senderDomainController = $senderDomainController;
  }

  public function getData(): array {
    // A site over its plan limit still sends with the Sending Service.
    if (
      !$this->bridge->isMailpoetSendingServiceEnabled()
      && !$this->servicesChecker->isMailPoetAPIKeyValid(false, true)
    ) {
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
