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
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedLightSchemeDeviceScenarioTest extends TestCase
{
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->noColor ? 'NO_COLOR' : 'NO_COLOR='.$this->noColor);
    }

    #[DataProvider('provideOriginalLightVariants')]
    public function testOriginalLightVariantKeepsItsSourceAndActualPaint(string $fixture, string $selector, string $color, string $label, Density $density)
    {
        if ('html-svg' === $fixture && !class_exists(\GdImage::class)) {
            $this->markTestSkipped('GD is required by the original SVG fixture.');
        }
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/'.$fixture.'.html');
        $options = null;
        foreach (FixtureVariants::fromHtml($html) as [$name,$actual]) {
            if ('light' === $name) {
                $options = $actual;
            }
        }
        $this->assertSame(['scheme' => 'light'], $options);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $nodes = iterator_to_array($document->querySelectorAll('p,div,svg'));
        [$session,$lines,$unsupported] = DocumentScenario::render($document, new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...)), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        $this->assertSame([], $unsupported);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($nodes, iterator_to_array($document->querySelectorAll('p,div,svg')));
        $this->assertSame('light', $session->getContext()->mediaFeatures['prefers-color-scheme']);
        $this->assertSame(['value' => $density->value], $session->getContext()->mediaFeatures['tui-density']);
        $result = $session->render();
        $element = $document->querySelector($selector);
        $this->assertNotNull($element);
        $this->assertSame($color, $result->getComputedStyle($element)['color']);
        $this->assertNotEmpty($result->getBounds($element));
        $physical = implode("\n", $lines);
        $paint = AnsiUtils::stripAnsiCodes($physical);
        $this->assertStringContainsString($label, $paint);
        $ops = $result->getDisplayList()->getOperations();
        $this->assertNotEmpty($ops);
        switch ($fixture) {
            case 'colors':$this->assertStringContainsString('38;2;0;0;255', $physical);
                $this->assertSame('#ffffff', $result->getComputedStyle($document->querySelector('.contrast'))['color']);
                break;
            case 'css-animation':$this->assertSame('0', $result->getComputedStyle($document->querySelector('.slide'))['margin-left']);
                $this->assertStringContainsString('38;2;34;197;94', $physical);
                break;
            case 'css-color-4':$this->assertStringContainsString('38;2;0;0;238', $physical);
                $this->assertSame('#000000', $result->getComputedStyle($document->querySelector('.field'))['color']);
                break;
            case 'css-color-alpha':$this->assertStringContainsString('48;2;255;255;255', $physical);
                $this->assertStringNotContainsString('invisible', $paint);
                break;
            case 'css-color-scheme':$this->assertSame('#ffff00', $result->getComputedStyle($document->querySelector('.always-dark p'))['color']);
                $this->assertSame('#0000ff', $result->getComputedStyle($document->querySelector('.always-light p'))['color']);
                break;
            case 'css-filter':$this->assertStringContainsString('48;2;165;184;239', $physical);
                $this->assertContains('push-filter', array_column($ops, 'type'));
                break;
            case 'css-function':foreach (['b', 'c', 'e'] as $class) {
                $this->assertSame('gray', $result->getComputedStyle($document->querySelector('.'.$class))['color']);
            }break;
            case 'html-meta-color-scheme':$this->assertSame('#ffff00', $result->getComputedStyle($document->querySelector('.dark p'))['color']);
                $this->assertStringContainsString('38;2;0;0;255', $physical);
                break;
            case 'html-svg':$this->assertCount(14, array_filter($ops, static fn ($o) => 'svg' === $o['type']));
                $this->assertStringContainsString('▀', $paint);
                break;
            case 'text-inline':$this->assertStringContainsString('H₂O', $paint);
                $this->assertStringContainsString('UPPER CASE', $paint);
                $this->assertStringContainsString('38;2;0;255;255', $physical);
                break;
        }
    }

    public static function provideOriginalLightVariants(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach ([
                ['colors', '.scheme', '#0000ff', 'light-dark()'],
                ['css-animation', '.live', '#22c55e', 'Live, pulsing green'],
                ['css-color-4', '.system', '#0000ee', 'LinkText on Canvas'],
                ['css-color-alpha', '.muted', 'rgba(255, 255, 255, 0.6)', 'text at 60%, blended over the blue'],
                ['css-color-scheme', 'main>p', '#0000ff', 'Follows the terminal'],
                ['css-filter', '.fade', '#fde047', 'opacity(40%)'],
                ['css-function', '.b', 'gray', 'Default argument'],
                ['html-meta-color-scheme', 'body>p', '#0000ff', 'Blue in both schemes'],
                ['html-svg', '.icon', '#f97316', 'A drawing, 160 by 96 pixels'],
                ['text-inline', '.lead', 'cyan', 'Block hot back to cyan'],
            ] as $row) {
                yield $row[0].'/light/'.$density->value => [...$row, $density];
            }
        }
    }
}
