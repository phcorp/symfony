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
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFieldsetDisabledStateTest extends TestCase
{
    private const HTML = '<fieldset disabled id="set">
            <legend><input type="checkbox" id="toggle" aria-label="Enable"></legend>
            <input id="a" aria-label="A">
            <div><select id="b" aria-label="B"><option>x</option></select></div>
            <p id="text">text</p>
            <fieldset><legend><input id="c" aria-label="C"></legend></fieldset>
        </fieldset>
        <input id="d" aria-label="D">';
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testDisabledFieldsetExemptsOnlyItsFirstLegendAndOnlyDisablesControls(Density $density)
    {
        [$view, $tui] = $this->mount('<style>[id]{--test-disabled:no}:disabled{--test-disabled:yes}</style>'.self::HTML, $density, 40, 16);
        $session = $view->getSession();
        $expected = ['set' => true, 'toggle' => false, 'a' => true, 'b' => true, 'text' => false, 'c' => true, 'd' => false];
        $elements = [];
        $result = $session->render();
        foreach ($expected as $id => $disabled) {
            $elements[$id] = $view->getById($id);
            self::assertSame($disabled ? 'yes' : 'no', $result->getComputedStyle($elements[$id])['--test-disabled'], $id);
        }
        $session->focusNext();
        self::assertSame($elements['toggle'], $session->getFocusedElement());
        $session->focusNext();
        self::assertSame($elements['d'], $session->getFocusedElement());
        $elements['set']->removeAttribute('disabled');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $enabled = $session->render();
        foreach ($elements as $id => $element) {
            self::assertSame('no', $enabled->getComputedStyle($element)['--test-disabled'], $id);
            self::assertSame($element, $view->getById($id));
        }
        $session->focus($elements['toggle']);
        $session->focusNext();
        self::assertSame($elements['a'], $session->getFocusedElement());
        $elements['set']->setAttribute('disabled', '');
        $session->invalidate();
        $tui->requestRender();
        $tui->processRender();
        foreach ($expected as $id => $disabled) {
            self::assertSame($disabled ? 'yes' : 'no', $session->render()->getComputedStyle($elements[$id])['--test-disabled'], $id);
        }
        $session->focus($elements['toggle']);
        $session->focusNext();
        self::assertSame($elements['d'], $session->getFocusedElement());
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
