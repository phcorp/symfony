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

final class RetainedLinkHoverTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheLinkOfATextUnderThePointerMatchesHover(Density $density)
    {
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>a:hover { color: red }</style><p id="p">Read <a href="https://example.com">the docs</a> or <a href="/blog">the blog</a>.</p>');
        $view->getRoot()->setMediaContext((new MediaContext(40, 6))->withDensity($density));
        $tui = new Tui(null, $terminal = new VirtualTerminal(40, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $links = $view->querySelectorAll('a');
            $paragraph = $view->getById('p');
            foreach ([[6, $links[0]], [18, $links[1]], [1, $paragraph]] as [$column, $target]) {
                self::assertSame($target, $view->getRoot()->handlePointer(0, $column));
                $tui->processRender();
                self::assertSame($target, $view->elementAt(0, $column));
                self::assertSame(['pointer', 'default'], [$view->cursorAt(0, 6), $view->cursorAt(0, 1)]);
                $result = $view->getSession()->render();
                foreach ($links as $link) {
                    self::assertSame($link === $target ? 'red' : '#e5e5e5', $result->getComputedStyle($link)['color']);
                }
                $cells = TerminalCellSnapshot::normalize($terminal->getOutput(), 40, 6, [229, 229, 229], [0, 0, 0]);
                foreach ([6, 18] as $index => $linkColumn) {
                    self::assertSame($links[$index] === $target ? [255, 0, 0] : [229, 229, 229], $cells[0][$linkColumn][1]);
                }
            }
            self::assertSame('https://example.com', $view->hrefAt(0, 6));
            self::assertNull($view->hrefAt(0, 18));
            self::assertSame('/blog', $links[1]->getAttribute('href'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
