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
            $this->markTestSkipped('The unchanged css-direction fixture declares requires: IntlChar.');
        }
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent } dialog:modal{--retained-modal:yes}';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $rows = (int) ($options['rows'] ?? 80);
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, $rows, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertFalse($session->isAnimating());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, $rows, [229, 229, 229], [0, 0, 0]);
        if ('css-effects' === $fixture) {
            $dialog = $document->querySelector($options['modal']);
            $this->assertSame($dialog->querySelector('button') ?? $dialog, $session->getFocusedElement());
            $this->assertTrue($dialog->hasAttribute('open'));
            $this->assertSame('yes', $result->getComputedStyle($dialog)['--retained-modal']);
            $copy = $document->cloneNode(true);
            $copy->querySelector($options['modal'])->removeAttribute('open');
            $this->assertSame($source, $copy->saveHtml());
            foreach ($document->querySelectorAll('dialog') as $other) {
                $this->assertSame($dialog === $other, [] !== $result->getBounds($other));
            }
            $this->assertSame(match ($variant) {
                'modal' => 'Discard changes?', 'no-backdrop' => 'No backdrop', 'tinted' => 'A blue backdrop',
            }, $dialog->querySelector('p')->textContent);
            $bounds = $result->getBounds($dialog)[0];
            // Centered in the initial containing block, which leaves out the one-column bar of the page behind it, as in Chrome
            $this->assertSame(236., $bounds->x + $bounds->width / 2);
            $this->assertSame(128., $bounds->y + $bounds->height / 2);
            $backdrops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'rectangle' === $operation['type'] && 0. === (float) $operation['x'] && 0. === (float) $operation['y'] && 472. === (float) $operation['width'] && 256. === (float) $operation['height']));
            $this->assertCount('no-backdrop' === $variant ? 0 : 1, $backdrops);
            if ($backdrops) {
                $this->assertSame('tinted' === $variant ? 'rgba(30, 64, 175, 0.4)' : 'rgba(0, 0, 0, 0.3)', $backdrops[0]['color']);
            }
            foreach (match ($variant) {
                'modal' => ['Discard', 'changes?'], 'no-backdrop' => ['No', 'backdrop'], 'tinted' => ['blue', 'backdrop'],
            } as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            $this->assertSame('┌', $cells[0][0][0]);
            $this->assertSame('tinted' === $variant ? [12, 26, 70] : [0, 0, 0], $cells[0][0][2]);
            $this->assertSame(match ($variant) {
                'modal' => [160, 160, 160], 'tinted' => [149, 163, 207], default => [229, 229, 229],
            }, $cells[0][0][1]);
        } else {
            $select = $document->querySelector($options['focus']);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($select, $session->getFocusedElement());
            if ('html-optgroup' === $fixture) {
                $this->assertSame(['PHP'], $session->getSelectedValues($select));
                $this->assertSame('6', $select->getAttribute('size'));
                $this->assertSame([], $result->getBounds($select, 'picker'));
                $scroll = $result->getScrollGeometry($select);
                $this->assertNotNull($scroll);
                $this->assertSame(96., $scroll->port->height);
                $this->assertSame(0., $scroll->offsetY);
                $this->assertSame(48., $scroll->maxY);
                foreach (['Compiled', 'Interpreted'] as $label) {
                    $group = $document->querySelector('optgroup[label="'.$label.'"]');
                    $this->assertSame('700', $result->getComputedStyle($group)['font-weight']);
                    $this->assertSame('#e5e5e5', $result->getComputedStyle($group)['color']);
                    $this->assertStringContainsString($label, $paint);
                }
                foreach (['Rust', 'Go', 'PHP', 'Python'] as $text) {
                    $this->assertStringContainsString($text, $paint);
                }
                $this->assertStringNotContainsString('Hidden', $paint);
                $this->assertTrue($document->querySelector('optgroup[disabled]')->hasAttribute('disabled'));
                $this->assertSame('P', $cells[4][2][0]);
                $this->assertSame([38, 79, 120], $cells[4][2][1]);
                $this->assertSame([255, 255, 255], $cells[4][2][2]);
            } else {
                $this->assertSame(['تفاحة'], $session->getSelectedValues($select));
                $this->assertSame('rtl', $result->getComputedStyle($select)['direction']);
                $bounds = $result->getBounds($select)[0];
                $picker = $result->getBounds($select, 'picker')[0];
                $this->assertSame(480., $bounds->x + $bounds->width);
                $this->assertSame(480., $picker->x + $picker->width);
                $this->assertSame($bounds->y + $bounds->height, $picker->y);
                $options = $document->querySelectorAll('#rtl-select option');
                $this->assertSame(16., $result->getBounds($options[1])[0]->y - $result->getBounds($options[0])[0]->y);
                $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type'] && 'تفاحة' === $operation['text']));
                $this->assertCount(2, $texts);
                foreach ($texts as $text) {
                    $this->assertSame('rtl', $text['direction']);
                }
                $this->assertStringContainsString('ﺔﺣﺎﻔﺗ', $paint);
                $this->assertStringContainsString('→', $paint);
                $this->assertStringContainsString('under the select', $paint);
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
