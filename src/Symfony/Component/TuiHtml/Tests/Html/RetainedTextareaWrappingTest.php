<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedTextareaWrappingTest extends TestCase
{
    #[DataProvider('wrappingScenes')]
    public function testOriginalHtmlAndAuthoredWrappingKeepTheirVisibleContent(string $css, string $html, array $expected, Density $density, int $scale)
    {
        $view = $this->create($css, $html, $density, $scale);
        $source = $view->getDocument()->saveHtml();
        $rows = $this->contentRows($view, $scale);
        $this->assertSame($expected, array_values(array_filter($rows, static fn (string $row): bool => '' !== $row)));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('devices')]
    public function testHorizontalScrollingFollowsEndAndHomeWithoutMovingSourceText(Density $density, int $scale)
    {
        $view = $this->create('', '<textarea id="t" wrap="off"></textarea>', $density, $scale);
        $session = $view->getSession();
        $textarea = $view->getById('t');
        $source = $view->getDocument()->saveHtml();
        $value = "abcdefghijklmno\nxy";
        $session->setValue($textarea, $value);
        $session->focus($textarea);
        $this->assertSame([18, 18], $session->getTextSelection($textarea));
        $this->assertSame(['abcdefghij', 'xy'], $this->contentRows($view, $scale));
        $session->handleKey(new KeyboardEvent('ArrowUp'));
        $session->handleKey(new KeyboardEvent('End'));
        $this->assertSame([15, 15], $session->getTextSelection($textarea));
        $this->assertSame(['ghijklmno', ''], $this->contentRows($view, $scale));
        $this->assertSame([48.0 * $scale, 0.0], $session->getScroll($textarea));
        $session->handleKey(new KeyboardEvent('Home'));
        $this->assertSame([0, 0], $session->getTextSelection($textarea));
        $this->assertSame(['abcdefghij', 'xy'], $this->contentRows($view, $scale));
        $this->assertSame([0.0, 0.0], $session->getScroll($textarea));
        $this->assertSame($value, $session->getValue($textarea));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('devices')]
    public function testWideGlyphCutAtTheLeftScrollEdgeKeepsItsRemainingCellBlank(Density $density, int $scale)
    {
        $view = $this->create('', '<textarea id="t" wrap="off"></textarea>', $density, $scale);
        $session = $view->getSession();
        $textarea = $view->getById('t');
        $source = $view->getDocument()->saveHtml();
        $session->setValue($textarea, 'a日本語のテキスト');
        $session->focus($textarea);
        $session->handleKey(new KeyboardEvent('End'));
        $this->assertSame(' テキスト', $this->contentRows($view, $scale)[0]);
        $this->assertSame([64.0 * $scale, 0.0], $session->getScroll($textarea));
        $this->assertSame('a日本語のテキスト', $session->getValue($textarea));
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function wrappingScenes(): iterable
    {
        $text = 'one two three four';
        $scenes = [
            ['', '<textarea id="t" aria-label="t">'.$text.'</textarea>', ['one two', 'three four']],
            ['div { white-space: nowrap }', '<div><textarea id="t" aria-label="t">'.$text.'</textarea></div>', ['one two', 'three four']],
            ['', '<textarea id="t" wrap="off" aria-label="t">'.$text."\nsecond</textarea>", ['one two th', 'second']],
            ['', '<textarea id="t" wrap="OFF" aria-label="t">'.$text.'</textarea>', ['one two th']],
            ['textarea { white-space: pre }', '<textarea id="t" aria-label="t">'.$text.'</textarea>', ['one two th']],
            ['textarea { white-space: pre-wrap }', '<textarea id="t" wrap="off" aria-label="t">'.$text.'</textarea>', ['one two', 'three four']],
        ];
        foreach ($scenes as $index => $scene) {
            foreach (self::devices() as $device => $profile) {
                yield $index.' '.$device => [...$scene, ...$profile];
            }
        }
    }

    public static function devices(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function create(string $css, string $html, Density $density, int $scale): HtmlView
    {
        $viewport = 'textarea{box-sizing:content-box;width:10ch;height:2lh;padding:0;border:0;margin:0;font:16px/16px monospace;scrollbar-width:none}';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>'.$viewport.$css.'</style>'.$html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));

        $view->getRoot()->render(new RenderContext(14, 8));

        return $view;
    }

    private function contentRows(HtmlView $view, int $scale): array
    {
        $lines = $view->getRoot()->render(new RenderContext(14, 8));
        $result = $view->getSession()->render();
        $textarea = $view->getById('t');
        $geometry = $result->getScrollGeometry($textarea);
        $this->assertNotNull($geometry);
        $port = $geometry->port;
        $this->assertSame([80.0 * $scale, 32.0 * $scale], [$port->width, $port->height]);
        $left = (int) round($port->x / (8 * $scale));
        $top = (int) round($port->y / (16 * $scale));
        $rows = [];
        for ($row = $top; $row < $top + 2; ++$row) {
            $rows[] = rtrim(AnsiUtils::stripAnsiCodes(AnsiUtils::sliceByColumn($lines[$row] ?? '', $left, 10)));
        }

        return $rows;
    }
}
