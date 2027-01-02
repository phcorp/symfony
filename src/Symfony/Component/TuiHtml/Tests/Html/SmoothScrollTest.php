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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\ProfilesTrait;

final class SmoothScrollTest extends TestCase
{
    use ProfilesTrait;

    private float $now = 100.0;
    private ?Tui $tui = null;
    private VirtualTerminal $terminal;
    private ScreenBuffer $buffer;

    protected function tearDown(): void
    {
        $this->tui?->stop();
    }

    #[DataProvider('profiles')]
    public function testTheContentGlides(Density $density, int $scale)
    {
        $view = $this->mount($density, $scale);
        $box = $view->getById('box');
        $session = $view->getSession();
        $this->assertTrue($session->navigate('#end'));
        $this->tui->processRender();
        $this->assertTrue($session->isAnimating());
        $this->assertNotNull($this->tick($view));
        $this->assertSame(0, $this->shown());
        $this->advance($view, .075);
        $this->assertSame(15, $this->shown(), 'Halfway in time, eased: three quarters of the way.');
        $this->advance($view, .1);
        $this->assertSame(20, $this->shown());
        $this->assertSame(20.0, $session->getScroll($box)[1] / (16 * $scale));
        $this->assertFalse($session->isAnimating());
        $this->assertNull($this->tick($view));
    }

    #[DataProvider('profiles')]
    public function testTheContentGlidesSideways(Density $density, int $scale)
    {
        $view = $this->mount($density, $scale, false, '<div id="box" style="overflow-x: auto; width: 10ch; scroll-behavior: smooth"><pre>'.implode('', range('a', 'z')).'abcd</pre></div>');
        $box = $view->getById('box');
        $session = $view->getSession();
        $first = function (): string {
            $this->buffer->write($this->terminal->consumeOutput());

            return explode("\n", $this->buffer->getScreen())[0][0];
        };
        $session->scroll($box, 20 * 8 * $scale, 0);
        $this->tui->processRender();
        $this->assertTrue($session->isAnimating());
        $this->assertNotNull($this->tick($view));
        $this->assertSame('a', $first(), 'The columns shown still start at the left.');
        $this->advance($view, .075);
        $this->assertSame('p', $first(), 'Halfway in time, eased: three quarters of the way, column 15.');
        $this->advance($view, .1);
        $this->assertSame('u', $first());
        $this->assertSame(20.0, $session->getScroll($box)[0] / (8 * $scale));
        $this->assertFalse($session->isAnimating());
        $this->assertNull($this->tick($view));
    }

    #[DataProvider('profiles')]
    public function testReducedMotionScrollsAtOnce(Density $density, int $scale)
    {
        $view = $this->mount($density, $scale, true);
        $this->assertTrue($view->getSession()->navigate('#end'));
        $this->tui->processRender();
        $this->assertSame(20, $this->shown());
        $this->assertFalse($view->getSession()->isAnimating());
        $this->assertNull($this->tick($view));
    }

    private function mount(Density $density, int $scale, bool $reducedMotion = false, ?string $html = null): HtmlView
    {
        $this->terminal = new VirtualTerminal(40, 10);
        $this->buffer = new ScreenBuffer(40, 10);
        $this->tui = new Tui(null, $this->terminal);
        $lines = implode('', \array_map(static fn (int $i) => "<p>line {$i}</p>", range(1, 20)));
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html ?? '<style>#box { overflow: auto; max-height: 4; scroll-behavior: smooth } p, h2 { margin: 0 }</style><div id="box">'.$lines.'<h2 id="end">The end</h2>'.$lines.'</div>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale))->withReducedMotion($reducedMotion));
        new \ReflectionProperty($view->getRoot(), 'clock')->setValue($view->getRoot(), fn (): float => $this->now);
        $view->mount($this->tui);
        $this->tui->start();
        $this->tui->processRender();

        return $view;
    }

    private function advance(HtmlView $view, float $seconds): void
    {
        $this->now += $seconds;
        new \ReflectionMethod($view->getRoot(), 'onScheduledTick')->invoke($view->getRoot());
        $this->tui->processRender();
    }

    private function tick(HtmlView $view): ?string
    {
        return new \ReflectionProperty($view->getRoot(), 'scheduledTickId')->getValue($view->getRoot());
    }

    private function shown(): int
    {
        $this->buffer->write($this->terminal->consumeOutput());
        $first = trim(explode("\n", $this->buffer->getScreen())[0], ' │┃');

        return 'The end' === $first ? 20 : (int) substr($first, 5) - 1;
    }
}
