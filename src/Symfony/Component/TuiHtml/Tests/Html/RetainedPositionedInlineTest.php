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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedPositionedInlineTest extends TestCase
{
    #[DataProvider('densities')]
    public function testAPositionedSpanKeepsItsParagraphAndPaintsAtTheCardEdge(Density $density)
    {
        $terminal = new VirtualTerminal(40, 8);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build('<style>.card { position: relative; height: 3; border: 1px solid } .badge { position: absolute; top: 0; right: 0 } </style>
            <div class="card"><p id="p">A title <span class="badge" id="badge">new</span> and more text</p></div>
            <p id="plain">Plain <span>inline</span> text</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 8)->withDensity($density));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $badge = $view->getById('badge');
            $paragraph = $view->getById('p');
            $plain = $view->getById('plain');
            $bounds = $view->getSession()->render()->getViewportBounds($badge);
            self::assertNotNull($bounds);
            self::assertSame([1.0, 36.0, 3.0], [$bounds->y / 16, $bounds->x / 8, $bounds->width / 8]);
            self::assertSame($paragraph, $badge->parentElement);
            $text = [];
            foreach ($paragraph->childNodes as $node) {
                if ($node instanceof \Dom\Text && '' !== trim($node->textContent)) {
                    $text[] = trim($node->textContent);
                }
            }
            self::assertSame('A title and more text', implode(' ', $text));
            self::assertSame('Plain inline text', $plain->textContent);
            $inline = $plain->querySelector('span');
            self::assertNotNull($inline);
            self::assertSame('inline', $inline->textContent);
            self::assertInstanceOf(DocumentWidget::class, $view->getRoot());
            $screen = new ScreenBuffer(40, 8);
            $screen->write($terminal->consumeOutput());
            $lines = explode("\n", $screen->getScreen());
            self::assertSame('new', mb_substr($lines[1], 36, 3));
            self::assertStringContainsString('Plain inline text', $screen->getScreen());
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
