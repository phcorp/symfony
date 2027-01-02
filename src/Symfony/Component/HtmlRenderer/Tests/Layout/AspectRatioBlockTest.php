<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AspectRatioBlockTest extends TestCase
{
    public function testRatioDependentBlockAndChildHeights()
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/AspectRatioBlocks/input.json'), true, 512, \JSON_THROW_ON_ERROR) as $case) {
            $document = \Dom\HTMLDocument::createFromString($case['html']);
            $source = $document->saveHtml();
            $owner = $document->getElementById('owner');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 300));
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($owner, $document->getElementById('owner'));
            foreach (['owner', 'image'] as $id) {
                $bounds = $result->getBounds($document->getElementById($id))[0];
                $this->assertSame($case['heights'][$id], $bounds->height, $case['name'].' '.$id);
            }
        }
    }

    public function testFractionalPreferredHeightKeepsContentAndBorderBoxGeometry()
    {
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer());
        // Like Chrome's, the border of .25px is one pixel wide
        foreach (['content-box' => [12.5, 7.375], 'border-box' => [10.25, 5.125]] as $sizing => [$width, $height]) {
            $style = ['width' => '10.25px', 'aspect-ratio' => '2', 'padding' => '.125px', 'border-width' => '.25px', 'box-sizing' => $sizing];
            $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', $style);
            $fragment = $engine->layout($box, 100, 100);
            $this->assertSame($width, $fragment->bounds->width);
            $this->assertSame($height, $fragment->bounds->height);
            $this->assertSame($style, $box->style);
        }
    }
}
