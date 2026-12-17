<?php declare(strict_types = 1);

namespace MailPoet\Subscribers;

use MailPoet\Config\Env;
use MailPoet\WP\Functions as WPFunctions;

/**
 * On multisite, WordPress users belong to the network and subscribers belong to
 * one site, so a site syncs only its own users: those with a role on it, as in
 * is_user_member_of_blog(). On a single site every user belongs to the site.
 */
class WPUserSiteMembership {
  public const META_KEY_PARAM = 'siteMemberMetaKey';

  /** @var WPFunctions */
  private $wp;

  public function __construct(
    WPFunctions $wp
  ) {
    $this->wp = $wp;
  }

  public function isMember(int $wpUserId): bool {
    if (!$this->wp->isMultisite()) {
      return true;
    }
    return is_array($this->wp->getUserMeta($wpUserId, $this->getMetaKey(), true));
  }

  /**
   * Joins only users who belong to the site. Empty on a single site.
   */
  public function getMemberJoin(string $userIdColumn): string {
    if (!$this->wp->isMultisite()) {
      return '';
    }
    global $wpdb;
    return "INNER JOIN {$wpdb->usermeta} AS site_member
      ON site_member.user_id = {$userIdColumn} AND site_member.meta_key = :" . self::META_KEY_PARAM;
  }

  /**
   * True for a user who doesn't belong to the site. Empty on a single site.
   */
  public function getNonMemberCondition(string $userIdColumn): string {
    if (!$this->wp->isMultisite()) {
      return '';
    }
    global $wpdb;
    return "NOT EXISTS (
      SELECT 1 FROM {$wpdb->usermeta} AS site_member
      WHERE site_member.user_id = {$userIdColumn} AND site_member.meta_key = :" . self::META_KEY_PARAM . '
    )';
  }

  /**
   * @return array<string, string>
   */
  public function getParams(): array {
    return $this->wp->isMultisite() ? [self::META_KEY_PARAM => $this->getMetaKey()] : [];
  }

  private function getMetaKey(): string {
    // The site MailPoet's tables belong to, which differs from the current one while WordPress is switched to another site
    $sitePrefix = substr(Env::$dbPrefix, 0, strlen(Env::$dbPrefix) - strlen(Env::$pluginPrefix));
    return $sitePrefix . 'capabilities';
  }
}
