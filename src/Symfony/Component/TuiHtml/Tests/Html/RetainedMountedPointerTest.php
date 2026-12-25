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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedMountedPointerTest extends TestCase
{
    use DensitiesTrait;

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
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $view->mount($tui, $host);
        $page = null;
        try {
            $tui->start();
            $tui->processRender();
            $this->assertSame($host, $view->getRoot()->getParent());
            $this->assertSame([$view->getRoot()], $host->all());
            $this->assertSame($view->getById('intro'), $view->getElementAt(1, 2));
            $rect = $tui->getWidgetRect($view->getRoot());
            $this->assertNotNull($rect);
            $this->assertSame(1, $rect->row);
            $pressed = new \ArrayObject();
            $view->getSession()->on('click', static function (DocumentEvent $event) use ($pressed): void {
                $pressed->append($event->target);
            }, $view->getById('save'));
            $point = $rect->toRelative(2, 2);
            $view->getRoot()->handlePointerAt($point['row'], $point['col'], true);
            $this->assertSame([$view->getById('save')], $pressed->getArrayCopy());
            $this->assertSame($view->getById('save'), $view->getSession()->getFocusedElement());
            $page = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p>Page</p>');
            $page->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $page->mount($tui);
            $root = $host->getParent();
            $this->assertInstanceOf(ParentInterface::class, $root);
            $this->assertSame([$above, $host, $page->getRoot()], $root->all());
            $view->unmount();
            $this->assertSame([], $host->all());
            $this->assertNull($view->getRoot()->getParent());
            $this->assertSame([$above, $host, $page->getRoot()], $root->all());
            $this->assertNotNull($page->getRoot()->getContext());
            $tui->processRender();
            $this->assertNull($view->getElementAt(1, 2));
            $this->assertTrue((new \ReflectionProperty(Tui::class, 'renderRequested'))->getValue($tui));
            $tui->processRender();
            $this->assertSame($page->querySelector('p'), $page->getElementAt(1, 2));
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
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $this->assertNull($view->getElementAt(0, 0));
        $this->assertNull($view->getElementAt(0, 0)?->closest('[title]'));
        $this->assertNull($view->getHrefAt(0, 0));
        $this->assertNull($view->getCursorAt(0, 0));
        $this->assertNull($view->getRoot()->getContext());
        $intro = $view->getById('intro');
        $this->assertSame($intro, $view->getSession()->render()->getElementAt(0, 0));
        $view->getRoot()->handlePointerAt(0, 0, true);
        $this->assertNull($view->getSession()->getFocusedElement());
        $this->assertFalse($view->getSession()->isChecked($view->getById('box')));
        $this->assertFalse($view->getById('more')->hasAttribute('open'));
        $this->assertNull($view->getElementAt(0, 0));
        $this->assertSame('The introduction', $intro->getAttribute('title'));
    }
}
