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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedPositionedDialogsTest extends TestCase
{
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testModalDialogs(Density $density)
    {
        [$tui, $view, $screen] = $this->mount($density, '<button id="before" autofocus>Before</button><dialog id="dialog"><p>Sure?</p><button id="yes">Yes</button></dialog><p>page text under it</p>');
        $session = $view->getSession();
        $dialog = $view->getById('dialog');
        $before = $view->getById('before');
        $yes = $view->getById('yes');
        self::assertSame($before, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        self::assertFalse($dialog->hasAttribute('open'));
        self::assertStringNotContainsString('Sure?', implode("\n", $screen()));
        $session->showModal($dialog);
        $tui->processRender();
        self::assertTrue($this->isModal($view, $dialog));
        self::assertSame($yes, $session->getFocusedElement());
        $clicks = new \ArrayObject();
        $session->on('click', static function (DocumentEvent $event) use ($clicks): void {
            $clicks->append($event->target);
        }, $before);
        $session->activate($before);
        self::assertSame([], $clicks->getArrayCopy());
        self::assertSame($yes, $session->getFocusedElement());
        $rect = $session->render()->getViewportBounds($dialog);
        self::assertNotNull($rect);
        self::assertGreaterThan(0.0, $rect->x / 8);
        self::assertSame((20.0 - $rect->width / 8) / 2, $rect->x / 8);
        self::assertStringContainsString('Sure?', implode("\n", $screen()));
        $tui->handleInput("\x1b");
        $tui->processRender();
        self::assertFalse($dialog->hasAttribute('open'));
        self::assertFalse($this->isModal($view, $dialog));
        self::assertSame($before, $session->getFocusedElement());
        self::assertSame($view->getRoot(), $tui->getFocus());
        $session->activate($before);
        self::assertSame([$before], $clicks->getArrayCopy());
    }

    #[DataProvider('densities')]
    public function testAModalDialogIsOverTheStackingContextsAroundIt(Density $density)
    {
        [$tui, $view, $screen] = $this->mount($density, '<div style="position: relative; z-index: 1"><dialog id="dialog"><p>Sure?</p></dialog></div><p style="position: fixed; top: 0; left: 0; width: 20ch; height: 10; background: red; z-index: 2000">cover</p>');
        $dialog = $view->getById('dialog');
        $view->getSession()->showModal($dialog);
        $tui->processRender();
        self::assertTrue($this->isModal($view, $dialog));
        self::assertStringContainsString('Sure?', implode("\n", $screen()));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(Density $density, string $html): array
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(20, 10)->withDensity($density));
        $this->mounted[] = [$tui, $view];
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }

    private function isModal(HtmlView $view, \Dom\Element $dialog): bool
    {
        $stack = [$view->getSession()->render()->getLayout()];
        while ($stack) {
            $fragment = array_pop($stack);
            if ($fragment->node === $dialog && null !== $fragment->topLayer) {
                return true;
            }
            foreach ($fragment->children as $child) {
                $stack[] = $child;
            }
        }

        return false;
    }
}
