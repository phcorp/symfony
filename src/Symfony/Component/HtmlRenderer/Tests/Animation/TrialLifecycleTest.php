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
        $this->assertSame('0.5', $discarded->apply($element, $target, [], 2)['opacity']);
        $this->assertFalse($base->hasPendingFrames(2));
        $chosen = clone $base;
        $chosen->apply($element, $target, [], 2);
        $this->assertSame('0.5', $chosen->apply($element, $target, [], 3)['opacity']);
        $base->adopt($chosen);
        $discarded->forget($element);
        $this->assertSame('0.5', $base->apply($element, $target, [], 3)['opacity']);
        $this->assertContains('opacity', $base->getAppliedProperties($element));
    }

    public function testIndependentSessionsCannotCommitEachOthersFrames()
    {
        $html = '<!doctype html><style>@keyframes fade{from{opacity:0}to{opacity:1}}p{animation:fade 1s linear both}</style><p>Target</p>';
        $renderer = new HtmlRenderer();
        $first = $renderer->createSession($html, new RenderingContext(400, 300));
        $second = $renderer->createSession($html, new RenderingContext(400, 300));
        $firstNode = $first->getDocument()->querySelector('p');
        $secondNode = $second->getDocument()->querySelector('p');
        $this->assertSame('0', $first->render()->getComputedStyle($firstNode)['opacity']);
        $second->render();
        $second->advance(1);
        $this->assertSame('1', $second->render()->getComputedStyle($secondNode)['opacity']);
        $this->assertSame('0', $first->render()->getComputedStyle($firstNode)['opacity']);
        $this->assertSame([], $first->render()->getComputedStyle($secondNode));
    }

    public function testRetainedStyleSnapshotsAndTrialsDoNotKeepTheirOwnerAlive()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>Target</p>');
        $element = $document->querySelector('p');
        $weak = \WeakReference::create($element);
        $timeline = new Timeline();
        $snapshot = $timeline->apply($element, ['opacity' => '0', 'transition' => 'opacity 1s linear'], [], 0);
        $trial = clone $timeline;
        $this->assertNotNull($weak->get());
        unset($element, $document);
        gc_collect_cycles();
        $this->assertNull($weak->get());
        $this->assertSame('0', $snapshot['opacity']);
        $this->assertFalse($timeline->hasPendingFrames(1));
        $this->assertFalse($trial->hasPendingFrames(1));
    }
}
