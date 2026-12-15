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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFontStateTest extends TestCase
{
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testNativeClassesAndHoverPreserveFontInheritanceAndSourceIdentity(Density $density)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>section{font-weight:bold;font-style:italic}.plain{font-weight:normal;font-style:normal}.hot:hover{font-weight:700}</style><section><p id="p">Text</p></section>');
        [$view, $tui, $terminal] = $this->mount($document->saveHtml(), $density);
        $stream = '';
        $cells = $this->paint($view, $tui, $terminal, $stream);
        $paragraph = $view->getById('p');
        $sourceDocument = $view->getDocument();
        $source = $sourceDocument->saveHtml();
        $this->assertFont($view, $paragraph, '700', 'italic');
        $this->assertInkAttributes($cells, '1;3');
        $paragraph->classList->add('plain');
        $cells = $this->paint($view, $tui, $terminal, $stream);
        $this->assertFont($view, $paragraph, '400', 'normal');
        $this->assertInkAttributes($cells, '');
        self::assertNotSame($source, $sourceDocument->saveHtml());
        self::assertSame('plain', $paragraph->getAttribute('class'));
        $paragraph->classList->remove('plain');
        $paragraph->classList->add('hot');
        $this->paint($view, $tui, $terminal, $stream);
        $sourceBeforeHover = $sourceDocument->saveHtml();
        $bounds = $view->getSession()->render()->getViewportBounds($paragraph);
        self::assertNotNull($bounds);
        self::assertSame($paragraph, $view->getRoot()->handlePointer((int) floor($bounds->y / 16), (int) floor($bounds->x / 8)));
        $cells = $this->paint($view, $tui, $terminal, $stream);
        $this->assertFont($view, $paragraph, '700', 'italic');
        $this->assertInkAttributes($cells, '1;3');
        self::assertSame($sourceBeforeHover, $sourceDocument->saveHtml());
        self::assertSame($paragraph, $view->getById('p'));
        self::assertSame($sourceDocument, $view->getDocument());
    }

    #[DataProvider('densities')]
    public function testLiveControlValueChangesValidityFontWithoutChangingTheDefaultAttribute(Density $density)
    {
        [$view, $tui, $terminal] = $this->mount('<!DOCTYPE html><style>input:invalid{font-weight:700}input:valid{font-weight:normal}</style><p id="plain">Text</p><input id="input" required>', $density);
        $stream = '';
        $this->paint($view, $tui, $terminal, $stream);
        $session = $view->getSession();
        $this->assertFont($view, $view->getById('plain'), '400', 'normal');
        $input = $view->getById('input');
        self::assertSame('700', $session->render()->getComputedStyle($input)['font-weight']);
        $source = $view->getDocument()->saveHtml();
        $session->setValue($input, 'Ada');
        $cells = $this->paint($view, $tui, $terminal, $stream);
        self::assertSame('400', $session->render()->getComputedStyle($input)['font-weight']);
        self::assertSame('Ada', $session->getValue($input));
        self::assertFalse($input->hasAttribute('value'));
        self::assertSame($source, $view->getDocument()->saveHtml());
        $valueCells = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if (\in_array($cell[0], ['A', 'd', 'a'], true)) {
                    $valueCells[] = $cell;
                }
            }
        }
        self::assertCount(3, $valueCells);
        self::assertSame('Ada', implode('', array_column($valueCells, 0)));
        foreach ($valueCells as $cell) {
            self::assertNotContains('1', explode(';', $cell[3]));
        }
    }

    #[DataProvider('fontDeclarations')]
    public function testNativeStyleAttributesRetainTheAuthoredFontSpellingAndResolvedPaint(Density $density, string $declarations, string $weight, string $style, string $family, string $attributes)
    {
        [$view, $tui, $terminal] = $this->mount('<!DOCTYPE html><section style="font-weight:300;font-style:italic"><p id="p" style="'.$declarations.'">Text</p></section>', $density);
        $stream = '';
        $cells = $this->paint($view, $tui, $terminal, $stream);
        $paragraph = $view->getById('p');
        self::assertSame($declarations, $paragraph->getAttribute('style'));
        $this->assertFont($view, $paragraph, $weight, $style);
        self::assertSame($family, $view->getSession()->render()->getComputedStyle($paragraph)['font-family']);
        $this->assertInkAttributes($cells, $attributes);
    }

    #[DataProvider('containerCases')]
    public function testFontContainerQueriesUseRealDocumentGeometryAfterWidthChanges(Density $density, string $minimum)
    {
        [$view, $tui, $terminal] = $this->mount('<!DOCTYPE html><style>#container{container-type:inline-size}@container(min-width:'.$minimum.'){p{font-weight:700}}</style><div id="container"><p id="p">Text</p></div>', $density);
        $stream = '';
        $cells = $this->paint($view, $tui, $terminal, $stream);
        $session = $view->getSession();
        $paragraph = $view->getById('p');
        $container = $view->getById('container');
        self::assertSame('700', $session->render()->getComputedStyle($paragraph)['font-weight']);
        $this->assertInkAttributes($cells, '1');
        foreach (['40ch' => [320.0, '700', '1'], '20ch' => [160.0, '400', '']] as $width => [$pixels, $weight, $attributes]) {
            $container->setAttribute('style', 'width:'.$width);
            $cells = $this->paint($view, $tui, $terminal, $stream);
            self::assertSame($pixels, $session->render()->getViewportBounds($container)?->width);
            self::assertSame($weight, $session->render()->getComputedStyle($paragraph)['font-weight']);
            $this->assertInkAttributes($cells, $attributes);
        }
        self::assertSame($paragraph, $view->getById('p'));
        self::assertSame($container, $paragraph->parentElement);
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    public static function fontDeclarations(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach ([
                'font-weight:inherit' => ['300', 'italic', 'monospace', '2;3'],
                'font-weight:bolder' => ['400', 'italic', 'monospace', '3'],
                '--weight:bold;font-weight:var(--weight)' => ['700', 'italic', 'monospace', '1;3'],
                'font-weight:700;font:italic 12px slant' => ['400', 'italic', 'slant', '3'],
                'all:initial' => ['400', 'normal', 'monospace', ''],
                'all:unset' => ['300', 'italic', 'monospace', '2;3'],
            ] as $declarations => $expected) {
                yield $density->value.' '.$declarations => [$density, $declarations, ...$expected];
            }
        }
    }

    public static function containerCases(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (['30ch', '30'] as $minimum) {
                yield $density->value.' '.$minimum => [$density, $minimum];
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertFont(\Symfony\Component\TuiHtml\Html\HtmlView $view, \Dom\Element $element, string $weight, string $style): void
    {
        $computed = $view->getSession()->render()->getComputedStyle($element);
        self::assertSame($weight, $computed['font-weight']);
        self::assertSame($style, $computed['font-style']);
    }

    private function assertInkAttributes(array $cells, string $attributes): void
    {
        $ink = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if (' ' !== $cell[0]) {
                    $ink[] = $cell;
                }
            }
        }
        self::assertNotEmpty($ink);
        foreach ($ink as $cell) {
            self::assertSame($attributes, $cell[3]);
        }
    }

    private function paint(\Symfony\Component\TuiHtml\Html\HtmlView $view, Tui $tui, VirtualTerminal $terminal, string &$stream): array
    {
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $stream .= $terminal->consumeOutput();

        return TerminalCellSnapshot::normalize($stream, 60, 16);
    }

    private function mount(string $html, Density $density): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(60, 16)->withDensity($density));
        $terminal = new VirtualTerminal(60, 16);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();

        return [$view, $tui, $terminal];
    }
}
