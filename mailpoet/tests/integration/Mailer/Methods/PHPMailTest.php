<?php declare(strict_types = 1);

namespace MailPoet\Test\Mailer\Methods;

use Codeception\Stub;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\Methods\Common\BlacklistCheck;
use MailPoet\Mailer\Methods\ErrorMappers\PHPMailMapper;
use MailPoet\Mailer\Methods\PHPMail;
use MailPoet\Util\Url;
use PHPMailer\PHPMailer\PHPMailer;

class PHPMailTest extends \MailPoetTest {
  public $extraParams;
  public $newsletter;
  public $subscriber;
  /** @var PHPMail */
  public $mailer;
  public $returnPath;
  public $replyTo;
  public $sender;

  /** @var callable|string */
  private $originalValidator;

  public function _before() {
    parent::_before();
    $this->originalValidator = PHPMailer::$validator;
    $this->sender = [
      'from_name' => 'Sender',
      'from_email' => 'staff@mailpoet.com',
      'from_name_email' => 'Sender <staff@mailpoet.com>',
    ];
    $this->replyTo = [
      'reply_to_name' => 'Reply To',
      'reply_to_email' => 'reply-to@mailpoet.com',
      'reply_to_name_email' => 'Reply To <reply-to@mailpoet.com>',
    ];
    $this->returnPath = 'bounce@mailpoet.com';
    $this->mailer = new PHPMail(
      $this->sender,
      $this->replyTo,
      $this->returnPath,
      new PHPMailMapper(),
      $this->diContainer->get(Url::class)
    );
    $this->subscriber = 'Recipient <blackhole@mailpoet.com>';
    $this->newsletter = [
      'subject' => 'testing local method (PHP mail) … © & ěščřžýáíéůėę€żąß∂ 😊👨‍👩‍👧‍👧', // try some special chars
      'body' => [
        'html' => 'HTML body',
        'text' => 'TEXT body',
      ],
    ];
    $this->extraParams = [
      'unsubscribe_url' => 'https://www.mailpoet.com',
    ];
  }

