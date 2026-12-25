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

final class FocusVisibilityTest extends TestCase
{
    #[DataProvider('provideClasses')]
    public function testFocusUsesCurrentVisualEligibility(string $class, bool $visible)
    {
        $html = '<!doctype html><style>.gone{display:none}.invisible{visibility:hidden}.skipped{content-visibility:hidden}</style><button id="before">Before</button><div id="parent"><input id="field"></div><button id="after">After</button>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(400, 300));
        $document = $session->getDocument();
        $field = $document->querySelector('#field');
        $before = $document->querySelector('#before');
        $parent = $document->querySelector('#parent');
        $session->focus($before);
        $parent->setAttribute('class', $class);
        $source = $document->saveHtml();
        $events = [];
        $session->on('focus', static function ($event) use (&$events): void { $events[] = $event->target; });
        if ($visible) {
            $session->focus($field, true);
            $this->assertSame($field, $session->getFocusedElement());
            $this->assertSame([$field], $events);
        } else {
            try {
                $session->focus($field, true);
                $this->fail('A hidden element cannot receive document focus.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame('The focused element must be connected, enabled and interactive in this document.', $exception->getMessage());
            }
            $this->assertSame($before, $session->getFocusedElement());
            $this->assertSame([], $events);
        }
        $this->assertSame($source, $document->saveHtml());
        $parent->removeAttribute('class');
        $session->focus($field, true);
        $this->assertSame($field, $session->getFocusedElement());
    }

    public function testProgrammaticFocusStillAllowsConnectedVisibleNonTabStops()
    {
        $session = new HtmlRenderer()->createSession('<p id="plain">Text</p><button id="negative" tabindex="-1">Button</button>', new RenderingContext(400, 300));
        foreach (['plain', 'negative'] as $id) {
            $element = $session->getDocument()->querySelector('#'.$id);
            $session->focus($element);
            $this->assertSame($element, $session->getFocusedElement());
        }
    }

    public static function provideClasses(): iterable
    {
        yield 'visible' => ['', true];
        yield 'display none' => ['gone', false];
        yield 'visibility hidden' => ['invisible', false];
        yield 'content visibility hidden' => ['skipped', false];
    }
}
