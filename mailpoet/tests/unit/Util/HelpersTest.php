<?php declare(strict_types = 1);

namespace MailPoet\Test\Util;

use MailPoet\Util\Helpers;

class HelpersTest extends \MailPoetUnitTest {
  public function testItReplacesLinkTags() {
    $source = '[link]example link[/link]';
    $link = 'http://example.com';
    verify(Helpers::replaceLinkTags($source, $link))
      ->equals('<a href="' . $link . '">example link</a>');
  }

  public function testItReplacesLinkTagsAndAddsAttributes() {
    $source = '[link]example link[/link]';
    $link = 'http://example.com';
    $attributes = [
      'class' => 'test class',
      'target' => '_blank',
    ];
    verify(Helpers::replaceLinkTags($source, $link, $attributes))
      ->equals('<a class="test class" target="_blank" href="' . $link . '">example link</a>');
  }

  public function testItAcceptsCustomLinkTag() {
    $source = '[custom_link_tag]example link[/custom_link_tag]';
    $link = 'http://example.com';
    verify(Helpers::replaceLinkTags($source, $link, [], 'custom_link_tag'))
      ->equals('<a href="' . $link . '">example link</a>');
  }

  public function testItChecksForValidJsonString() {
    verify(Helpers::isJson(123))->false();
    $json = json_encode(['one' => 1, 'two' => 2]);
    verify(Helpers::isJson($json))->true();
  }

  public function testItTrimStringsRecursively() {
    verify(Helpers::recursiveTrim('  foo'))->equals('foo');
    verify(Helpers::recursiveTrim('foo  '))->equals('foo');
    verify(Helpers::recursiveTrim(123))->equals(123);
    verify(Helpers::recursiveTrim([
      'name' => '   some text here   ',
      'list' => [
        'string 1',
        'string 2   ',
        '  string 3   ',
      ],
      'number' => 523,
    ]))->equals([
      'name' => 'some text here',
      'list' => [
        'string 1',
        'string 2',
        'string 3',
      ],
      'number' => 523,
    ]);
  }

  public function testSanitizeSearch() {
    verify(Helpers::escapeSearch('Hello'))->equals('Hello');
    verify(Helpers::escapeSearch('Hello '))->equals('Hello');
    verify(Helpers::escapeSearch(' Hello '))->equals('Hello');
    verify(Helpers::escapeSearch('%Hello '))->equals('\%Hello');
    verify(Helpers::escapeSearch('%Hello %'))->equals('\%Hello \%');
    verify(Helpers::escapeSearch('He%llo'))->equals('He\%llo');
    verify(Helpers::escapeSearch('He_llo'))->equals('He\_llo');
    verify(Helpers::escapeSearch('He\\llo'))->equals('He\\\llo');
  }

  public function testMaskEmail() {
    verify(Helpers::maskEmail('john.doe@example.com'))->equals('j***@e***.com');
    verify(Helpers::maskEmail('a@b.com'))->equals('a***@b***.com');
    verify(Helpers::maskEmail('a@mail.example.com'))->equals('a***@m***.com');
    verify(Helpers::maskEmail('  john.doe@example.com  '))->equals('j***@e***.com');
    verify(Helpers::maskEmail('john+tag@example.co.uk'))->equals('j***@e***.uk');
    verify(Helpers::maskEmail('john@doe@example.com'))->equals('j***@e***.com');
  }

  public function testMaskEmailsInText() {
    verify(Helpers::maskEmailsInText('Recipients failed: <jane@example.com>, \'john@doe.org\'.'))
      ->equals('Recipients failed: <j***@e***.com>, \'j***@d***.org\'.');
    verify(Helpers::maskEmailsInText('SMTP Error: jane@example.com: 550 5.7.1'))->equals('SMTP Error: j***@e***.com: 550 5.7.1');
    verify(Helpers::maskEmailsInText('Connection refused'))->equals('Connection refused');
  }

  public function testMaskEmailHandlesValuesThatAreNotEmails() {
    verify(Helpers::maskEmail('a@localhost'))->equals('a***@l***');
    verify(Helpers::maskEmail('notanemail'))->equals('***');
    verify(Helpers::maskEmail('@example.com'))->equals('***');
    verify(Helpers::maskEmail('john.doe@'))->equals('***');
    verify(Helpers::maskEmail(''))->equals('');
    verify(Helpers::maskEmail('   '))->equals('');
  }

  public function testMaskEmailLengthDoesNotFollowTheInput() {
    verify(Helpers::maskEmail('j@example.com'))
      ->equals(Helpers::maskEmail('jonathan.livingston.seagull@example.com'));
  }
}
