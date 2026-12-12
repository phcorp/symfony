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

final class EmbeddedAccessKeyTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testAnEmbeddedAccessKeyFocusesTheWholeOwnedFrameChain(float $width, float $height, float $dpr, int $depth)
    {
        $html = '<input id="inner" accesskey="k">';
        for ($index = 0; $index < $depth; ++$index) {
            $html = '<iframe style="width:240px;height:80px" srcdoc="'.htmlspecialchars($html).'"></iframe>';
        }
        $root = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $owner = $root;
        $frames = $sources = $events = [];
        $record = static function ($event) use (&$events): void { $events[] = $event->target; };
        for ($index = 0; $index < $depth; ++$index) {
            $frame = $owner->getDocument()->querySelector('iframe');
            $frames[] = [$owner, $frame];
            $sources[] = [$owner->getDocument(), $owner->getDocument()->saveHtml()];
            $owner->on('focus', $record);
            $owner = $owner->getEmbeddedSession($frame);
        }
        $field = $owner->getDocument()->getElementById('inner');
        $owner->on('focus', $record);
        $sources[] = [$owner->getDocument(), $owner->getDocument()->saveHtml()];
        self::assertTrue($root->focusAccessKey('K'));
        foreach ($frames as [$parent, $frame]) {
            self::assertSame($frame, $parent->getFocusedElement());
        }
        self::assertSame($owner, $root->getFocusedSession());
        self::assertSame($field, $owner->getFocusedElement());
        self::assertSame([...array_column($frames, 1), $field], $events);
        self::assertTrue($root->focusAccessKey('k'));
        self::assertCount($depth + 1, $events);
        foreach ($sources as [$document, $source]) {
            self::assertSame($source, $document->saveHtml());
        }
    }

    public function testAnOwnAccessKeyStillPrecedesAnEmbeddedDuplicate()
    {
        $root = (new HtmlRenderer())->createSession('<input id="own" accesskey="k"><iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>', new RenderingContext(390, 844));
        $own = $root->getDocument()->getElementById('own');
        $child = $root->getEmbeddedSession($root->getDocument()->querySelector('iframe'));
        self::assertTrue($root->focusAccessKey('K'));
        self::assertSame($own, $root->getFocusedElement());
        self::assertNull($child->getFocusedElement());
    }

    public function testIneligibleEmbeddingFramesAndDisabledTargetsAreSkipped()
    {
        foreach (['display:none', 'visibility:hidden', 'inert', 'disabled'] as $condition) {
            $root = (new HtmlRenderer())->createSession('<input id="before"><iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>', new RenderingContext(390, 844));
            $before = $root->getDocument()->getElementById('before');
            $frame = $root->getDocument()->querySelector('iframe');
            $child = $root->getEmbeddedSession($frame);
            $field = $child->getDocument()->getElementById('inner');
            $root->focus($before, true);
            if ('inert' === $condition) {
                $frame->setAttribute('inert', '');
            } elseif ('disabled' === $condition) {
                $field->setAttribute('disabled', '');
            } else {
                $frame->setAttribute('style', $condition);
            }
            self::assertFalse($root->focusAccessKey('k'));
            self::assertSame($before, $root->getFocusedElement());
            self::assertNull($child->getFocusedElement());
        }
    }

    public function testAChildFocusHandlerCanRedirectTheDefaultFocus()
    {
        $root = (new HtmlRenderer())->createSession('<input id="before"><iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>', new RenderingContext(390, 844));
        $before = $root->getDocument()->getElementById('before');
        $frame = $root->getDocument()->querySelector('iframe');
        $child = $root->getEmbeddedSession($frame);
        $root->focus($before);
        $events = [];
        $child->on('focus', static function ($event) use ($root, $before, &$events): void {
            $events[] = $event->target;
            $root->focus($before);
        });
        self::assertTrue($root->focusAccessKey('k'));
        self::assertSame($before, $root->getFocusedElement());
        self::assertNull($child->getFocusedElement());
        self::assertSame([$child->getDocument()->getElementById('inner')], $events);
    }

    public function testHostFocusChangesCannotFocusAnObsoleteChildDocument()
    {
        foreach ([false, true] as $remove) {
            $root = (new HtmlRenderer())->createSession('<iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>', new RenderingContext(390, 844));
            $frame = $root->getDocument()->querySelector('iframe');
            $child = $root->getEmbeddedSession($frame);
            $events = [];
            $child->on('focus', static function ($event) use (&$events): void { $events[] = $event->target; });
            $root->on('focus', static function () use ($frame, $remove): void {
                if ($remove) {
                    $frame->remove();
                } else {
                    $frame->setAttribute('srcdoc', '<button>Replacement</button>');
                }
            });
            self::assertTrue($root->focusAccessKey('k'));
            self::assertSame([], $events);
            self::assertNull($child->getFocusedElement());
            self::assertNotSame($child, $root->getEmbeddedSession($frame));
        }
    }

    public function testAHostFocusHandlerCanKeepFocusOutsideTheChild()
    {
        $root = (new HtmlRenderer())->createSession('<input id="before"><iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>', new RenderingContext(390, 844));
        $before = $root->getDocument()->getElementById('before');
        $frame = $root->getDocument()->querySelector('iframe');
        $child = $root->getEmbeddedSession($frame);
        $root->focus($before);
        $events = [];
        $child->on('focus', static function ($event) use (&$events): void { $events[] = $event->target; });
        $root->on('focus', static function ($event) use ($root, $frame, $before): void {
            if ($event->target === $frame) {
                $root->focus($before);
            }
        });
        self::assertTrue($root->focusAccessKey('k'));
        self::assertSame($before, $root->getFocusedElement());
        self::assertNull($child->getFocusedElement());
        self::assertSame([], $events);
    }

    public function testAHostFocusMutationCanHideTheNextFrameInThePlan()
    {
        $inside = '<iframe srcdoc="&lt;input id=inner accesskey=k&gt;"></iframe>';
        $root = (new HtmlRenderer())->createSession('<iframe srcdoc="'.htmlspecialchars($inside).'"></iframe>', new RenderingContext(390, 844));
        $outer = $root->getDocument()->querySelector('iframe');
        $middle = $root->getEmbeddedSession($outer);
        $inner = $middle->getDocument()->querySelector('iframe');
        $child = $middle->getEmbeddedSession($inner);
        $events = [];
        $middle->on('focus', static function ($event) use (&$events): void { $events[] = $event->target; });
        $root->on('focus', static function () use ($inner): void { $inner->setAttribute('style', 'display:none'); });
        self::assertTrue($root->focusAccessKey('k'));
        self::assertSame($outer, $root->getFocusedElement());
        self::assertNull($middle->getFocusedElement());
        self::assertNull($child->getFocusedElement());
        self::assertSame([], $events);
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                foreach ([1, 3] as $depth) {
                    yield $width.'-'.$dpr.'-'.$depth => [$width, $height, $dpr, $depth];
                }
            }
        }
    }
}
