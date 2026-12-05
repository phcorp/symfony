<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TrialLifecycleTest extends TestCase
{
    public function testOnlyTheAdoptedTrialChangesTheRetainedTransition()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>Target</p>');
        $element = $document->querySelector('p');
        $base = new Timeline();
        $initial = ['opacity' => '0', 'transition' => 'opacity 2s linear'];
        $target = array_replace($initial, ['opacity' => '1']);
        $base->apply($element, $initial, [], 0);
        $discarded = clone $base;
        $discarded->apply($element, $target, [], 1);
        self::assertSame('0.5', $discarded->apply($element, $target, [], 2)['opacity']);
        self::assertFalse($base->hasPendingFrames(2));
        $chosen = clone $base;
        $chosen->apply($element, $target, [], 2);
        self::assertSame('0.5', $chosen->apply($element, $target, [], 3)['opacity']);
        $base->adopt($chosen);
        $discarded->forget($element);
        self::assertSame('0.5', $base->apply($element, $target, [], 3)['opacity']);
        self::assertContains('opacity', $base->getAppliedProperties($element));
    }

    public function testIndependentSessionsCannotCommitEachOthersFrames()
    {
        $html = '<!doctype html><style>@keyframes fade{from{opacity:0}to{opacity:1}}p{animation:fade 1s linear both}</style><p>Target</p>';
        $renderer = new HtmlRenderer();
        $first = $renderer->createSession($html, new RenderingContext(400, 300));
        $second = $renderer->createSession($html, new RenderingContext(400, 300));
        $firstNode = $first->getDocument()->querySelector('p');
        $secondNode = $second->getDocument()->querySelector('p');
        self::assertSame('0', $first->render()->getComputedStyle($firstNode)['opacity']);
        $second->render();
        $second->advance(1);
        self::assertSame('1', $second->render()->getComputedStyle($secondNode)['opacity']);
        self::assertSame('0', $first->render()->getComputedStyle($firstNode)['opacity']);
        self::assertSame([], $first->render()->getComputedStyle($secondNode));
    }

    public function testRetainedStyleSnapshotsAndTrialsDoNotKeepTheirOwnerAlive()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>Target</p>');
        $element = $document->querySelector('p');
        $weak = \WeakReference::create($element);
        $timeline = new Timeline();
        $snapshot = $timeline->apply($element, ['opacity' => '0', 'transition' => 'opacity 1s linear'], [], 0);
        $trial = clone $timeline;
        self::assertNotNull($weak->get());
        unset($element, $document);
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertSame('0', $snapshot['opacity']);
        self::assertFalse($timeline->hasPendingFrames(1));
        self::assertFalse($trial->hasPendingFrames(1));
    }
}
