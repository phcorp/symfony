<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

class StableDocumentMeasurementsTest extends TestCase
{
    public function testBidiChangesRevokeTheContextBeforeCoreRendering()
    {
        if (!class_exists(\IntlChar::class)) {
            $this->markTestSkipped('The intl extension is required for bidirectional rendering.');
        }
        $view = (new HtmlBuilder())->build('<p id="text" style="margin:0;text-shadow:1px 0 red">abc אבג</p>');
        $context = new RenderContext(30, 4);
        $owner = $view->getById('text');
        $frames = [];
        try {
            foreach ([true, false, true] as $enabled) {
                Bidi::setEnabled($enabled);
                $lines = $view->getRoot()->render($context);
                $frames[] = [$view->getSession()->getContext(), $view->getSession()->render()->getDisplayList()->getOperations(), $lines];
                $this->assertSame($owner, $view->getById('text'));
            }
        } finally {
            Bidi::setEnabled(null);
        }
        $this->assertNotSame($frames[0][0], $frames[1][0]);
        $this->assertNotSame($frames[1][0], $frames[2][0]);
        $this->assertNotSame($frames[0][1], $frames[1][1]);
        $this->assertSame($frames[0][1], $frames[2][1]);
        $this->assertNotSame($frames[0][2], $frames[1][2]);
        $this->assertSame($frames[0][2], $frames[2][2]);
    }

