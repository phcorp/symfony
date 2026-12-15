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

final class RetainedFieldSizingScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalTypingKeepsContentSizingAndTheAuthoredCap(Density $density, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-field-sizing.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $source = $document->saveHtml();
        $name = $document->getElementById('name');
        $options['keys'] = 'end,'.($options['keys'] ?? '');
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($name, $session->getFocusedElement());
        $this->assertSame('Ada!!', $session->getValue($name));
        $this->assertSame('Ada', $name->getAttribute('value'));
        $result = $session->render();
        $this->assertSame('content', $result->getComputedStyle($name)['field-sizing']);
        $this->assertSame('12ch', $result->getComputedStyle($document->querySelector('.capped'))['width']);
        $this->assertSame(96., $result->getBounds($document->querySelector('.capped'))[0]->width);
        $this->assertStringContainsString('> Ada!!', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        $this->assertStringContainsString('Search the docs', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        $this->assertSame(80., $result->getBounds($name)[0]->width);
        $this->assertStringContainsString('┌────────┐', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
    }

    public static function provideOriginalActions(): iterable
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-field-sizing.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                if ('typed' === $variant) {
                    yield $density->value.' '.$variant => [$density, $options];
                }
            }
        }
    }
}
