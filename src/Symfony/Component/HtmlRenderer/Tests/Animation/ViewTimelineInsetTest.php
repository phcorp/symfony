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
use Symfony\Component\HtmlRenderer\Animation\ScrollTimeline;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ViewTimelineInsetTest extends TestCase
{
    #[DataProvider('provideBrowserMatrix')]
    public function testAsymmetricInsetsUseTheCorrectPhysicalRangeEndpoints(string $axis, int $length, string $insets, string $range, array $samples, bool $percent)
    {
        $horizontal = 'x' === $axis;
        $html =
            '<!doctype html><style>html,body{margin:0}@keyframes fade{from{opacity:0}to{opacity:1}}#port{width:'
            .($horizontal ? '96px;height:20px;display:flex' : '200px;height:96px')
            .';overflow:auto}#port>*{flex-shrink:0}#lead{'
            .($horizontal ? 'width' : 'height')
            .':128px}#tail{'
            .($horizontal ? 'width' : 'height')
            .':400px}#subject{'
            .($horizontal ? 'width:'.$length.'px;height:16px' : 'height:'.$length.'px')
            .';view-timeline:--item '
            .$axis
            .';view-timeline-inset:'
            .$insets
            .';animation:fade linear both;animation-timeline:--item;animation-range:'
            .$range
            .' 0% '
            .$range
            .' 100%}</style><div id=port><div id=lead></div><div id=subject>X</div><div id=tail></div></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(300, 300, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $port = $document->getElementById('port');
        $subject = $document->getElementById('subject');
        $maximum = null;
        foreach ($samples as [$offset, $expected]) {
            $session->scroll($port, 'x' === $axis ? $offset : 0, 'y' === $axis ? $offset : 0);
            $result = $session->render();
            // Chromium quantizes percentage-derived inset geometry to 1/64 CSS px;
            // the smallest tested range is 16px. Core retains continuous geometry.
            $this->assertEqualsWithDelta($expected, (float) $result->getComputedStyle($subject)['opacity'], $percent ? 1 / 1024 : .000001);
            $scroll = $result->getScrollGeometry($port);
            $extent = [$scroll->maxX, $scroll->maxY];
            if (null !== $maximum) {
                $this->assertSame($maximum, $extent);
            }
            $maximum = $extent;
        }
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
    }

    public function testContinuousPercentageInsetMathKeepsItsFractionalPrecision()
    {
        $this->assertEqualsWithDelta(44 / 78.4, ScrollTimeline::view(100, 96, 128, 16, [9.6, 24], [['cover', 0], ['cover', 100]])[0], .00000000000001);
    }

    public static function provideBrowserMatrix(): iterable
    {
        yield 'y-16-0-16-cover' => ['y', 16, '0px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.541667], [128, 0.833333], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-0-16-entry' => ['y', 16, '0px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-0-16-exit' => ['y', 16, '0px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-0-16-contain' => ['y', 16, '0px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.5625], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-16-0-cover' => ['y', 16, '16px 0px', 'cover', [[0, 0.0], [48, 0.166667], [100, 0.708333], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.166667]], false];
        yield 'y-16-16-0-entry' => ['y', 16, '16px 0px', 'entry', [[0, 0.0], [48, 1.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 1.0]], false];
        yield 'y-16-16-0-exit' => ['y', 16, '16px 0px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-16-0-contain' => ['y', 16, '16px 0px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.8125], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-8-16-cover' => ['y', 16, '8px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.590909], [128, 0.909091], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-8-16-entry' => ['y', 16, '8px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-8-16-exit' => ['y', 16, '8px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.5], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-8-16-contain' => ['y', 16, '8px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.642857], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-10%-25%-cover' => ['y', 16, '10% 25%', 'cover', [[0, 0.0], [48, 0.0], [100, 0.56118], [128, 0.918294], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'y-16-10%-25%-entry' => ['y', 16, '10% 25%', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'y-16-10%-25%-exit' => ['y', 16, '10% 25%', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.599609], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'y-16-10%-25%-contain' => ['y', 16, '10% 25%', 'contain', [[0, 0.0], [48, 0.0], [100, 0.603367], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'y-144-0-16-cover' => ['y', 144, '0px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.232143], [128, 0.357143], [160, 0.5], [224, 0.785714], [48, 0.0]], false];
        yield 'y-144-0-16-entry' => ['y', 144, '0px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 0.65], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-0-16-exit' => ['y', 144, '0px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.4], [48, 0.0]], false];
        yield 'y-144-0-16-contain' => ['y', 144, '0px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.5], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-16-0-cover' => ['y', 144, '16px 0px', 'cover', [[0, 0.0], [48, 0.0714286], [100, 0.303571], [128, 0.428571], [160, 0.571429], [224, 0.857143], [48, 0.0714286]], false];
        yield 'y-144-16-0-entry' => ['y', 144, '16px 0px', 'entry', [[0, 0.0], [48, 0.2], [100, 0.85], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.2]], false];
        yield 'y-144-16-0-exit' => ['y', 144, '16px 0px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.6], [48, 0.0]], false];
        yield 'y-144-16-0-contain' => ['y', 144, '16px 0px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.25], [160, 0.75], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-8-16-cover' => ['y', 144, '8px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.240741], [128, 0.37037], [160, 0.518519], [224, 0.814815], [48, 0.0]], false];
        yield 'y-144-8-16-entry' => ['y', 144, '8px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 0.722222], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-8-16-exit' => ['y', 144, '8px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.444444], [48, 0.0]], false];
        yield 'y-144-8-16-contain' => ['y', 144, '8px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.111111], [160, 0.555556], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-10%-25%-cover' => ['y', 144, '10% 25%', 'cover', [[0, 0.0], [48, 0.0], [100, 0.213172], [128, 0.348827], [160, 0.503861], [224, 0.813929], [48, 0.0]], true];
        yield 'y-144-10%-25%-entry' => ['y', 144, '10% 25%', 'entry', [[0, 0.0], [48, 0.0], [100, 0.705058], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'y-144-10%-25%-exit' => ['y', 144, '10% 25%', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.384577], [48, 0.0]], true];
        yield 'y-144-10%-25%-contain' => ['y', 144, '10% 25%', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.117579], [160, 0.509766], [224, 1.0], [48, 0.0]], true];
        yield 'x-16-0-16-cover' => ['x', 16, '0px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.541667], [128, 0.833333], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-0-16-entry' => ['x', 16, '0px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-0-16-exit' => ['x', 16, '0px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-0-16-contain' => ['x', 16, '0px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.5625], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-16-0-cover' => ['x', 16, '16px 0px', 'cover', [[0, 0.0], [48, 0.166667], [100, 0.708333], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.166667]], false];
        yield 'x-16-16-0-entry' => ['x', 16, '16px 0px', 'entry', [[0, 0.0], [48, 1.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 1.0]], false];
        yield 'x-16-16-0-exit' => ['x', 16, '16px 0px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-16-0-contain' => ['x', 16, '16px 0px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.8125], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-8-16-cover' => ['x', 16, '8px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.590909], [128, 0.909091], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-8-16-entry' => ['x', 16, '8px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-8-16-exit' => ['x', 16, '8px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.5], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-8-16-contain' => ['x', 16, '8px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.642857], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-10%-25%-cover' => ['x', 16, '10% 25%', 'cover', [[0, 0.0], [48, 0.0], [100, 0.56118], [128, 0.918294], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'x-16-10%-25%-entry' => ['x', 16, '10% 25%', 'entry', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'x-16-10%-25%-exit' => ['x', 16, '10% 25%', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.599609], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'x-16-10%-25%-contain' => ['x', 16, '10% 25%', 'contain', [[0, 0.0], [48, 0.0], [100, 0.603367], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'x-144-0-16-cover' => ['x', 144, '0px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.232143], [128, 0.357143], [160, 0.5], [224, 0.785714], [48, 0.0]], false];
        yield 'x-144-0-16-entry' => ['x', 144, '0px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 0.65], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-0-16-exit' => ['x', 144, '0px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.4], [48, 0.0]], false];
        yield 'x-144-0-16-contain' => ['x', 144, '0px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.5], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-16-0-cover' => ['x', 144, '16px 0px', 'cover', [[0, 0.0], [48, 0.0714286], [100, 0.303571], [128, 0.428571], [160, 0.571429], [224, 0.857143], [48, 0.0714286]], false];
        yield 'x-144-16-0-entry' => ['x', 144, '16px 0px', 'entry', [[0, 0.0], [48, 0.2], [100, 0.85], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.2]], false];
        yield 'x-144-16-0-exit' => ['x', 144, '16px 0px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.6], [48, 0.0]], false];
        yield 'x-144-16-0-contain' => ['x', 144, '16px 0px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.25], [160, 0.75], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-8-16-cover' => ['x', 144, '8px 16px', 'cover', [[0, 0.0], [48, 0.0], [100, 0.240741], [128, 0.37037], [160, 0.518519], [224, 0.814815], [48, 0.0]], false];
        yield 'x-144-8-16-entry' => ['x', 144, '8px 16px', 'entry', [[0, 0.0], [48, 0.0], [100, 0.722222], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-8-16-exit' => ['x', 144, '8px 16px', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.444444], [48, 0.0]], false];
        yield 'x-144-8-16-contain' => ['x', 144, '8px 16px', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.111111], [160, 0.555556], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-10%-25%-cover' => ['x', 144, '10% 25%', 'cover', [[0, 0.0], [48, 0.0], [100, 0.213172], [128, 0.348827], [160, 0.503861], [224, 0.813929], [48, 0.0]], true];
        yield 'x-144-10%-25%-entry' => ['x', 144, '10% 25%', 'entry', [[0, 0.0], [48, 0.0], [100, 0.705058], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], true];
        yield 'x-144-10%-25%-exit' => ['x', 144, '10% 25%', 'exit', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.0], [224, 0.384577], [48, 0.0]], true];
        yield 'x-144-10%-25%-contain' => ['x', 144, '10% 25%', 'contain', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.117579], [160, 0.509766], [224, 1.0], [48, 0.0]], true];
        yield 'x-16-0-16-entry-crossing' => ['x', 16, '0px 16px', 'entry-crossing', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-16-0-16-exit-crossing' => ['x', 16, '0px 16px', 'exit-crossing', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-0-16-entry-crossing' => ['x', 144, '0px 16px', 'entry-crossing', [[0, 0.0], [48, 0.0], [100, 0.361111], [128, 0.555556], [160, 0.777778], [224, 1.0], [48, 0.0]], false];
        yield 'x-144-0-16-exit-crossing' => ['x', 144, '0px 16px', 'exit-crossing', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.222222], [224, 0.666667], [48, 0.0]], false];
        yield 'y-16-0-16-entry-crossing' => ['y', 16, '0px 16px', 'entry-crossing', [[0, 0.0], [48, 0.0], [100, 1.0], [128, 1.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-16-0-16-exit-crossing' => ['y', 16, '0px 16px', 'exit-crossing', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 1.0], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-0-16-entry-crossing' => ['y', 144, '0px 16px', 'entry-crossing', [[0, 0.0], [48, 0.0], [100, 0.361111], [128, 0.555556], [160, 0.777778], [224, 1.0], [48, 0.0]], false];
        yield 'y-144-0-16-exit-crossing' => ['y', 144, '0px 16px', 'exit-crossing', [[0, 0.0], [48, 0.0], [100, 0.0], [128, 0.0], [160, 0.222222], [224, 0.666667], [48, 0.0]], false];
    }
}
