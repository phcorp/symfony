<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MarqueeMotionTest extends TestCase
{
    #[DataProvider('cases')]
    public function testMarqueeMotionMatchesTheNativeBrowserTrajectory(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $advance = $case['advance'];
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($advance / 16), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $document = $session->getDocument();
        $element = $document->getElementById('m');
        $text = $element->firstChild;
        while ($text instanceof \Dom\Element) {
            $text = $text->firstChild;
        }
        $this->assertInstanceOf(\Dom\Text::class, $text);
        $source = $document->saveHtml();
        $elapsed = 0.0;
        foreach ($case['samples'] as $sample) {
            $time = $sample['fraction'] * $case['timing']['duration'] / 1000;
            $session->advance($time - $elapsed);
            $elapsed = $time;
            $result = $session->render();
            $bounds = $result->getBounds($text);
            $this->assertNotEmpty($bounds);
            foreach ($bounds as $rect) {
                $this->assertEqualsWithDelta($sample['rect'][0], $rect->x, .02);
                $this->assertEqualsWithDelta($sample['rect'][2], $rect->width, .02);
                if (isset($case['origin'])) {
                    $this->assertEqualsWithDelta($sample['rect'][1] - $case['origin'][1], $rect->y, .02);
                }
            }
            if (isset($sample['contentRect'])) {
                $content = $element->querySelector($case['contentSelector']);
                $this->assertNotNull($content);
                $box = $result->getBounds($content)[0];
                foreach ([$box->x, $box->y, $box->width, $box->height] as $index => $value) {
                    $this->assertEqualsWithDelta($sample['contentRect'][$index], $value, .02);
                }
            }
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($element, $document->getElementById('m'));
        }
    }

    #[DataProvider('loopCases')]
    public function testFiniteLoopsFollowTheNativeSequencesAndStopRequestingFrames(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($case['advance'] / 16), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $element = $session->getDocument()->getElementById('m');
        $this->assertCount($case['loop'], $case['sequence']);
        $this->assertNotEmpty($case['sequence']);
        $vertical = \in_array($case['direction'], ['up', 'down'], true);
        $session->render();
        $this->assertTrue($session->isAnimating());
        foreach ($case['sequence'] as $index => $sequence) {
            preg_match('/translate([XY])\\(([-0-9.]+)px\\)/', $sequence['frames'][0]['transform'], $start);
            preg_match('/translate([XY])\\(([-0-9.]+)px\\)/', $sequence['frames'][1]['transform'], $end);
            $vertical = 'Y' === $start[1];
            $duration = $sequence['timing']['duration'] / 1000;
            $session->advance($duration / 2);
            $half = $session->render()->getBounds($element->firstChild)[0];
            $this->assertEqualsWithDelta(((float) $start[2] + (float) $end[2]) / 2, $vertical ? $half->y : $half->x, .02);
            $this->assertTrue($session->isAnimating());
            $session->advance($duration / 2);
            $edge = $session->render()->getBounds($element->firstChild)[0];
            $this->assertEqualsWithDelta((float) $end[2], $vertical ? $edge->y : $edge->x, .02);
            $this->assertSame($index + 1 < $case['loop'], $session->isAnimating());
        }
        $session->advance(1);
        $final = $session->render()->getBounds($element->firstChild)[0];
        $this->assertEqualsWithDelta($vertical ? $case['final'][1] - $case['origin'][1] : $case['final'][0], $vertical ? $final->y : $final->x, .02);
        $this->assertFalse($session->isAnimating());
    }

    public static function loopCases(): iterable
    {
        foreach (['MarqueeLoopCases.json', 'MarqueeVerticalLoopCases.json'] as $file) {
            $reference = json_decode(file_get_contents(__DIR__.'/'.$file), true, 512, \JSON_THROW_ON_ERROR);
            foreach ($reference['cases'] as $case) {
                yield $file.' '.implode('x', $case['viewport']).' '.$case['behavior'].' '.$case['direction'].' '.$case['loop'] => [$case];
            }
        }
    }

    #[DataProvider('zeroCases')]
    public function testZeroMotionMatchesTheStaticNativeContent(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($case['advance'] / 16), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $element = $session->getDocument()->getElementById('m');
        foreach ([0.0, .085, 10.0] as $advance) {
            $session->advance($advance);
            $result = $session->render();
            $this->assertFalse($session->isAnimating());
            foreach ($result->getBounds($element->firstChild) as $rect) {
                $this->assertEqualsWithDelta($case['rect'][0], $rect->x, .02);
                $this->assertEqualsWithDelta($case['rect'][2], $rect->width, .02);
            }
        }
    }

    public static function zeroCases(): iterable
    {
        foreach (['MarqueeZeroCases.json', 'MarqueeZeroDelayCases.json'] as $file) {
            $reference = json_decode(file_get_contents(__DIR__.'/'.$file), true, 512, \JSON_THROW_ON_ERROR);
            foreach ($reference['cases'] as $case) {
                yield $file.' '.implode('x', $case['viewport']).' '.$case['behavior'].' '.$case['direction'] => [$case];
            }
        }
    }

    #[DataProvider('dimensionCases')]
    public function testNativeDefaultsAndDimensionAttributesRemainPhysicalCssLengths(array $case)
    {
        [$width, $height, $dpr] = $case['viewport'];
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext($width, $height, new MonospaceTextMeasurer($case['advance'] / 16), null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr]));
        $element = $session->getDocument()->getElementById('m');
        $result = $session->render();
        $bounds = $result->getBounds($element)[0];
        foreach ([$bounds->x, $bounds->y, $bounds->width, $bounds->height] as $index => $value) {
            $this->assertEqualsWithDelta($case['rect'][$index], $value, .02);
        }
        $this->assertSame($case['display'], $result->getComputedStyle($element)['display']);
        $this->assertSame($case['whiteSpace'], $result->getComputedStyle($element)['white-space']);
        $this->assertFalse($session->isAnimating());
    }

    public static function dimensionCases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/MarqueeDimensionCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $case) {
            yield implode('x', $case['viewport']).' '.$case['direction'].' '.$case['dimensions'] => [$case];
        }
    }

    public static function cases(): iterable
    {
        foreach (['MarqueeCases.json', 'MarqueeAttributeCases.json', 'MarqueeVerticalCases.json', 'MarqueeBlockCases.json'] as $file) {
            $reference = json_decode(file_get_contents(__DIR__.'/'.$file), true, 512, \JSON_THROW_ON_ERROR);
            foreach ($reference['cases'] as $case) {
                $attributes = isset($case['field']) ? $case['field'].' '.json_encode($case['value']) : '';
                yield $file.' '.implode('x', $case['viewport']).' '.$case['behavior'].' '.$case['direction'].' '.(str_contains($case['html'], ' truespeed') ? 'true speed' : 'normal speed').' '.$attributes => [$case];
            }
        }
    }
}
