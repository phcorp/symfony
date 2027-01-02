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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;

final class DialogCanvasBackgroundTest extends TestCase
{
    public function testOriginalNoBackdropTitleHasOpaqueSpacesAtBothDensities()
    {
        foreach (['regular', 'condensed'] as $density) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/css-effects.html');
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
            $style = $document->createElement('style');
            $style->textContent = 'html,body{margin:0;padding:0;font-size:16px;line-height:normal;color:default;background-color:transparent}';
            $document->head->prepend($style);
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 16, ['modal' => '#plain', 'density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($document, $session->getDocument());
            $this->assertStringContainsString('No backdrop', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        }
    }

    public function testCanvasFollowsProfileAndAuthorBackgroundsKeepPrecedence()
    {
        foreach (['dark' => '#000000', 'light' => '#ffffff'] as $scheme => $canvas) {
            foreach (['' => $canvas, 'background:none' => null, 'background:transparent' => null, 'background:#334455' => '#334455'] as $author => $expected) {
                $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;color:default}dialog{width:16ch;height:5lh;border:0;padding:0;'.$author.'}dialog::backdrop{background:none}p{margin:0}</style><dialog id="d"><p>Readable title</p></dialog>', \LIBXML_NOERROR);
                [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, ['modal' => '#d', 'scheme' => $scheme], 'light' === $scheme ? '#000000' : '#e5e5e5');
                $this->assertSame([], $unsupported);
                $dialog = $document->querySelector('#d');
                $result = $session->render();
                $bounds = $result->getBounds($dialog)[0];
                $rectangles = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'rectangle' === $operation['type'] && $operation['x'] === $bounds->x && $operation['y'] === $bounds->y && $operation['width'] === $bounds->width && $operation['height'] === $bounds->height));
                if (null === $expected) {
                    $this->assertSame([], $rectangles);
                } else {
                    $this->assertCount(1, $rectangles);
                    $this->assertSame($expected, $rectangles[0]['color']);
                }
                $this->assertStringContainsString('Readable title', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            }
        }
    }

    public function testCanvasAliasAndForcedColorsStillClearUnderlyingInk()
    {
        foreach ([[], ['forced-colors' => true], ['colors' => 0]] as $options) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;color:default}#under{position:absolute;inset:0}dialog{width:16ch;height:5lh;border:0;padding:0}dialog::backdrop{background:none}p{margin:0}</style><div id="under">'.str_repeat('X', 480).'</div><dialog id="d"><p>Clear spaces</p></dialog>', \LIBXML_NOERROR);
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 12, $options + ['modal' => '#d'], '#e5e5e5', static fn (string $name, string $scheme): ?array => 'canvas' === strtolower($name) ? [[17 / 255, 34 / 255, 51 / 255], 1.] : null);
            $this->assertSame([], $unsupported);
            $this->assertStringContainsString('Clear spaces', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            $computed = $session->render()->getComputedStyle($document->querySelector('#d'));
            $this->assertArrayHasKey('background-color', $computed);
            $background = $computed['background-color'];
            $this->assertSame('#112233', $background);
            if ($options) {
                $this->assertStringNotContainsString('48;2;17;34;51', implode('', $lines));
            } else {
                $this->assertStringContainsString('48;2;17;34;51', implode('', $lines));
            }
        }
    }
}
