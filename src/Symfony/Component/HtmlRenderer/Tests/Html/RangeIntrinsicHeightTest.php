<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RangeIntrinsicHeightTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testNativeRangeAutoHeightKeepsItsNaturalContentSize(string $font, string $extra, float $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}input{margin:0;width:160px;box-sizing:border-box;border:1px solid;padding:4px;font:'.$font.' monospace;'.$extra.'}</style><input id="level" type="range" min="0" max="10" value="5">', new RenderingContext(320, 160));
        $element = $session->getDocument()->getElementById('level');
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $this->assertSame($expected, $result->getBounds($element)[0]->height);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame($element, $session->getDocument()->getElementById('level'));
    }

    public static function sizes(): iterable
    {
        foreach (['8px/8px', '16px/16px', '16px/32px', '32px/32px'] as $font) {
            yield $font.' default' => [$font, '', 26.0];
            yield $font.' auto' => [$font, 'height:auto', 26.0];
        }
        yield 'minimum zero' => ['16px/16px', 'height:auto;min-height:0', 26.0];
        yield 'content box' => ['16px/16px', 'height:auto;box-sizing:content-box', 26.0];
        yield 'explicit height' => ['16px/16px', 'height:32px', 32.0];
        yield 'authored minimum wins' => ['16px/16px', 'height:auto;min-height:40px;max-height:8px', 40.0];
        yield 'existing block aspect ratio wins' => ['16px/16px', 'display:block;height:auto;aspect-ratio:2', 80.0];
        yield 'size containment' => ['16px/16px', 'height:auto;contain:size', 10.0];
        yield 'strict containment' => ['16px/16px', 'height:auto;contain:strict', 10.0];
        yield 'intrinsic containment' => ['16px/16px', 'height:auto;contain:size;contain-intrinsic-size:40px', 50.0];
        yield 'hidden containment' => ['16px/16px', 'height:auto;content-visibility:hidden;contain-intrinsic-size:40px', 50.0];
        yield 'layout containment' => ['16px/16px', 'height:auto;contain:layout', 26.0];
        yield 'paint containment' => ['16px/16px', 'height:auto;contain:paint', 26.0];
        yield 'author maximum wins' => ['16px/16px', 'height:auto;max-height:8px;padding:0', 8.0];
    }

    public function testAuthoredFlowPseudosAreNotAddedToTheNaturalStrut()
    {
        foreach (['before', 'after'] as $pseudo) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}input{width:160px;height:auto;box-sizing:border-box;border:1px solid;padding:4px;font:16px/16px monospace}input::'.$pseudo.'{content:"B";display:block;height:40px}</style><input id="level" type="range">', new RenderingContext(320, 160));
            $this->assertSame(50.0, $session->render()->getBounds($session->getDocument()->getElementById('level'))[0]->height);
        }
    }

    public function testSmallAuthoredPseudoKeepsItsOwnContentHeight()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}input{width:160px;height:auto;border:0;padding:0;font:8px/8px monospace}input::before{content:"B";display:block}</style><input id="level" type="range">', new RenderingContext(320, 160));
        $element = $session->getDocument()->getElementById('level');
        foreach ($session->render()->getBounds($element, 'before') as $bounds) {
            $this->assertSame(8.0, $bounds->height);
        }
        $this->assertNotEmpty($session->render()->getBounds($element, 'before'));
    }
}