    public function testDefaultBackendQualifiesMeasurementsAndRegistryChangesRevokeThem()
    {
        $registry = new \Symfony\Component\Tui\Widget\Figlet\FontRegistry();
        $view = (new HtmlBuilder())->build('<p id="text" style="margin:0;font-family:unresolved-alias">Hi</p>');
        $render = new RenderContext(40, 12, null, $registry);
        $session = $view->getSession();
        $owner = $view->getById('text');
        foreach ([1, 2, 3] as $frame) {
            $session->invalidate();
            $initialLines = $view->getRoot()->render($render);
        }
        $before = $session->getContext();
        $this->assertTrue($before->stableMeasurements);
        $fontDirectory = \dirname((new \ReflectionClass(\Symfony\Component\Tui\Widget\Figlet\FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('unresolved-alias', $fontDirectory.'/small.flf');
        $smallLines = $view->getRoot()->render($render);
        $small = $session->getContext();
        $this->assertNotSame($before->textMeasurer, $small->textMeasurer);
        $this->assertNotSame($before, $small);
        $this->assertNotSame($initialLines, $smallLines);
        $this->assertSame(80.0, $session->render()->getBounds($owner)[0]->height);
        foreach ([1, 2, 3] as $frame) {
            $session->invalidate();
            $view->getRoot()->render($render);
        }
        $registry->register('unresolved-alias', $fontDirectory.'/mini.flf');
        $miniLines = $view->getRoot()->render($render);
        $this->assertNotSame($small->textMeasurer, $session->getContext()->textMeasurer);
        $this->assertNotSame($small, $session->getContext());
        $this->assertNotSame($smallLines, $miniLines);
        $this->assertSame(64.0, $session->render()->getBounds($owner)[0]->height);
        $this->assertSame($owner, $view->getById('text'));
    }

    public function testDensityViewportAndTextSizingRebindTheStableContext()
    {
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<p id="text" style="margin:0;font-size:32px;line-height:16px">Big</p>', new \Symfony\Component\HtmlRenderer\RenderingContext(160, 128));
        $widget = new \Symfony\Component\TuiHtml\Widget\DocumentWidget($session);
        $render = new RenderContext(20, 8);
        $widget->render($render);
        $regular = $session->getContext();
        $this->assertTrue($regular->stableMeasurements);
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity(\Symfony\Component\TuiHtml\Style\Density::Condensed))->render($render);
        $condensed = $session->getContext();
        $this->assertNotSame($regular, $condensed);
        $widget->render(new RenderContext(30, 10));
        $resized = $session->getContext();
        $this->assertNotSame($condensed, $resized);
        $this->assertSame(240.0, $resized->width);
        $media = (new MediaContext())->withTextSizing(true);
        $widget->setMediaContext($media)->render(new RenderContext(30, 10));
        $sized = $session->getContext();
        $this->assertNotSame($resized, $sized);
        $this->assertNotSame($resized->textMeasurer, $sized->textMeasurer);
        $this->assertTrue($sized->stableMeasurements);
        $this->assertSame(32.0, $session->render()->getBounds($session->getDocument()->getElementById('text'))[0]->height);
    }

    public function testCustomLayoutMetricsRequireTheCallerPromise()
    {
        foreach ([false, true] as $promise) {
            $metrics = new StableDelegatingLayoutMetrics();
            $context = new \Symfony\Component\HtmlRenderer\RenderingContext(160, 64, null, null, $metrics, null, [], null, [], null, null, null, false, $promise);
            $view = (new HtmlBuilder($context))->build('<p>ABC</p>');
            $view->getRoot()->render(new RenderContext(20, 4));
            $this->assertSame($promise, $view->getSession()->getContext()->stableMeasurements);
            $this->assertSame($metrics, $view->getSession()->getContext()->layoutMetrics);
        }
    }

    public function testDefaultBuilderMatchesFreshPlacementAcrossDirtyFrames()
    {
        $source = '<style>#s{height:64px;overflow:auto}#s::before{content:"before"}p{margin:0}.changed{letter-spacing:1px}</style><div id="s">'.implode('', \array_map(static fn (int $i): string => '<p id="p'.$i.'">ABC '.$i.'</p>', range(1, 80))).'</div>';
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(640, 384, $metrics, null, new StableDelegatingLayoutMetrics(), new \Symfony\Component\HtmlRenderer\Font\FontStyle('monospace', 16, 16));
        $views = [(new HtmlBuilder($context))->build($source), (new HtmlBuilder())->build($source)];
        $render = new RenderContext(40, 12);
        foreach (['cold', 'capture', 'hit', 'scroll', 'text', 'class', 'scroll-back'] as $phase) {
            $frames = [];
            foreach ($views as $view) {
                $session = $view->getSession();
                if ('scroll' === $phase || 'scroll-back' === $phase) {
                    $session->scroll($view->getById('s'), 0, 'scroll' === $phase ? 32 : 0);
                } elseif ('text' === $phase) {
                    $view->getById('p40')->textContent = 'changed text';
                } elseif ('class' === $phase) {
                    $view->getById('p40')->setAttribute('class', 'changed');
                }
                $session->invalidate();
                $lines = $view->getRoot()->render($render);
                $result = $session->render();
                $styles = [];
                foreach ($session->getDocument()->querySelectorAll('*') as $owner) {
                    $styles[] = [$owner->getNodePath(), $result->getComputedStyle($owner)];
                }
                $frames[] = [$lines, $result->getDisplayList()->getOperations(), $this->normalize($result->getLayout()), $styles, $session->getScroll($view->getById('s'))];
            }
            $this->assertSame($frames[0], $frames[1], $phase);
        }
        $this->assertFalse($views[0]->getSession()->getContext()->stableMeasurements);
        $this->assertTrue($views[1]->getSession()->getContext()->stableMeasurements);
    }

    public function testBidiContextRevocationReachesTheExistingIframeDocument()
    {
        if (!class_exists(\IntlChar::class)) {
            $this->markTestSkipped('The intl extension is required for bidirectional rendering.');
        }
        $source = '<p id="text" style="margin:0;text-shadow:1px 0 red">abc אבג</p>';
        $view = (new HtmlBuilder())->build('<iframe id="frame" style="width:160px;height:64px" srcdoc="'.htmlspecialchars($source, \ENT_QUOTES).'"></iframe>');
        $render = new RenderContext(30, 8);
        $frames = [];
        try {
            foreach ([true, false, true] as $enabled) {
                Bidi::setEnabled($enabled);
                $lines = $view->getRoot()->render($render);
                $child = $view->getSession()->getEmbeddedSession($view->getById('frame'));
                $frames[] = [$child, $child->getContext(), $child->render()->getDisplayList()->getOperations(), $lines];
            }
        } finally {
            Bidi::setEnabled(null);
        }
        $this->assertSame($frames[0][0], $frames[1][0]);
        $this->assertSame($frames[1][0], $frames[2][0]);
        $this->assertNotSame($frames[0][1], $frames[1][1]);
        $this->assertNotSame($frames[1][1], $frames[2][1]);
        $this->assertNotSame($frames[0][2], $frames[1][2]);
        $this->assertSame($frames[0][2], $frames[2][2]);
        $this->assertNotSame($frames[0][3], $frames[1][3]);
        $this->assertSame($frames[0][3], $frames[2][3]);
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

class StableDelegatingLayoutMetrics implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface
{
    private \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics $metrics;

    public function __construct()
    {
        $this->metrics = new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics();
    }

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $this->metrics->resolveUnit($number, $unit, $vertical, $resolved);
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
    {
        return $this->metrics->constrainLength($length, $property, $vertical, $font);
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return $this->metrics->outsideMarkerGutter($naturalGroupWidth);
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return $this->metrics->scrollbarThickness($vertical, $thin);
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $this->metrics->distribute($lengths, $vertical);
    }
}
