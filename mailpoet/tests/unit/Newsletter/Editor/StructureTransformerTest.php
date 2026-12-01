<?php declare(strict_types = 1);

namespace MailPoet\Test\Newsletter\Editor;

use MailPoet\Newsletter\Editor\StructureTransformer;

class StructureTransformerTest extends \MailPoetUnitTest {
  /** @var StructureTransformer */
  private $transformer;

  public function _before() {
    parent::_before();
    $this->transformer = new StructureTransformer();
  }

  public function testItExtractsImagesAsImageBlocks() {
    $html = '<p><i>italic</i><em>previous text<a href="#mylink"><img src="#myimage" /></a>next text</em><b>bolded</b></p>';

    $blocks = $this->transformer->transform($html, false);

    verify($blocks)->arrayCount(3);
    verify($blocks[0]['type'])->equals('text');
    verify($blocks[0]['text'])->equals('<p><i>italic</i><em>previous text</em></p>');

    verify($blocks[1]['type'])->equals('image');
    verify($blocks[1]['src'])->equals('#myimage');
    verify($blocks[1]['link'])->equals('#mylink');

    verify($blocks[2]['type'])->equals('text');
    verify($blocks[2]['text'])->equals('<p><em>next text</em><b>bolded</b></p>');
  }

  public function testItDecodesHtmlEntitiesInImageBlockValues() {
    $html = '<a href="https://example.com/?a=1&amp;b=2"><img src="https://example.com/image.php?w=600&amp;h=400" alt="Tom &amp; Jerry" /></a>';

    $blocks = $this->transformer->transform($html, false);

    verify($blocks[0]['src'])->same('https://example.com/image.php?w=600&h=400');
    verify($blocks[0]['alt'])->same('Tom & Jerry');
    verify($blocks[0]['link'])->same('https://example.com/?a=1&b=2');
  }
}
