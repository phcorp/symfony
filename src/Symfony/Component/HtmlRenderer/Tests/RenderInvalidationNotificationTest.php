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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RenderInvalidationNotificationTest extends TestCase
{
    public function testAReentrantSubscriberKeepsItsFreshPublishedResult()
    {
        $session = null;
        $armed = false;
        $callback = static function ($node) use (&$session, &$armed) {
            if ($armed && 'target' === $node->id) {
                $armed = false;
                $session->setState($node, 'loading');
            }

            return null;
        };
        $context = new RenderingContext(320, 160, null, null, null, null, [], null, [], null, $callback);
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p:loading{font-weight:700}</style><p id="target">Text</p>', $context);
        $session->render();
        $session->invalidate();
        $subscriberResult = null;
        $notifications = 0;
        $session->onInvalidation(static function () use ($session, &$subscriberResult, &$notifications): void {
            ++$notifications;
            $subscriberResult = $session->render();
        });
        $armed = true;
        $outer = $session->render();
        $next = $session->render();
        $this->assertNotSame($outer, $next);
        $this->assertSame($subscriberResult, $next);
        $this->assertSame('700', $next->getComputedStyle($session->getDocument()->getElementById('target'))['font-weight']);
        $this->assertSame(1, $notifications);
    }

    public function testSubscriberMutationIsCoalescedWithoutRecursiveDelivery()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p:loading{font-weight:700}</style><p id="target">Text</p>', new RenderingContext(320, 160));
        $target = $session->getDocument()->getElementById('target');
        $session->render();
        $notifications = 0;
        $remove = $session->onInvalidation(static function () use ($session, $target, &$notifications): void {
            ++$notifications;
            $session->render();
            if ($notifications < 4) {
                $session->setState($target, 'loading');
                $session->invalidate();
            }
        });
        $session->invalidate();
        $this->assertSame(1, $notifications);
        $this->assertSame('700', $session->render()->getComputedStyle($target)['font-weight']);
        $remove();
        $session->invalidate();
        $this->assertSame(1, $notifications);
        $session->render();
    }

    public function testAThrowingListenerDoesNotLeaveNotificationDeliveryLocked()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><p>Text</p>', new RenderingContext(320, 160));
        $session->render();
        $remove = $session->onInvalidation(static function (): void { throw new \RuntimeException('listener failed'); });
        try {
            $session->invalidate();
            $this->fail('The listener exception must propagate.');
        } catch (\RuntimeException $error) {
            $this->assertSame('listener failed', $error->getMessage());
        }
        $remove();
        $session->render();
        $notifications = 0;
        $session->onInvalidation(static function () use (&$notifications): void { ++$notifications; });
        $session->invalidate();
        $session->invalidate();
        $this->assertSame(1, $notifications);
    }
}
