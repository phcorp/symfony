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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class MarkerTimelineLifecycleTest extends TestCase
{
    public function testNonGeneratingMarkerRetainsItsStyleButHasNoAnimationMembership()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes markerPulse{from{color:red}to{color:blue}}p::marker{content:"X";color:green;animation:markerPulse 1s linear infinite}</style><p>Text</p>');
        $owner = $document->querySelector('p');
        $resolver = new StyleResolver();
        $timeline = new Timeline();
        $resolver->resolve($document, 400, 200, [], $timeline, 0);
        $resolver->resolve($document, 400, 200, [], $timeline, .5);
        $this->assertSame('"X"', $resolver->getPseudoStyle($owner, 'marker')['content']);
        $this->assertSame('green', $resolver->getPseudoStyle($owner, 'marker')['color']);
        $this->assertSame('markerPulse 1s linear infinite', $resolver->getPseudoStyle($owner, 'marker')['animation']);
        $this->assertSame('isolate', $resolver->getPseudoStyle($owner, 'marker')['unicode-bidi']);
        $this->assertSame([], $timeline->getAppliedProperties($owner, 'marker'));
        $this->assertFalse($timeline->hasPendingFrames(.5));
    }

    public function testChangingDisplayCreatesAndReleasesMarkerAnimationState()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes markerPulse{from{color:red}to{color:blue}}p::marker{content:"X";color:green;animation:markerPulse 1s linear infinite}</style><p>Text</p>');
        $owner = $document->querySelector('p');
        $resolver = new StyleResolver();
        $timeline = new Timeline();
        $resolver->resolve($document, 400, 200, [], $timeline, 0);
        $owner->setAttribute('style', 'display:list-item');
        $resolver->resolve($document, 400, 200, [], $timeline, 2);
        $resolver->resolve($document, 400, 200, [], $timeline, 2.5);
        $this->assertSame('#800080', $resolver->getPseudoStyle($owner, 'marker')['color']);
        $this->assertSame(['color'], $timeline->getAppliedProperties($owner, 'marker'));
        $this->assertTrue($timeline->hasPendingFrames(2.5));
        $owner->setAttribute('style', 'display:block');
        $resolver->resolve($document, 400, 200, [], $timeline, 3);
        $this->assertSame('green', $resolver->getPseudoStyle($owner, 'marker')['color']);
        $this->assertSame([], $timeline->getAppliedProperties($owner, 'marker'));
        $this->assertFalse($timeline->hasPendingFrames(3));
        $owner->setAttribute('style', 'display:list-item');
        $resolver->resolve($document, 400, 200, [], $timeline, 4.25);
        $this->assertSame('red', $resolver->getPseudoStyle($owner, 'marker')['color']);
        $resolver->resolve($document, 400, 200, [], $timeline, 4.75);
        $this->assertSame('#800080', $resolver->getPseudoStyle($owner, 'marker')['color']);
    }
}
