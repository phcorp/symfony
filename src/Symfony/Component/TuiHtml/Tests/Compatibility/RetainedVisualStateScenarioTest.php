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

final class RetainedVisualStateScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalVisualStateActionsKeepTheirSourceAndVisibleEffect(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $columns = (int) ($options['columns'] ?? 60);
        $rows = (int) ($options['rows'] ?? 80);
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), $columns, $rows, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if (isset($options['focus'])) {
            self::assertSame($document->querySelector($options['focus']), $session->getFocusedElement());
        }
        if ('css-appearance' === $fixture) {
            $flag = $document->querySelector('#flag');
            self::assertTrue($session->isChecked($flag));
            self::assertFalse($flag->hasAttribute('checked'));
            self::assertSame('none', $result->getComputedStyle($flag)['appearance']);
            self::assertContains('● on ', array_column($result->getDisplayList()->getOperations(), 'text'));
            self::assertStringContainsString('● on', $paint);
            self::assertStringNotContainsString('○ off', $paint);
        } elseif ('css-button-label-ancestor-state' === $fixture) {
            $shown = $document->querySelector('hovered' === $variant ? '.label' : '.hint');
            $hidden = $document->querySelector('hovered' === $variant ? '.hint' : '.label');
            self::assertSame('inline', $result->getComputedStyle($shown)['display']);
            self::assertNotEmpty($result->getBounds($shown));
            self::assertSame([], $result->getBounds($hidden));
            self::assertStringContainsString('hovered' === $variant ? 'Edit ✎' : 'Ok (enter)', $paint);
            self::assertStringNotContainsString('hovered' === $variant ? '(enter)' : 'Edit', $paint);
        } elseif ('css-button-label-media' === $fixture) {
            $tip = $document->querySelector('#copy .tip');
            self::assertSame('inline', $result->getComputedStyle($tip)['display']);
            self::assertNotEmpty($result->getBounds($tip));
            self::assertStringContainsString('Copy (copied)', $paint);
            foreach ($document->querySelectorAll('.label,.d-none,[hidden]') as $hidden) {
                self::assertSame([], $result->getBounds($hidden));
            }
            self::assertStringNotContainsString('Loading', $paint);
        } elseif ('css-button-look' === $fixture) {
            $button = $document->querySelector('.plain');
            self::assertSame('#2563eb', $result->getComputedStyle($button)['background-color']);
            self::assertSame('white', $result->getComputedStyle($button)['color']);
            self::assertStringContainsString('Native', $paint);
            self::assertStringContainsString('48;2;37;99;235', implode('', $lines));
        } elseif ('css-nesting' === $fixture) {
            $card = $document->querySelector('.card');
            self::assertSame('green', $result->getComputedStyle($card)['border-top-color']);
            self::assertSame('cyan', $result->getComputedStyle($card->querySelector('h2'))['color']);
            self::assertSame('italic', $result->getComputedStyle($card->querySelector('p'))['font-style']);
            self::assertSame('magenta', $result->getComputedStyle($card->querySelector('footer span'))['color']);
            self::assertStringContainsString('Nested heading', $paint);
            self::assertStringContainsString('deeply nested', $paint);
            self::assertStringContainsString('38;2;0;128;0', implode('', $lines));
        } elseif ('css-opacity-zero' === $fixture) {
            $toggle = $document->querySelector('#toggle');
            self::assertTrue($session->isChecked($toggle));
            self::assertSame('0', $result->getComputedStyle($toggle)['opacity']);
            self::assertNotEmpty($result->getBounds($toggle));
            self::assertSame('block', $result->getComputedStyle($document->querySelector('.menu'))['display']);
            self::assertStringContainsString('Home', $paint);
            self::assertStringContainsString('About', $paint);
            self::assertStringNotContainsString('ghost', $paint);
            self::assertStringNotContainsString('A transparent paragraph', $paint);
            self::assertStringContainsString('Before       after', $paint);
        } elseif (\in_array($fixture, ['css-outline', 'css-quotes-letters'], true)) {
            $input = $document->querySelector('#name');
            self::assertSame('cyan', $result->getComputedStyle($input)['outline-color'] ?? null);
            self::assertSame('2px', $result->getComputedStyle($input)['outline-width'] ?? null);
            self::assertStringContainsString('38;2;0;255;255', implode('', $lines));
            if ('css-quotes-letters' === $fixture) {
                self::assertStringContainsString('“outer ‘inner’ outer”', $paint);
                self::assertStringContainsString('« dehors ‹ dedans › dehors »', $paint);
                self::assertStringContainsString('no quotes', $paint);
            } else {
                self::assertStringContainsString('an outline around the box', $paint);
            }
        } elseif ('css-overflow-x' === $fixture) {
            $toolbar = $document->querySelector('.toolbar');
            $scroll = $result->getScrollGeometry($toolbar);
            self::assertNotNull($scroll);
            self::assertSame(144., $scroll->maxX);
            self::assertSame(144., $scroll->offsetX);
            $last = $result->getBounds($document->querySelector('#last'))[0];
            self::assertSame(16., $last->height);
            self::assertGreaterThanOrEqual($scroll->port->x, $last->x);
            self::assertLessThanOrEqual($scroll->port->x + $scroll->port->width, $last->x + $last->width);
            self::assertStringContainsString('[ Export ] [ Print ] [ Close ]', $paint);
        } elseif ('css-positioned-pseudo' === $fixture) {
            $tip = $document->querySelector('#tip');
            self::assertSame('A tooltip', $tip->getAttribute('data-tip'));
            $bounds = $result->getBounds($tip, 'after');
            self::assertNotEmpty($bounds);
            self::assertStringContainsString('tooltip', $paint);
            self::assertStringContainsString('NEW', $paint);
            self::assertStringContainsString('Fixed', $paint);
            self::assertStringContainsString('48;2;0;0;255', implode('', $lines));
        } else {
            $toggle = $document->querySelector('#toggle');
            self::assertTrue($session->isChecked($toggle));
            self::assertStringContainsString('Notifications on', $paint);
            self::assertStringNotContainsString('Skip to content', $paint);
            self::assertStringNotContainsString('Close', $paint);
            self::assertStringNotContainsString('Not drawn', $paint);
            self::assertStringNotContainsString('Folders and files', $paint);
            self::assertStringContainsString('Before after, like', $paint);
            self::assertStringContainsString('Search docs', $paint);
            self::assertStringNotContainsString('Loading', $paint);
        }
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-appearance', 'css-button-label-ancestor-state', 'css-button-label-media', 'css-button-look', 'css-nesting', 'css-opacity-zero', 'css-outline', 'css-overflow-x', 'css-positioned-pseudo', 'css-quotes-letters', 'css-visually-hidden'] as $fixture) {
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
