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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedMarqueeTest extends TestCase
{
    #[DataProvider('sequences')]
    public function testMotionUsesTheExistingNativeWriterAndRetainsCellSequences(Density $density, string $direction, string $behavior, int $amount, array $expected)
    {
        $terminal = new VirtualTerminal(6, 3);
        $tui = new Tui(null, $terminal);
        $html = '<style>html,body{margin:0;padding:0}marquee{width:6ch;height:16px;font:16px/16px monospace}</style><marquee direction="'.$direction.'" behavior="'.$behavior.'" scrollamount="'.$amount.'" scrolldelay="85">Hi</marquee>';
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(6, 3)->withDensity($density));
        $view->mount($tui);
        $screen = new ScreenBuffer(6, 3);
        $source = $view->getDocument()->saveHtml();
        $frames = [];
        $tui->start();
        try {
            foreach ($expected as $index => $_) {
                if ($index) {
                    $view->getSession()->advance(.085);
                }
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $frames[] = implode('', array_column($screen->getCells()[0], 'char'));
            }
            self::assertSame($expected, $frames);
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testReducedMotionUsesTheExistingNativeTickerPolicy(Density $density)
    {
        $terminal = new VirtualTerminal(6, 3);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>marquee{width:6ch;height:16px}</style><marquee>Hi</marquee>');
        $widget = $view->getRoot();
        $widget->setMediaContext(new MediaContext(6, 3, ColorScheme::Dark, $density, false, false, true));
        $tick = new \ReflectionProperty($widget, 'scheduledTickId');
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            self::assertTrue($view->getSession()->isAnimating());
            self::assertNull($tick->getValue($widget));
            $widget->setMediaContext(new MediaContext(6, 3)->withDensity($density));
            $tui->requestRender();
            $tui->processRender();
            self::assertNotNull($tick->getValue($widget));
            $widget->setMediaContext(new MediaContext(6, 3, ColorScheme::Dark, $density, false, false, true));
            $tui->processRender();
            self::assertNull($tick->getValue($widget));
            $view->unmount();
            self::assertNull($tick->getValue($widget));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testFiniteScrollEndsOutsideTheViewportAndClearsItsNativeTicker(Density $density)
    {
        $terminal = new VirtualTerminal(6, 3);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>html,body{margin:0;padding:0}marquee{width:6ch;height:16px;font:16px/16px monospace}</style><marquee scrollamount="8" loop="1">Hi</marquee>');
        $widget = $view->getRoot();
        $widget->setMediaContext(new MediaContext(6, 3)->withDensity($density));
        $tick = new \ReflectionProperty($widget, 'scheduledTickId');
        $view->mount($tui);
        $screen = new ScreenBuffer(6, 3);
        $tui->start();
        try {
            $tui->processRender();
            self::assertNotNull($tick->getValue($widget));
            for ($index = 0; $index < 8; ++$index) {
                $view->getSession()->advance(.085);
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
            }
            self::assertSame('      ', implode('', array_column($screen->getCells()[0], 'char')));
            self::assertFalse($view->getSession()->isAnimating());
            self::assertNull($tick->getValue($widget));
            $view->getSession()->advance(.255);
            $tui->requestRender();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame('      ', implode('', array_column($screen->getCells()[0], 'char')));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testTheOriginalMarqueeDocumentKeepsItsAttributesAndMovesThroughCoreBoxes(Density $density)
    {
        $html = '<marquee id="m" behavior="alternate" direction="right" scrollamount="16" scrolldelay="10">News</marquee><marquee id="block"><p>Block</p></marquee>';
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(6, 5)->withDensity($density));
        $terminal = new VirtualTerminal(6, 5);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $screen = new ScreenBuffer(6, 5);
        $tui->start();
        try {
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame('News  ', implode('', array_column($screen->getCells()[0], 'char')));
            $element = $view->getById('m');
            $source = $view->getDocument()->saveHtml();
            $view->getSession()->advance(.085);
            $tui->requestRender();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame('  News', implode('', array_column($screen->getCells()[0], 'char')));
            self::assertSame($element, $view->getById('m'));
            self::assertSame($source, $view->getDocument()->saveHtml());
            $paragraph = $view->getById('block')->firstElementChild;
            self::assertSame('p', $paragraph->localName);
            self::assertSame('block', $view->getSession()->render()->getComputedStyle($paragraph)['display']);
            self::assertGreaterThan(0.0, $view->getSession()->render()->getBounds($paragraph)[0]->height);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('verticalSequences')]
    public function testVerticalMotionUsesPhysicalRowsAndTheExistingClip(Density $density, string $direction, string $behavior, array $expected)
    {
        $terminal = new VirtualTerminal(6, 3);
        $tui = new Tui(null, $terminal);
        $html = '<style>html,body{margin:0;padding:0}marquee{width:6ch;height:32px;font:16px/16px monospace}</style><marquee direction="'.$direction.'" behavior="'.$behavior.'" scrollamount="16" scrolldelay="85">Hi</marquee>';
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(6, 3)->withDensity($density));
        $view->mount($tui);
        $screen = new ScreenBuffer(6, 3);
        $frames = [];
        $tui->start();
        try {
            foreach ($expected as $index => $_) {
                if ($index) {
                    $view->getSession()->advance(.085);
                }
                $tui->requestRender();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                $frames[] = array_map(static fn (array $row): string => str_pad(implode('', array_column($row, 'char')), 6), $screen->getCells());
            }
            self::assertSame($expected, $frames);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function verticalSequences(): iterable
    {
        $empty = ['      ', '      ', '      '];
        $top = ['Hi    ', '      ', '      '];
        $bottom = ['      ', 'Hi    ', '      '];
        $cases = [
            ['up', 'scroll', [$empty, $bottom, $top, $empty]],
            ['down', 'scroll', [$empty, $top, $bottom, $empty]],
            ['up', 'slide', [$empty, $bottom, $top, $top]],
            ['down', 'slide', [$empty, $top, $bottom, $bottom]],
            ['up', 'alternate', [$bottom, $top, $bottom, $top]],
            ['down', 'alternate', [$top, $bottom, $top, $bottom]],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $index => $case) {
                yield $density->value.' '.$index => [$density, ...$case];
            }
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    public static function sequences(): iterable
    {
        $cases = [
            ['left', 'scroll', 8, ['      ', '     H', '    Hi', '   Hi ', '  Hi  ', ' Hi   ', 'Hi    ', 'i     ', '      ', '     H']],
            ['right', 'scroll', 8, ['      ', 'i     ', 'Hi    ', ' Hi   ']],
            ['left', 'scroll', 16, ['      ', '    Hi', '  Hi  ', 'Hi    ']],
            ['left', 'slide', 8, ['      ', '     H', '    Hi', '   Hi ', '  Hi  ', ' Hi   ', 'Hi    ', 'Hi    ', 'Hi    ']],
            ['left', 'alternate', 8, ['    Hi', '   Hi ', '  Hi  ', ' Hi   ', 'Hi    ', ' Hi   ', '  Hi  ']],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $index => $case) {
                yield $density->value.' '.$index => [$density, ...$case];
            }
        }
    }
}
