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
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NumericControlContentBoxTest extends TestCase
{
    #[DataProvider('controlCases')]
    public function testPartsUseTheFinalContentBox(string $tag, string $style)
    {
        $attributes = 'input' === $tag ? 'type="range" min="0" max="10" value="5"' : 'min="0" max="10" value="5"';
        $html = '<style>body{margin:0;font:16px/16px monospace}#control{box-sizing:border-box;width:160px;height:32px;padding:4px 24px 6px 32px;border:1px solid;'.$style.'}</style><'.$tag.' id="control" '.$attributes.'>'.('input' === $tag ? '' : '</'.$tag.'>');
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 160, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $element = $session->getDocument()->getElementById('control');
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $content = $this->owner($result->getLayout(), $element)->getContentBox();
        $part = $result->getBounds($element, 'input' === $tag ? 'track' : 'bar')[0];
        $this->assertEqualsWithDelta([$content->x, $content->y + $content->height / 4, $content->width, $content->height / 2], [$part->x, $part->y, $part->width, $part->height], 1e-10);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame($element, $session->getDocument()->getElementById('control'));
    }

    public function testPixelPaddingMatchesIndependentChromeRangeEndpoints()
    {
        foreach (['ltr' => ['0', '5', '10'], 'rtl' => ['10', '5', '0']] as $direction => $expected) {
            $session = (new HtmlRenderer())->createSession('<style>body{margin:0}input{box-sizing:border-box;margin:0;width:160px;height:32px;padding:0 24px 0 32px;border:1px solid;direction:'.$direction.'}</style><input id="control" type="range" min="0" max="10" value="5">', new RenderingContext(320, 160));
            $element = $session->getDocument()->getElementById('control');
            $track = $session->render()->getBounds($element, 'track')[0];
            $this->assertSame([33.0, 102.0], [$track->x, $track->width]);
            $values = [];
            foreach ([33.0, 80.0, 134.0] as $x) {
                $session->handlePointer(new PointerEvent('down', $x, 16));
                $session->handlePointer(new PointerEvent('up', $x, 16));
                $values[] = $session->getValue($element);
            }
            $this->assertSame($expected, $values);
            $this->assertSame($element, $session->getFocusedElement());
        }
    }

    public function testAuthoredPseudoFlowAndAbsoluteContainingBlocksRemainOutsideTheParts()
    {
        foreach (['before' => 'B', 'after' => 'A'] as $pseudo => $text) {
            $session = (new HtmlRenderer())->createSession('<style>body{margin:0}input{box-sizing:border-box;margin:0;width:160px;height:32px;padding:0 24px 0 32px;border:1px solid}input::'.$pseudo.'{content:"'.$text.'";position:absolute;left:0;top:0}</style><input id="control" type="range">', new RenderingContext(320, 160));
            $element = $session->getDocument()->getElementById('control');
            $bounds = $session->render()->getBounds($element, $pseudo)[0];
            $this->assertSame([1.0, 1.0], [$bounds->x, $bounds->y]);
        }
        $session = (new HtmlRenderer())->createSession('<style>body{margin:0}input{box-sizing:border-box;margin:0;width:160px;height:auto;padding:0 24px 0 32px;border:1px solid}input::before{content:"B";display:block;height:40px}</style><input id="control" type="range">', new RenderingContext(320, 160));
        $this->assertSame(42.0, $session->render()->getBounds($session->getDocument()->getElementById('control'))[0]->height);
    }

    #[DataProvider('ordinaryContainingBlocks')]
    public function testInternalRoleDoesNotChangeAnOrdinaryAuthorsContainingBlock(string $namespace, string $tag, string $type, string $role, bool $sourceChild)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>');
        $owner = $document->createElementNS($namespace, $tag);
        $owner->setAttribute('type', $type);
        $document->body->appendChild($owner);
        $style = ['position' => 'relative', 'box-sizing' => 'border-box', 'width' => '160px', 'height' => '32px', 'padding-left' => '32px', 'padding-right' => '24px'];
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $style['border-'.$side.'-width'] = '1px';
            $style['border-'.$side.'-style'] = 'solid';
        }
        $part = new Box($sourceChild ? $document->createElement('span') : null, 'block', ['position' => 'absolute', 'left' => '0', 'right' => '0', 'top' => '0', 'bottom' => '0'], [], null, null, null, $role);
        $root = new Box($owner, 'block', $style, [$part]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($root, 320, 160);
        $this->assertSame([1.0, 158.0], [$fragment->children[0]->bounds->x, $fragment->children[0]->bounds->width]);
    }

    public static function controlCases(): iterable
    {
        foreach (['input', 'progress', 'meter'] as $tag) {
            foreach ([
                'fixed' => '',
                'auto height' => 'height:auto',
                'min height' => 'min-height:64px',
                'max height' => 'min-height:0;max-height:24px',
                'percentage' => 'width:50%;height:50%;padding:2% 15%',
                'content box' => 'box-sizing:content-box',
                'fractional' => 'width:160.5px;height:32.75px;padding:1.125px 24.375px 2.375px 32.125px',
                'RTL' => 'direction:rtl',
            ] as $name => $style) {
                yield $tag.' '.$name => [$tag, $style];
            }
        }
    }

    public static function ordinaryContainingBlocks(): iterable
    {
        yield 'ordinary HTML owner' => ['http://www.w3.org/1999/xhtml', 'div', '', 'numeric-content', false];
        yield 'foreign input' => ['http://www.w3.org/2000/svg', 'input', 'range', 'numeric-content', false];
        yield 'text input' => ['http://www.w3.org/1999/xhtml', 'input', 'text', 'numeric-content', false];
        yield 'ordinary pseudo role' => ['http://www.w3.org/1999/xhtml', 'input', 'range', 'after', false];
        yield 'source child' => ['http://www.w3.org/1999/xhtml', 'input', 'range', 'numeric-content', true];
    }

    private function owner(Fragment $fragment, \Dom\Element $element): ?Fragment
    {
        if ($fragment->node === $element && null === $fragment->pseudoElement) {
            return $fragment;
        }
        foreach ($fragment->children as $child) {
            if (null !== $owner = $this->owner($child, $element)) {
                return $owner;
            }
        }

        return null;
    }
}
