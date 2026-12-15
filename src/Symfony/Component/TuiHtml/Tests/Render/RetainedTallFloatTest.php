<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;
use Symfony\Component\TuiHtml\Tests\Fixtures\LayoutWork;

final class RetainedTallFloatTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testTextWaitsBelowAllSixHundredFloatRows(Density $density)
    {
        $html = '<div style="float: left; width: 20ch; height: 600">x</div><p>after the float</p>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $paragraph = $view->querySelector('p');
        $this->assertNotNull($paragraph);
        $source = $view->getDocument()->saveHtml();
        // A viewport that holds the whole page, so that nothing is outside it
        $terminal = new VirtualTerminal(20, 601);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertSame(1, LayoutWork::of($view)->floatSteps, 'One step down past the float, not one per row beside it.');
            $result = $view->getSession()->render();
            $bounds = $result->getBounds($paragraph);
            $this->assertCount(1, $bounds);
            $this->assertSame([0, 601], [(int) ($bounds[0]->y / 16), (int) ($bounds[0]->height / 16)]);
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame(['x', 'after the float'], array_column($text, 'text'));
            $this->assertSame([0.0, 9600.0], array_column($text, 'y'));
            $this->assertSame([8.0, 120.0], array_column($text, 'width'));
            $this->assertSame([16.0, 16.0], array_column($text, 'height'));
            $screen = new ScreenBuffer(20, 601);
            $screen->write($terminal->consumeOutput());
            $this->assertSame('x'.str_repeat(' ', 19), implode('', array_column($screen->getCells()[0], 'char')));
            foreach (\array_slice($screen->getCells(), 1, 599) as $row) {
                $this->assertSame(str_repeat(' ', 20), implode('', array_column($row, 'char')));
            }
            $this->assertSame(str_pad('after the float', 20), implode('', array_column($screen->getCells()[600], 'char')));
            $this->assertSame($paragraph, $view->querySelector('p'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
