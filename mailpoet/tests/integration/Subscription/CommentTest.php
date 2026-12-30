<?php declare(strict_types = 1);

namespace MailPoet\Subscription;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\Settings\SettingsController;
use MailPoet\Test\DataFactories\Subscriber as SubscriberFactory;

class CommentTest extends \MailPoetTest {
  private Comment $comment;

  private SettingsController $settings;

  public function _before() {
    parent::_before();
    $this->comment = $this->diContainer->get(Comment::class);
    $this->settings = $this->diContainer->get(SettingsController::class);
  }

  public function testItRendersTheSavedLabel() {
    $this->settings->set('subscribe.on_comment.label', 'Join our list');
    verify($this->comment->extendLoggedInForm(''))->stringContainsString('Join our list');
  }

  public function testItRendersTheDefaultLabelWhenTheSavedLabelIsEmpty() {
    $this->settings->set('subscribe.on_comment.label', '');
    verify($this->comment->extendLoggedInForm(''))
      ->stringContainsString('Yes, add me to your mailing list');
  }

  public function testItRendersTheDefaultLabelWhenTheSavedLabelIsWhitespace() {
    $this->settings->set('subscribe.on_comment.label', '   ');
    verify($this->comment->extendLoggedInForm(''))
      ->stringContainsString('Yes, add me to your mailing list');
  }

  public function testItKeepsCommentApprovalWorkingWhenTheEmailDiffersFromTheFoundSubscriber() {
    $subscriber = (new SubscriberFactory())
      ->withEmail('commenter@exämple.com')
      ->withFirstName('First')
      ->withStatus(SubscriberEntity::STATUS_UNCONFIRMED)
      ->create();
    $this->settings->set('subscribe.on_comment.segments', [1]);
    $commentId = (int)wp_insert_comment([
      'comment_post_ID' => 1,
      'comment_author' => 'Second',
      'comment_author_email' => 'commenter@example.com',
      'comment_content' => 'Hello',
      'comment_approved' => 1,
    ]);
    add_comment_meta($commentId, 'mailpoet', 'subscribe_on_comment', true);

    $this->comment->onStatusUpdate($commentId, 'approve');

    $this->entityManager->refresh($subscriber);
    $commentMeta = get_comment_meta($commentId, 'mailpoet', true);
    wp_delete_comment($commentId, true);
    verify($subscriber->getEmail())->same('commenter@exämple.com');
    verify($subscriber->getFirstName())->same('First');
    verify($subscriber->getUnconfirmedData())->null();
    verify($commentMeta)->same('');
  }
}
