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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;

final class RetainedLinkHoverTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testTheLinkOfATextUnderThePointerMatchesHover(Density $density)
    {
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>a:hover { color: red }</style><p id="p">Read <a href="https://example.com">the docs</a> or <a href="/blog">the blog</a>.</p>');
        $view->getRoot()->setMediaContext((new MediaContext())->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(40, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $links = $view->querySelectorAll('a');
            $paragraph = $view->getById('p');
            foreach ([[6, $links[0]], [18, $links[1]], [1, $paragraph]] as [$column, $target]) {
                $this->assertSame($target, $view->getRoot()->handlePointerAt(0, $column));
                $tui->processRender();
                $this->assertSame($target, $view->getElementAt(0, $column));
                $this->assertSame(['pointer', 'default'], [$view->getCursorAt(0, 6), $view->getCursorAt(0, 1)]);
                $result = $view->getSession()->render();
                foreach ($links as $link) {
                    $this->assertSame($link === $target ? 'red' : '#e5e5e5', $result->getComputedStyle($link)['color']);
                }
                $cells = TerminalCellSnapshot::normalize($terminal->getOutput(), 40, 6, [229, 229, 229], [0, 0, 0]);
                foreach ([6, 18] as $index => $linkColumn) {
                    $this->assertSame($links[$index] === $target ? [255, 0, 0] : [229, 229, 229], $cells[0][$linkColumn][1]);
                }
            }
            $this->assertSame('https://example.com', $view->getHrefAt(0, 6));
            $this->assertNull($view->getHrefAt(0, 18));
            $this->assertSame('/blog', $links[1]->getAttribute('href'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
