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

final class RetainedButtonLabelRenderingTest extends TestCase
{
    #[DataProvider('provideScenes')]
    public function testAncestorHoverUpdatesTheSameNativeButtonWithoutChangingFocus(string $html, Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $button = $view->getById('b');
        $terminal = new VirtualTerminal(60, 10);
        $buffer = new ScreenBuffer(60, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $buffer->write($terminal->consumeOutput());
            $focus = $view->getSession()->getFocusedElement();
            foreach ([false, true, false] as $hover) {
                $bounds = $view->getSession()->render()->getBounds($button)[0];
                $row = $hover ? (int) floor($bounds->y / 16) : -1;
                $column = $hover ? (int) floor($bounds->x / 8) + 1 : -1;
                $view->getRoot()->handlePointerGesture('move', $row, $column);
                $tui->processRender();
                $buffer->write($terminal->consumeOutput());
                $this->assertSame($hover ? 'Text [ Edit it ]' : 'Text [ it ]', rtrim(explode("\n", $buffer->getScreen())[0]));
                $this->assertSame($focus, $view->getSession()->getFocusedElement());
                $this->assertSame($button, $view->getById('b'));
                $this->assertSame($source, $document->saveHtml());
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideScenes(): iterable
    {
        foreach ([
            'wrappers' => '<style>.label { display: none } .card:hover .label { display: inline }</style><div><div class="card" id="card"><div><p>Text <button id="b"><span class="label">Edit </span>it</button></p></div></div></div>',
            'direct ancestor' => '<style>.label { display: none } .card:hover .label { display: inline }</style><div class="card" id="card"><p>Text <button id="b"><span class="label">Edit </span>it</button></p></div>',
        ] as $name => $html) {
            foreach (Density::cases() as $density) {
                yield $name.' '.$density->value => [$html, $density];
            }
        }
    }
}
