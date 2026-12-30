<?php declare(strict_types = 1);

namespace MailPoet\Test\Services;

use Codeception\Stub;
use MailPoet\Mailer\Mailer;
use MailPoet\Mailer\MailerFactory;
use MailPoet\Services\Bridge;
use MailPoet\Services\CongratulatoryMssEmailController;
use MailPoet\Settings\SettingsController;
use MailPoet\WP\Functions as WPFunctions;

class CongratulatoryMssEmailControllerTest extends \MailPoetTest {
  private const FOOTER = 'This email was sent automatically with the MailPoet Sending Service after you activated your key in your MailPoet settings.';

  /** @var array */
  private $sentNewsletter = [];

  /** @var CongratulatoryMssEmailController */
  private $controller;

  /** @var WPFunctions */
  private $wp;

  public function _before() {
    parent::_before();
    $this->wp = $this->diContainer->get(WPFunctions::class);
    $mailer = Stub::makeEmpty(Mailer::class, [
      'send' => function ($newsletter) {
        $this->sentNewsletter = $newsletter;
        return ['response' => true];
      },
    ]);
    $this->controller = $this->getServiceWithOverrides(CongratulatoryMssEmailController::class, [
      'mailerFactory' => Stub::makeEmpty(MailerFactory::class, ['getDefaultMailer' => $mailer]),
    ]);
  }

  /**
   * @dataProvider pendingReviews
   */
  public function testItSaysThatOnlyTestEmailsWorkWhileThePlanIsPending(?array $review, string $body): void {
    $this->setKeyState(false);
    if ($review) {
      $this->wp->setTransient(Bridge::REVIEW_STATUS_TRANSIENT_NAME, $review);
    }

    $this->controller->sendCongratulatoryEmail('test@example.com');

    $this->assertSame('You’re almost ready to send', $this->sentNewsletter['subject']);
    $this->assertSame("Almost ready to send\n\n$body\n\n" . self::FOOTER . "\n", $this->sentNewsletter['body']['text']);
    $html = $this->sentNewsletter['body']['html'];
    $this->assertStringContainsString('Almost ready to send', $html);
    $this->assertStringContainsString($body, $html);
    $this->assertStringContainsString(self::FOOTER, $html);
    $this->assertStringNotContainsString('Congrats!', $html);
    $this->assertStringNotContainsString('MailPoet is now sending your emails', $html);
  }

  public static function pendingReviews(): array {
    $inReview = 'You can now send test emails to yourself. We’re reviewing your subscription, and we’ll email you once you can send to your subscribers.';
    $actionRequired = 'You can now send test emails to yourself. Before you can send to your subscribers, please reply to our email about your subscription.';
    $since = '2026-11-20T10:00:00.000Z';
    return [
      'reviewing' => [['status' => 'reviewing', 'reason' => null, 'since' => $since], $inReview],
      'replied' => [['status' => 'replied', 'reason' => null, 'since' => $since], $inReview],
      'fix' => [['status' => 'fix', 'reason' => 'generic_content', 'since' => $since], $actionRequired],
      'question' => [['status' => 'question', 'reason' => null, 'since' => $since], $actionRequired],
      'unknown status' => [null, $inReview],
    ];
  }

  public function testItCongratulatesWhenThePlanIsApproved(): void {
    $this->setKeyState(true);

    $this->controller->sendCongratulatoryEmail('test@example.com');

    $this->assertSame('Sending with MailPoet works!', $this->sentNewsletter['subject']);
    $this->assertSame("Congrats!\n\nMailPoet is now sending your emails\n\n" . self::FOOTER . "\n", $this->sentNewsletter['body']['text']);
    $html = $this->sentNewsletter['body']['html'];
    $this->assertStringContainsString('Congrats!', $html);
    $this->assertStringContainsString('MailPoet is now sending your emails', $html);
    $this->assertStringNotContainsString('test emails', $html);
  }

  private function setKeyState(bool $isApproved): void {
    $settings = $this->diContainer->get(SettingsController::class);
    $settings->set(Mailer::MAILER_CONFIG_SETTING_NAME, ['method' => Mailer::METHOD_MAILPOET]);
    $settings->set(Bridge::API_KEY_SETTING_NAME, 'key');
    $settings->set(Bridge::API_KEY_STATE_SETTING_NAME, [
      'state' => Bridge::KEY_VALID,
      'data' => ['is_approved' => $isApproved],
    ]);
  }

  public function _after() {
    $this->wp->deleteTransient(Bridge::REVIEW_STATUS_TRANSIENT_NAME);
    parent::_after();
  }
}
