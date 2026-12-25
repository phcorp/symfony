<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class EmbeddedFocusVisibilityTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testCheckedFocusRequiresEveryEmbeddingFrameToRemainVisible(float $width, float $height, float $dpr, int $depth, string $hidden)
    {
        $html = '<input id="field" value="initial">';
        for ($index = 0; $index < $depth; ++$index) {
            $html = '<iframe style="width:240px;height:80px" srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $parent = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $parent->getDocument();
        $source = $document->saveHtml();
        $outer = $document->querySelector('iframe');
        $style = $outer->getAttribute('style');
        $child = $parent;
        for ($index = 0; $index < $depth; ++$index) {
            $child = $child->getEmbeddedSession($child->getDocument()->querySelector('iframe'));
        }
        $field = $child->getDocument()->getElementById('field');
        $childSource = $child->getDocument()->saveHtml();
        $events = [];
        $child->on('focus', static function ($event) use (&$events): void { $events[] = $event->target; });
        $child->focus($field, true);
        $child->setValue($field, 'live');
        $this->assertSame($field, $child->getFocusedElement());
        $this->assertSame([$field], $events);
        $outer->setAttribute('style', $style.';'.$hidden);
        try {
            $child->focus($field, true);
            $this->fail('Hidden embedding frames cannot expose checked focus targets.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('The focused element must be connected, enabled and interactive in this document.', $exception->getMessage());
        }
        $this->assertSame([$field], $events);
        $this->assertSame('live', $child->getValue($field));
        $this->assertSame($field, $child->getFocusedElement());
        $outer->setAttribute('style', $style);
        $child->focus($field, true);
        $this->assertSame($field, $child->getFocusedElement());
        $this->assertSame([$field], $events);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($childSource, $child->getDocument()->saveHtml());
    }

    #[DataProvider('responsiveViewports')]
    public function testCheckedFocusUsesTheChildLayoutAfterAnAncestorResize(float $width, float $height, float $dpr)
    {
        $inner = '<style>@media(width < 150px){input{display:none}}</style><input id="field">';
        $parent = (new HtmlRenderer())->createSession('<iframe style="width:240px;height:80px" srcdoc="'.htmlspecialchars($inner).'"></iframe>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $frame = $parent->getDocument()->querySelector('iframe');
        $child = $parent->getEmbeddedSession($frame);
        $field = $child->getDocument()->getElementById('field');
        $source = $parent->getDocument()->saveHtml();
        $child->focus($field, true);
        $frame->setAttribute('style', 'width:100.5px;height:80px');
        try {
            $child->focus($field, true);
            $this->fail('Checked focus must use the resized child layout.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertSame('The focused element must be connected, enabled and interactive in this document.', $exception->getMessage());
        }
        $this->assertSame(100.5, $child->getContext()->width);
        $this->assertSame([], $child->render()->getBounds($field));
        $this->assertSame($field, $child->getFocusedElement());
        $frame->setAttribute('style', 'width:240px;height:80px');
        $child->focus($field, true);
        $this->assertSame($field, $child->getFocusedElement());
        $this->assertSame($source, $parent->getDocument()->saveHtml());
    }

    public function testAReentrantContentCallbackCanCheckFocusInAnExistingChild()
    {
        $state = new class {
            public ?RenderSession $child = null;
            public ?\Dom\Element $field = null;
            public bool $focused = false;
        };
        $callback = static function () use ($state): null {
            if (null !== $state->child && null !== $state->field && !$state->focused) {
                $state->focused = true;
                $state->child->focus($state->field, true);
            }

            return null;
        };
        $parent = (new HtmlRenderer())->createSession('<iframe srcdoc="&lt;input id=field&gt;"></iframe>', new RenderingContext(390, 844, null, null, null, null, [], null, [], null, $callback));
        $frame = $parent->getDocument()->querySelector('iframe');
        $child = $parent->getEmbeddedSession($frame);
        $field = $child->getDocument()->getElementById('field');
        $state->child = $child;
        $state->field = $field;
        $source = $parent->getDocument()->saveHtml();
        $parent->invalidate();
        $parent->render();
        $this->assertTrue($state->focused);
        $this->assertSame($field, $child->getFocusedElement());
        $this->assertSame($child, $parent->getEmbeddedSession($frame));
        $this->assertSame($source, $parent->getDocument()->saveHtml());
    }

    public static function responsiveViewports(): iterable
    {
        foreach (self::viewports() as $name => [$width, $height, $dpr, $depth, $hidden]) {
            if (1 === $depth && 'display:none' === $hidden) {
                yield $name => [$width, $height, $dpr];
            }
        }
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                foreach ([1, 3] as $depth) {
                    foreach (['display:none', 'visibility:hidden'] as $hidden) {
                        yield $width.'-'.$dpr.'-'.$depth.'-'.$hidden => [$width, $height, $dpr, $depth, $hidden];
                    }
                }
            }
        }
    }
}
