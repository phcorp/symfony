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

final class RetainedPopoverScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalInvokerActionsKeepSourceOwnershipFocusAndVisibleLayers(Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-popover.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $style->textContent .= ' #confirm:modal { --retained-modal: yes } #menu:popover-open, #helptip:popover-open { --retained-open: yes }';
        $document->head->prepend($style);
        $menu = $document->getElementById('menu');
        $dialog = $document->getElementById('confirm');
        $hint = $document->getElementById('helptip');
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, (int) ($options['rows'] ?? 80), $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($menu, $document->getElementById('menu'));
        self::assertSame($dialog, $document->getElementById('confirm'));
        self::assertSame($hint, $document->getElementById('helptip'));
        $focus = $document->querySelector(match ($variant) {
            'hint' => '#help', 'open' => '#toggle', 'dialog' => '#confirm button',
        });
        self::assertSame($focus, $session->getFocusedElement());
        self::assertSame('dialog' === $variant, $dialog->hasAttribute('open'));
        if ('dialog' === $variant) {
            $copy = $document->cloneNode(true);
            $copy->querySelector('#confirm')->removeAttribute('open');
            self::assertSame($source, $copy->saveHtml());
        } else {
            self::assertSame($source, $document->saveHtml());
        }
        $result = $session->render();
        self::assertSame('dialog' === $variant ? 'yes' : null, $result->getComputedStyle($dialog)['--retained-modal'] ?? null);
        self::assertSame('open' === $variant ? 'yes' : null, $result->getComputedStyle($menu)['--retained-open'] ?? null);
        self::assertSame('hint' === $variant ? 'yes' : null, $result->getComputedStyle($hint)['--retained-open'] ?? null);
        foreach (['hint' => $hint, 'open' => $menu, 'dialog' => $dialog] as $state => $element) {
            self::assertSame($state === $variant, [] !== $result->getBounds($element));
        }
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        foreach (match ($variant) {
            'hint' => ['A tooltip, shown while Help is pointed at or focused'], 'open' => ['Open', 'Save as…'], 'dialog' => ['Delete the file?', 'Cancel'],
        } as $text) {
            self::assertStringContainsString($text, $paint);
        }
        foreach (match ($variant) {
            'hint' => ['Save as…', 'Delete the file?'], 'open' => ['A tooltip', 'Delete the file?'], 'dialog' => ['A tooltip', 'Save as…'],
        } as $text) {
            self::assertStringNotContainsString($text, $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/html-popover.html');
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                if (isset($options['keys']) || isset($options['focus'])) {
                    yield $density->value.' '.$variant => [$density, $variant, $options];
                }
            }
        }
    }
}
