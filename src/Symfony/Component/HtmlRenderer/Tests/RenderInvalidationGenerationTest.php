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

final class RenderInvalidationGenerationTest extends TestCase
{
    #[DataProvider('callbackMutations')]
    public function testTheNextPublicRenderSeesInvalidationDuringComputation(string $mode)
    {
        $session = null;
        $armed = false;
        $calls = 0;
        $callback = static function ($node) use (&$session, &$armed, &$calls, $mode) {
            ++$calls;
            if (!$armed || 'target' !== $node->id) {
                return null;
            }
            $armed = false;
            if ('advance' === $mode) {
                $session->advance(.25);
            } elseif ('state' === $mode || 'state-reentry' === $mode) {
                $session->setState($node, 'loading');
            } else {
                $session->invalidate();
            }
            if ('state-reentry' === $mode) {
                $session->render();
            }

            return null;
        };
        $context = new RenderingContext(320, 160, null, null, null, null, [], null, [], null, $callback);
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes fade{from{width:16px}to{width:48px}}p{animation:fade 1s linear infinite}p:loading{font-weight:700}</style><p id="target">Text</p>', $context);
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->getElementById('target');
        $session->render();
        $session->advance(.25);
        $armed = true;
        $outer = $session->render();
        $before = $calls;
        $next = $session->render();
        $this->assertNotSame($outer, $next);
        $this->assertGreaterThan($before, $calls);
        $this->assertSame('advance' === $mode ? '32px' : '24px', $next->getComputedStyle($target)['width']);
        $this->assertSame(str_starts_with($mode, 'state') ? '700' : '400', $next->getComputedStyle($target)['font-weight']);
        $this->assertSame($next, $session->render());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($target, $document->getElementById('target'));
    }

    public static function callbackMutations(): iterable
    {
        foreach (['advance', 'state', 'invalidate', 'state-reentry'] as $mode) {
            yield $mode => [$mode];
        }
    }
}
