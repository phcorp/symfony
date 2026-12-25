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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class OptionBuildLifecycleTest extends TestCase
{
    #[DataProvider('provideFailure')]
    public function testFinishedAndFailedBuildsReleaseTemporaryRichBodies(bool $fail)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><select size="2"><option id="rich"></option><option id="stop">stop</option></select>');
        $span = $document->createElement('span');
        $span->id = 'body';
        $document->querySelector('#rich')->append($span);
        $weak = null;
        $callback = static function (\Dom\Element $element) use (&$weak, $fail): ?ReplacedContentInterface {
            if ('stop' === $element->id && $fail) {
                throw new \RuntimeException('stop');
            }
            if ('body' !== $element->id) {
                return null;
            }
            $provider = new class implements ReplacedContentInterface {
                public function getIntrinsicSize(): IntrinsicSize
                {
                    return new IntrinsicSize(8, 8, 16);
                }

                public function layout(float $width, float $availableHeight): ContentLayout
                {
                    return new ContentLayout(16, new DisplayList());
                }
            };
            $weak = \WeakReference::create($provider);

            return $provider;
        };
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 240);
        $builder = new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), $callback);
        try {
            $box = $builder->build($document->documentElement);
            $this->assertFalse($fail);
            $this->assertNotNull($weak?->get());
            unset($box);
        } catch (\RuntimeException $exception) {
            $this->assertTrue($fail);
            $this->assertSame('stop', $exception->getMessage());
            unset($exception);
        }
        gc_collect_cycles();
        $this->assertNotNull($weak);
        $this->assertNull($weak->get());
    }

    public function testNativeRichBodyProvidersAreNotInvokedTwice()
    {
        foreach ([false, true] as $group) {
            $html = '<select size="2">'.($group ? '<optgroup label="Group">' : '').'<option selected></option>'.($group ? '</optgroup>' : '').'</select>';
            $calls = 0;
            $context = new RenderingContext(320, 240, null, null, null, null, [], null, [], null, static function (\Dom\Element $element) use (&$calls) {
                if ('body' === $element->id) {
                    ++$calls;
                }

                return null;
            });
            $session = new HtmlRenderer()->createSession($html, $context);
            $span = $session->getDocument()->createElement('span');
            $span->id = 'body';
            $span->textContent = 'Rich';
            $session->getDocument()->querySelector('option')->append($span);
            $this->assertNotEmpty($session->render()->getBounds($span));
            $this->assertSame(1, $calls);
            $session->render();
            $this->assertSame(1, $calls);
        }
    }

    public function testTrustedUsedVisibilityWinsOverTheUncheckedDefault()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>option::checkmark{content:"*"}</style><select size="2"><option selected>a</option><option>b</option></select>');
        $options = $document->querySelectorAll('option');
        $used = new \SplObjectStorage();
        $used[$options[0]] = ['checkmark' => ['visibility' => 'hidden']];
        $used[$options[1]] = ['checkmark' => ['visibility' => 'visible']];
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 240);
        $box = new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), null, null, $used)->build($document->documentElement);
        $operations = new Painter()->paint(new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 320, 240))->getOperations();
        $marks = array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && '*' === $operation['text']));
        $this->assertCount(1, $marks);
        $labels = array_values(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && 'b' === $operation['text']));
        $this->assertCount(1, $labels);
        $this->assertSame($labels[0]['y'], $marks[0]['y']);
    }

    public function testSourceByteAdmissionPrecedesNewRichOptionWork()
    {
        $calls = 0;
        $context = new RenderingContext(320, 240, null, null, null, null, [], null, [], null, static function () use (&$calls) {
            ++$calls;

            return null;
        });
        $session = new HtmlRenderer(256)->createSession('<select size="2"><option>a</option></select>', $context);
        $span = $session->getDocument()->createElement('span');
        $span->textContent = str_repeat('x', 1024);
        $session->getDocument()->querySelector('option')->append($span);
        try {
            $session->render();
            $this->fail('The source exceeds the configured document budget.');
        } catch (\LengthException) {
            $this->assertSame(0, $calls);
            $this->assertSame($span, $session->getDocument()->querySelector('span'));
        }
    }

    #[DataProvider('provideDeepVisibility')]
    public function testDeepOptgroupRowsRespectVisibilityAndBoundProviderDepth(bool $hidden)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>');
        $parent = $document->body;
        for ($i = 0; $i < 510; ++$i) {
            $child = $document->createElement('div');
            $parent->append($child);
            $parent = $child;
        }
        $select = $document->createElement('select');
        $select->setAttribute('size', '2');
        $parent->append($select);
        $group = $document->createElement('optgroup');
        $select->append($group);
        $option = $document->createElement('option');
        $group->append($option);
        $parent = $option;
        for ($i = 0; $i < 32; ++$i) {
            $child = $document->createElement('span');
            $parent->append($child);
            $parent = $child;
        }
        $parent->textContent = 'leaf';
        $styles = new \SplObjectStorage();
        foreach ($document->querySelectorAll('*') as $element) {
            $styles[$element] = ['display' => $hidden && 'optgroup' === $element->localName ? 'none' : ('select' === $element->localName || 'option' === $element->localName ? 'block' : 'inline')];
        }
        $selectDepth = $maximumSpanDepth = 0;
        $callback = static function (\Dom\Element $element) use (&$selectDepth, &$maximumSpanDepth): ?ReplacedContentInterface {
            $depth = \count(array_filter(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $frame): bool => BoxBuilder::class === ($frame['class'] ?? null) && 'buildNode' === $frame['function']));
            if ('select' === $element->localName) {
                $selectDepth = $depth;
            } elseif ('span' === $element->localName) {
                $maximumSpanDepth = max($maximumSpanDepth, $depth);
            }

            return null;
        };
        $resolver = new StyleResolver();
        $resolver->resolve(\Dom\HTMLDocument::createFromString('<!doctype html>'), 320, 240);
        $builder = new BoxBuilder($styles, $resolver, new ResourceCollection(new ResourceLoader()), new \SplObjectStorage(), $callback);
        $box = $builder->build($document->documentElement);
        $this->assertGreaterThan(0, $selectDepth);
        if ($hidden) {
            $this->assertSame(0, $maximumSpanDepth);
            $this->assertSame([], array_values(array_filter(new Painter()->paint(new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 320, 240))->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'])));
        } else {
            $this->assertGreaterThan($selectDepth, $maximumSpanDepth);
            $this->assertLessThanOrEqual($selectDepth + 2, $maximumSpanDepth);
        }
    }

    public static function provideDeepVisibility(): iterable
    {
        yield 'hidden' => [true];
        yield 'visible' => [false];
    }

    public static function provideFailure(): iterable
    {
        yield 'finished' => [false];
        yield 'failed' => [true];
    }
}
