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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingFrame;

class FlowReuseTest extends TestCase
{
    public function testStableMeasurementsReusePlacementAfterFreshStyles()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>p{margin:0}</style>'.implode('', \array_map(static fn (int $i): string => '<p>ABC '.$i.'</p>', range(1, 80))), $context);
        $first = $session->render();
        $cold = $metrics->calls;
        $metrics->calls = 0;
        $session->invalidate();
        $second = $session->render();
        $this->assertEquals($first->getDisplayList(), $second->getDisplayList());
        $this->assertLessThan($cold / 2, $metrics->calls);
        $metrics->calls = 0;
        $session->invalidate();
        $third = $session->render();
        $this->assertSame($second->getDisplayList()->getOperations(), $third->getDisplayList()->getOperations());
        $this->assertLessThan($cold / 2, $metrics->calls);
    }

    public function testMutableMeasurementsRemainFreshByDefault()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '');
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $first = $session->render()->getBounds($session->getDocument()->querySelector('span'))[0];
        $metrics->scale = 2;
        $session->invalidate();
        $second = $session->render()->getBounds($session->getDocument()->querySelector('span'))[0];
        $this->assertSame($first->width * 2, $second->width);
        $this->assertGreaterThan(0, $metrics->calls);
        $metrics->scale = 1;
        $session->invalidate();
        $this->assertSame($first->width, $session->render()->getBounds($session->getDocument()->querySelector('span'))[0]->width);
    }

    public function testSameContextResetRevokesTheMeasurementPromise()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $owner = $session->getDocument()->querySelector('span');
        $first = $session->render()->getBounds($owner)[0];
        $session->invalidate();
        $session->render();
        $metrics->scale = 2;
        $session->setContext($context);
        $this->assertSame($first->width * 2, $session->render()->getBounds($owner)[0]->width);
        $this->assertTrue($context->withViewport(300, 100)->stableMeasurements);
    }

    public function testFreshCallbacksAndComputedRecordsArePreserved()
    {
        $calls = [];
        $callback = static function (\Dom\Element $owner, array $style) use (&$calls): null {
            $calls[] = [$owner, $style];

            return null;
        };
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, $callback, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>span{color:red}</style><span>ABC</span>', $context);
        $owner = $session->getDocument()->querySelector('span');
        $first = $session->render();
        $before = $calls;
        $calls = [];
        $session->invalidate();
        $after = $session->render();
        $this->assertNotEmpty($before);
        $this->assertSame($before, $calls);
        $this->assertSame($first->getComputedStyle($owner), $after->getComputedStyle($owner));
        $this->assertSame($first->getDisplayList()->getOperations(), $after->getDisplayList()->getOperations());
    }

    public function testScrollOffsetsReplayWithCompleteFragmentStyles()
    {
        $source = '<style>#s{height:32px;overflow:auto}#s::before{content:"before"}p{margin:0}</style><div id="s">'.implode('', \array_map(static fn (int $i): string => '<p>ABC '.$i.'</p>', range(1, 80))).'</div>';
        $sessions = [];
        foreach ([false, true] as $stable) {
            $sessions[] = (new HtmlRenderer())->createSession($source, new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, [], '', [], null, null, null, false, $stable));
        }
        foreach ([0, 16, 0] as $offset) {
            $frames = [];
            foreach ($sessions as $session) {
                $owner = $session->getDocument()->getElementById('s');
                $session->scroll($owner, 0, $offset);
                $result = $session->render();
                $frames[] = [$result->getDisplayList()->getOperations(), $this->normalize($result->getLayout()), $session->getScroll($owner)];
            }
            $this->assertSame($frames[0], $frames[1]);
        }
    }

    public function testSourceTextAttributesAndTopologyInvalidateFlow()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>.wide{letter-spacing:2px}</style><span>ABC</span>', $context);
        $owner = $session->getDocument()->querySelector('span');
        $session->render();
        foreach (['text', 'class', 'hidden-text', 'topology'] as $mutation) {
            if ('text' === $mutation) {
                $owner->textContent = 'longer';
            } elseif ('class' === $mutation) {
                $owner->setAttribute('class', 'wide');
            } elseif ('hidden-text' === $mutation) {
                $session->getDocument()->querySelector('style')->textContent .= '/* native source changes */';
            } else {
                $copy = $owner->cloneNode(true);
                $owner->replaceWith($copy);
                $owner = $copy;
            }
            $session->invalidate();
            $actual = $session->render();
            $expected = (new HtmlRenderer())->render($session->getDocument(), $context);
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations(), $mutation);
            $this->assertSame($this->normalize($expected->getLayout()), $this->normalize($actual->getLayout()), $mutation);
        }
    }

    public function testExceptionDoesNotPublishAnIncompleteFlow()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $session->render();
        $owner = $session->getDocument()->querySelector('span');
        $owner->textContent = 'throw';
        $metrics->throw = true;
        $session->invalidate();
        try {
            $session->render();
            $this->fail('The provider must throw.');
        } catch (\RuntimeException $error) {
            $this->assertSame('measurement failure', $error->getMessage());
        }
        unset($error);
        gc_collect_cycles();
        $this->assertNull($metrics->throwFont->get());
        $metrics->throw = false;
        $metrics->scale = 2;
        $owner->textContent = 'ABC';
        $session->setContext($context);
        $this->assertSame(48.0, $session->render()->getBounds($owner)[0]->width);
    }

    public function testReferenceBackedContextValuesArePartOfTheReadSet()
    {
        $scheme = 'light';
        $features = ['prefers-color-scheme' => &$scheme];
        $context = new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, $features, '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span style="color:light-dark(red,blue)">ABC</span>', $context);
        $session->render();
        $scheme = 'dark';
        $session->invalidate();
        $actual = $session->render();
        $expected = (new HtmlRenderer())->render($session->getDocument(), $context);
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
    }

    public function testOnlySessionsRetainPlacementFonts()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, new FlowReuseLayoutMetrics(), null, [], '', [], null, null, null, false, true);
        $html = '<div style="height:16px;overflow:auto"><span>ABC</span><p>overflow</p></div>';
        $once = (new HtmlRenderer())->createSession($html, $context);
        $once->renderOnce();
        gc_collect_cycles();
        $this->assertNotEmpty($metrics->fonts);
        $this->assertNull($metrics->fonts[array_key_last($metrics->fonts)]->get());
        $session = (new HtmlRenderer())->createSession($html, $context);
        $session->render();
        gc_collect_cycles();
        $this->assertNotNull($metrics->fonts[array_key_last($metrics->fonts)]->get());
    }

    public function testCallbacksCanInvalidateWithoutChangingPublicResults()
    {
        $invalidate = false;
        $session = null;
        $callback = static function () use (&$session, &$invalidate): null {
            if ($invalidate) {
                $invalidate = false;
                $session->invalidate();
            }

            return null;
        };
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, $callback, null, false, true);
        $session = (new HtmlRenderer())->createSession(implode('', \array_map(static fn (int $i): string => '<p>ABC '.$i.'</p>', range(1, 80))), $context);
        $session->render();
        $invalidate = true;
        $session->invalidate();
        $session->render();
        $metrics->calls = 0;
        $session->invalidate();
        $session->render();
        $actual = $session->render();
        $expected = (new HtmlRenderer())->render($session->getDocument(), $context);
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($this->normalize($expected->getLayout()), $this->normalize($actual->getLayout()));
        $this->assertFalse($invalidate);
    }

    public function testReplacingOwnersReleasesTheOldFlowAfterRendering()
    {
        $context = new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $owner = $session->getDocument()->querySelector('span');
        $weak = \WeakReference::create($owner);
        $session->render();
        $session->invalidate();
        $session->render();
        $owner->replaceWith($owner->cloneNode(true));
        unset($owner);
        $session->invalidate();
        $session->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }

    public function testActiveHyphenationNeverUsesTheMeasurementPromise()
    {
        $metrics = new FlowReuseMetrics();
        $hyphenator = new class implements \Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return [2];
            }
        };
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], $hyphenator, null, null, false, true);
        $session = (new HtmlRenderer())->createSession(implode('', \array_map(static fn (int $i): string => '<p lang="en" style="hyphens:auto">alphabet '.$i.'</p>', range(1, 80))), $context);
        $calls = [];
        foreach ([1, 2, 3] as $frame) {
            $metrics->calls = 0;
            $session->invalidate();
            $session->render();
            $calls[] = $metrics->calls;
        }
        $this->assertGreaterThan(80, $calls[0]);
        $this->assertSame($calls[0], $calls[1]);
        $this->assertSame($calls[1], $calls[2]);
    }

    public function testColorLookupCallbacksRemainFreshAndOrdered()
    {
        $lookups = [];
        $lookup = static function (string $name, string $scheme) use (&$lookups): null {
            $lookups[] = [$name, $scheme];

            return null;
        };
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, $lookup, false, true);
        $session = (new HtmlRenderer())->createSession('<span style="color:terminal-accent">ABC</span>', $context);
        $snapshots = [];
        foreach ([1, 2, 3] as $frame) {
            $lookups = [];
            $session->invalidate();
            $session->render();
            $snapshots[] = $lookups;
        }
        $this->assertNotEmpty($snapshots[0]);
        $this->assertSame($snapshots[0], $snapshots[1]);
        $this->assertSame($snapshots[1], $snapshots[2]);
    }

    public function testAReentrantRenderDoesNotShareTheActivePlacementEpoch()
    {
        $reenter = false;
        $nested = null;
        $session = null;
        $callback = static function () use (&$session, &$reenter, &$nested): null {
            if ($reenter) {
                $reenter = false;
                $nested = $session->render();
            }

            return null;
        };
        $context = new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, [], '', [], null, $callback, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $session->render();
        $session->invalidate();
        $session->render();
        $reenter = true;
        $session->invalidate();
        $outer = $session->render();
        $this->assertNotNull($nested);
        $this->assertSame($nested->getDisplayList()->getOperations(), $outer->getDisplayList()->getOperations());
        $this->assertSame($this->normalize($nested->getLayout()), $this->normalize($outer->getLayout()));
    }

    public function testOversizeEnvironmentDeclinesReuseWithoutRejectingRendering()
    {
        foreach ([array_fill(0, 4097, false), ['unused' => str_repeat('x', 1048577)]] as $features) {
            $metrics = new FlowReuseMetrics();
            $context = new RenderingContext(200, 100, $metrics, null, null, null, $features, '', [], null, null, null, false, true);
            $session = (new HtmlRenderer())->createSession(implode('', \array_map(static fn (int $i): string => '<p>ABC '.$i.'</p>', range(1, 80))), $context);
            $counts = [];
            foreach ([1, 2, 3] as $frame) {
                $metrics->calls = 0;
                $session->invalidate();
                $session->render();
                $counts[] = $metrics->calls;
            }
            $this->assertGreaterThan(80, $counts[0]);
            $this->assertSame($counts[0], $counts[1]);
            $this->assertSame($counts[1], $counts[2]);
        }
    }

    public function testDeclinedFlowDoesNotRetainMeasurementFonts()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<div style="display:flex"><span>ABC</span></div>', $context);
        $session->render();
        $session->invalidate();
        $session->render();
        gc_collect_cycles();
        $this->assertNotEmpty($metrics->fonts);
        foreach ($metrics->fonts as $font) {
            $this->assertNull($font->get());
        }
    }

    public function testContextReplacementReleasesTheOldProviderAfterRendering()
    {
        $metrics = new FlowReuseMetrics();
        $weak = \WeakReference::create($metrics);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true));
        unset($metrics);
        foreach ([1, 2, 3] as $frame) {
            $session->invalidate();
            $session->render();
        }
        $session->setContext(new RenderingContext(200, 100));
        $session->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }

    public function testSemanticStateStylesInvalidateFlowWithoutChangingSource()
    {
        $context = new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<style>p:ready{padding-left:8px;color:red}</style><p>ABC</p>', $context);
        $owner = $session->getDocument()->querySelector('p');
        $source = $session->getDocument()->saveHtml();
        $session->render();
        $session->invalidate();
        $session->render();
        $session->setState($owner, 'ready');
        $actual = $session->render();
        $expected = (new RenderingFrame())->compute($session->getDocument(), $context, [[$owner, ['ready']]]);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $this->assertSame('8px', $actual->getComputedStyle($owner)['padding-left']);
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($this->normalize($expected->getLayout()), $this->normalize($actual->getLayout()));
    }

    public function testAnonymousScrollHintsRemainPartOfTheFlowWitness()
    {
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $child = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['height' => '128px'], [], 'ABC');
        $style = ['width' => '160px', 'height' => '16px', 'overflow' => 'auto', '--html-scroll-y' => '0'];
        $engine->layout(new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', $style, [$child]), 200, 100);
        $style['--html-scroll-y'] = '80';
        $actual = $engine->layout(new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', $style, [$child]), 200, 100);
        $this->assertSame(80.0, $actual->scroll->offsetY);
    }

    public function testConflictingScrollHintsForOneOwnerDeclineReuse()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="owner"></div>');
        $owner = $document->getElementById('owner');
        $children = [];
        foreach ([0, 80] as $offset) {
            $children[] = new \Symfony\Component\HtmlRenderer\Layout\Box($owner, 'block', ['height' => '16px', 'overflow' => 'auto', '--html-scroll-y' => (string) $offset], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['height' => '128px'], [], 'ABC')]);
        }
        $root = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [], $children);
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $first = $engine->layout($root, 200, 100);
        $second = $engine->layout($root, 200, 100);
        $this->assertSame(0.0, $first->children[0]->scroll->offsetY);
        $this->assertSame(80.0, $first->children[1]->scroll->offsetY);
        $this->assertSame(0.0, $second->children[0]->scroll->offsetY);
        $this->assertSame(80.0, $second->children[1]->scroll->offsetY);
        $this->assertFalse($engine->hasRetainedFlow());
    }

    public function testEqualScrollHintsForRepeatedOwnerRolesRemainEligible()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="owner"></div>');
        $owner = $document->getElementById('owner');
        $children = [];
        foreach ([1, 2] as $item) {
            $children[] = new \Symfony\Component\HtmlRenderer\Layout\Box($owner, 'block', ['height' => '16px', 'overflow' => 'auto', '--html-scroll-y' => '0'], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['height' => '128px'], [], 'ABC')]);
        }
        $root = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [], $children);
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $first = $engine->layout($root, 200, 100);
        $second = $engine->layout($root, 200, 100);
        $this->assertTrue($engine->hasRetainedFlow());
        $this->assertSame($this->normalize($first), $this->normalize($second));
    }

    public function testMutableLayoutMetricsRemainFreshWithoutThePromise()
    {
        $metrics = new FlowReuseLayoutMetrics();
        $context = new RenderingContext(200, 100, null, null, $metrics, null, [], '');
        $session = (new HtmlRenderer())->createSession('<span style="display:block;width:20px">ABC</span>', $context);
        $owner = $session->getDocument()->querySelector('span');
        foreach ([[1.0, 20.0], [2.0, 40.0]] as [$factor, $expected]) {
            $metrics->factor = $factor;
            $session->invalidate();
            $this->assertSame($expected, $session->render()->getBounds($owner)[0]->width);
        }
        $metrics->factor = 1;
        $session->invalidate();
        $this->assertSame(20.0, $session->render()->getBounds($owner)[0]->width);
    }

    public function testNativeSourceNodeBudgetDeclinesReuseWithoutRejectingTheDocument()
    {
        foreach ([[39994, true], [39995, false]] as [$comments, $retained]) {
            $metrics = new FlowReuseMetrics();
            $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
            $source = '<!doctype html><div>'.str_repeat('<!--ignored-->', $comments).'<span>ABC</span></div>';
            $session = (new HtmlRenderer())->createSession($source, $context);
            $session->render();
            $session->invalidate();
            $result = $session->render();
            gc_collect_cycles();
            $this->assertSame($retained, null !== $metrics->fonts[array_key_last($metrics->fonts)]->get());
            $this->assertSame('ABC', $session->getDocument()->querySelector('span')->textContent);
            $this->assertSame(24.0, $result->getBounds($session->getDocument()->querySelector('span'))[0]->width);
        }
    }

    public function testLargeSharedStylePayloadDeclinesReuseWithoutChangingGeometry()
    {
        $declarations = '';
        foreach (range(0, 99) as $index) {
            $declarations .= '--budget-'.$index.':'.str_repeat('x', 1024).';';
        }
        foreach ([[50, true], [300, false]] as [$owners, $retained]) {
            $metrics = new FlowReuseMetrics();
            $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
            $source = '<style>p{'.$declarations.'}</style>'.str_repeat('<p>ABC</p>', $owners);
            $session = (new HtmlRenderer())->createSession($source, $context);
            $session->render();
            $session->invalidate();
            $result = $session->render();
            gc_collect_cycles();
            $this->assertSame($retained, null !== $metrics->fonts[array_key_last($metrics->fonts)]->get());
            $this->assertSame(24.0, $result->getBounds($session->getDocument()->querySelector('p')->firstChild)[0]->width);
        }
    }

    public function testUnsettledGeometryReleasesProviderResultsBeforeTheNextPass()
    {
        $provider = new FlowReuseContent();
        $child = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['width' => '100%'], [], null, null, null, null, null, null, null, $provider);
        $root = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['width' => '200px', 'height' => '16px', 'overflow' => 'auto'], [$child]);
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), new FlowReuseLayoutMetrics());
        $result = $engine->layout($root, 200, 100);
        $this->assertSame([200.0, 196.0], $provider->widths);
        $this->assertFalse($provider->previousRetainedAtNextPass);
        $this->assertSame(196.0, $result->scroll->port->width);
    }

    public function testLargeEnvironmentKeysAreCheckedBeforeSerializingThem()
    {
        $baseline = 0;
        $calls = [];
        $callback = static function (\Dom\Element $owner, array $style) use (&$baseline, &$calls): null {
            $calls[] = [$owner, $style];
            memory_reset_peak_usage();
            $baseline = memory_get_usage(false);

            return null;
        };
        $features = [str_repeat('k', 8 * 1048576) => false];
        $context = new RenderingContext(200, 100, new FlowReuseMetrics(), null, null, null, $features, '', [], null, $callback, null, false, true);
        $session = (new HtmlRenderer())->createSession('<span>ABC</span>', $context);
        $first = $session->render();
        $before = $calls;
        $calls = [];
        $session->invalidate();
        $second = $session->render();
        $this->assertLessThan(1048576, memory_get_peak_usage(false) - $baseline);
        $this->assertSame($before, $calls);
        $this->assertSame($first->getDisplayList()->getOperations(), $second->getDisplayList()->getOperations());
        $this->assertSame('ABC', $session->getDocument()->querySelector('span')->textContent);
    }

    public function testOversizeFragmentOutputDeclinesBeforeEpochCopies()
    {
        $metrics = new FlowBudgetMetrics();
        $extra = null;
        $loader = new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(static function () use ($metrics, &$extra): null {
            $extra = memory_get_peak_usage(false) - $metrics->baseline;

            return null;
        });
        $children = [];
        foreach (range(0, 15999) as $index) {
            $style = ['white-space' => 'pre'];
            if (0 === $index) {
                $style['background-image'] = 'url(https://example.test/probe)';
            }
            $children[] = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', $style, [], 15999 === $index ? "LAST\nB" : "A\nB");
        }
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($metrics, null, [], 'light', null, null, new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection($loader), true);
        // The cycle collector's own buffers are not the engine's output
        $collector = gc_enabled();
        gc_disable();
        try {
            $result = $engine->layout(new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [], $children), 200, 100);
        } finally {
            if ($collector) {
                gc_enable();
            }
        }
        $this->assertFalse($engine->hasRetainedFlow());
        $this->assertCount(16000, $result->children);
        $this->assertNotNull($extra);
        $this->assertLessThan(1048576, $extra);
    }

    public function testParentContextRevocationReachesEqualInheritedIframeContexts()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $inner = '<span id="text">ABC</span>';
        $source = '<iframe id="frame" style="width:160px;height:64px" srcdoc="'.htmlspecialchars($inner, \ENT_QUOTES).'"></iframe>';
        $session = (new HtmlRenderer())->createSession($source, $context);
        $frame = $session->getDocument()->getElementById('frame');
        $session->render();
        $child = $session->getEmbeddedSession($frame);
        $owner = $child->getDocument()->getElementById('text');
        $this->assertSame(24.0, $child->render()->getBounds($owner)[0]->width);
        foreach ([[2.0, 48.0], [1.0, 24.0]] as [$scale, $width]) {
            $metrics->scale = $scale;
            $session->setContext($context);
            $session->render();
            $this->assertSame($child, $session->getEmbeddedSession($frame));
            $this->assertSame($width, $child->render()->getBounds($owner)[0]->width);
            $this->assertSame($owner, $child->getDocument()->getElementById('text'));
        }
    }

    public function testContextRevocationReachesAncestryBeforeDirectGrandchildRendering()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(400, 200, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $grandSource = '<span id="deep">ABC</span>';
        $childSource = '<span id="inner">ABC</span><iframe id="nested" style="width:80px;height:32px" srcdoc="'.htmlspecialchars($grandSource, \ENT_QUOTES).'"></iframe>';
        $source = '<iframe id="left" style="width:160px;height:80px" srcdoc="'.htmlspecialchars($childSource, \ENT_QUOTES).'"></iframe><iframe id="right" style="width:160px;height:80px" srcdoc="'.htmlspecialchars('<span id="other">ABC</span>', \ENT_QUOTES).'"></iframe>';
        $session = (new HtmlRenderer())->createSession($source, $context);
        $session->render();
        $left = $session->getEmbeddedSession($session->getDocument()->getElementById('left'));
        $right = $session->getEmbeddedSession($session->getDocument()->getElementById('right'));
        $grand = $left->getEmbeddedSession($left->getDocument()->getElementById('nested'));
        $owner = $grand->getDocument()->getElementById('deep');
        $metrics->scale = 2;
        $session->setContext($context);
        $this->assertSame(48.0, $grand->render()->getBounds($owner)[0]->width);
        $left->render();
        $right->render();
        $observed = [];
        $stop = $left->onInvalidation(static function () use ($session, $left, $right, $grand, &$observed): void {
            $session->render();
            foreach ([[$left, 'inner'], [$right, 'other'], [$grand, 'deep']] as [$scope, $id]) {
                $element = $scope->getDocument()->getElementById($id);
                $observed[] = $scope->render()->getBounds($element)[0]->width;
            }
        });
        $metrics->scale = 1;
        $session->setContext($context);
        $session->render();
        $stop();
        $this->assertSame([24.0, 24.0, 24.0], $observed);
        $this->assertSame($owner, $grand->getDocument()->getElementById('deep'));
    }

    public function testContextNotificationCanDetachTheOwnedIframeWithoutResurrection()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="&lt;span id=&quot;text&quot;&gt;ABC&lt;/span&gt;"></iframe>', $context);
        $frame = $session->getDocument()->getElementById('frame');
        $session->render();
        $child = $session->getEmbeddedSession($frame);
        $calls = 0;
        $stop = $child->onInvalidation(static function () use ($session, $frame, &$calls): void {
            ++$calls;
            $frame->remove();
            $session->render();
        });
        $metrics->scale = 2;
        $session->setContext($context);
        $session->render();
        $stop();
        $this->assertSame(1, $calls);
        $this->assertNull($session->getEmbeddedSession($frame));
        $this->assertSame([], iterator_to_array($session->getEmbeddedSessions()));
        $this->assertSame([], $session->render()->getBounds($frame));
        $this->assertSame(48.0, $child->render()->getBounds($child->getDocument()->getElementById('text'))[0]->width);
    }

    public function testDetachedIframeDoesNotInheritLaterContextRevocations()
    {
        $metrics = new FlowReuseMetrics();
        $context = new RenderingContext(200, 100, $metrics, null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="ABC"></iframe>', $context);
        $frame = $session->getDocument()->getElementById('frame');
        $session->render();
        $child = $session->getEmbeddedSession($frame);
        $before = $child->getContext();
        $frame->remove();
        $this->assertNull($session->getEmbeddedSession($frame));
        $calls = 0;
        $stop = $child->onInvalidation(static function () use (&$calls): void { ++$calls; });
        $session->setContext($context);
        $session->render();
        $stop();
        $this->assertSame(0, $calls);
        $this->assertSame($before, $child->getContext());
        $this->assertSame([], iterator_to_array($session->getEmbeddedSessions()));
    }

    public function testKeptMarginsFollowTheViewport()
    {
        // The paragraphs keep their width when the viewport changes, but not their margins
        $html = '<style>body{margin:0}div{width:100px}p{margin:5vw 0;display:flow-root}.on{color:red}</style><div>'.implode('', \array_map(static fn (int $i): string => '<p id="p'.$i.'">ABC '.$i.'</p>', range(1, 6))).'</div>';
        $context = new RenderingContext(200, 400, new MonospaceTextMeasurer(), null, null, null, [], '', [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession($html, $context);
        $session->render();
        $session->getDocument()->getElementById('p1')->setAttribute('class', 'on');
        $session->invalidate();
        $session->render();
        $resized = $context->withViewport(400, 400);
        $session->setContext($resized);
        $session->getDocument()->getElementById('p1')->removeAttribute('class');
        $session->invalidate();
        $actual = $session->render();

        $expected = (new HtmlRenderer())->render($session->getDocument(), $resized);
        $paragraph = $session->getDocument()->getElementById('p6');
        $this->assertEquals($expected->getBounds($paragraph), $actual->getBounds($paragraph));
    }

    private function normalize(mixed $value): mixed
    {
        if ($value instanceof \Dom\Node) {
            return [$value->nodeType, $value->getNodePath()];
        }
        if (\is_object($value)) {
            return [$value::class, $this->normalize(get_object_vars($value))];
        }
        if (\is_array($value)) {
            return \array_map($this->normalize(...), $value);
        }

        return $value;
    }
}

class FlowReuseMetrics implements TextMeasurerInterface
{
    public int $calls = 0;
    public float $scale = 1;
    public bool $throw = false;
    public ?\WeakReference $throwFont = null;
    public array $fonts = [];

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        ++$this->calls;
        if ('ABC' === $text) {
            $this->fonts[] = \WeakReference::create($font);
        }
        if ($this->throw && 'throw' === $text) {
            $this->throwFont = \WeakReference::create($font);
            throw new \RuntimeException('measurement failure');
        }
        $metrics = (new MonospaceTextMeasurer())->measure($text, $font);

        return new TextMetrics($metrics->width * $this->scale, $metrics->ascent, $metrics->descent);
    }
}

class FlowReuseLayoutMetrics implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface
{
    public float $factor = 1;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        return 'width' === $property ? $length * $this->factor : $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 4;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}

class FlowReuseContent implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface
{
    public array $widths = [];
    public bool $previousRetainedAtNextPass = false;
    private ?\WeakReference $previous = null;

    public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
    {
        return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(0, 200, 128);
    }

    public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
    {
        $this->widths[] = $width;
        if (196.0 === $width) {
            $this->previousRetainedAtNextPass = null !== $this->previous?->get();
        }
        $result = new \Symfony\Component\HtmlRenderer\Content\ContentLayout(128, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
        $this->previous = \WeakReference::create($result);

        return $result;
    }
}

class FlowBudgetMetrics extends FlowReuseMetrics
{
    public int $baseline = 0;

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $result = parent::measure($text, $font);
        if (str_contains($text, 'LAST')) {
            memory_reset_peak_usage();
            $this->baseline = memory_get_usage(false);
        }

        return $result;
    }
}
