<?php declare(strict_types = 1);

namespace MailPoet\Test\Mailer\Methods\ErrorMappers;

use Codeception\Stub;
use MailPoet\Mailer\MailerError;
use MailPoet\Mailer\Methods\ErrorMappers\SMTPMapper;
use MailPoet\WP\Functions as WPFunctions;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

class SMTPMapperTest extends \MailPoetUnitTest {

  /** @var SMTPMapper */
  private $mapper;

  public function _before() {
    parent::_before();
    $this->mapper = new SMTPMapper();
    WPFunctions::set(Stub::make(new WPFunctions, [
      '__' => function ($value) {
        return $value;
      },
    ]));
  }

  public function testItCreatesSoftErrorForInvalidEmail() {
    $message = 'Invalid address (to): john@rambo.com';
    $error = $this->mapper->getErrorFromException(new Exception($message), 'john@rambo.com');
    verify($error->getLevel())->equals(MailerError::LEVEL_SOFT);
  }

  public function testItCreatesSoftErrorForRefusedMailbox() {
    $message = 'SMTP Error: The following recipients failed: john@rambo.com: 550 5.1.1 User unknown';
    $smtpError = ['smtp_code' => '550', 'smtp_code_ex' => '5.1.1'];
    $error = $this->mapper->getErrorFromException(new Exception($message, PHPMailer::STOP_CONTINUE), 'john@rambo.com', $smtpError);
    verify($error->getLevel())->equals(MailerError::LEVEL_SOFT);
    verify($error->getSubscriberErrors())->arrayCount(1);
  }

  public function testItCreatesHardErrorForRefusalByPolicy() {
    $smtpError = ['smtp_code' => '550', 'smtp_code_ex' => '5.7.1'];
    $error = $this->mapper->getErrorFromException(new Exception('SMTP Error: The following recipients failed: john@rambo.com: 550 5.7.1 Relay denied', PHPMailer::STOP_CONTINUE), 'john@rambo.com', $smtpError);
    verify($error->getLevel())->equals(MailerError::LEVEL_HARD);
  }

  public function testItCreatesHardErrorForRefusalAboutSenderAddress() {
    foreach (['5.1.7', '5.1.8'] as $extendedCode) {
      $smtpError = ['smtp_code' => '550', 'smtp_code_ex' => $extendedCode];
      $error = $this->mapper->getErrorFromException(new Exception('SMTP Error: The following recipients failed: john@rambo.com', PHPMailer::STOP_CONTINUE), 'john@rambo.com', $smtpError);
      verify($error->getLevel())->equals(MailerError::LEVEL_HARD);
    }
  }

  public function testItCreatesHardErrorForTemporaryRefusal() {
    $smtpError = ['smtp_code' => '452', 'smtp_code_ex' => '4.5.3'];
    $error = $this->mapper->getErrorFromException(new Exception('SMTP Error: The following recipients failed: john@rambo.com: 452 Too many recipients', PHPMailer::STOP_CONTINUE), 'john@rambo.com', $smtpError);
    verify($error->getLevel())->equals(MailerError::LEVEL_HARD);
  }

  public function testItCreatesHardErrorWithoutSmtpCode() {
    $error = $this->mapper->getErrorFromException(new Exception('SMTP Error: The following recipients failed: john@rambo.com', PHPMailer::STOP_CONTINUE), 'john@rambo.com');
    verify($error->getLevel())->equals(MailerError::LEVEL_HARD);
  }

  public function testItCreatesHardErrorForConnectionFailure() {
    $error = $this->mapper->getErrorFromException(new Exception('SMTP Error: Could not connect to SMTP host.', PHPMailer::STOP_CRITICAL), 'john@rambo.com', ['smtp_code' => '550']);
    verify($error->getLevel())->equals(MailerError::LEVEL_HARD);
  }

  public function _after() {
    parent::_after();
    WPFunctions::set(new WPFunctions);
  }
}
