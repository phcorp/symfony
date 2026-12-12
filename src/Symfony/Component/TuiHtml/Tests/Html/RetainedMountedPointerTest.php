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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedMountedPointerTest extends TestCase
{
    private const HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';

    #[DataProvider('densities')]
    public function testMountedContainerUsesGlobalHitCoordinatesAndUnmountsOnlyItsDocument(Density $density)
    {
        $terminal = new VirtualTerminal(50, 12);
        $tui = new Tui(null, $terminal);
        $tui->add($above = new TextWidget('Above'));
        $tui->add($host = new ContainerWidget());
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(self::HTML);
        $view->getRoot()->setMediaContext(new MediaContext(50, 12)->withDensity($density));
        $view->mount($tui, $host);
        $page = null;
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame($host, $view->getRoot()->getParent());
            self::assertSame([$view->getRoot()], $host->all());
            self::assertSame($view->getById('intro'), $view->elementAt(1, 2));
            $rect = $tui->getWidgetRect($view->getRoot());
            self::assertNotNull($rect);
            self::assertSame(1, $rect->row);
            $pressed = new \ArrayObject();
            $view->getSession()->on('click', static function (DocumentEvent $event) use ($pressed): void {
                $pressed->append($event->target);
            }, $view->getById('save'));
            $point = $rect->toRelative(2, 2);
            $view->getRoot()->handlePointer($point['row'], $point['col'], true);
            self::assertSame([$view->getById('save')], $pressed->getArrayCopy());
            self::assertSame($view->getById('save'), $view->getSession()->getFocusedElement());
            $page = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p>Page</p>');
            $page->getRoot()->setDensity($density);
            $page->mount($tui);
            $root = $host->getParent();
            self::assertInstanceOf(ParentInterface::class, $root);
            self::assertSame([$above, $host, $page->getRoot()], $root->all());
            $view->unmount();
            self::assertSame([], $host->all());
            self::assertNull($view->getRoot()->getParent());
            self::assertSame([$above, $host, $page->getRoot()], $root->all());
            self::assertNotNull($page->getRoot()->getContext());
            $tui->processRender();
            self::assertNull($view->elementAt(1, 2));
            self::assertTrue((new \ReflectionProperty(Tui::class, 'renderRequested'))->getValue($tui));
            $tui->processRender();
            self::assertSame($page->querySelector('p'), $page->elementAt(1, 2));
        } finally {
            $view->unmount();
            $page?->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testAnUnmountedDocumentHasNoNativeHitOrTitleEvenWhenItsSessionHasLayout(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(self::HTML);
        $view->getRoot()->setDensity($density);
        self::assertNull($view->elementAt(0, 0));
        self::assertNull($view->elementAt(0, 0)?->closest('[title]'));
        self::assertNull($view->hrefAt(0, 0));
        self::assertNull($view->cursorAt(0, 0));
        self::assertNull($view->getRoot()->getContext());
        $intro = $view->getById('intro');
        self::assertSame($intro, $view->getSession()->render()->hitTest(0, 0));
        $view->getRoot()->handlePointer(0, 0, true);
        self::assertNull($view->getSession()->getFocusedElement());
        self::assertFalse($view->getSession()->isChecked($view->getById('box')));
        self::assertFalse($view->getById('more')->hasAttribute('open'));
        self::assertNull($view->elementAt(0, 0));
        self::assertSame('The introduction', $intro->getAttribute('title'));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
