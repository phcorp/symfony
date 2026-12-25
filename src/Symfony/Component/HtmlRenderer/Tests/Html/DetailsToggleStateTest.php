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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DetailsToggleStateTest extends TestCase
{
    public function testConditionalExpansionNotifiesOnlyChangesAfterUpdatingItsState()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><details><summary>Summary</summary>Body</details>', new RenderingContext(400, 200));
        $details = $session->getDocument()->querySelector('details');
        $summary = $details->querySelector('summary');
        $events = [];
        $session->on('toggle', static function (DocumentEvent $event) use (&$events, $details): void {
            $events[] = [$event->data['oldState'] ?? null, $event->data['newState'] ?? null, $details->hasAttribute('open')];
        }, $details);
        if (!$details->hasAttribute('open')) {
            $session->activate($summary);
        }
        if (!$details->hasAttribute('open')) {
            $session->activate($summary);
        }
        if ($details->hasAttribute('open')) {
            $session->activate($summary);
        }
        $this->assertSame([['closed', 'open', true], ['open', 'closed', false]], $events);
    }

    public function testNamedPeerClosesBeforeTheNewDetailsOpens()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><details name="g" id="one" open><summary>One</summary></details><details name="g" id="two"><summary>Two</summary></details>', new RenderingContext(400, 200));
        $events = [];
        $session->on('toggle', static function (DocumentEvent $event) use (&$events): void {
            $events[] = [$event->target->id, $event->data['open'], $event->data['oldState'] ?? null, $event->data['newState'] ?? null, $event->target->hasAttribute('open')];
        });
        $session->activate($session->getDocument()->querySelector('#two summary'));
        $this->assertSame([['one', false, 'open', 'closed', false], ['two', true, 'closed', 'open', true]], $events);
    }
}
