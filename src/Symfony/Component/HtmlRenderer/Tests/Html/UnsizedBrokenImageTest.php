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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class UnsizedBrokenImageTest extends TestCase
{
    #[DataProvider('provideSources')]
    public function testUnsizedFallbackPreservesTheSource(string $doctype, string $source, string $alt, string $css, bool $indicator)
    {
        $document = \Dom\HTMLDocument::createFromString($doctype.'<style>html,body{margin:0}img{font:16px/16px monospace;'.$css.'}</style><img id="image" '.$source.' '.$alt.'>', \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $sourceHtml = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 160, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $icons = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount($indicator ? 1 : 0, $icons);
        if ($indicator) {
            $this->assertSame([16.0, 16.0], [$icons[0]['width'], $icons[0]['height']]);
            $this->assertSame('' === $alt ? 16.0 : 64.0, $result->getBounds($image)[0]->width);
            $this->assertSame($image, $result->getElementAt($icons[0]['x'] + 8, $icons[0]['y'] + 8));
        }
        $this->assertSame($image, $document->getElementById('image'));
        $this->assertSame($sourceHtml, $document->saveHtml());
    }

    public function testMutationKeepsTheSemanticImageAndFontRelativeAlternative()
    {
        $document = \Dom\HTMLDocument::createFromString('<style>html,body{margin:0}img{font:24px/24px monospace}</style><img id="image" alt="broken">', \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(320, 160, new MonospaceTextMeasurer()));
        $first = $session->render();
        $this->assertSame(88.0, $first->getBounds($image)[0]->width);
        $texts = array_values(array_filter($first->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'broken' === $op['text']));
        $this->assertCount(1, $texts);
        $this->assertSame(24.0, $texts[0]['font-size']);
        $image->setAttribute('alt', '');
        $session->invalidate();
        $this->assertSame([], array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type'])));
        $image->setAttribute('alt', 'broken');
        $image->setAttribute('src', 'missing.png');
        $session->invalidate();
        $restored = $session->render();
        $this->assertSame(88.0, $restored->getBounds($image)[0]->width);
        $this->assertCount(1, array_values(array_filter($restored->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type'])));
        $this->assertSame($image, $document->getElementById('image'));
        $this->assertSame('broken', $image->getAttribute('alt'));
        $this->assertSame('missing.png', $image->getAttribute('src'));
    }

    public function testExplicitAnonymousPresentationFloatKeepsItsDeviceGap()
    {
        $document = \Dom\HTMLDocument::createFromString('<div id="root">broken</div>', \LIBXML_NOERROR);
        $owner = $document->getElementById('root');
        $source = $document->saveHtml();
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $styles = $resolver->resolve($document, 64, 160);
        $styles[$owner] = ['width' => '64px', 'font-size' => '16px', 'line-height' => '16px'];
        $groups = new \SplObjectStorage();
        $groups[$owner] = [['style' => ['float' => 'left', 'width' => '16px', 'height' => '16px'], 'children' => []], $owner->firstChild];
        $box = (new \Symfony\Component\HtmlRenderer\Html\BoxBuilder($styles, $resolver, new \Symfony\Component\HtmlRenderer\Resource\ResourceCollection(new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader()), new \SplObjectStorage(), null, $groups))->build($owner);
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public int $gapCalls = 0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if ('float-exclusion-gap' === $property) {
                    ++$this->gapCalls;

                    return 8.0;
                }

                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $fragment = (new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout($box, 64, 160);
        $ops = (new \Symfony\Component\HtmlRenderer\Paint\Painter())->paint($fragment)->getOperations();
        $text = array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type'] && 'broken' === $op['text']));
        $this->assertCount(1, $text);
        $this->assertSame(16.0, $text[0]['y']);
        $this->assertSame(1, $metrics->gapCalls);
        $this->assertNull($box->children[0]->node);
        $this->assertNull($box->children[0]->image);
        $this->assertSame($owner->firstChild, $box->children[1]->node);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideSources(): iterable
    {
        foreach (['quirks' => '', 'standards' => '<!doctype html>'] as $mode => $doctype) {
            foreach (['absent' => '', 'empty' => 'src=""', 'failed' => 'src="missing.png"'] as $kind => $source) {
                foreach (['missing' => '', 'empty' => 'alt=""', 'nonempty' => 'alt="broken"'] as $alternative => $alt) {
                    // Like Chrome, an image that fails to load shows the broken image icon without alternative text too
                    yield $mode.' '.$kind.' '.$alternative => [$doctype, $source, $alt, '', 'nonempty' === $alternative || 'failed' === $kind && 'missing' === $alternative];
                }
            }
            yield $mode.' explicit auto' => [$doctype, '', 'alt="broken"', 'width:auto;height:auto', true];
            yield $mode.' uppercase auto' => [$doctype, '', 'alt="broken"', 'width:AUTO;height:AUTO', true];
            yield $mode.' variable uppercase auto' => [$doctype, '', 'alt="broken"', '--size:AUTO;width:var(--size);height:var(--size)', true];
            yield $mode.' sized' => [$doctype, '', 'alt="broken"', 'width:20px;height:20px', '' !== $doctype];
        }
    }
}
