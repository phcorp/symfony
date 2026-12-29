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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class AutomaticPreparedCascadeTest extends TestCase
{
    private const HTML = '<!doctype html><style>@keyframes fade{from{color:red;width:16px}to{color:blue;width:48px}}p{animation:fade 1s linear infinite}p.hot,p:loading{font-weight:700}</style><p id="target">Text</p><style>@media(min-width:23ch){p{--matching-witness:1}}</style>';

    public function testPositiveTicksReuseMatchingAndStillMatchForcedFullFrames()
    {
        $actual = (new HtmlRenderer())->createSession(self::HTML, self::context());
        $full = (new HtmlRenderer())->createSession(self::HTML, self::context());
        foreach ([0., .25, .25, .25] as $tick => $seconds) {
            $actual->advance($seconds);
            $full->advance($seconds);
            $full->invalidate();
            $actual->getContext()->layoutMetrics->mediaChecks = 0;
            $a = self::snapshot($actual);
            $this->assertSame($tick > 1 ? 0 : 1, $actual->getContext()->layoutMetrics->mediaChecks);
            $this->assertSame($a, self::snapshot($full));
        }
    }

    #[DataProvider('invalidations')]
    public function testChangedReadsetsAndExplicitInvalidationRequireFreshMatching(string $change)
    {
        $session = (new HtmlRenderer())->createSession(self::HTML, self::context());
        $session->render();
        $session->advance(.125);
        $session->render();
        $session->advance(.25);
        $document = $session->getDocument();
        $target = $document->getElementById('target');
        match ($change) {
            'explicit' => $session->invalidate(),
            'context' => $session->setContext($session->getContext()),
            'class' => $target->setAttribute('class', 'hot'),
            'text' => $target->textContent = 'Changed',
            'rules' => $document->querySelector('style')->textContent .= 'p{background:red}',
            'uri' => $document->documentURI = 'https://example.test/new/document.html',
            'owner' => $target->replaceWith($target->cloneNode(true)),
            'state' => $session->setState($target, 'loading'),
        };
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
    }

    public static function invalidations(): iterable
    {
        foreach (['explicit', 'context', 'class', 'text', 'rules', 'uri', 'owner', 'state'] as $change) {
            yield $change => [$change];
        }
    }

    public function testExplicitInvalidationFromTickNotificationCannotBeLostWhileAlreadyDirty()
    {
        $session = (new HtmlRenderer())->createSession(self::HTML, self::context());
        $session->render();
        $session->advance(.125);
        $session->render();
        $remove = $session->onInvalidation(static function () use ($session): void { $session->invalidate(); });
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
        $remove();
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(0, $session->getContext()->layoutMetrics->mediaChecks);
    }

    public function testDefaultMutableMeasurementProviderNeverReusesMatching()
    {
        $provider = new class implements TextMeasurerInterface {
            public float $ratio = .5;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return (new MonospaceTextMeasurer($this->ratio))->measure($text, $font);
            }
        };
        $session = (new HtmlRenderer())->createSession(self::HTML.'<style>@media(min-width:30ch){p{font-style:italic}}</style>', self::context($provider, false));
        $this->assertSame('italic', $session->render()->getComputedStyle($session->getDocument()->getElementById('target'))['font-style']);
        $provider->ratio = 1.;
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $this->assertSame('normal', $session->render()->getComputedStyle($session->getDocument()->getElementById('target'))['font-style']);
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
    }

    #[DataProvider('callbackChanges')]
    public function testCallbackChangesAndReentryCannotCommitPreparedOwnership(string $change)
    {
        $session = null;
        $armed = false;
        $calls = 0;
        $callback = static function ($element) use (&$session, &$armed, &$calls, $change) {
            ++$calls;
            if (!$armed || 'target' !== $element->id) {
                return null;
            }
            $armed = false;
            match ($change) {
                'invalidate' => $session->invalidate(),
                'advance' => $session->advance(.125),
                'reentry' => $session->render(),
                'source' => $element->setAttribute('class', 'hot'),
                'throw' => throw new \RuntimeException('callback failed'),
            };

            return null;
        };
        $context = self::context(null, true, $callback);
        $session = (new HtmlRenderer())->createSession(self::HTML, $context);
        $session->render();
        $session->advance(.125);
        $session->render();
        $before = $calls;
        $session->advance(.25);
        $armed = true;
        try {
            $session->render();
            $this->assertNotSame('throw', $change);
        } catch (\RuntimeException $error) {
            $this->assertSame('throw', $change);
            $this->assertSame('callback failed', $error->getMessage());
        }
        $this->assertGreaterThan($before, $calls);
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
    }

    public static function callbackChanges(): iterable
    {
        foreach (['invalidate', 'advance', 'reentry', 'source', 'throw'] as $change) {
            yield $change => [$change];
        }
    }

    #[DataProvider('excludedContexts')]
    public function testUnqualifiedContextsKeepFullMatching(string $extra)
    {
        $session = (new HtmlRenderer())->createSession(self::HTML.$extra, self::context());
        $session->render();
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertGreaterThanOrEqual(1, $session->getContext()->layoutMetrics->mediaChecks);
        $this->assertFalse((new \ReflectionProperty($session, 'resolver'))->getValue($session)->isPreparedFor($session->getDocument()));
    }

    public static function excludedContexts(): iterable
    {
        yield 'shadow' => ['<div><template shadowrootmode="open"><p>Shadow</p></template></div>'];
        yield 'embedded' => ['<iframe srcdoc="&lt;p&gt;Child&lt;/p&gt;"></iframe>'];
        yield 'container' => ['<style>body{container-type:inline-size}@container(min-width:1px){p{font-style:italic}}</style>'];
        yield 'scroll-state' => ['<style>body{container-type:scroll-state}@container scroll-state(stuck:top){p{font-style:italic}}</style>'];
        yield 'scroll-animation' => ['<style>p{animation-timeline:scroll()}</style>'];
    }

    public function testExplicitStableProviderOptInKeepsFreshLayoutAndRevokesOnSameContextSetter()
    {
        $provider = new class implements TextMeasurerInterface {
            public int $calls = 0;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->calls;

                return (new MonospaceTextMeasurer())->measure($text, $font);
            }
        };
        $context = self::context($provider);
        $session = (new HtmlRenderer())->createSession(self::HTML, $context);
        $session->render();
        $session->advance(.25);
        $session->render();
        $before = $provider->calls;
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(0, $session->getContext()->layoutMetrics->mediaChecks);
        $this->assertGreaterThan($before, $provider->calls);
        $session->setContext($context);
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(1, $session->getContext()->layoutMetrics->mediaChecks);
    }

    public function testPublicDeviceQueriesProveMatchingReuseWhileFormattingRemainsFresh()
    {
        $metrics = new PreparedQueryMetrics();
        $context = new RenderingContext(320, 160, null, null, $metrics, null, [], null, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession(self::HTML, $context);
        $owner = $session->getDocument()->getElementById('target');
        $this->assertSame('1', $session->render()->getComputedStyle($owner)['--matching-witness']);
        $this->assertSame(1, $metrics->mediaChecks);
        $formatting = $metrics->formattingChecks;
        $session->advance(.25);
        $session->render();
        $this->assertSame(2, $metrics->mediaChecks);
        $this->assertGreaterThan($formatting, $metrics->formattingChecks);
        $formatting = $metrics->formattingChecks;
        $session->advance(.25);
        $session->render();
        $this->assertSame(2, $metrics->mediaChecks);
        $this->assertGreaterThan($formatting, $metrics->formattingChecks);
        $session->invalidate();
        $session->render();
        $this->assertSame(3, $metrics->mediaChecks);
    }

    public function testUriChangeRebasesTheExistingStylesheetDeclarations()
    {
        $session = (new HtmlRenderer())->createSession(self::HTML.'<style>p{background-image:url(icon.svg)}</style>', self::context());
        foreach (['a', 'b'] as $directory) {
            $session->getDocument()->documentURI = 'https://example.test/'.$directory.'/document.html';
            $session->advance(.25);
            $style = $session->render()->getComputedStyle($session->getDocument()->getElementById('target'));
            $this->assertSame('url("https://example.test/'.$directory.'/icon.svg")', $style['background-image']);
        }
    }

    public function testStaticTicksAndTheInitialAnimationFrameKeepNoPreparedOwners()
    {
        foreach (['<!doctype html><p id="target">Static</p>', self::HTML] as $html) {
            $session = (new HtmlRenderer())->createSession($html, self::context());
            $session->render();
            $resolver = (new \ReflectionProperty($session, 'resolver'))->getValue($session);
            $frame = (new \ReflectionProperty($session, 'frame'))->getValue($session);
            $this->assertFalse($resolver->isPreparedFor($session->getDocument()));
            $this->assertNull((new \ReflectionProperty($frame, 'preparedWitness'))->getValue($frame));
            if (self::HTML !== $html) {
                for ($tick = 0; $tick < 3; ++$tick) {
                    $session->advance(.25);
                    $session->render();
                    $this->assertFalse($resolver->isPreparedFor($session->getDocument()));
                    $this->assertNull((new \ReflectionProperty($frame, 'preparedWitness'))->getValue($frame));
                }
            }
        }
    }

    public function testDroppingTheSessionReleasesPreparedOwnerAndProvider()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return (new MonospaceTextMeasurer())->measure($text, $font);
            }
        };
        $context = self::context($provider);
        $session = (new HtmlRenderer())->createSession(self::HTML, $context);
        $session->render();
        $session->advance(.25);
        $session->render();
        $session->advance(.25);
        $session->getContext()->layoutMetrics->mediaChecks = 0;
        $session->render();
        $this->assertSame(0, $session->getContext()->layoutMetrics->mediaChecks);
        $owner = \WeakReference::create($session->getDocument()->getElementById('target'));
        $measurement = \WeakReference::create($provider);
        unset($provider, $context, $session);
        gc_collect_cycles();
        $this->assertNull($owner->get());
        $this->assertNull($measurement->get());
    }

    public function testFreshFrameStatesAreComparedIndependentlyOfSessionInvalidation()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML);
        $context = self::context();
        $resources = new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection($context->resourceLoader);
        $resolver = self::resolver($context, $resources);
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $frame = new \Symfony\Component\HtmlRenderer\RenderingFrame(true);
        $frame->compute($document, $context, [], $timeline, 0, $resources, $resolver, null, null, false, 'r');
        $frame->compute($document, $context, [], $timeline, .125, $resources, $resolver, null, null, true, 'r');
        $target = $document->getElementById('target');
        $context->layoutMetrics->mediaChecks = 0;
        $result = $frame->compute($document, $context, [[$target, ['loading']]], $timeline, .25, $resources, $resolver, null, null, true, 'r');
        $this->assertSame(1, $context->layoutMetrics->mediaChecks);
        $this->assertSame('700', $result->getComputedStyle($target)['font-weight']);
    }

    public function testOpaqueStatePayloadDeclinesPreparedRetention()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML);
        $context = self::context();
        $resources = new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection($context->resourceLoader);
        $resolver = self::resolver($context, $resources);
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $frame = new \Symfony\Component\HtmlRenderer\RenderingFrame(true);
        $payload = new \stdClass();
        $states = [[$document->getElementById('target'), ['opaque' => $payload]]];
        foreach ([0., .125, .25] as $time) {
            $payload->changed = $time;
            $context->layoutMetrics->mediaChecks = 0;
            $frame->compute($document, $context, $states, $timeline, $time, $resources, $resolver, null, null, $time > 0, 'r');
            $this->assertSame(1, $context->layoutMetrics->mediaChecks);
            $this->assertFalse($resolver->isPreparedFor($document));
        }
    }

    public function testIdenticalMarkupReplacementCannotReuseOldPreparedOwnersWithoutStates()
    {
        $document = \Dom\HTMLDocument::createFromString(str_replace('<p id="target">', '<p id="keeper">Keep</p><p id="target">', self::HTML));
        $context = self::context();
        $resources = new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection($context->resourceLoader);
        $resolver = self::resolver($context, $resources);
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $frame = new \Symfony\Component\HtmlRenderer\RenderingFrame(true);
        $frame->compute($document, $context, [], $timeline, 0, $resources, $resolver, null, null, false, 'r');
        $frame->compute($document, $context, [], $timeline, .125, $resources, $resolver, null, null, true, 'r');
        $source = $document->saveHtml();
        $original = $document->getElementById('target');
        $target = $original->cloneNode(true);
        $original->replaceWith($target);
        $this->assertSame($source, $document->saveHtml());
        $context->layoutMetrics->mediaChecks = 0;
        $result = $frame->compute($document, $context, [], $timeline, .25, $resources, $resolver, null, null, true, 'r');
        $this->assertSame(1, $context->layoutMetrics->mediaChecks);
        $this->assertNotEmpty($result->getComputedStyle($target));
        $this->assertSame([], $result->getComputedStyle($original));
        $this->assertNotEmpty($result->getBounds($target));
        $this->assertSame([], $result->getBounds($original));
    }

    public function testDefaultDeterministicMetricsReuseThePreparedOwnerStage()
    {
        $context = new RenderingContext(320, 160);
        $this->assertFalse($context->stableMeasurements);
        $this->assertNull($context->layoutMetrics);
        $session = (new HtmlRenderer())->createSession(self::HTML, $context);
        $session->render();
        $resolver = (new \ReflectionProperty($session, 'resolver'))->getValue($session);
        $this->assertFalse($resolver->isPreparedFor($session->getDocument()));
        $session->advance(.25);
        $session->render();
        $stage = (new \ReflectionProperty($resolver, 'preparedCascade'))->getValue($resolver);
        $this->assertNotNull($stage);
        $session->advance(.25);
        $result = $session->render();
        $this->assertSame($stage, (new \ReflectionProperty($resolver, 'preparedCascade'))->getValue($resolver));
        $this->assertSame('#800080', $result->getComputedStyle($session->getDocument()->getElementById('target'))['color']);
    }

    public function testStandaloneFramesDoNotRetainPreparedMatching()
    {
        $document = \Dom\HTMLDocument::createFromString(self::HTML);
        $context = self::context();
        $resources = new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection($context->resourceLoader);
        $resolver = self::resolver($context, $resources);
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $frame = new \Symfony\Component\HtmlRenderer\RenderingFrame();
        foreach ([0., .25, .5] as $time) {
            $frame->compute($document, $context, [], $timeline, $time, $resources, $resolver, null, null, $time > 0, 'r');
            $this->assertFalse($resolver->isPreparedFor($document));
        }
    }

    private static function context(?TextMeasurerInterface $measurer = null, bool $stable = true, ?\Closure $content = null): RenderingContext
    {
        return new RenderingContext(320, 160, $measurer, null, new PreparedQueryMetrics(), null, [], null, [], null, $content, null, false, $stable);
    }

    private static function resolver(RenderingContext $context, \Symfony\Component\HtmlRenderer\Resource\ResourceCollection $resources): \Symfony\Component\HtmlRenderer\Css\StyleResolver
    {
        return new \Symfony\Component\HtmlRenderer\Css\StyleResolver($resources, $context->defaultFont, $context->textMeasurer, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $context->colorLookup, null, $context->layoutMetrics, $context->allowUnitlessLengths);
    }

    private static function snapshot(RenderSession $session): array
    {
        $result = $session->render();
        $styles = [];
        $records = [];
        $resolver = (new \ReflectionProperty($session, 'resolver'))->getValue($session);
        $bounds = [];
        foreach ($session->getDocument()->querySelectorAll('*') as $element) {
            $styles[] = $result->getComputedStyle($element);
            $records[] = $resolver->getCascadeRecord($element);
            $bounds[] = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
        }

        return [$styles, $records, $bounds, $result->getDisplayList()->getOperations(), $session->isAnimating(), $session->getDocument()->saveHtml()];
    }
}

final class PreparedQueryMetrics implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface
{
    public int $mediaChecks = 0;
    public int $formattingChecks = 0;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        if (23.0 === $number && 'ch' === $unit) {
            ++$this->mediaChecks;
        }

        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        ++$this->formattingChecks;

        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
