<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedSmoothScrollScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalContracts')]
    public function testOriginalRequestedAndShownOffsetsRemainDistinct(Density $density, string $case, float $time, string $claim, mixed $expected)
    {
        $lines = implode('', \array_map(static fn (int $i) => "<p>line {$i}</p>", range(1, 20)));
        $html = 'horizontal' === $case
            ? '<div id="box" style="overflow-x: auto; width: 10ch; scroll-behavior: smooth"><pre>'.implode('', range('a', 'z')).'abcd</pre></div>'
            : '<style>#box { overflow: auto; max-height: 4; scroll-behavior: smooth } p, h2 { margin: 0 }</style><div id="box">'.$lines.'<h2 id="end">The end</h2>'.$lines.'</div>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $session = $view->getSession();
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $box = $view->getById('box');
        $events = [];
        $session->on('scroll', static function ($event) use (&$events, $box): void { if ($event->target === $box) { $events[] = $event->data; } });
        $widget = $view->getRoot();
        $widget->setMediaContext((new MediaContext())->withDensity($density)->withReducedMotion('reduced' === $case));
        $context = new RenderContext(40, 10);
        $widget->render($context);
        if ('horizontal' === $case) {
            $session->scroll($box, 20 * 8, 0);
        } else {
            $this->assertTrue($session->navigate('#end'));
        }
        $this->assertSame([['x' => 'horizontal' === $case ? 160.0 : 0.0, 'y' => 'horizontal' === $case ? 0.0 : 320.0]], $events);
        $session->advance(0);
        $physical = $widget->render($context);
        foreach ([[.075, .075], [.175, .1]] as [$at, $elapsed]) {
            if ($time >= $at) {
                $session->advance($elapsed);
                $physical = $widget->render($context);
            }
        }
        $result = $session->render();
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($box, $view->getById('box'));
        $this->assertSame($source, $document->saveHtml());
        $horizontal = 'horizontal' === $case;
        $geometry = $result->getScrollGeometry($box);
        $this->assertNotNull($geometry);
        $this->assertSame([$geometry->offsetX, $geometry->offsetY], $session->getScroll($box));
        $this->assertCount(1, $events);
        $value = match ($claim) {
            'requested' => $events[0][$horizontal ? 'x' : 'y'] / ($horizontal ? 8 : 16),
            'used' => ($horizontal ? $geometry->offsetX : $geometry->offsetY) / ($horizontal ? 8 : 16),
            'active' => $session->isAnimating(),
            'physical' => self::shown($physical, $horizontal),
        };
        $this->assertSame($expected, $value, $case.' '.$claim.' at '.$time.' seconds');
    }

    public static function provideOriginalContracts(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['vertical', 'horizontal', 'reduced'] as $case) {
                foreach ('reduced' === $case ? [0.0] : [0.0, .075, .175] as $time) {
                    $shown = 'reduced' === $case || $time >= .15 ? 20 : (0.0 === $time ? 0 : 15);
                    foreach (['requested' => 20.0, 'used' => (float) $shown, 'active' => 'reduced' !== $case && $time < .15, 'physical' => 'horizontal' === $case ? ['a', 'p', 'u'][0 === $shown ? 0 : (15 === $shown ? 1 : 2)] : $shown] as $claim => $expected) {
                        yield $density->value.' '.$case.' '.$time.' '.$claim => [$density, $case, $time, $claim, $expected];
                    }
                }
            }
        }
    }

    private static function shown(array $lines, bool $horizontal): int|string
    {
        $buffer = new ScreenBuffer(40, 10);
        $buffer->write("\033[H".implode("\r\n", $lines));
        $first = explode("\n", $buffer->getScreen())[0];
        if ($horizontal) {
            return $first[0];
        }
        $first = trim($first, ' │┃');

        return 'The end' === $first ? 20 : (int) substr($first, 5) - 1;
    }
}
