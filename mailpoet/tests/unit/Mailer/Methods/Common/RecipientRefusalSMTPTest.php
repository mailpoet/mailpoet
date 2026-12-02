<?php declare(strict_types = 1);

namespace MailPoet\Test\Mailer\Methods\Common;

use MailPoet\Mailer\Methods\Common\RecipientRefusalSMTP;

class RecipientRefusalSMTPTest extends \MailPoetUnitTest {
  public function testItKeepsTheReplyOfEachRefusedRecipient() {
    $smtp = $this->createSmtp([
      'first@example.com' => ['smtp_code' => '550', 'smtp_code_ex' => '5.7.1'],
      'second@example.com' => ['smtp_code' => '550', 'smtp_code_ex' => '5.1.1'],
    ]);
    $smtp->mail('sender@example.com');
    verify($smtp->recipient('first@example.com'))->false();
    verify($smtp->recipient('second@example.com'))->false();
    verify($smtp->recipient('third@example.com'))->true();

    verify($smtp->getRefusal('first@example.com'))->equals(['smtp_code' => '550', 'smtp_code_ex' => '5.7.1']);
    verify($smtp->getRefusal('SECOND@example.com'))->equals(['smtp_code' => '550', 'smtp_code_ex' => '5.1.1']);
    verify($smtp->getRefusal('third@example.com'))->equals([]);
  }

  public function testItForgetsRefusalsWhenANewMessageStarts() {
    $smtp = $this->createSmtp(['first@example.com' => ['smtp_code' => '550']]);
    $smtp->mail('sender@example.com');
    $smtp->recipient('first@example.com');
    $smtp->mail('sender@example.com');

    verify($smtp->getRefusal('first@example.com'))->equals([]);
  }

  /**
   * The unit stub of PHPMailer's SMTP class refuses the addresses listed in $refusedAddresses.
   * @param array<string, array<string, string>> $refusedAddresses
   */
  private function createSmtp(array $refusedAddresses): RecipientRefusalSMTP {
    return new class($refusedAddresses) extends RecipientRefusalSMTP {
      /** @var array<string, array<string, string>> */
      public $refusedAddresses = [];

      /** @param array<string, array<string, string>> $refusedAddresses */
      public function __construct(
        array $refusedAddresses
      ) {
        $this->refusedAddresses = $refusedAddresses;
      }
    };
  }
}
