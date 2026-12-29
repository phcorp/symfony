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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedSummaryMutationTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testSummaryDescriptionMutationMovesBodyControlsAndInvalidatesTheirPointerRows(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<details id="d" open><summary>Sum</summary><button id="b">Press</button></details><details id="h" open><summary style="display: none">Hidden</summary><button id="c">Other</button></details>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $terminal = new VirtualTerminal(40, 12);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $first = $view->getById('b');
            $second = $view->getById('c');
            $this->assertSame(16.0, $session->render()->getViewportBounds($first)?->y);
            $this->assertSame(32.0, $session->render()->getViewportBounds($second)?->y);
            $this->assertSame($second, $view->getElementAt(2, 1));
            $details = $view->getById('d');
            $summary = $details->querySelector('summary');
            $this->assertInstanceOf(\Dom\Element::class, $summary);
            $description = $view->getDocument()->createElement('span');
            $description->setAttribute('style', 'display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis');
            $description->textContent = str_repeat('a long description ', 3);
            $summary->appendChild($description);
            $session->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(32.0, $session->render()->getViewportBounds($first)?->y);
            $this->assertSame($first, $view->getElementAt(2, 1));
            $this->assertSame(48.0, $session->render()->getViewportBounds($second)?->y);
            $screen = new ScreenBuffer(40, 12);
            $screen->write($terminal->consumeOutput());
            $rows = explode("\n", $screen->getScreen());
            $this->assertStringStartsWith('a long description a long description', $rows[1]);
            $this->assertStringContainsString('…', $rows[1]);
            $this->assertStringContainsString('Press', $rows[2]);
            $this->assertStringContainsString('Other', $rows[3]);
            $pressed = new \ArrayObject();
            $session->on('click', static function (DocumentEvent $event) use ($pressed): void {
                $pressed->append($event->target);
            }, $first);
            $view->getRoot()->handlePointerAt(2, 1, true);
            $this->assertSame([$first], $pressed->getArrayCopy());
            $this->assertTrue($details->hasAttribute('open'));
            $this->assertSame($first, $view->getById('b'));
            $this->assertSame($second, $view->getById('c'));
            $this->assertSame($description, $summary->lastElementChild);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
