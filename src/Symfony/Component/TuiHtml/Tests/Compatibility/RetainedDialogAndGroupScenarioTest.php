<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedDialogAndGroupScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalModalAndSelectActionsKeepTheirSourceOwnersAndPaint(string $fixture, Density $density, string $variant, array $options)
    {
        if ('css-direction' === $fixture && !class_exists(\IntlChar::class)) {
            self::markTestSkipped('The unchanged css-direction fixture declares requires: IntlChar.');
        }
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent } dialog:modal{--retained-modal:yes}';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $rows = (int) ($options['rows'] ?? 80);
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, $rows, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertFalse($session->isAnimating());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, $rows, [229, 229, 229], [0, 0, 0]);
        if ('css-effects' === $fixture) {
            $dialog = $document->querySelector($options['modal']);
            self::assertSame($dialog->querySelector('button') ?? $dialog, $session->getFocusedElement());
            self::assertTrue($dialog->hasAttribute('open'));
            self::assertSame('yes', $result->getComputedStyle($dialog)['--retained-modal']);
            $copy = $document->cloneNode(true);
            $copy->querySelector($options['modal'])->removeAttribute('open');
            self::assertSame($source, $copy->saveHtml());
            foreach ($document->querySelectorAll('dialog') as $other) {
                self::assertSame($dialog === $other, [] !== $result->getBounds($other));
            }
            self::assertSame(match ($variant) {
                'modal' => 'Discard changes?', 'no-backdrop' => 'No backdrop', 'tinted' => 'A blue backdrop',
            }, $dialog->querySelector('p')->textContent);
            $bounds = $result->getBounds($dialog)[0];
            // Centered in the initial containing block, which leaves out the one-column bar of the page behind it, as in Chrome
            self::assertSame(236., $bounds->x + $bounds->width / 2);
            self::assertSame(128., $bounds->y + $bounds->height / 2);
            $backdrops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'rectangle' === $operation['type'] && 0. === (float) $operation['x'] && 0. === (float) $operation['y'] && 472. === (float) $operation['width'] && 256. === (float) $operation['height']));
            self::assertCount('no-backdrop' === $variant ? 0 : 1, $backdrops);
            if ($backdrops) {
                self::assertSame('tinted' === $variant ? 'rgba(30, 64, 175, 0.4)' : 'rgba(0, 0, 0, 0.3)', $backdrops[0]['color']);
            }
            foreach (match ($variant) {
                'modal' => ['Discard', 'changes?'], 'no-backdrop' => ['No', 'backdrop'], 'tinted' => ['blue', 'backdrop'],
            } as $text) {
                self::assertStringContainsString($text, $paint);
            }
            self::assertSame('┌', $cells[0][0][0]);
            self::assertSame('tinted' === $variant ? [12, 26, 70] : [0, 0, 0], $cells[0][0][2]);
            self::assertSame(match ($variant) {
                'modal' => [160, 160, 160], 'tinted' => [149, 163, 207], default => [229, 229, 229],
            }, $cells[0][0][1]);
        } else {
            $select = $document->querySelector($options['focus']);
            self::assertSame($source, $document->saveHtml());
            self::assertSame($select, $session->getFocusedElement());
            if ('html-optgroup' === $fixture) {
                self::assertSame(['PHP'], $session->getSelectedValues($select));
                self::assertSame('6', $select->getAttribute('size'));
                self::assertSame([], $result->getBounds($select, 'picker'));
                $scroll = $result->getScrollGeometry($select);
                self::assertNotNull($scroll);
                self::assertSame(96., $scroll->port->height);
                self::assertSame(0., $scroll->offsetY);
                self::assertSame(48., $scroll->maxY);
                foreach (['Compiled', 'Interpreted'] as $label) {
                    $group = $document->querySelector('optgroup[label="'.$label.'"]');
                    self::assertSame('700', $result->getComputedStyle($group)['font-weight']);
                    self::assertSame('#e5e5e5', $result->getComputedStyle($group)['color']);
                    self::assertStringContainsString($label, $paint);
                }
                foreach (['Rust', 'Go', 'PHP', 'Python'] as $text) {
                    self::assertStringContainsString($text, $paint);
                }
                self::assertStringNotContainsString('Hidden', $paint);
                self::assertTrue($document->querySelector('optgroup[disabled]')->hasAttribute('disabled'));
                self::assertSame('P', $cells[4][2][0]);
                self::assertSame([38, 79, 120], $cells[4][2][1]);
                self::assertSame([255, 255, 255], $cells[4][2][2]);
            } else {
                self::assertSame(['تفاحة'], $session->getSelectedValues($select));
                self::assertSame('rtl', $result->getComputedStyle($select)['direction']);
                $bounds = $result->getBounds($select)[0];
                $picker = $result->getBounds($select, 'picker')[0];
                self::assertSame(480., $bounds->x + $bounds->width);
                self::assertSame(480., $picker->x + $picker->width);
                self::assertSame($bounds->y + $bounds->height, $picker->y);
                $options = $document->querySelectorAll('#rtl-select option');
                self::assertSame(16., $result->getBounds($options[1])[0]->y - $result->getBounds($options[0])[0]->y);
                $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type'] && 'تفاحة' === $operation['text']));
                self::assertCount(2, $texts);
                foreach ($texts as $text) {
                    self::assertSame('rtl', $text['direction']);
                }
                self::assertStringContainsString('ﺔﺣﺎﻔﺗ', $paint);
                self::assertStringContainsString('→', $paint);
                self::assertStringContainsString('under the select', $paint);
            }
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-effects', 'html-optgroup', 'css-direction'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['modal']) || isset($options['focus'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
