<?php declare(strict_types = 1);

namespace MailPoet\Services;

use MailPoet\Config\Renderer;
use MailPoet\Config\ServicesChecker;
use MailPoet\Mailer\MailerFactory;
use MailPoet\Mailer\MetaInfo;
use MailPoet\Services\Bridge\ReviewStatus;
use MailPoet\WP\Functions as WPFunctions;

class CongratulatoryMssEmailController {
  /** @var MailerFactory */
  private $mailerFactory;

  /** @var MetaInfo */
  private $mailerMetaInfo;

  /** @var Renderer */
  private $renderer;

  /** @var ServicesChecker */
  private $servicesChecker;

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    MailerFactory $mailerFactory,
    MetaInfo $mailerMetaInfo,
    Renderer $renderer,
    ServicesChecker $servicesChecker,
    WPFunctions $wp
  ) {
    $this->mailerFactory = $mailerFactory;
    $this->mailerMetaInfo = $mailerMetaInfo;
    $this->renderer = $renderer;
    $this->servicesChecker = $servicesChecker;
    $this->wp = $wp;
  }

  public function sendCongratulatoryEmail(string $toEmailAddress) {
    $isPendingApproval = $this->servicesChecker->isMailPoetAPIKeyPendingApproval();
    $review = ReviewStatus::fromArray($this->wp->getTransient(Bridge::REVIEW_STATUS_TRANSIENT_NAME));
    $context = [
      'isPendingApproval' => $isPendingApproval,
      'isActionRequired' => $review && $review->isActionRequired(),
    ];

    $subject = $isPendingApproval
      ? _x('You’re almost ready to send', 'Subject of an email sent after key activation while the MailPoet subscription is still under review', 'mailpoet')
      : _x('Sending with MailPoet works!', 'Subject of an email confirming that MailPoet Sending Service works', 'mailpoet');
    $renderedNewsletter = [
      'subject' => $subject,
      'body' => [
        'html' => $this->renderer->render('emails/congratulatoryMssEmail.html', $context),
        'text' => $this->renderer->render('emails/congratulatoryMssEmail.txt', $context),
      ],
    ];

    $extraParams = [
      'meta' => $this->mailerMetaInfo->getSendingTestMetaInfo(),
    ];
    $this->mailerFactory->getDefaultMailer()->send($renderedNewsletter, $toEmailAddress, $extraParams);
  }
}