  public function testItCanBuildMailer() {
    $mailer = $this->mailer->buildMailer();
    verify($mailer)->instanceOf(PHPMailer::class);

    // uses PHP's mail() function
    verify($mailer->Mailer)->equals('mail'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItCanConfigureMailerWithMessage() {
    $mailer = $this->mailer
      ->configureMailerWithMessage($this->newsletter, $this->subscriber, $this->extraParams);
    verify($mailer->CharSet)->equals('UTF-8'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->getToAddresses())->equals(
      [
        [
          'blackhole@mailpoet.com',
          'Recipient',
        ],
      ]
    );
    verify($mailer->getAllRecipientAddresses())
      ->equals(['blackhole@mailpoet.com' => true]);
    verify($mailer->From)->equals($this->sender['from_email']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->FromName)->equals($this->sender['from_name']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $replyToAddresses = $mailer->getReplyToAddresses();
    verify(reset($replyToAddresses))
      ->equals([
        $this->replyTo['reply_to_email'],
        $this->replyTo['reply_to_name'],
      ]);
    verify($mailer->Sender)->equals($this->returnPath); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->ContentType)->equals('text/html'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->Subject)->equals($this->newsletter['subject']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->Body) // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      ->equals($this->newsletter['body']['html']);
    verify($mailer->AltBody) // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      ->equals($this->newsletter['body']['text']);
    verify($mailer->getCustomHeaders())->equals([
      ['List-Unsubscribe-Post', 'List-Unsubscribe=One-Click'],
      ['List-Unsubscribe', '<https://www.mailpoet.com>'],
    ]);
  }

  public function testItCanConfigureMailerWithTextEmail() {
    $mailer = $this->mailer
      ->configureMailerWithMessage([
        'subject' => 'testing local method (PHP mail)',
        'body' => [
          'text' => 'TEXT body',
        ],
      ], $this->subscriber);
    verify($mailer->ContentType)->equals('text/plain'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    verify($mailer->Body)->equals('TEXT body'); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItCanProcessSubscriber() {
    verify($this->mailer->processSubscriber('test@test.com'))->equals(
      [
        'email' => 'test@test.com',
        'name' => '',
      ]
    );
    verify($this->mailer->processSubscriber('First <test@test.com>'))->equals(
      [
        'email' => 'test@test.com',
        'name' => 'First',
      ]
    );
    verify($this->mailer->processSubscriber('First Last <test@test.com>'))->equals(
      [
        'email' => 'test@test.com',
        'name' => 'First Last',
      ]
    );
  }

  public function testItCanProcessSubscriberWithSpecialCharactersInName() {
    verify($this->mailer->processSubscriber('Jane <Doe> <test@test.com>'))->equals(
      [
        'email' => 'test@test.com',
        'name' => 'Jane <Doe>',
      ]
    );
  }

  public function testItChecksBlacklistBeforeSending() {
    $blacklistedSubscriber = 'blacklist_test@example.com';
    $blacklist = Stub::make(new BlacklistCheck(), ['isBlacklisted' => true], $this);
    $mailer = Stub::make(
      $this->mailer,
      ['blacklist' => $blacklist, 'errorMapper' => new PHPMailMapper()],
      $this
    );
    $result = $mailer->send(
      $this->newsletter,
      $blacklistedSubscriber
    );
    verify($result['response'])->false();
    verify($result['error'])->instanceOf(MailerError::class);
    verify($result['error']->getMessage())->stringContainsString('PHPMail has returned an unknown error.');
  }

  public function testItAddsExtraToCcAndBccRecipients() {
    $mailer = $this->mailer->configureMailerWithMessage(
      $this->newsletter,
      $this->subscriber,
      array_merge($this->extraParams, $this->getExtraRecipients())
    );
    verify($mailer->getToAddresses())->equals([
      ['blackhole@mailpoet.com', 'Recipient'],
      ['to2@example.com', 'To Two'],
    ]);
    verify($mailer->getCcAddresses())->equals([['cc1@example.com', 'Cc One']]);
    verify($mailer->getBccAddresses())->equals([['bcc1@example.com', '']]);
  }

  public function testItDoesNotKeepExtraRecipientsForTheNextMessage() {
    $this->mailer->configureMailerWithMessage($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    $mailer = $this->mailer->configureMailerWithMessage($this->newsletter, $this->subscriber, $this->extraParams);
    verify($mailer->getToAddresses())->equals([['blackhole@mailpoet.com', 'Recipient']]);
    verify($mailer->getCcAddresses())->equals([]);
    verify($mailer->getBccAddresses())->equals([]);
    verify($mailer->getAllRecipientAddresses())->equals(['blackhole@mailpoet.com' => true]);
  }

  public function testItChecksBlacklistForExtraRecipients() {
    $blacklist = Stub::make(new BlacklistCheck(), [
      'isBlacklisted' => function ($address) {
        return $address === 'bcc1@example.com';
      },
    ], $this);
    $mailer = Stub::make(
      $this->mailer,
      ['blacklist' => $blacklist, 'errorMapper' => new PHPMailMapper()],
      $this
    );
    $result = $mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify($result['response'])->false();
    verify($result['error'])->instanceOf(MailerError::class);
    verify($result['error']->getSubscriberErrors()[0]->getEmail())->equals('bcc1@example.com');
  }

  public function testItReportsSuccessWhenTheServerRejectsOnlySomeRecipients() {
    $this->mailer->mailer = $this->getMailerThatRejects(['cc1@example.com']);
    $result = $this->mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify($result['response'])->true();
  }

  public function testItReportsSuccessWhenAMailerWithoutExceptionsRejectsOnlySomeRecipients() {
    $this->mailer->mailer = $this->getMailerThatRejects(['cc1@example.com'], false);
    $result = $this->mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify($result['response'])->true();
  }

  public function testItReportsAnErrorWhenAMailerWithoutExceptionsRejectsEveryRecipient() {
    $this->mailer->mailer = $this->getMailerThatRejects(['blackhole@mailpoet.com', 'to2@example.com', 'cc1@example.com', 'bcc1@example.com'], false);
    $result = $this->mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify($result['response'])->false();
  }

  public function testItKeepsADeliveryCallbackSetOnTheMailer() {
    $calls = [];
    $siteCallback = function (...$args) use (&$calls) {
      $calls[] = $args;
    };
    $this->mailer->mailer = $this->getMailerThatRejects(['cc1@example.com']);
    $this->mailer->mailer->action_function = $siteCallback; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify(array_column($calls, 0))->equals([true, true, false, true]);
    verify($calls[0][1])->equals([['blackhole@mailpoet.com', '']]);
    verify(count($calls[0]))->equals(8);
    verify($this->mailer->mailer->action_function)->same($siteCallback); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
  }

  public function testItReportsAnErrorWhenTheServerRejectsEveryRecipient() {
    $this->mailer->mailer = $this->getMailerThatRejects(['blackhole@mailpoet.com', 'to2@example.com', 'cc1@example.com', 'bcc1@example.com']);
    $result = $this->mailer->send($this->newsletter, $this->subscriber, $this->getExtraRecipients());
    verify($result['response'])->false();
  }

  /**
   * @param string[] $rejected
   */
  private function getMailerThatRejects(array $rejected, bool $exceptions = true): PHPMailer {
    return new class($exceptions, $rejected) extends PHPMailer {
      /** @var string[] */
      private $rejected;

      public function __construct(
        $exceptions,
        array $rejected
      ) {
        parent::__construct($exceptions);
        $this->rejected = $rejected;
      }

      public function send() {
        foreach (array_keys($this->getAllRecipientAddresses()) as $address) {
          $this->doCallback(!in_array($address, $this->rejected, true), [[$address, '']], [], [], '', '', '', []);
        }
        if (!$this->exceptions) {
          return false;
        }
        throw new \PHPMailer\PHPMailer\Exception('SMTP Error: The following recipients failed', PHPMailer::STOP_CONTINUE);
      }
    };
  }

  private function getExtraRecipients(): array {
    return [
      'recipients' => [
        'to' => [['address' => 'to2@example.com', 'name' => 'To Two']],
        'cc' => [['address' => 'cc1@example.com', 'name' => 'Cc One']],
        'bcc' => [['address' => 'bcc1@example.com', 'name' => '']],
      ],
    ];
  }

  public function testItCanSend() {
    if (getenv('WP_TEST_MAILER_ENABLE_SENDING') !== 'true') $this->markTestSkipped();
    $result = $this->mailer->send(
      $this->newsletter,
      $this->subscriber
    );
    verify($result['response'])->true();
  }

  public function _after() {
    PHPMailer::$validator = $this->originalValidator;
    parent::_after();
  }

  public function testItCanValidateEmailAddresses() {
    // a call to wp_mail can override PHPMailer's validator to is_email, which is
    // less strict. This ensures the default of 'php' is set in case a previous test
    // caused an override.
    $this->mailer->mailer::$validator = 'php';
    $result = $this->mailer->mailer::validateAddress('john.@doe.com');
    verify($result)->false();
  }
}
