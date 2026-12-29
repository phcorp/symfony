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

final class RetainedTextareaRowsTest extends TestCase
{
    public function testOriginalRowsSourceUsesCoreFixedDefaultsAndExplicitContentSizing()
    {
        $this->assertOriginalRows('', ['fixed' => 2., 'grow' => 5., 'free' => 2.]);
    }

    public function testAuthoredRulesAddTheirOwnRowsWithoutRestoringImplicitWidgetChrome()
    {
        $this->assertOriginalRows('textarea { box-sizing: content-box; border-block: 1px solid; padding: 0 }', ['fixed' => 4., 'grow' => 7., 'free' => 4.]);
    }

    private function assertOriginalRows(string $observer, array $expected): void
    {
        $text = "one\ntwo\nthree\nfour\nfive";
        $html = '<style>.grow { field-sizing: content }</style><textarea id="fixed" rows="2" aria-label="a">'.$text.'</textarea><textarea id="grow" class="grow" rows="2" aria-label="b">'.$text.'</textarea><textarea id="free" aria-label="c">'.$text.'</textarea>';
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal;color:default}'.$observer.'</style>'.$html);
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 40, 30, ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($document, $session->getDocument());
            $this->assertSame($source, $document->saveHtml());
            $result = $session->render();
            $paint = \array_map(AnsiUtils::stripAnsiCodes(...), $lines);
            foreach ($expected as $id => $rows) {
                $element = $document->querySelector('#'.$id);
                $this->assertSame($text, $session->getValue($element));
                $this->assertSame($text, $element->textContent);
                $bounds = $result->getBounds($element)[0];
                $this->assertSame($rows * 16, $bounds->height, $density.' '.$id);
                $region = [];
                for ($row = (int) ($bounds->y / 16); $row < ($bounds->y + $bounds->height) / 16; ++$row) {
                    $region[] = mb_substr($paint[$row], (int) ($bounds->x / 8), (int) ($bounds->width / 8));
                }
                $this->assertStringContainsString('one', implode("\n", $region));
                $this->assertStringContainsString('two', implode("\n", $region));
                if ('grow' === $id) {
                    $this->assertStringContainsString('five', implode("\n", $region));
                } else {
                    $this->assertStringNotContainsString('five', implode("\n", $region));
                }
            }
        }
    }
}
