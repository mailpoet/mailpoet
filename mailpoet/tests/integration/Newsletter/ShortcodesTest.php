<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter;

use MailPoet\Config\Populator;
use MailPoet\Entities\CustomFieldEntity;
use MailPoet\Entities\NewsletterEntity;
use MailPoet\Entities\SendingQueueEntity;
use MailPoet\Entities\SubscriberCustomFieldEntity;
use MailPoet\Entities\SubscriberEntity;
use MailPoet\Newsletter\Shortcodes\Categories\Date;
use MailPoet\Newsletter\Shortcodes\Shortcodes;
use MailPoet\Newsletter\Url as NewsletterUrl;
use MailPoet\Settings\MailPoetPageResolver;
use MailPoet\Settings\SettingsController;
use MailPoet\Settings\TrackingConfig;
use MailPoet\Subscribers\LinkTokens;
use MailPoet\Subscribers\SubscribersRepository;
use MailPoet\Subscription\SubscriptionUrlFactory;
use MailPoet\Test\DataFactories\Newsletter as NewsletterFactory;
use MailPoet\Util\Security;
use MailPoet\WP\Functions as WPFunctions;
use WP_Post;

class ShortcodesTest extends \MailPoetTest {
  private $wPPost;
  private $wPUser;
  /** @var NewsletterEntity */
  private $newsletter;
  /** @var SubscriberEntity */
  private $subscriber;
  /** @var Shortcodes */
  private $shortcodesObject;
  /** @var SettingsController */
  private $settings;
  /** @var SubscriptionUrlFactory */
  private $subscriptionUrlFactory;

  /** @var LinkTokens */
  private $linkTokens;

  /** @var NewsletterUrl */
  private $newsletterUrl;

  /** @var string */
  private $blognameBackup;

  /** @var int[] */
  private $additionalPostIds = [];

  public function _before() {
    parent::_before();
    $this->cleanup();
    $this->settings = SettingsController::getInstance();
    $this->linkTokens = $this->diContainer->get(LinkTokens::class);
    $this->newsletterUrl = $this->diContainer->get(NewsletterUrl::class);
    $populator = $this->diContainer->get(Populator::class);
    $populator->up();
    $this->wPUser = $this->_createWPUser();
    $this->wPPost = $this->_createWPPost();
    $this->subscriber = $this->_createSubscriber();
    $this->entityManager->persist($this->subscriber);
    $this->newsletter = $this->_createNewsletter();
    $this->entityManager->persist($this->newsletter);
    $this->shortcodesObject = $this->diContainer->get(Shortcodes::class);
    $this->shortcodesObject->setNewsletter($this->newsletter);
    $this->shortcodesObject->setSubscriber($this->subscriber);
    $this->shortcodesObject->setWpUserPreview(false);
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_BASIC);
    $this->subscriptionUrlFactory = new SubscriptionUrlFactory(WPFunctions::get(), $this->linkTokens, $this->diContainer->get(MailPoetPageResolver::class));
    $this->entityManager->flush();

