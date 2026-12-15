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
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $session->getFocusedElement());
        $this->assertSame(['chosen' === $variant ? 'Cherry' : 'Banana'], $session->getSelectedValues($fruit));
        $this->assertSame(['Its list opens below its border'], $session->getSelectedValues($bordered));
        $this->assertSame([], $session->getSelectedValues($document->querySelector('select[aria-label="Sized"]')));
        foreach (['Country' => 'Japan (JP)', 'Server' => 'US Boston down'] as $label => $value) {
            $this->assertSame([$value], $session->getSelectedValues($document->querySelector('select[aria-label="'.$label.'"]')));
        }
        $result = $session->render();
        $this->assertSame('chosen' !== $variant, [] !== $result->getBounds($owner, 'picker'));
        $this->assertSame([], $result->getBounds('bordered' === $variant ? $fruit : $bordered, 'picker'));
        if ('bordered' === $variant) {
            $box = $result->getBounds($bordered)[0];
            $picker = $result->getBounds($bordered, 'picker')[0];
            $this->assertGreaterThanOrEqual($box->y + $box->height, $picker->y);
        }
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $this->assertStringContainsString('Fruit [ '.('chosen' === $variant ? 'Cherry' : 'Banana'), $paint);
        if ('bordered' === $variant) {
            $this->assertStringNotContainsString('under the select', $paint, 'Like Chrome and the original renderer, its list opens over the text under it.');
        } else {
            $this->assertStringContainsString('under the select', $paint);
        }
        if (\in_array($variant, ['open', 'moved'], true)) {
            foreach (['Apple', 'Banana', 'Cherry'] as $option) {
                $this->assertStringContainsString($option, $paint);
            }
        } elseif ('bordered' === $variant) {
            $this->assertStringContainsString('Two', $paint);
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
