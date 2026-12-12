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

final class RetainedSelectDropdownScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalSelectActionsPreserveSelectionFocusAndOverlayOwnership(Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-select-dropdown.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $fruit = $document->querySelector('select[name=fruit]');
        $bordered = $document->getElementById('bordered');
        $owner = 'bordered' === $variant ? $bordered : $fruit;
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($owner, $session->getFocusedElement());
        self::assertSame(['chosen' === $variant ? 'Cherry' : 'Banana'], $session->getSelectedValues($fruit));
        self::assertSame(['Its list opens below its border'], $session->getSelectedValues($bordered));
        self::assertSame([], $session->getSelectedValues($document->querySelector('select[aria-label="Sized"]')));
        foreach (['Country' => 'Japan (JP)', 'Server' => 'US Boston down'] as $label => $value) {
            self::assertSame([$value], $session->getSelectedValues($document->querySelector('select[aria-label="'.$label.'"]')));
        }
        $result = $session->render();
        self::assertSame('chosen' !== $variant, [] !== $result->getBounds($owner, 'picker'));
        self::assertSame([], $result->getBounds('bordered' === $variant ? $fruit : $bordered, 'picker'));
        if ('bordered' === $variant) {
            $box = $result->getBounds($bordered)[0];
            $picker = $result->getBounds($bordered, 'picker')[0];
            self::assertGreaterThanOrEqual($box->y + $box->height, $picker->y);
        }
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        self::assertStringContainsString('Fruit [ '.('chosen' === $variant ? 'Cherry' : 'Banana'), $paint);
        if ('bordered' === $variant) {
            self::assertStringNotContainsString('under the select', $paint, 'Like Chrome and the original renderer, its list opens over the text under it.');
        } else {
            self::assertStringContainsString('under the select', $paint);
        }
        if (\in_array($variant, ['open', 'moved'], true)) {
            foreach (['Apple', 'Banana', 'Cherry'] as $option) {
                self::assertStringContainsString($option, $paint);
            }
        } elseif ('bordered' === $variant) {
            self::assertStringContainsString('Two', $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-select-dropdown.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                if (isset($options['keys']) || isset($options['focus'])) {
                    yield $density->value.' '.$variant => [$density, $variant, $options];
                }
            }
        }
    }
}
