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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;

final class PreparedCascadeReferenceTest extends TestCase
{
    private const CSS = '@keyframes fade{from{color:red}to{color:blue}}p{animation:fade 1s linear infinite}';

    #[DataProvider('mediaReferences')]
    public function testReferencedContextFeaturesKeepMatchingFresh(string $kind)
    {
        $value = 'scheme' === $kind ? 'light' : 'screen';
        $features = 'scheme' === $kind ? ['prefers-color-scheme' => &$value] : ['type' => [&$value]];
        $query = 'scheme' === $kind ? '(prefers-color-scheme:dark)' : 'print';
        $context = new RenderingContext(320, 160, null, null, null, null, $features);
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>'.self::CSS.'@media '.$query.'{p{font-weight:700}}</style><p id="target">Text</p>', $context);
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->getElementById('target');
        $session->render();
        $session->advance(.25);
        $this->assertSame('400', $session->render()->getComputedStyle($target)['font-weight']);
        $value = 'scheme' === $kind ? 'dark' : 'print';
        $session->advance(.25);
        $actual = $session->render();
        $this->assertSame('700', $actual->getComputedStyle($target)['font-weight']);
        $session->invalidate();
        $full = $session->render();
        $this->assertSame($full->getComputedStyle($target), $actual->getComputedStyle($target));
        $this->assertSame($full->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($context, $session->getContext());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($target, $document->getElementById('target'));
    }

    public static function mediaReferences(): iterable
    {
        yield 'feature reference' => ['scheme'];
        yield 'nested feature reference' => ['type'];
    }

    #[DataProvider('stateReferences')]
    public function testReferencedStatePayloadsKeepMatchingFresh(bool $nested)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.self::CSS.'p.hot{font-weight:700}</style><p id="target">Text</p>');
        $source = $document->saveHtml();
        $target = $document->getElementById('target');
        $context = new RenderingContext(320, 160);
        $resources = new ResourceCollection($context->resourceLoader);
        $resolver = new StyleResolver($resources);
        $timeline = new Timeline();
        $frame = new RenderingFrame(true);
        $classes = [];
        $class = 'cold';
        $payload = $nested ? ['class-list' => [&$class]] : ['class-list' => &$classes];
        $states = [[$target, $payload]];
        $frame->compute($document, $context, $states, $timeline, 0, $resources, $resolver, null, null, false, 'r');
        $initial = $frame->compute($document, $context, $states, $timeline, .25, $resources, $resolver, null, null, true, 'r');
        $this->assertSame('400', $initial->getComputedStyle($target)['font-weight']);
        $classes = ['hot'];
        $class = 'hot';
        $actual = $frame->compute($document, $context, $states, $timeline, .5, $resources, $resolver, null, null, true, 'r');
        $this->assertSame('700', $actual->getComputedStyle($target)['font-weight']);
        $full = $frame->compute($document, $context, $states, $timeline, .5, $resources, $resolver, null, null, false, 'r');
        $this->assertSame($full->getComputedStyle($target), $actual->getComputedStyle($target));
        $this->assertSame($full->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('pairReferences')]
    public function testReferencesAroundAStatePairCannotChangeTheCapturedOwnerOrPayload(string $kind)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.self::CSS.'p.hot{font-weight:700}</style><p id="a">A</p><p id="b">B</p>');
        $source = $document->saveHtml();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $owner = $a;
        $payload = ['class-list' => ['hot']];
        $entry = [$a, $payload];
        $states = match ($kind) {
            'pair' => [&$entry],
            'owner' => [[&$owner, $payload]],
            'payload' => [[$a, &$payload]],
        };
        $context = new RenderingContext(320, 160);
        $resources = new ResourceCollection($context->resourceLoader);
        $resolver = new StyleResolver($resources);
        $timeline = new Timeline();
        $frame = new RenderingFrame(true);
        $frame->compute($document, $context, $states, $timeline, 0, $resources, $resolver, null, null, false, 'r');
        $frame->compute($document, $context, $states, $timeline, .25, $resources, $resolver, null, null, true, 'r');
        if ('payload' === $kind) {
            $payload = ['class-list' => []];
        } else {
            $owner = $b;
            $entry = [$b, $payload];
        }
        $actual = $frame->compute($document, $context, $states, $timeline, .5, $resources, $resolver, null, null, true, 'r');
        $this->assertSame('400', $actual->getComputedStyle($a)['font-weight']);
        $this->assertSame('payload' === $kind ? '400' : '700', $actual->getComputedStyle($b)['font-weight']);
        $full = $frame->compute($document, $context, $states, $timeline, .5, $resources, $resolver, null, null, false, 'r');
        $this->assertSame($full->getComputedStyle($a), $actual->getComputedStyle($a));
        $this->assertSame($full->getComputedStyle($b), $actual->getComputedStyle($b));
        $this->assertSame($full->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function pairReferences(): iterable
    {
        foreach (['pair', 'owner', 'payload'] as $kind) {
            yield $kind => [$kind];
        }
    }

    public static function stateReferences(): iterable
    {
        yield 'array reference' => [false];
        yield 'nested scalar reference' => [true];
    }
}
