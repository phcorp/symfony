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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class TableGroupOrderDocumentTest extends TestCase
{
    private ?Tui $tui = null;

    protected function tearDown(): void
    {
        $this->tui?->stop();
    }

    public function testCaptionsAndSourceElementsSurviveReordering()
    {
        $view = $this->render('<table><caption id="before">before</caption><tfoot id="footer"><tr><td>footer</td></tr></tfoot><tbody id="row"><tr><td>23</td></tr></tbody><thead id="header"><tr><td>header</td></tr></thead><caption id="after" style="caption-side: bottom">after</caption></table>');
        $rows = [];
        foreach (['before', 'footer', 'row', 'header', 'after'] as $id) {
            $rows[$id] = $view->getSession()->render()->getBounds($view->getById($id))[0]->y / 16;
        }
        asort($rows);
        $this->assertSame(['before', 'header', 'row', 'footer', 'after'], array_keys($rows));
        $this->assertSame(['before', 'header', '23', 'footer', 'after'], $this->screen(), 'Each element draws its own content where it moved.');
    }

    public function testFirstHeaderAndFooterDetermineRenderedOrder()
    {
        $this->render('<table><caption>CAPTION</caption><tfoot><tr><td>FOOTONE</td></tr></tfoot><thead><tr><td>HEADONE</td></tr></thead><tbody><tr><td>BODY</td></tr></tbody><thead><tr><td>HEADTWO</td></tr></thead><tfoot><tr><td>FOOTTWO</td></tr></tfoot></table>');
        $this->assertSame(['CAPTION', 'HEADONE', 'BODY', 'HEADTWO', 'FOOTTWO', 'FOOTONE'], $this->screen());
    }

    private function screen(): array
    {
        $buffer = new ScreenBuffer(40, 20);
        $buffer->write($this->tui->getTerminal()->getOutput());

        return array_values(array_filter(\array_map(trim(...), explode("\n", $buffer->getScreen())), static fn (string $line): bool => '' !== $line));
    }

    private function render(string $html): HtmlView
    {
        $this->tui = new Tui(null, new VirtualTerminal(40, 20));
        $view = (new HtmlBuilder())->build($html)->mount($this->tui);
        $this->tui->start();
        $this->tui->processRender();

        return $view;
    }
}
