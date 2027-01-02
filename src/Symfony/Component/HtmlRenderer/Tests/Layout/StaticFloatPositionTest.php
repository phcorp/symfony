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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class StaticFloatPositionTest extends TestCase
{
    #[DataProvider('browserCases')]
    public function testFloatOnlyStaticPointsMatchTheirSourcePosition(array $case)
    {
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $nodes = [];
        foreach (['owner', 'a', 'p', 'b'] as $id) {
            $nodes[$id] = $document->getElementById($id);
        }
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 192));
        foreach ($nodes as $id => $node) {
            $actual = $result->getBounds($node)[0];
            foreach (['x', 'y', 'width', 'height'] as $axis => $property) {
                $this->assertEqualsWithDelta($case['result']['ids'][$id][$axis], $actual->$property, 1e-12, $case['name'].' '.$id.' '.$property);
            }
            $this->assertSame($node, $document->getElementById($id));
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public function testSourceReorderingUpdatesThePointWithoutChangingOldResults()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}#owner{position:relative;width:160px;height:64px}#a,#b{float:left;width:40px;height:16px;background:blue}#p{position:absolute;width:8px;height:16px;background:red}</style><div id="owner"><span id="a"></span><span id="p"></span><span id="b"></span></div>', new RenderingContext(320, 192));
        $document = $session->getDocument();
        $owner = $document->getElementById('owner');
        $a = $document->getElementById('a');
        $p = $document->getElementById('p');
        $first = $session->render();
        $this->assertSame(40.0, $first->getBounds($p)[0]->x);
        $this->assertSame($p, $first->getElementAt(41, 1));
        $rectangles = array_values(array_filter($first->getDisplayList()->getOperations(), static fn (array $op): bool => 'rectangle' === $op['type']));
        $this->assertSame(['#0000ff', '#0000ff', '#ff0000'], array_column($rectangles, 'color'));
        $this->assertSame(40.0, $rectangles[2]['x']);
        $owner->insertBefore($p, $a);
        $second = $session->render();
        $this->assertSame(0.0, $second->getBounds($p)[0]->x);
        $this->assertSame($p, $second->getElementAt(1, 1));
        $owner->appendChild($p);
        $third = $session->render();
        $this->assertSame(80.0, $third->getBounds($p)[0]->x);
        $this->assertSame($p, $third->getElementAt(81, 1));
        $this->assertSame(40.0, $first->getBounds($p)[0]->x);
        $this->assertSame(0.0, $second->getBounds($p)[0]->x);
        $this->assertSame($p, $document->getElementById('p'));
    }

    public function testAdjacentPlaceholdersKeepOnePrefixAndTheirPaintOrder()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}#owner{position:relative;width:160px;height:64px}#a{float:left;width:40px;height:16px}#p,#q{position:absolute;width:8px;height:16px;background:red}#q{background:blue}</style><div id="owner"><span id="a"></span><span id="p"></span><span id="q"></span></div>', new RenderingContext(320, 192));
        $p = $session->getDocument()->getElementById('p');
        $q = $session->getDocument()->getElementById('q');
        $result = $session->render();
        $this->assertSame(40.0, $result->getBounds($p)[0]->x);
        $this->assertSame(40.0, $result->getBounds($q)[0]->x);
        $this->assertSame($q, $result->getElementAt(41, 1));
        $this->assertSame(['#ff0000', '#0000ff'], array_column($result->getDisplayList()->getOperations(), 'color'));
    }

    public function testEachSeparatedPlaceholderUsesItsOwnFloatPrefix()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}#owner{position:relative;width:160px;height:64px}#a,#b{float:left;width:40px;height:16px}#p,#q{position:absolute;width:8px;height:16px}</style><div id="owner"><span id="a"></span><span id="p"></span><span id="b"></span><span id="q"></span></div>', new RenderingContext(320, 192));
        $result = $session->render();
        $this->assertSame(40.0, $result->getBounds($session->getDocument()->getElementById('p'))[0]->x);
        $this->assertSame(80.0, $result->getBounds($session->getDocument()->getElementById('q'))[0]->x);
    }

    public function testOverflowingFloatEdgeRetainsTheFiniteOrigin()
    {
        $owner = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['width' => '1e308px', 'margin-left' => '1e308px', 'height' => '32px'], [
            new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['float' => 'left', 'width' => '1e308px', 'height' => '16px']),
            new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', ['position' => 'absolute', 'width' => '8px', 'height' => '16px']),
        ]);
        $result = (new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer()))->layout($owner, 320, 192);
        $this->assertSame(1e308, $result->children[1]->bounds->x);
        $this->assertSame(0.0, $result->children[1]->bounds->y);
    }

    public static function browserCases(): iterable
    {
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/static-position-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            if (\in_array($case['name'], ['left-pab', 'left-apb', 'left-abp', 'right-pab', 'right-apb', 'right-abp', 'float-prefix-block-positioned', 'relative-owner', 'explicit-left', 'explicit-top', 'explicit-both', 'clear-positioned', 'tall-first-float', 'float-middle-top-ancestor', 'float-full-room'], true)) {
                yield $case['name'] => [$case];
            }
        }
    }
}
