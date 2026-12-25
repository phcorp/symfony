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

final class RetainedDatalistScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalDatalistActionsKeepTheirSourceFocusValuesAndPopupPaint(Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-input-list.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $owner = $document->querySelector($options['focus']);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $session->getFocusedElement());
        $this->assertSame(match ($variant) {
            'stepped' => '14', 'number-list' => '10', 'taken' => 'Lille', default => 'l',
        }, $session->getValue($owner));
        $open = \in_array($variant, ['typed', 'moved', 'number-list'], true);
        $this->assertSame($open, [] !== $session->render()->getBounds($owner, 'picker'));
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        $this->assertStringContainsString('City', $paint);
        $this->assertStringContainsString('Size', $paint);
        if (\in_array($variant, ['typed', 'moved'], true)) {
            $this->assertStringContainsString('Lyon', $paint);
            $this->assertStringContainsString('Lille', $paint);
            $this->assertStringNotContainsString('Paris', $paint);
        } elseif ('number-list' === $variant) {
            foreach (['12', '16', '24'] as $suggestion) {
                $this->assertStringContainsString($suggestion, $paint);
            }
        } else {
            $this->assertStringNotContainsString('Lyon', $paint);
            if ('taken' === $variant) {
                $this->assertStringContainsString('Lille', $paint);
            }
        }
    }

    public static function provideOriginalActions(): iterable
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-input-list.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                if (isset($options['keys'])) {
                    yield $density->value.' '.$variant => [$density, $variant, $options];
                }
            }
        }
    }
}
