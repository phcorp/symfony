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
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if (isset($options['focus'])) {
            $this->assertSame($document->querySelector($options['focus']), $session->getFocusedElement());
        }
        if ('css-appearance' === $fixture) {
            $flag = $document->querySelector('#flag');
            $this->assertTrue($session->isChecked($flag));
            $this->assertFalse($flag->hasAttribute('checked'));
            $this->assertSame('none', $result->getComputedStyle($flag)['appearance']);
            $this->assertContains('● on ', array_column($result->getDisplayList()->getOperations(), 'text'));
            $this->assertStringContainsString('● on', $paint);
            $this->assertStringNotContainsString('○ off', $paint);
        } elseif ('css-button-label-ancestor-state' === $fixture) {
            $shown = $document->querySelector('hovered' === $variant ? '.label' : '.hint');
            $hidden = $document->querySelector('hovered' === $variant ? '.hint' : '.label');
            $this->assertSame('inline', $result->getComputedStyle($shown)['display']);
            $this->assertNotEmpty($result->getBounds($shown));
            $this->assertSame([], $result->getBounds($hidden));
            $this->assertStringContainsString('hovered' === $variant ? 'Edit ✎' : 'Ok (enter)', $paint);
            $this->assertStringNotContainsString('hovered' === $variant ? '(enter)' : 'Edit', $paint);
        } elseif ('css-button-label-media' === $fixture) {
            $tip = $document->querySelector('#copy .tip');
            $this->assertSame('inline', $result->getComputedStyle($tip)['display']);
            $this->assertNotEmpty($result->getBounds($tip));
            $this->assertStringContainsString('Copy (copied)', $paint);
            foreach ($document->querySelectorAll('.label,.d-none,[hidden]') as $hidden) {
                $this->assertSame([], $result->getBounds($hidden));
            }
            $this->assertStringNotContainsString('Loading', $paint);
        } elseif ('css-button-look' === $fixture) {
            $button = $document->querySelector('.plain');
            $this->assertSame('#2563eb', $result->getComputedStyle($button)['background-color']);
            $this->assertSame('white', $result->getComputedStyle($button)['color']);
            $this->assertStringContainsString('Native', $paint);
            $this->assertStringContainsString('48;2;37;99;235', implode('', $lines));
        } elseif ('css-nesting' === $fixture) {
            $card = $document->querySelector('.card');
            $this->assertSame('green', $result->getComputedStyle($card)['border-top-color']);
            $this->assertSame('cyan', $result->getComputedStyle($card->querySelector('h2'))['color']);
            $this->assertSame('italic', $result->getComputedStyle($card->querySelector('p'))['font-style']);
            $this->assertSame('magenta', $result->getComputedStyle($card->querySelector('footer span'))['color']);
            $this->assertStringContainsString('Nested heading', $paint);
            $this->assertStringContainsString('deeply nested', $paint);
            $this->assertStringContainsString('38;2;0;128;0', implode('', $lines));
        } elseif ('css-opacity-zero' === $fixture) {
            $toggle = $document->querySelector('#toggle');
            $this->assertTrue($session->isChecked($toggle));
            $this->assertSame('0', $result->getComputedStyle($toggle)['opacity']);
            $this->assertNotEmpty($result->getBounds($toggle));
            $this->assertSame('block', $result->getComputedStyle($document->querySelector('.menu'))['display']);
            $this->assertStringContainsString('Home', $paint);
            $this->assertStringContainsString('About', $paint);
            $this->assertStringNotContainsString('ghost', $paint);
            $this->assertStringNotContainsString('A transparent paragraph', $paint);
            $this->assertStringContainsString('Before       after', $paint);
        } elseif (\in_array($fixture, ['css-outline', 'css-quotes-letters'], true)) {
            $input = $document->querySelector('#name');
            $this->assertSame('cyan', $result->getComputedStyle($input)['outline-color'] ?? null);
            $this->assertSame('2px', $result->getComputedStyle($input)['outline-width'] ?? null);
            $this->assertStringContainsString('38;2;0;255;255', implode('', $lines));
            if ('css-quotes-letters' === $fixture) {
                $this->assertStringContainsString('“outer ‘inner’ outer”', $paint);
                $this->assertStringContainsString('« dehors ‹ dedans › dehors »', $paint);
                $this->assertStringContainsString('no quotes', $paint);
            } else {
                $this->assertStringContainsString('an outline around the box', $paint);
            }
        } elseif ('css-overflow-x' === $fixture) {
            $toolbar = $document->querySelector('.toolbar');
            $scroll = $result->getScrollGeometry($toolbar);
            $this->assertNotNull($scroll);
            $this->assertSame(144., $scroll->maxX);
            $this->assertSame(144., $scroll->offsetX);
            $last = $result->getBounds($document->querySelector('#last'))[0];
            $this->assertSame(16., $last->height);
            $this->assertGreaterThanOrEqual($scroll->port->x, $last->x);
            $this->assertLessThanOrEqual($scroll->port->x + $scroll->port->width, $last->x + $last->width);
            $this->assertStringContainsString('[ Export ] [ Print ] [ Close ]', $paint);
        } elseif ('css-positioned-pseudo' === $fixture) {
            $tip = $document->querySelector('#tip');
            $this->assertSame('A tooltip', $tip->getAttribute('data-tip'));
            $bounds = $result->getBounds($tip, 'after');
            $this->assertNotEmpty($bounds);
            $this->assertStringContainsString('tooltip', $paint);
            $this->assertStringContainsString('NEW', $paint);
            $this->assertStringContainsString('Fixed', $paint);
            $this->assertStringContainsString('48;2;0;0;255', implode('', $lines));
        } else {
            $toggle = $document->querySelector('#toggle');
            $this->assertTrue($session->isChecked($toggle));
            $this->assertStringContainsString('Notifications on', $paint);
            $this->assertStringNotContainsString('Skip to content', $paint);
            $this->assertStringNotContainsString('Close', $paint);
            $this->assertStringNotContainsString('Not drawn', $paint);
            $this->assertStringNotContainsString('Folders and files', $paint);
            $this->assertStringContainsString('Before after, like', $paint);
            $this->assertStringContainsString('Search docs', $paint);
            $this->assertStringNotContainsString('Loading', $paint);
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
