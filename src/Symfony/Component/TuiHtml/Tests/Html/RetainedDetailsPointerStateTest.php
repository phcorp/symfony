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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedDetailsPointerStateTest extends TestCase
{
    private const HTML = [
        'testPointerEventsNoneLetsThePointerThrough' => '<style>
            .overlay { pointer-events: none } .overlay .back { pointer-events: auto }
        </style><main id="main"><div class="overlay" id="overlay"><p id="ghost">ghost</p><p id="back" class="back">back</p></div></main>',
        'testDetailsSharingANameAreAnAccordion' => '<main>
            <details name="faq" id="a" open><summary>A</summary><p>a</p></details>
            <details name="faq" id="b" open><summary>B</summary><p>b</p></details>
            <details name="other" id="c" open><summary>C</summary><p>c</p></details>
        </main>',
        'testAClosedDetailsForgetsWhereItsContentWas' => '<details id="d" open><summary>Sum</summary><input id="i"></details>',
    ];
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testPointerEventsInheritanceAllowsADescendantToTakeThePointerBack(Density $density)
    {
        [$view] = $this->mount(self::HTML['testPointerEventsNoneLetsThePointerThrough'], $density);
        $result = $view->getSession()->render();
        $ghost = $view->getById('ghost');
        $back = $view->getById('back');
        self::assertSame('none', $result->getComputedStyle($ghost)['pointer-events']);
        self::assertSame('auto', $result->getComputedStyle($back)['pointer-events']);
        $this->assertCellPosition($view, 'ghost', 0, 0);
        $this->assertCellPosition($view, 'back', 1, 0);
        self::assertSame($view->getById('main'), $view->elementAt(0, 0));
        self::assertSame($back, $view->elementAt(1, 0));
    }

    #[DataProvider('densities')]
    public function testClosingDetailsRemovesBodyGeometryAndItsCachedHitTarget(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['testAClosedDetailsForgetsWhereItsContentWas'], $density, 40, 6);
        $session = $view->getSession();
        $input = $view->getById('i');
        $details = $view->getById('d');
        self::assertSame('details', $details->localName);
        self::assertNotEmpty($session->render()->getBounds($input));
        self::assertSame($input, $view->elementAt(1, 0));
        $details->removeAttribute('open');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        self::assertSame([], $session->render()->getBounds($input));
        self::assertNotSame($input, $view->elementAt(1, 0));
        self::assertSame($input, $view->getById('i'));
        self::assertSame($details, $input->parentElement);
    }

    #[DataProvider('densities')]
    public function testNamedDetailsKeepOnlyTheFirstInitiallyOpenAndCloseTheirSiblingOnActivation(Density $density)
    {
        [$view, $tui] = $this->mount(self::HTML['testDetailsSharingANameAreAnAccordion'], $density);
        $details = array_map($view->getById(...), ['a', 'b', 'c']);
        foreach ($details as $element) {
            self::assertSame('details', $element->localName);
        }
        $open = static fn (): array => array_map(static fn (\Dom\Element $element): bool => $element->hasAttribute('open'), $details);
        self::assertSame([true, false, true], $open());
        $summary = $details[1]->querySelector('summary');
        $view->getSession()->activate($summary);
        $tui->processRender();
        self::assertSame([false, true, true], $open());
        self::assertSame($details, array_map($view->getById(...), ['a', 'b', 'c']));
        self::assertSame([], $view->getSession()->render()->getBounds($details[0]->querySelector('p')));
        self::assertNotEmpty($view->getSession()->render()->getBounds($details[1]->querySelector('p')));
        self::assertNotEmpty($view->getSession()->render()->getBounds($details[2]->querySelector('p')));
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertCellPosition(HtmlView $view, string $id, int $row, int $column): void
    {
        $bounds = $view->getSession()->render()->getBounds($view->getById($id));
        self::assertNotEmpty($bounds);
        self::assertSame($row * 16.0, $bounds[0]->y);
        self::assertSame($column * 8.0, $bounds[0]->x);
    }

    private function mount(string $html, Density $density, int $columns = 40, int $rows = 8): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext($columns, $rows, ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
