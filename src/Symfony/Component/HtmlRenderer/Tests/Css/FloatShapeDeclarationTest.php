<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FloatShapeDeclarationTest extends TestCase
{
    public function testInvalidLaterRadiusPreservesTheEarlierShape()
    {
        foreach (['circle(-1px)', 'ellipse(1px)', 'circle() circle()', 'border-box padding-box', 'inset(0 round 1px / 1px / 1px)'] as $invalid) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}#float{float:left;width:96px;height:96px;shape-outside:circle();shape-outside:'.$invalid.'}p{margin:0}</style><div id="float"></div><p>ab cd ef gh ij kl mn op qr st uv wx yz</p>');
            $owner = $document->getElementById('float');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
            $this->assertSame('circle()', $result->getComputedStyle($owner)['shape-outside']);
            $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertSame(48 + sqrt(48 ** 2 - 32 ** 2), $lines[0]['x']);
        }
    }

    public function testVariablesMathAndNegativeInsetsUseTheExistingLengthGrammar()
    {
        foreach (['circle(calc(10px + 5%))', 'circle(10px at -5px 50%)', 'inset(-2px)', 'inset(0 round calc(1px + 2px))', 'polygon(0 0,calc(50% + 1px) 0,100% 100%)', 'circle(2px) border-box'] as $shape) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0}#float{--shape:'.$shape.';float:left;width:96px;height:96px;shape-outside:var(--shape)}</style><div id="float"></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
            $this->assertSame($shape, $result->getComputedStyle($document->getElementById('float'))['shape-outside']);
        }
    }

    public function testNegativeCalculatedRadiusClampsAtUsedValueWithoutDiscardingTheShape()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}#float{float:left;width:96px;height:96px;shape-outside:circle(calc(-1px))}p{margin:0}</style><div id="float"></div><p>ab cd ef gh</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $this->assertSame('circle(calc(-1px))', $result->getComputedStyle($document->getElementById('float'))['shape-outside']);
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(0.0, $lines[0]['x']);
        $this->assertTrue((new CssParser())->supports('(shape-outside:circle(calc(-1px)))'));
        $this->assertTrue((new CssParser())->supports('(shape-outside:var(--shape))'));
        $this->assertTrue((new CssParser())->supports('(shape-outside:url(image.png))'));
    }

    public function testSupportedBasicShapeConditionsGateActualPaint()
    {
        $parser = new CssParser();
        foreach (['circle()', 'ellipse(2px 3px)', 'inset(-2px)', 'circle(calc(2px + 3%))', 'circle(2px at -3px 50%)', 'polygon(0 0,100% 0,100% 100%)', 'content-box', 'none'] as $shape) {
            $this->assertTrue($parser->supports('(shape-outside:'.$shape.')'), $shape);
        }
        foreach (['circle(-1px)', 'ellipse(1px)', 'circle() circle()', 'border-box padding-box'] as $shape) {
            $this->assertFalse($parser->supports('(shape-outside:'.$shape.')'), $shape);
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:blue}@supports(shape-outside:circle()){p{color:red}}</style><p id="text">word</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $this->assertSame('red', $result->getComputedStyle($document->getElementById('text'))['color']);
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('#ff0000', $lines[0]['color']);
    }

    public function testExistingUnitlessLengthOptInAlsoAppliesToBasicShapes()
    {
        $html = '<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}#float{float:left;width:96px;height:96px;shape-outside:circle();shape-outside:circle(2 at 0 0)}p{margin:0}</style><div id="float"></div><p>ab cd ef gh ij kl</p>';
        foreach ([false, true] as $allow) {
            $document = \Dom\HTMLDocument::createFromString($html);
            $context = new RenderingContext(192, 300, null, null, null, null, [], null, [], null, null, null, $allow);
            $result = (new HtmlRenderer())->render($document, $context);
            $this->assertSame($allow ? 'circle(2 at 0 0)' : 'circle()', $result->getComputedStyle($document->getElementById('float'))['shape-outside']);
            $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertSame($allow ? 2.0 : 48 + sqrt(48 ** 2 - 32 ** 2), $lines[0]['x']);
        }
    }
}
