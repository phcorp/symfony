<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPositionedLengthOverflowTest extends TestCase
{
    #[DataProvider('provideHeights')]
    public function testPositionedHeightNeedsExplicitClippingToHideItsOverflow(string $height, array $legacy, float $usedHeight, array $clippedLines, Density $density, bool $clip)
    {
        $html = '<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; width: 10ch; '.$height.'"><p>one two three four five six</p></div></div>';
        if ($clip) {
            $html = str_replace($height.'"', $height.'; overflow: hidden"', $html);
        }
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $box = $view->querySelector('body > div > div');
        $paragraph = $view->querySelector('p');
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(20, 10);
            $screen->write($terminal->consumeOutput());
            $expected = $clip ? $clippedLines : ['one two', 'three four', 'five six'];
            $lines = \array_slice(\array_map(rtrim(...), explode("\n", $screen->getScreen())), 0, 3);
            $this->assertSame($expected, $lines);
            if (1 === \count($legacy)) {
                $this->assertSame($clip ? $legacy : ['one two', 'three four', 'five six'], $lines);
            } elseif (!$clip) {
                $this->assertSame($legacy, $lines);
            }
            $result = $view->getSession()->render();
            $this->assertSame($usedHeight, $result->getBounds($box)[0]->height);
            if ($clip) {
                $this->assertNotSame($paragraph, $result->getElementAt(4, 40));
            } else {
                $this->assertSame($paragraph, $result->getElementAt(4, 40));
            }
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideHeights(): iterable
    {
        $cases = [
            ['height: 50%', ['one two', 'three four', 'five six'], 32.0, ['one two', 'three four']],
            ['height: calc(50% - 1px)', ['one two', 'three four', 'five six'], 32.0, ['one two', 'three four']],
            ['height: 1em', ['one two'], 16.0, ['one two']],
            ['height: auto; max-height: 1em', ['one two'], 16.0, ['one two']],
            ['height: 1lh', ['one two', 'three four', 'five six'], 16.0, ['one two']],
            ['height: fit-content; max-height: 1em', ['one two'], 16.0, ['one two']],
        ];
        foreach ($cases as $case) {
            foreach (Density::cases() as $density) {
                foreach ([false, true] as $clip) {
                    yield $case[0].' '.$density->value.($clip ? ' clipped' : ' visible') => [...$case, $density, $clip];
                }
            }
        }
    }
}
