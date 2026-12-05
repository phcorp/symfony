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

final class RetainedAnchorScenarioTest extends TestCase
{
    #[DataProvider('densities')]
    public function testOriginalEnterActionOpensTheMenuUnderItsNamedAnchor(Density $density)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-anchor.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$variant, $settings]) {
            if ('open' === $variant) {
                $options = $settings;
            }
        }
        self::assertSame(['focus' => '#file', 'keys' => 'enter', 'rows' => '10'], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, (int) $options['rows'], $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($source, $document->saveHtml());
        self::assertSame($document, $session->getDocument());
        $file = $document->querySelector('#file');
        $menu = $document->querySelector('#menu');
        self::assertSame($file, $session->getFocusedElement());
        $result = $session->render();
        self::assertSame('block', $result->getComputedStyle($menu)['display']);
        self::assertNotEmpty($result->getBounds($menu));
        $anchor = $result->getBounds($file)[0];
        $popup = $result->getBounds($menu)[0];
        self::assertSame($anchor->x, $popup->x);
        self::assertSame($anchor->y + $anchor->height, $popup->y);
        self::assertGreaterThanOrEqual($anchor->width + 32., $popup->width);
        self::assertSame('blue', $result->getComputedStyle($menu)['background-color']);
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        foreach (['New', 'Open…'] as $label) {
            self::assertStringContainsString($label, $paint);
        }
        self::assertContains('Quit', array_column($result->getDisplayList()->getOperations(), 'text'));
        if (Density::Condensed === $density) {
            self::assertStringContainsString('Quit', $paint);
        } else {
            self::assertGreaterThan($session->getContext()->height, $popup->y + $popup->height);
            self::assertStringNotContainsString('Quit', $paint);
        }
        $session->hidePopover($menu);
        self::assertSame([], $session->render()->getBounds($menu));
        self::assertSame($menu, $document->querySelector('#menu'));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
