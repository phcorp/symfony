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
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedTextEntryTest extends TestCase
{
    use DensitiesTrait;

    private array $mounted = [];

    #[DataProvider('densities')]
    public function testMaxlengthStopsTypingAndCutsPastes(Density $density)
    {
        [$tui, $view] = $this->mount($density, '<input id="i" aria-label="I" maxlength="5" value="ab">');
        $input = $view->getById('i');
        $session = $view->getSession();
        $session->focus($input);
        $tui->handleInput("\x1b[F");
        $tui->handleInput('c');
        $tui->handleInput("\x1b[200~defgh\x1b[201~");
        $this->assertSame('abcde', $session->getValue($input));
        $tui->handleInput('z');
        $this->assertSame('abcde', $session->getValue($input));
        $session->setValue($input, 'longer than five');
        $this->assertSame('longer than five', $session->getValue($input));
    }

    #[DataProvider('densities')]
    public function testTextareaPlaceholderReadonlyAndMaxlength(Density $density)
    {
        [$tui, $view, $screen] = $this->mount($density, '<textarea id="p" aria-label="P" placeholder="Tell us"></textarea>
            <textarea id="r" aria-label="R" readonly>fixed</textarea>
            <textarea id="m" aria-label="M" maxlength="3">ab</textarea>');
        $placeholder = $view->getById('p');
        $readonly = $view->getById('r');
        $limited = $view->getById('m');
        $session = $view->getSession();
        $this->assertSame('textarea', $placeholder->localName);
        $this->assertSame('textarea', $readonly->localName);
        $this->assertSame('textarea', $limited->localName);
        $this->assertStringContainsString('Tell us', $screen());
        $changes = 0;
        $session->on('input', static function () use (&$changes): void { ++$changes; }, $readonly);
        $session->on('change', static function () use (&$changes): void { ++$changes; }, $readonly);
        $session->focus($readonly);
        foreach (['x', "\x7f", "\x1b[200~pasted\x1b[201~"] as $data) {
            $tui->handleInput($data);
        }
        $this->assertSame('fixed', $session->getValue($readonly));
        $this->assertSame(0, $changes);
        $this->assertTrue($readonly->hasAttribute('readonly'));
        $session->focus($limited);
        $tui->handleInput('c');
        $tui->handleInput('d');
        $this->assertSame('cab', $session->getValue($limited));
        $tui->handleInput("\x7f");
        $this->assertSame('ab', $session->getValue($limited));
    }

    #[DataProvider('densities')]
    public function testDatalistSuggestions(Density $density)
    {
        [$tui, $view, $screen] = $this->mount($density, '<input id="i" aria-label="Lang" list="langs"><datalist id="langs"><option value="PHP"><option>Python</option><option value="Perl" disabled></datalist>');
        $input = $view->getById('i');
        $session = $view->getSession();
        $this->assertSame('input', $input->localName);
        $this->assertCount(2, $view->querySelectorAll('body > *'));
        $this->assertNull($session->render()->getViewportBounds($view->getById('langs')));
        $session->focus($input);
        $tui->handleInput('p');
        $this->assertSame('HP', $session->getCompletion($input));
        $tui->handleInput('y');
        $this->assertSame('thon', $session->getCompletion($input));
        $tui->processRender();
        $this->assertStringContainsString('python', $screen());
        $tui->handleInput("\t");
        $this->assertSame('python', $session->getValue($input));
        $this->assertNull($session->getCompletion($input));
        $this->assertSame($input, $session->getFocusedElement());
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
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $this->mounted[] = [$tui, $view];
        $view->mount($tui);
        $tui->start();
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $buffer = new ScreenBuffer(80, 24);

        return [$tui, $view, static function () use ($terminal, $buffer): string {
            $buffer->write($terminal->consumeOutput());

            return $buffer->getScreen();
        }];
    }
}
