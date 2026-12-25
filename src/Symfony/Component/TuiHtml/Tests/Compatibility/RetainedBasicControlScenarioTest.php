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

final class RetainedBasicControlScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalControlFocusAndHoverKeepNativeOwnersAndVisibleState(string $fixture, Density $density, string $variant, array $options)
    {
        if ('html-buttons' === $fixture && !class_exists(\GdImage::class)) {
            $this->markTestSkipped('The unchanged html-buttons fixture declares requires: GdImage.');
        }
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $focused = $document->querySelector($options['focus'] ?? '#first');
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($focused, $session->getFocusedElement());
        $this->assertNull($session->getTarget());
        $this->assertSame([], $session->getVisitedLinks());
        $result = $session->render();
        $operations = $result->getDisplayList()->getOperations();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, 80, [229, 229, 229], [0, 0, 0]);
        if ('html-checkbox-radio' === $fixture) {
            $this->assertTrue($session->isChecked($document->getElementById('remember')));
            $this->assertFalse($session->isChecked($document->getElementById('news')));
            $this->assertFalse($session->isChecked($document->getElementById('locked')));
            $small = $document->querySelector('input[name=size][value=s]');
            $large = $document->querySelector('input[name=size][value=l]');
            $this->assertFalse($session->isChecked($small));
            $this->assertTrue($session->isChecked($large));
            $this->assertSame('s', $session->getValue($small));
            $this->assertSame('l', $session->getValue($large));
            $this->assertTrue($document->getElementById('locked')->hasAttribute('disabled'));
            foreach (['[x] Remember me', '[ ] Newsletter', '[ ] Locked', '( ) Small', '(•) Large', '[ ] opt in', 'terms', 'radios written together'] as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            $this->assertSame([229, 229, 229], $cells[0][0][2]);
            $this->assertSame([0, 0, 0], $cells[0][0][1]);
            $this->assertStringContainsString('2', $cells[2][0][3]);
            // ::box is an invalid legacy part selector; checkedness and visible markers remain required.
            $this->assertSame('#e5e5e5', $result->getComputedStyle($large)['color']);
        } elseif ('html-buttons' === $fixture) {
            $this->assertSame('cyan', $result->getComputedStyle($focused)['color']);
            $this->assertSame('#e5e5e5', $result->getComputedStyle($focused)['background-color']);
            // Chrome rejects .danger::label too: the real button retains authored cyan.
            $this->assertSame('cyan', $result->getComputedStyle($document->querySelector('.danger'))['color']);
            foreach (['[ Save ]', '[ Delete ]', '[ Disabled ]', 'bare', '<x>', 'Download'] as $text) {
                $this->assertStringContainsString($text, $paint);
            }
            $this->assertStringNotContainsString('[ bare ]', $paint);
            $image = $document->querySelector('input[type=image]');
            $data = base64_decode(explode(',', $image->getAttribute('src'), 2)[1], true);
            $images = array_values(array_filter($operations, static fn (array $operation) => 'image' === $operation['type']));
            $this->assertCount(1, $images);
            $this->assertSame($data, $images[0]['data']);
            $this->assertSame([32.0, 32.0], [$images[0]['width'], $images[0]['height']]);
            $pixels = [];
            $x = (int) ($images[0]['x'] / 8);
            $y = (int) ($images[0]['y'] / 16);
            for ($row = $y; $row < $y + 2; ++$row) {
                for ($column = $x; $column < $x + 4; ++$column) {
                    if (isset($cells[$row][$column])) {
                        $pixels[] = $cells[$row][$column][1];
                        $pixels[] = $cells[$row][$column][2];
                    }
                }
            }
            foreach ([[255, 0, 0], [0, 255, 0], [0, 0, 255]] as $color) {
                $this->assertContains($color, $pixels);
            }
            $vectors = array_values(array_filter($operations, static fn (array $operation) => 'svg' === $operation['type']));
            $this->assertCount(1, $vectors);
            $this->assertStringContainsString('#22c55e', $vectors[0]['data']);
            $this->assertSame('#22c55e', $result->getComputedStyle($document->querySelector('svg'))['color']);
            $save = array_values(array_filter($operations, static fn (array $operation) => 'text' === $operation['type'] && 'Save' === $operation['text']))[0];
            $this->assertSame([229, 229, 229], $cells[(int) ($save['y'] / 16)][(int) ($save['x'] / 8)][2]);
        } else {
            $first = $document->getElementById('first');
            $second = $document->getElementById('second');
            $third = $document->getElementById('third');
            $hovered = $document->getElementById('hovered');
            $this->assertSame('first', $session->getValue($first));
            $this->assertSame('second', $session->getValue($second));
            $this->assertSame('disabled', $session->getValue($third));
            $this->assertTrue($third->hasAttribute('disabled'));
            $this->assertSame('line-through', $result->getComputedStyle($third)['text-decoration-line']);
            $this->assertSame('white', $result->getComputedStyle($first)['color']);
            $this->assertSame('white', $result->getComputedStyle($second)['color']);
            $this->assertSame('700', $result->getComputedStyle($focused)['font-weight']);
            $this->assertSame('green', $result->getComputedStyle($focused)['border-top-color']);
            $this->assertSame('hover' === $variant ? 'magenta' : '#e5e5e5', $result->getComputedStyle($hovered)['color']);
            $group = $document->querySelector('.group');
            $this->assertSame('hover' === $variant ? 'double' : 'none', $result->getComputedStyle($group)['border-top-style'] ?? 'none');
            if ('hover' === $variant) {
                $this->assertStringContainsString('╔', $paint);
                $text = array_values(array_filter($operations, static fn (array $operation) => 'text' === $operation['type'] && 'hover me' === $operation['text']))[0];
                $this->assertSame([255, 0, 255], $cells[(int) ($text['y'] / 16)][(int) ($text['x'] / 8)][1]);
            } else {
                $this->assertStringNotContainsString('╔', $paint);
            }
            $this->assertStringContainsString('hover me', $paint);
            $this->assertStringContainsString('disabled', $paint);
            $this->assertSame([], $session->getSelectedValues($document->getElementById('pick')));
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['html-checkbox-radio', 'html-buttons', 'states'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['focus']) || isset($options['hover'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
