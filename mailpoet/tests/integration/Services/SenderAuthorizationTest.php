<?php declare(strict_types = 1);

namespace MailPoet\Test\Services;

use MailPoet\Services\AuthorizedEmailsController;
use MailPoet\Services\AuthorizedSenderDomainController;
use MailPoet\Services\Bridge;
use MailPoet\Services\SenderAuthorization;
use MailPoet\Settings\SettingsController;

class SenderAuthorizationTest extends \MailPoetTest {
  public function testItReturnsTheListsForAValidKeyWhileAnotherMethodSends(): void {
    // The page can switch to the Sending Service only with these lists
    $this->setKey('SMTP', Bridge::KEY_VALID, 200);

    $data = $this->getSenderAuthorization()->getData();

    $this->assertSame(['sender@example.com'], $data['authorized_emails']);
    $this->assertSame(['example.com'], $data['verified_sender_domains']);
  }

  public function testItReturnsTheListsWhileTheSendingServiceSendsOverItsLimit(): void {
    $this->setKey('MailPoet', Bridge::KEY_VALID_UNDERPRIVILEGED, 403);

    $data = $this->getSenderAuthorization()->getData();

    $this->assertSame(['sender@example.com'], $data['authorized_emails']);
    $this->assertSame(['example.com'], $data['verified_sender_domains']);
  }

  public function testItReturnsNoListsWithoutAValidKeyWhileAnotherMethodSends(): void {
    $this->setKey('SMTP', Bridge::KEY_INVALID, 400);

    $data = $this->getSenderAuthorization()->getData();

    $this->assertSame([], $data['authorized_emails']);
    $this->assertSame([], $data['verified_sender_domains']);
  }

  private function setKey(string $method, string $state, int $code): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set('mta.method', $method);
    $settings->set(Bridge::API_KEY_SETTING_NAME, 'key');
    $settings->set(Bridge::API_KEY_STATE_SETTING_NAME, ['state' => $state, 'code' => $code]);
  }

  private function getSenderAuthorization(): SenderAuthorization {
    $emails = $this->createMock(AuthorizedEmailsController::class);
    $emails->method('getAuthorizedEmailAddresses')->willReturn(['sender@example.com']);
    $domains = $this->createMock(AuthorizedSenderDomainController::class);
    $domains->method('getFullyVerifiedSenderDomains')->willReturn(['example.com']);
    $domains->method('getPartiallyVerifiedSenderDomains')->willReturn([]);
    $domains->method('getAllSenderDomains')->willReturn(['example.com']);
    return $this->getServiceWithOverrides(SenderAuthorization::class, [
      'authorizedEmailsController' => $emails,
      'senderDomainController' => $domains,
    ]);
  }
}