    $blogname = get_option('blogname');
    $this->assertIsString($blogname);
    $this->blognameBackup = $blogname;
  }

  public function testItCanExtractShortcodes() {
    $content = '[category:action] [notshortcode]';
    $shortcodes = $this->shortcodesObject->extract($content);
    verify(count($shortcodes))->equals(1);
  }

  public function testItCanExtractOnlySelectShortcodes() {
    $content = '[link:action] [newsletter:action]';
    $limit = ['link'];
    $shortcodes = $this->shortcodesObject->extract($content, $limit);
    verify(count($shortcodes))->equals(1);
    verify(preg_match('/link/', $shortcodes[0]))->equals(1);
  }

  public function testItCanMatchShortcodeDetails() {
    $shortcodesObject = $this->shortcodesObject;
    $content = '[category:action]';
    $details = $shortcodesObject->match($content);
    verify($details['category'])->equals('category');
    verify($details['action'])->equals('action');
    $content = '[category:action|default:default_value]';
    $details = $shortcodesObject->match($content);
    verify($details['category'])->equals('category');
    verify($details['action'])->equals('action');
    verify($details['argument'])->equals('default');
    verify($details['argument_value'])->equals('default_value');
    $content = '[category:action|default]';
    $details = $shortcodesObject->match($content);
    verify($details)->empty();
    $content = '[category|default:default_value]';
    $details = $shortcodesObject->match($content);
    verify($details)->empty();
  }

  public function testItCanProcessCustomShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $shortcode = ['[some:shortcode arg1="val1" arg2="val2"]']; // WP style arguments
    $result = $shortcodesObject->process($shortcode);
    verify($result[0])->false();
    add_filter(
      'mailpoet_newsletter_shortcode',
      function($shortcode, $newsletter, $subscriber, $queue, $content, $arguments) {
        verify($arguments)->arrayCount(2);
        verify($arguments['arg1'])->equals('val1');
        verify($arguments['arg2'])->equals('val2');
        if (strpos($shortcode, '[some:shortcode') === 0) return 'success';
      },
      10,
      6
    );
    $result = $shortcodesObject->process($shortcode);
    verify($result[0])->equals('success');
  }

  public function testItCanProcessDateShortcodes() {
    $date = $this->diContainer->get(Date::class);
    $shortcodeDetails = ['action' => 'd'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('d', WPFunctions::get()->currentTime('timestamp')));
    $shortcodeDetails = ['action' => 'dordinal'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('jS', WPFunctions::get()->currentTime('timestamp')));
    $shortcodeDetails = ['action' => 'dtext'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('l', WPFunctions::get()->currentTime('timestamp')));
    $shortcodeDetails = ['action' => 'm'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('m', WPFunctions::get()->currentTime('timestamp')));
    $shortcodeDetails = ['action' => 'mtext'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('F', WPFunctions::get()->currentTime('timestamp')));
    $shortcodeDetails = ['action' => 'y'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('Y', WPFunctions::get()->currentTime('timestamp')));
    // allow custom date formats (http://php.net/manual/en/function.date.php)
    $shortcodeDetails = ['action' => 'custom', 'action_argument' => 'format', 'action_argument_value' => 'U F'];
    verify($date->process($shortcodeDetails))->equals(date_i18n('U F', WPFunctions::get()->currentTime('timestamp')));
  }

  public function testItCanProcessDateWhenNewsletterIsSent() {
    $date = $this->diContainer->get(Date::class);
    $newsletter = $this->_createNewsletter();
    $newsletter->setSentAt(new \DateTimeImmutable('2017-12-31'));
    $shortcodeDetails = ['action' => 'd'];
    verify($date->process($shortcodeDetails, $newsletter))->equals('31');
  }

  public function testItUsesTheSiteTimezoneForTheDateWhenNewsletterIsSent(): void {
    $newsletter = $this->_createNewsletter();
    $newsletter->setSentAt(new \DateTimeImmutable('2026-12-01 01:30:00', new \DateTimeZone('UTC')));
    $previousTimezone = get_option('timezone_string');
    update_option('timezone_string', 'America/New_York');
    $day = $this->diContainer->get(Date::class)->process(['action' => 'd'], $newsletter);
    update_option('timezone_string', $previousTimezone);

    verify($day)->same('30');
  }

  public function testItCanProcessNewsletterShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $content =
      '<a data-post-id="' . $this->wPPost . '" href="#">latest post</a>' .
      '<a data-post-id="10" href="#">another post</a>' .
      '<a href="#">not post</a>';
    $result =
      $shortcodesObject->process(['[newsletter:subject]'], $content);
    verify($result[0])->equals($this->newsletter->getSubject());
    $result =
      $shortcodesObject->process(['[newsletter:total]'], $content);
    verify($result[0])->equals(2);
    $result =
      $shortcodesObject->process(['[newsletter:post_title]'], $content);
    $wpPost = get_post($this->wPPost);
    $this->assertInstanceOf(WP_Post::class, $wpPost);
    verify($result['0'])->equals('Sample Post & strong');
  }

  public function testItDoesNotTurnEncodedTagsInPostTitleIntoMarkup() {
    $postId = $this->createPostWithTitle('&lt;b&gt;Bold&lt;/b&gt;Title');
    $out = $this->processPostTitle($postId);
    verify($out)->stringNotContainsString('<b');
    verify($out)->equals('BoldTitle');
  }

  public function testItDoesNotTurnEncodedScriptTagInPostTitleIntoMarkup() {
    $postId = $this->createPostWithTitle('&lt;script&gt;ignored&lt;/script&gt;Title');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('Title');
  }

  public function testItDoesNotTurnNumericEntityTagsInPostTitleIntoMarkup() {
    // WP pads decimal numeric entities to 3 digits on save (wp_kses_normalize_entities), hence &#060;/&#062;.
    $postId = $this->createPostWithTitle('&#060;b&#062;Bold&#060;/b&#062;Title');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('BoldTitle');
  }

  public function testItDoesNotTurnTagsInPostTitlesSavedWithKsesIntoMarkup() {
    // Users without unfiltered_html save titles through kses; WordPress 7.2 stores them decoded.
    $this->assertNotFalse(has_filter('title_save_pre', 'wp_filter_kses'));
    $titles = ['&lt;b&gt;Bold&lt;/b&gt;Title', '&#060;b&#062;Bold&#060;/b&#062;Title', '&#x3c;b&#x3e;Bold&#x3c;/b&#x3e;Title', '<b>Bold</b>Title'];
    foreach ($titles as $title) {
      $postId = wp_insert_post(['post_title' => $title, 'post_content' => 'contents', 'post_status' => 'publish']);
      $this->additionalPostIds[] = $postId;
      verify($this->processPostTitle($postId))->equals('BoldTitle');
    }
  }

  public function testItDoesNotTurnHexEntityTagsInPostTitleIntoMarkup() {
    $postId = $this->createPostWithTitle('&#x3c;b&#x3e;Bold&#x3c;/b&#x3e;Title');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('BoldTitle');
  }

  public function testItKeepsDoubleEncodedPostTitleMarkupAsText() {
    $postId = $this->createPostWithTitle('&amp;lt;b&amp;gt;Bold&amp;lt;/b&amp;gt;Title');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('&lt;b&gt;Bold&lt;/b&gt;Title');
    verify($out)->stringNotContainsString('<b');
  }

  public function testItDecodesAmpersandInPostTitleOnce() {
    $postId = $this->createPostWithTitle('Sales &amp; Marketing');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('Sales & Marketing');
  }

  public function testItDecodesApostropheInPostTitleOnce() {
    $postId = $this->createPostWithTitle('Rock &#039;n&#039; Roll');
    $out = $this->processPostTitle($postId);
    verify($out)->equals("Rock 'n' Roll");
  }

  public function testItTruncatesPostTitleAtAnUnspacedLessThanSign() {
    // Known, accepted consequence of stripping tags after decoding entities:
    // a decoded '<' immediately followed by a non-space character reads as
    // the start of a tag, so everything from it on is stripped.
    $postId = $this->createPostWithTitle('Save &lt;50% this week');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('Save');
  }

  public function testItDoesNotTruncatePostTitleAtALessThanSignFollowedBySpace() {
    // A '<' followed by whitespace is not mistaken for a tag start, so it survives.
    $postId = $this->createPostWithTitle('Price &lt; $10');
    $out = $this->processPostTitle($postId);
    verify($out)->equals('Price &lt; $10');
    verify($this->processPostTitle($this->createPostWithTitle('5 &gt; 3')))->same('5 &gt; 3');
  }

  public function testItKeepsATagInPostTitleAsText() {
    $postId = $this->createPostWithTitle('Hello [subscriber:email]');
    verify($this->processPostTitle($postId))->same("Hello [\u{2060}subscriber:email]");
    $postMarker = '<h3 data-post-id="' . $postId . '">x</h3>';
    $subject = $this->shortcodesObject->replace('New: [newsletter:post_title]', $postMarker, null, $isPlainText = true);
    verify($this->shortcodesObject->replace($subject, $postMarker, null, $isPlainText = true))->same($subject);
  }

  public function testItShowsALessThanSignInPostTitleAsItIsInPlainText() {
    $postId = $this->createPostWithTitle('Price &lt; $10');
    $postMarker = '<h3 data-post-id="' . $postId . '">x</h3>';
    $out = $this->shortcodesObject->replace('New: [newsletter:post_title]', $postMarker, null, $isPlainText = true);
    verify($out)->same('New: Price < $10');
  }

  public function testItEncodesQuotesInPostTitleReplacedInsideAnAttribute() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<img alt="[newsletter:post_title]" />');
    verify($out)->equals('<img alt="Spring sale&quot; data-extra=&quot;yes" />');
  }

  public function testItEncodesApostrophesInPostTitleReplacedInsideASingleQuotedAttribute() {
    $postId = $this->createPostWithTitle('Rock &#039;n&#039; Roll');
    $out = $this->replaceWithPostTitle($postId, "<a title='[newsletter:post_title]'>x</a>");
    verify($out)->equals("<a title='Rock &#039;n&#039; Roll'>x</a>");
  }

  public function testItEncodesAngleBracketsInPostTitleReplacedInsideAnAttribute() {
    $postId = $this->createPostWithTitle('Price &lt; $10 &gt; $5');
    $out = $this->replaceWithPostTitle($postId, '<a title="[newsletter:post_title]">x</a>');
    verify($out)->equals('<a title="Price &lt; $10 &gt; $5">x</a>');
  }

  public function testItEncodesPostTitleInsideAnAttributeThatAlsoContainsAGreaterThanSign() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<a title="Read more > [newsletter:post_title]">x</a>');
    verify($out)->equals('<a title="Read more > Spring sale&quot; data-extra=&quot;yes">x</a>');
  }

  public function testItKeepsQuotesInPostTitleReplacedInText() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<a title="Read > more">[newsletter:post_title]</a>');
    verify($out)->equals('<a title="Read > more">Spring sale" data-extra="yes</a>');
  }

  public function testItKeepsPostTitleUnencodedInTextAfterALessThanSignThatIsNotATag() {
    $postId = $this->createPostWithTitle('Rock &#039;n&#039; Roll');
    $out = $this->replaceWithPostTitle($postId, "We <3 you, don't miss [newsletter:post_title]");
    verify($out)->equals("We <3 you, don't miss Rock 'n' Roll");
  }

  public function testItKeepsShortcodeMarkupInTextAfterALessThanSignInsideAnAttribute() {
    $markup = $this->shortcodesObject->process(['[site:homepage_link]'])[0];
    $out = $this->shortcodesObject->replace('<td title="1<2 deal">[site:homepage_link]</td>');
    verify($out)->equals('<td title="1<2 deal">' . $markup . '</td>');
  }

  public function testItEncodesPostTitleInsideAnAttributeThatAlsoContainsALessThanSign() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<a title="Save < 10 [newsletter:post_title]">x</a>');
    verify($out)->equals('<a title="Save < 10 Spring sale&quot; data-extra=&quot;yes">x</a>');
  }

  public function testItEncodesPostTitleInsideAnAttributeAfterAnotherAttributeContainingATag() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<img title="Save <b>50%</b>" alt="[newsletter:post_title]" />');
    verify($out)->equals('<img title="Save <b>50%</b>" alt="Spring sale&quot; data-extra=&quot;yes" />');
  }

  public function testItKeepsPostTitleUnencodedInTextAfterALessThanSignThatNeverCloses() {
    $postId = $this->createPostWithTitle('Rock &#039;n&#039; Roll');
    $out = $this->replaceWithPostTitle($postId, "Sale <ends soon, don't miss [newsletter:post_title]");
    verify($out)->equals("Sale <ends soon, don't miss Rock 'n' Roll");
  }

  public function testItEncodesPostTitleInsideAnAttributeAfterAnUnquotedValueWithAnApostrophe() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, "<img data-note=it's alt=\"[newsletter:post_title]\" />");
    verify($out)->equals("<img data-note=it's alt=\"Spring sale&quot; data-extra=&quot;yes\" />");
  }

  public function testItKeepsPostTitleUnencodedInsideAngleBracketsInPlainText() {
    $postId = $this->createPostWithTitle('Rock &#039;n&#039; Roll');
    $postMarker = '<h3 data-post-id="' . $postId . '">x</h3>';
    $out = $this->shortcodesObject->replace('Deal <<New: [newsletter:post_title]>>', $postMarker, null, $isPlainText = true);
    verify($out)->equals("Deal <<New: Rock 'n' Roll>>");
  }

  public function testItLeavesLinkPartEmptyWhenTheUrlBuiltFromShortcodesIsInvalid() {
    $this->newsletter->setSubject('script:void(0)');
    verify($this->shortcodesObject->replace('<a href="java[newsletter:subject]">x</a>'))->equals('<a href="">x</a>');
    verify($this->shortcodesObject->replace('<a href="[date:custom | format:\j\a\v\a][newsletter:subject]">x</a>'))->equals('<a href="">x</a>');
    $this->newsletter->setSubject('javascript:void(0)');
    verify($this->shortcodesObject->replace('<a href=" [newsletter:subject]">x</a>'))->equals('<a href="">x</a>');
    verify($this->shortcodesObject->replace("<a class='b' href='" . str_repeat(' ', 2049) . "[newsletter:subject]'>x</a>"))->equals("<a class='b' href=''>x</a>");
    verify($this->shortcodesObject->replace('<a href="https://example.com/?q=[newsletter:subject]">x</a>'))->equals('<a href="https://example.com/?q=javascript:void(0)">x</a>');
    $this->newsletter->setSubject('javascript');
    verify($this->shortcodesObject->replace('<a href="[newsletter:subject]:void(0)">x</a>'))->equals('<a href="">x</a>');
    verify($this->shortcodesObject->replace('<img src=[newsletter:subject]:void(0) alt="x">'))->equals('<img src= alt="x">');
    $this->newsletter->setSubject("\t");
    verify($this->shortcodesObject->replace('<a href="java[newsletter:subject]script:void(0)">x</a>'))->equals('<a href="">x</a>');
  }

  public function testItShowsNewsletterSubjectAsTextInHtml() {
    $this->newsletter->setSubject('Deals <b>now</b> & more');
    $out = $this->shortcodesObject->replace('<p>[newsletter:subject]</p>');
    verify($out)->equals('<p>Deals &lt;b&gt;now&lt;/b&gt; &amp; more</p>');
  }

  public function testItShowsCustomFieldDefaultAsTextInHtml() {
    $out = $this->shortcodesObject->replace('<p>[subscriber:cf_999999 | default:<b>Friend</b>]</p>');
    verify($out)->equals('<p>&lt;b&gt;Friend&lt;/b&gt;</p>');
  }

  public function testItDoesNotDoubleEncodeCustomFieldDefaultFromHtml() {
    $out = $this->shortcodesObject->replace('<p>[subscriber:cf_999999 | default:Friend&#039;s &amp; co &lt;3]</p>');
    verify($out)->equals('<p>Friend&#039;s &amp; co &lt;3</p>');
  }

  public function testItShowsCustomFieldDefaultWithWordPressSyntaxAsTextInHtml() {
    $out = $this->shortcodesObject->replace('<p>[subscriber:cf_999999 default=&quot;&lt;b&gt;Friend&lt;/b&gt;&quot;]</p>');
    verify($out)->equals('<p>&lt;b&gt;Friend&lt;/b&gt;</p>');
  }

  public function testItShowsCustomDateFormatAsTextInHtml() {
    $out = $this->shortcodesObject->replace('<p>[date:custom | format:\<\b\>]</p>');
    verify($out)->equals('<p>&lt;b&gt;</p>');
  }

  public function testItKeepsSubjectAndDefaultValuesAsTheyAreInPlainText() {
    $this->newsletter->setSubject('Deals <b>now</b> & more');
    $out = $this->shortcodesObject->replace("[newsletter:subject] / [subscriber:cf_999999 | default:Friend's] / [date:custom | format:\<\b\>]", null, null, $isPlainText = true);
    verify($out)->equals("Deals <b>now</b> & more / Friend's / <b>");
  }

  public function testItLeavesLinkEmptyWhenTheReplacedUrlIsInvalid() {
    $this->newsletter->setSubject('javascript:void(0)');
    verify($this->shortcodesObject->replace('<a href="[newsletter:subject]">x</a>'))->equals('<a href="">x</a>');
    verify($this->shortcodesObject->replace("<a class='b' href = '[newsletter:subject]'>x</a>"))->equals("<a class='b' href = ''>x</a>");
    verify($this->shortcodesObject->replace('<a href="[subscriber:cf_999999 | default:JavaScript:void(0)]">x</a>'))->equals('<a href="">x</a>');
    verify($this->shortcodesObject->replace('<img src="[subscriber:cf_999999 | default:data:text/html,x]" />'))->equals('<img src="" />');
  }

  public function testItKeepsAllowedUrlsReplacedInLinks() {
    verify($this->shortcodesObject->replace('<a href="[subscriber:cf_999999 | default:mailto:sales@example.com]">x</a>'))->equals('<a href="mailto:sales@example.com">x</a>');
    verify($this->shortcodesObject->replace('<a href="tel:[subscriber:cf_999999 | default:+420123456789]">x</a>'))->equals('<a href="tel:+420123456789">x</a>');
    $this->newsletter->setSubject('javascript:void(0)');
    verify($this->shortcodesObject->replace('<a title="[newsletter:subject]" href="#">x</a>'))->equals('<a title="javascript:void(0)" href="#">x</a>');
  }

  public function testItEncodesOnlyTheAttributeOccurrenceWhenTheSameShortcodeIsAlsoInText() {
    $postId = $this->createPostWithTitle('Spring sale" data-extra="yes');
    $out = $this->replaceWithPostTitle($postId, '<img alt="[newsletter:post_title]" /><p>[newsletter:post_title]</p>');
    verify($out)->equals('<img alt="Spring sale&quot; data-extra=&quot;yes" /><p>Spring sale" data-extra="yes</p>');
  }

  public function testItDoesNotReplaceShortcodesInsideAValueAlreadyReplacedInAnAttribute() {
    $postId = $this->createPostWithTitle('Sale [newsletter:post_title]"');
    $out = $this->replaceWithPostTitle($postId, '<img alt="[newsletter:post_title]" />');
    verify($out)->equals("<img alt=\"Sale [\u{2060}newsletter:post_title]&quot;\" />");
  }

  public function testItKeepsLinkShortcodeUrlUnchangedInsideAnAttribute() {
    $url = $this->shortcodesObject->process(['[link:subscription_unsubscribe_url]'])[0];
    verify($url)->stringContainsString('&');
    $out = $this->shortcodesObject->replace('<a href="[link:subscription_unsubscribe_url]">x</a>');
    verify($out)->equals('<a href="' . $url . '">x</a>');
  }

  public function testItDoesNotDoubleEncodeSubscriberValuesInsideAnAttribute() {
    $this->subscriber->setFirstName('Tom & "Jerry"');
    $out = $this->shortcodesObject->replace('<img alt="[subscriber:firstname]" />');
    verify($out)->equals('<img alt="Tom &amp; &quot;Jerry&quot;" />');
  }

  public function testPostNotificationNumberStaysTheSameAfterSending(): void {
    $parent = (new NewsletterFactory())->withPostNotificationsType()->create();
    $first = (new NewsletterFactory())->withPostNotificationHistoryType()->withParent($parent)
      ->withSentStatus()->create();
    $second = (new NewsletterFactory())->withPostNotificationHistoryType()->withParent($parent)
      ->withSentStatus()->create();
    $sending = (new NewsletterFactory())->withPostNotificationHistoryType()->withParent($parent)
      ->withStatus(NewsletterEntity::STATUS_SENDING)->create();

    $this->shortcodesObject->setNewsletter($first);
    verify($this->shortcodesObject->process(['[newsletter:number]'])[0])->same('1');
    $this->shortcodesObject->setNewsletter($second);
    verify($this->shortcodesObject->process(['[newsletter:number]'])[0])->same('2');
    $this->shortcodesObject->setNewsletter($sending);
    verify($this->shortcodesObject->process(['[newsletter:number]'])[0])->same('3');
  }

  public function testPostNotificationNumbersStayTheSameWhileResendingAnEarlierOne(): void {
    $parent = (new NewsletterFactory())->withPostNotificationsType()->create();
    $resent = (new NewsletterFactory())->withPostNotificationHistoryType()->withParent($parent)
      ->withSentStatus()->create();
    $later = (new NewsletterFactory())->withPostNotificationHistoryType()->withParent($parent)
      ->withSentStatus()->create();
    $resent->setSentAt(new \DateTime('2026-01-01 10:00:00'));
    $resent->setStatus(NewsletterEntity::STATUS_SENDING);
    $this->entityManager->flush();

    $this->shortcodesObject->setNewsletter($resent);
    verify($this->shortcodesObject->process(['[newsletter:number]'])[0])->same('1');
    $this->shortcodesObject->setNewsletter($later);
    verify($this->shortcodesObject->process(['[newsletter:number]'])[0])->same('2');
  }

  public function testSubscriberShortcodesRequireSubscriberObjectOrFalseValue() {
    // when subscriber is empty, original value is returned
    $this->shortcodesObject->setSubscriber(null);
    $result = $this->shortcodesObject->process(['[subscriber:firstname | default:test]']);
    verify($result[0])->equals('[subscriber:firstname | default:test]');
    // when subscriber is an object, proper value is returned
    $this->shortcodesObject->setSubscriber($this->subscriber);
    $result = $this->shortcodesObject->process(['[subscriber:firstname | default:test]']);
    verify($result[0])->equals($this->subscriber->getFirstName());
    // when subscriber hasn't name, the default value is returned
    $this->subscriber->setFirstName('');
    $this->shortcodesObject->setSubscriber($this->subscriber);
    $result = $this->shortcodesObject->process(['[subscriber:firstname | default:test]']);
    verify($result[0])->equals('test');
  }

  public function testSubscriberFirstAndLastNameShortcodesReturnDefaultValueWhenDataIsEmpty() {
    // when subscriber exists but first or last names are empty, default value is returned
    $subscriber = $this->subscriber;
    $subscriber->setFirstName('');
    $subscriber->setLastName('');
    $result = $this->shortcodesObject->process(['[subscriber:firstname | default:test]']);
    verify($result[0])->equals('test');
    $result = $this->shortcodesObject->process(['[subscriber:lastname | default:test]']);
    verify($result[0])->equals('test');
  }

  public function testSanitizeName() {
    $subscriber = $this->subscriber;
    $subscriber->setFirstName(' "><img src=x onError=prompt(1)>');
    $subscriber->setLastName(' "><img src=x onError=prompt(2)>');
    $result = $this->shortcodesObject->process(['[subscriber:firstname | default:test]']);
    verify($result[0])->equals(' &quot;&gt;&lt;img src=x onError=prompt(1)&gt;');
    $result = $this->shortcodesObject->process(['[subscriber:lastname | default:test]']);
    verify($result[0])->equals(' &quot;&gt;&lt;img src=x onError=prompt(2)&gt;');
  }

  public function testSanitizeEmailAndDisplayName() {
    $subscriber = $this->subscriber;
    $subscriber->setEmail('"><img src=x>@example.com');
    $result = $this->shortcodesObject->process(['[subscriber:email]']);
    verify($result[0])->equals('&quot;&gt;&lt;img src=x&gt;@example.com');

    wp_update_user(['ID' => $this->wPUser->ID, 'display_name' => 'x & y']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $subscriber->setWpUserId((int)$this->wPUser->ID); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $result = $this->shortcodesObject->process(['[subscriber:displayname | default:test]']);
    verify($result[0])->equals('x &amp; y');
  }

  public function testItKeepsTagsInSubscriberValuesAsText() {
    $customField = new CustomFieldEntity();
    $customField->setName('nickname');
    $customField->setType(CustomFieldEntity::TYPE_TEXT);
    $this->entityManager->persist($customField);
    $this->entityManager->persist(new SubscriberCustomFieldEntity($this->subscriber, $customField, '[date:d]'));
    $this->entityManager->flush();
    wp_update_user(['ID' => $this->wPUser->ID, 'display_name' => '[date:m]']); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->subscriber->setWpUserId((int)$this->wPUser->ID); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    $this->subscriber->setLastName('[date:y]');
    $result = $this->shortcodesObject->process(['[subscriber:lastname]', '[subscriber:displayname]', '[subscriber:cf_' . $customField->getId() . ']']);
    verify($result)->same(["[\u{2060}date:y]", "[\u{2060}date:m]", "[\u{2060}date:d]"]);
  }

  public function testItCanProcessSubscriberShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $result =
      $shortcodesObject->process(['[subscriber:firstname]']);
    verify($result[0])->equals($this->subscriber->getFirstName());
    $result =
      $shortcodesObject->process(['[subscriber:lastname]']);
    verify($result[0])->equals($this->subscriber->getLastName());
    $result =
      $shortcodesObject->process(['[subscriber:displayname]']);
    verify($result[0])->equals($this->wPUser->display_name);

    $subscribersRepository = $this->diContainer->get(SubscribersRepository::class);
    $subscriberCount = $subscribersRepository->countBy(
      [
        'status' => [
          SubscriberEntity::STATUS_SUBSCRIBED,
        ],
      ]
    );

    $result =
      $shortcodesObject->process(['[subscriber:count]']);
    verify($result[0])->equals($subscriberCount);
    $this->subscriber->setStatus('unsubscribed');
  }

  public function testItCanProcessSubscriberCustomFieldShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $subscriber = $this->subscriber;
    $customField = new CustomFieldEntity();
    $customField->setName('custom_field_name');
    $customField->setType('text');
    $this->entityManager->persist($customField);
    $this->entityManager->flush();
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ']']
    );
    verify($result[0])->equals('');
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ' | default:custom field value]']
    );
    verify($result[0])->equals('custom field value');
    $subscriberCustomField = new SubscriberCustomFieldEntity($subscriber, $customField, 'custom_field_value');
    $this->entityManager->persist($subscriberCustomField);
    $this->entityManager->flush();
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ']']
    );
    verify($result[0])->equals($subscriberCustomField->getValue());
  }

  public function testItCanProcessCheckboxCustomFieldShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $subscriber = $this->subscriber;

    $customField = new CustomFieldEntity();
    $customField->setName('terms_agreement');
    $customField->setType(CustomFieldEntity::TYPE_CHECKBOX);
    $customField->setParams(['values' => [['value' => 'I agree to the <a href="https://example.com">terms &amp; conditions</a>']]]);
    $this->entityManager->persist($customField);
    $this->entityManager->flush();

    // No value set — should return empty string
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ']']
    );
    verify($result[0])->equals('');

    // Checked (value = '1') — should return the checkbox label, not '1'
    $subscriberCustomField = new SubscriberCustomFieldEntity($subscriber, $customField, '1');
    $this->entityManager->persist($subscriberCustomField);
    $this->entityManager->flush();
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ']']
    );
    verify($result[0])->equals('I agree to the terms &amp; conditions');

    // Unchecked (value = '') — should return empty string
    $subscriberCustomField->setValue('');
    $this->entityManager->flush();
    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ']']
    );
    verify($result[0])->equals('');
  }

  public function testItCanFormatDateCustomFieldShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $subscriber = $this->subscriber;

    $customField = new CustomFieldEntity();
    $customField->setName('birthday');
    $customField->setType(CustomFieldEntity::TYPE_DATE);
    $customField->setParams(['date_type' => 'year_month_day', 'date_format' => 'YYYY-MM-DD']);
    $this->entityManager->persist($customField);
    $this->entityManager->flush();

    $subscriberCustomField = new SubscriberCustomFieldEntity($subscriber, $customField, '2010-04-20 00:00:00');
    $this->entityManager->persist($subscriberCustomField);
    $this->entityManager->flush();

    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ' | format:F j]']
    );
    verify($result[0])->equals('April 20');

    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ' | format:Y]']
    );
    verify($result[0])->equals('2010');
  }

  public function testItShowsFormattedDateCustomFieldAsTextInHtml() {
    $customField = new CustomFieldEntity();
    $customField->setName('birthday');
    $customField->setType(CustomFieldEntity::TYPE_DATE);
    $customField->setParams(['date_type' => 'year_month_day', 'date_format' => 'YYYY-MM-DD']);
    $this->entityManager->persist($customField);
    $this->entityManager->persist(new SubscriberCustomFieldEntity($this->subscriber, $customField, '2010-04-20 00:00:00'));
    $this->entityManager->flush();

    $out = $this->shortcodesObject->replace('<p>[subscriber:cf_' . $customField->getId() . ' | format:\<\b\>Y]</p>');
    verify($out)->equals('<p>&lt;b&gt;2010</p>');
  }

  public function testItReturnsEmptyStringForEmptyDateCustomFieldWithFormat() {
    $shortcodesObject = $this->shortcodesObject;
    $subscriber = $this->subscriber;

    $customField = new CustomFieldEntity();
    $customField->setName('birthday');
    $customField->setType(CustomFieldEntity::TYPE_DATE);
    $customField->setParams(['date_type' => 'year_month_day', 'date_format' => 'YYYY-MM-DD']);
    $this->entityManager->persist($customField);
    $this->entityManager->flush();

    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ' | format:F j]']
    );
    verify($result[0])->equals('');
  }

  public function testItIgnoresFormatForNonDateCustomField() {
    $shortcodesObject = $this->shortcodesObject;
    $subscriber = $this->subscriber;

    $customField = new CustomFieldEntity();
    $customField->setName('nickname');
    $customField->setType('text');
    $this->entityManager->persist($customField);
    $this->entityManager->flush();

    $subscriberCustomField = new SubscriberCustomFieldEntity($subscriber, $customField, 'John');
    $this->entityManager->persist($subscriberCustomField);
    $this->entityManager->flush();

    $result = $shortcodesObject->process(
      ['[subscriber:cf_' . $customField->getId() . ' | format:F j]']
    );
    verify($result[0])->equals('John');
  }

  public function testItCanProcessLinkShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $result =
      $shortcodesObject->process(['[link:subscription_unsubscribe_url]']);
    verify($result['0'])->stringMatchesRegExp('/^http.*?action=confirm_unsubscribe/');
    $linkData = $this->getLinkData($result['0']);
    verify($linkData['email'])->equals($this->subscriber->getEmail());
    verify($linkData['token'])->equals($this->subscriber->getLinkToken());

    $result =
      $shortcodesObject->process(['[link:subscription_instant_unsubscribe_url]']);
    verify($result['0'])->stringMatchesRegExp('/^http.*?action=unsubscribe/');
    $linkData = $this->getLinkData($result['0']);
    verify($linkData['email'])->equals($this->subscriber->getEmail());
    verify($linkData['token'])->equals($this->subscriber->getLinkToken());

    $result =
      $shortcodesObject->process(['[link:subscription_manage_url]']);
    verify($result['0'])->stringMatchesRegExp('/^http.*?action=manage/');
    $linkData = $this->getLinkData($result['0']);
    verify($linkData['email'])->equals($this->subscriber->getEmail());
    verify($linkData['token'])->equals($this->subscriber->getLinkToken());

    $result =
      $shortcodesObject->process(['[link:newsletter_view_in_browser_url]']);
    verify($result['0'])->stringMatchesRegExp('/^http.*?endpoint=view_in_browser/');
    $linkData = $this->getLinkData($result['0']);
    verify($linkData['newsletter_id'])->equals($this->newsletter->getId());
    verify($linkData['newsletter_hash'])->equals($this->newsletter->getHash());
    verify($linkData['subscriber_token'])->equals($this->subscriber->getLinkToken());
    verify($linkData['subscriber_id'])->equals($this->subscriber->getId());

    $result = $shortcodesObject->process(['[link:subscription_re_engage_url]']);
    verify($result['0'])->stringMatchesRegExp('/^http.*?endpoint=subscription&action=re_engagement/');
    $linkData = $this->getLinkData($result['0']);
    verify($linkData['email'])->equals($this->subscriber->getEmail());
    verify($linkData['token'])->equals($this->subscriber->getLinkToken());
  }

  public function testItReplacesTrackingOptOutLinkShortcode() {
    $result = $this->shortcodesObject->replace('[link:subscription_tracking_opt_out_url]');
    $this->assertStringContainsString('action=tracking_opt_out', (string)$result);
    $this->assertStringContainsString('endpoint=subscription', (string)$result);
  }

  private function getLinkData(string $link): array {
    $parsedUrlQuery = parse_url($link, PHP_URL_QUERY);
    $queryData = [];
    parse_str((string)$parsedUrlQuery, $queryData);
    $queryData['data'] = is_string($queryData['data']) ? $queryData['data'] : implode('', array_map(static fn($v): string => is_scalar($v) ? (string)$v : '', $queryData['data']));
    return $this->newsletterUrl->transformUrlDataObject(json_decode(base64_decode($queryData['data']), true));
  }

  public function testItReturnsShortcodeWhenTrackingEnabled() {
    $shortcodesObject = $this->shortcodesObject;
    $shortcodesObject->setWpUserPreview(false);
    // Returns URL when tracking is not enabled
    $shortcode = '[link:subscription_unsubscribe_url]';
    $result =
      $shortcodesObject->process([$shortcode]);
    verify($result['0'])->stringMatchesRegExp('/^http.*?action=confirm_unsubscribe/');
    // Returns shortcodes when tracking enabled
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    $initialShortcodes = [
      '[link:subscription_unsubscribe_url]',
      '[link:subscription_instant_unsubscribe_url]',
      '[link:subscription_manage_url]',
      '[link:newsletter_view_in_browser_url]',
    ];
    $expectedTransformedShortcodes = [
      '[link:subscription_unsubscribe_url]',
      '[link:subscription_instant_unsubscribe_url]',
      '[link:subscription_manage_url]',
      '[link:newsletter_view_in_browser_url]',
    ];
    // tracking function only works during sending, so queue object must not be false
    $shortcodesObject->setQueue($this->_createQueue());
    $result = $shortcodesObject->process($initialShortcodes);
    foreach ($result as $index => $transformedShortcode) {
      // 1. result must not contain a link
      verify($transformedShortcode)->stringMatchesRegExp('/^((?!href="http).)*$/');
      // 2. result must include a URL shortcode. for example:
      // [link:subscription_unsubscribe] should become
      // [link:subscription_unsubscribe_url]
      verify($transformedShortcode)
        ->stringMatchesRegExp('/' . preg_quote($expectedTransformedShortcodes[$index]) . '/');
    }
  }

  public function testItReturnsDefaultLinksWhenPreviewIsEnabled() {
    $shortcodesObject = $this->shortcodesObject;
    $shortcodesObject->setWpUserPreview(true);
    $shortcodesObject->setSubscriber(null);
    $shortcodes = [
      '[link:subscription_unsubscribe_url]',
      '[link:subscription_instant_unsubscribe_url]',
      '[link:subscription_manage_url]',
      '[link:newsletter_view_in_browser_url]',
    ];
    $links = [
      $this->subscriptionUrlFactory->getConfirmUnsubscribeUrl(null),
      $this->subscriptionUrlFactory->getUnsubscribeUrl(null),
      $this->subscriptionUrlFactory->getManageUrl(null),
      $this->newsletterUrl->getViewInBrowserUrl($this->newsletter),
    ];
    $result = $shortcodesObject->process($shortcodes);
    // hash is returned
    foreach ($result as $index => $transformedShortcode) {
      verify($transformedShortcode)->equals($links[$index]);
    }
  }

  public function testItCanProcessShortcodeWithEmptyDefault() {
    $shortcode = '[subscriber:lastname | default:]';
    $shortcodesObject = $this->shortcodesObject;
    $subscriberWithoutLastname = new SubscriberEntity();
    $shortcodesObject->setSubscriber($subscriberWithoutLastname);
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals('');
  }

  public function testItCanProcessCustomLinkShortcodes() {
    $shortcodesObject = $this->shortcodesObject;
    $shortcodesObject->setWpUserPreview(false);
    $shortcode = '[link:shortcode arg1="val1" arg2="val2"]'; // WP style arguments
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->null();
    remove_all_filters('mailpoet_newsletter_shortcode_link');
    add_filter('mailpoet_newsletter_shortcode_link', function($shortcode, $newsletter, $subscriber, $queue, $arguments) {
      verify($arguments)->arrayCount(2);
      verify($arguments['arg1'])->equals('val1');
      verify($arguments['arg2'])->equals('val2');
      if ($shortcode === '[link:shortcode]') return 'success';
    }, 10, 5);

    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals('success');
    $this->settings->set('tracking.level', TrackingConfig::LEVEL_PARTIAL);
    // tracking function only works during sending, so queue object must not be false
    $shortcodesObject->setQueue($this->_createQueue());
    $result = $shortcodesObject->process([$shortcode], 'x');
    // when tracking is enabled, the shortcode is returned without arguments
    verify($result[0])->equals('[link:shortcode]');
  }

  public function testItPassesArgumentsToCustomLinkShortcodesInClickTracking() {
    $linkCategory = $this->diContainer->get(\MailPoet\Newsletter\Shortcodes\Categories\Link::class);

    // Set up a custom filter that expects arguments
    remove_all_filters('mailpoet_newsletter_shortcode_link');
    $argumentsReceived = null;
    add_filter('mailpoet_newsletter_shortcode_link', function($shortcode, $newsletter, $subscriber, $queue, $arguments, $wpUserPreview) use (&$argumentsReceived) {
      $argumentsReceived = $arguments;
      if ($shortcode === '[link:express_login]') {
        return 'https://example.com/express-login?token=xyz&valid_for=' . ($arguments['valid_for'] ?? 'missing');
      }
      return $shortcode;
    }, 10, 6);

    // Test the processShortcodeAction method (used during click tracking for URL fields)
    $shortcodeWithArgs = '[link:express_login valid_for="1month" link="https://example.com/checkout"]';
    $result = $linkCategory->processShortcodeAction(
      $shortcodeWithArgs,
      $this->newsletter,
      $this->subscriber,
      null,
      false
    );

    verify($argumentsReceived)->isArray();
    verify($argumentsReceived)->arrayHasKey('valid_for');
    verify($argumentsReceived['valid_for'])->equals('1month');
    verify($argumentsReceived)->arrayHasKey('link');
    verify($argumentsReceived['link'])->equals('https://example.com/checkout');
    verify($result)->equals('https://example.com/express-login?token=xyz&valid_for=1month');
  }

  public function testItStripsQuotesFromShortcodeArguments() {
    // Test that quotes are properly stripped from attribute values
    $linkCategory = $this->diContainer->get(\MailPoet\Newsletter\Shortcodes\Categories\Link::class);

    remove_all_filters('mailpoet_newsletter_shortcode_link');
    $argumentsReceived = null;
    add_filter('mailpoet_newsletter_shortcode_link', function($shortcode, $newsletter, $subscriber, $queue, $arguments, $wpUserPreview) use (&$argumentsReceived) {
      $argumentsReceived = $arguments;
      if ($shortcode === '[link:test_link]') {
        $token = $arguments['token'] ?? 'default';
        return "https://example.com/test?token={$token}";
      }
      return $shortcode;
    }, 10, 6);

    // Test with regular double quotes
    $result = $linkCategory->processShortcodeAction(
      '[link:test_link token="abc123"]',
      $this->newsletter,
      $this->subscriber,
      null,
      false
    );

    verify($argumentsReceived)->isArray();
    verify($argumentsReceived['token'])->equals('abc123');
    verify($result)->equals('https://example.com/test?token=abc123');

    // Test with HTML-encoded quotes (as it appears when extracted from HTML)
    $result2 = $linkCategory->processShortcodeAction(
      '[link:test_link token=&quot;abc123&quot;]',
      $this->newsletter,
      $this->subscriber,
      null,
      false
    );

    verify($argumentsReceived['token'])->equals('abc123');
    verify($result2)->equals('https://example.com/test?token=abc123');
  }

  public function testItSupportsMailPoetPipeSyntaxForArguments() {
    // Test MailPoet-style pipe syntax: [link:action | argument:value]
    $linkCategory = $this->diContainer->get(\MailPoet\Newsletter\Shortcodes\Categories\Link::class);

    remove_all_filters('mailpoet_newsletter_shortcode_link');
    $argumentsReceived = null;
    add_filter('mailpoet_newsletter_shortcode_link', function($shortcode, $newsletter, $subscriber, $queue, $arguments, $wpUserPreview) use (&$argumentsReceived) {
      $argumentsReceived = $arguments;
      if ($shortcode === '[link:test_pipe]') {
        $token = $arguments['token'] ?? 'default';
        return "https://example.com/pipe?token={$token}";
      }
      return $shortcode;
    }, 10, 6);

    // Test MailPoet pipe syntax
    $result = $linkCategory->processShortcodeAction(
      '[link:test_pipe | token:pipe123]',
      $this->newsletter,
      $this->subscriber,
      null,
      false
    );

    verify($argumentsReceived)->isArray();
    verify($argumentsReceived['token'])->equals('pipe123');
    verify($result)->equals('https://example.com/pipe?token=pipe123');
  }

  public function testItCanProcessSiteTitleShortcode() {
    $siteName = "Test site name with characters like ', & and more";
    update_option('blogname', $siteName);

    $shortcode = '[site:title]';
    $shortcodesObject = $this->shortcodesObject;
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals($siteName);
  }

  public function testItDoesNotTurnEncodedSiteTitleIntoMarkup() {
    update_option('blogname', '<b>Bold</b>Site');
    verify(get_option('blogname'))->equals('&lt;b&gt;Bold&lt;/b&gt;Site');

    $shortcode = '[site:title]';
    $shortcodesObject = $this->shortcodesObject;
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals('BoldSite');
    verify($result[0])->stringNotContainsString('<b');
  }

  public function testItTruncatesSiteTitleAtAnUnspacedLessThanSign() {
    // Same known limitation as post titles: an unspaced '<' after decoding
    // reads as the start of a tag and everything from it on is stripped.
    update_option('blogname', 'Save &lt;50% this week');

    $shortcode = '[site:title]';
    $shortcodesObject = $this->shortcodesObject;
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals('Save');
  }

  public function testItCanProcessSiteHomepageLinkShortcode() {
    /** @var string $home */
    $home = get_option('home');
    $siteUrl = strval($home);
    /** @var string $blogName */
    $blogName = get_option('blogname');
    $siteName = strval($blogName);

    $shortcode = '[site:homepage_link]';
    $shortcodesObject = $this->shortcodesObject;
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals("<a target=\"_blank\" href=\"{$siteUrl}\">{$siteName}</a>");
  }

  public function testItCanProcessSiteHomepageUrlShortcode() {
    $optionName = 'home';
    $siteUrl = get_option($optionName);

    $shortcode = '[site:homepage_url]';
    $shortcodesObject = $this->shortcodesObject;
    $result = $shortcodesObject->process([$shortcode]);
    verify($result[0])->equals($siteUrl);
  }

  public function _createWPPost() {
    // Because when a user with role author publish a post containing in the title the character "&", the title is saved as "&amp;"
    $data = [
      'post_title' => 'Sample Post &amp; <strong>strong</strong>',
      'post_content' => 'contents',
      'post_status' => 'publish',
    ];
    return wp_insert_post($data);
  }

  /**
   * Saves the title as is, the way it is stored for users with the unfiltered_html capability.
   * Since WordPress 7.2, the kses title filter for other users decodes entities.
   */
  private function createPostWithTitle(string $title): int {
    $ksesPriority = has_filter('title_save_pre', 'wp_filter_kses');
    remove_filter('title_save_pre', 'wp_filter_kses');
    try {
      $postId = wp_insert_post([
        'post_title' => $title,
        'post_content' => 'contents',
        'post_status' => 'publish',
      ]);
    } finally {
      if ($ksesPriority !== false) {
        add_filter('title_save_pre', 'wp_filter_kses', $ksesPriority);
      }
    }
    $this->additionalPostIds[] = $postId;
    $post = get_post($postId);
    $this->assertInstanceOf(WP_Post::class, $post);
    verify($post->post_title)->equals($title); // phpcs:ignore Squiz.NamingConventions.ValidVariableName.MemberNotCamelCaps
    return $postId;
  }

  private function processPostTitle(int $postId): string {
    $content = '<a data-post-id="' . $postId . '" href="#">x</a>';
    $result = $this->shortcodesObject->process(['[newsletter:post_title]'], $content);
    return $result[0];
  }

  private function replaceWithPostTitle(int $postId, string $content): string {
    $postMarker = '<h3 data-post-id="' . $postId . '">x</h3>';
    $out = $this->shortcodesObject->replace($postMarker . $content);
    return substr($out, strlen($postMarker));
  }

  public function _createWPUser() {
    wp_create_user('phoenix_test_user', 'pass', 'phoenix@test.com');
    $wPUser = get_user_by('login', 'phoenix_test_user');
    return $wPUser;
  }

  public function _createSubscriber(): SubscriberEntity {
    $subscriber = new SubscriberEntity();
    $subscriber->setFirstName('Donald');
    $subscriber->setLastName('Trump');
    $subscriber->setEmail('mister@trump.com');
    $subscriber->setStatus(SubscriberEntity::STATUS_SUBSCRIBED);
    $subscriber->setWpUserId($this->wPUser->ID);
    $subscriber->setLinkToken(Security::generateHash());
    return $subscriber;
  }

  public function _createNewsletter(?NewsletterEntity $parent = null, $type = NewsletterEntity::TYPE_NOTIFICATION): NewsletterEntity {
    $newsletter = new NewsletterEntity();
    $newsletter->setSubject('some subject');
    $newsletter->setType($type);
    $newsletter->setHash(Security::generateHash());
    $newsletter->setStatus(NewsletterEntity::STATUS_SENT);
    if ($parent) {
      $newsletter->setParent($parent);
    }
    return $newsletter;
  }

  /** @return SendingQueueEntity */
  public function _createQueue(): SendingQueueEntity {
    $queue = new SendingQueueEntity();
    $queue->setNewsletter($this->newsletter);
    return $queue;
  }

  public function _after() {
    parent::_after();
    $this->cleanup();
    if (get_option('blogname') !== $this->blognameBackup) {
      update_option('blogname', $this->blognameBackup);
    }
  }

  public function cleanup() {
    require_once ABSPATH . 'wp-admin/includes/user.php';
    require_once ABSPATH . 'wp-admin/includes/ms.php';
    if ($this->wPPost) wp_delete_post($this->wPPost, true);
    if ($this->wPUser) {
      is_multisite() ? wpmu_delete_user($this->wPUser->ID) : wp_delete_user($this->wPUser->ID);
    }
    foreach ($this->additionalPostIds as $postId) {
      wp_delete_post($postId, true);
    }
    $this->additionalPostIds = [];
  }
}
