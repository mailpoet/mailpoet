<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Entities\SubscriberEntity;
use MailPoet\WP\Functions as WPFunctions;

/**
 * Tracks WordPress users linked to a subscriber whose email address they
 * haven't confirmed yet: an existing subscriber, an address the user set up
 * themselves, or a new address the user changed to.
 *
 * Stores the address the user was linked with, as a per-site user option
 * because subscribers are per site. A confirmation counts only while the user
 * still has that address.
 */
class WPUserSubscriberLink {
  private const UNCONFIRMED_OPTION = 'mailpoet_subscriber_link_unconfirmed';
  private const OWN_SUBSCRIBER_OPTION = 'mailpoet_subscriber_link_own_subscriber';
  // The sync creates the subscriber in the sign-up request, so a link without a list (5.48.0)
  // counts as the user's own only a subscriber created this soon after registration
  private const SIGN_UP_SECONDS = 30;
  // A marketing opt-in at checkout changes the source to the checkout
  private const SIGN_UP_SOURCES = [Source::WORDPRESS_USER, Source::WOOCOMMERCE_USER, Source::WOOCOMMERCE_CHECKOUT];

  /** @var WPFunctions */
  private $wp;

  /** @var array<string, int> Subscriber IDs by email */
  private $createdForSignUp = [];

  public function __construct(
    WPFunctions $wp
  ) {
    $this->wp = $wp;
  }

  public function markUnconfirmed(int $wpUserId, string $email): void {
    $this->wp->updateUserOption($wpUserId, self::UNCONFIRMED_OPTION, strtolower($email));
  }

  public function isUnconfirmed(int $wpUserId): bool {
    return $this->getUnconfirmedEmail($wpUserId) !== null;
  }

  public function getUnconfirmedEmail(int $wpUserId): ?string {
    $linkedEmail = $this->wp->getUserOption(self::UNCONFIRMED_OPTION, $wpUserId);
    return is_string($linkedEmail) && $linkedEmail !== '' ? $linkedEmail : null;
  }

  /**
   * Adds to the user's own subscribers: one the sync created for the account, or the one
   * linked before the user changed to an address they haven't confirmed.
   */
  public function markOwnSubscriber(int $wpUserId, int $subscriberId): void {
    $ownSubscriberIds = $this->getOwnSubscriberIds($wpUserId) ?? [];
    if (!in_array($subscriberId, $ownSubscriberIds, true)) {
      $ownSubscriberIds[] = $subscriberId;
    }
    $this->wp->updateUserOption($wpUserId, self::OWN_SUBSCRIBER_OPTION, $ownSubscriberIds);
  }

  /**
   * Remembers, for this request, a subscriber a sign-up created before the account. The
   * block checkout and, on a single site, the registration form's subscribe checkbox
   * create it that way.
   */
  public function markCreatedForSignUp(SubscriberEntity $subscriber): void {
    $this->createdForSignUp[strtolower((string)$subscriber->getEmail())] = (int)$subscriber->getId();
  }

  public function wasCreatedForSignUp(SubscriberEntity $subscriber): bool {
    return ($this->createdForSignUp[strtolower((string)$subscriber->getEmail())] ?? null) === (int)$subscriber->getId();
  }

  /**
   * Starts an empty list for a user linked to a subscriber that was already there, so the
   * check for links made by 5.48.0 doesn't apply to them.
   */
  public function markLinkedToExistingSubscriber(int $wpUserId): void {
    if ($this->getOwnSubscriberIds($wpUserId) === null) {
      $this->resetOwnSubscribers($wpUserId);
    }
  }

  /**
   * Writes an empty list without reading the current one, for the full sync.
   */
  public function resetOwnSubscribers(int $wpUserId): void {
    $this->wp->updateUserOption($wpUserId, self::OWN_SUBSCRIBER_OPTION, []);
  }

  /**
   * Whether the subscriber is the user's own. Until the user confirms the address, only
   * the recorded ones are. Any other one, such as a form sign-up, a guest order or an
   * earlier account's, belongs to someone else.
   */
  public function ownsSubscriber(\WP_User $wpUser, SubscriberEntity $subscriber): bool {
    $wpUserId = (int)$wpUser->ID; // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if (!$this->isUnconfirmed($wpUserId)) {
      return true;
    }
    $ownSubscriberIds = $this->getOwnSubscriberIds($wpUserId);
    if ($ownSubscriberIds !== null) {
      return in_array($subscriber->getId(), $ownSubscriberIds, true);
    }
    // Links made by 5.48.0 have no list: own only a subscriber created at sign-up
    $createdAt = $subscriber->getCreatedAt();
    // WordPress saves the registration date in UTC
    $registeredAt = date_create_immutable($wpUser->user_registered, new \DateTimeZone('UTC')); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    if ($createdAt === null || $registeredAt === false || !in_array($subscriber->getSource(), self::SIGN_UP_SOURCES, true)) {
      return false;
    }
    $secondsAfterSignUp = $createdAt->getTimestamp() - $registeredAt->getTimestamp();
    return $secondsAfterSignUp >= 0 && $secondsAfterSignUp <= self::SIGN_UP_SECONDS;
  }

  /**
   * @param string $confirmedEmail The address the user just proved they can read.
   * @return bool Whether the link was waiting on that address and is now confirmed.
   */
  public function confirm(int $wpUserId, string $confirmedEmail): bool {
    $linkedEmail = $this->getUnconfirmedEmail($wpUserId);
    if ($linkedEmail === null || strtolower($confirmedEmail) !== $linkedEmail) {
      return false;
    }
    $wpUser = $this->wp->getUserdata($wpUserId);
    if (!$wpUser instanceof \WP_User || strtolower($wpUser->user_email) !== $linkedEmail) { // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
      return false;
    }
    $this->clear($wpUserId);
    return true;
  }

  /**
   * The user meta key the option is stored under on the current site.
   */
  public function getUnconfirmedMetaKey(): string {
    global $wpdb;
    return $wpdb->get_blog_prefix() . self::UNCONFIRMED_OPTION;
  }

  /**
   * @return int[]|null Null for a link made before the list existed.
   */
  private function getOwnSubscriberIds(int $wpUserId): ?array {
    $ownSubscriberIds = $this->wp->getUserOption(self::OWN_SUBSCRIBER_OPTION, $wpUserId);
    if (!is_array($ownSubscriberIds)) {
      return null;
    }
    return array_map(function ($id): int {
      return is_numeric($id) ? (int)$id : 0;
    }, $ownSubscriberIds);
  }

  public function getOwnSubscriberMetaKey(): string {
    global $wpdb;
    return $wpdb->get_blog_prefix() . self::OWN_SUBSCRIBER_OPTION;
  }

  public function clear(int $wpUserId): void {
    $this->wp->deleteUserOption($wpUserId, self::UNCONFIRMED_OPTION);
    $this->wp->deleteUserOption($wpUserId, self::OWN_SUBSCRIBER_OPTION);
  }
}
