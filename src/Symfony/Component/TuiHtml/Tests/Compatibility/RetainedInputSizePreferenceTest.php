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

final class RetainedInputSizePreferenceTest extends TestCase
{
    public function testOriginalSizeHintKeepsElevenColumnsWhileAuthorWidthAndCheckboxPolicyWin()
    {
        $html = '<style>.wide { width: 30ch }</style><input id="short" size="10" aria-label="a"><input id="wide" class="wide" size="10" aria-label="b"><input id="box" type="checkbox" size="10">';
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal;color:default}</style>'.$html);
            $source = $document->saveHtml();
            [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 80, 10, ['density' => $density], '#e5e5e5');
            $this->assertSame([], $unsupported);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($document, $session->getDocument());
            $result = $session->render();
            foreach (['short' => 11., 'wide' => 30., 'box' => 3.] as $id => $columns) {
                $input = $document->querySelector('#'.$id);
                $this->assertSame($columns * 8, $result->getBounds($input)[0]->width, $density.' '.$id);
            }
            $this->assertArrayNotHasKey('width', $result->getComputedStyle($document->querySelector('#short')));
            $this->assertSame('30ch', $result->getComputedStyle($document->querySelector('#wide'))['width']);
            $this->assertStringContainsString('[ ]', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
            $this->assertStringStartsWith('>'.str_repeat(' ', 10).'>'.str_repeat(' ', 29).'[ ]', AnsiUtils::stripAnsiCodes($lines[0]));
        }
    }

    public function testContentSizingIgnoresSizeAndExplicitAutoUsesTheHint()
    {
        foreach (['regular', 'condensed'] as $density) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font-size:16px;line-height:normal;color:default}#auto{width:auto}#grow{field-sizing:content}</style><input id="auto" size="10" value="Ada"><input id="grow" size="10" value="Ada"><input id="default"><input id="number" type="number" size="10">');
            [$session, $lines] = DocumentScenario::render($document, new ResourceLoader(), 80, 10, ['density' => $density], '#e5e5e5');
            $result = $session->render();
            $this->assertSame(88., $result->getBounds($document->querySelector('#auto'))[0]->width);
            $this->assertSame(184., $result->getBounds($document->querySelector('#default'))[0]->width);
            $this->assertSame(184., $result->getBounds($document->querySelector('#number'))[0]->width);
            $this->assertLessThan(88., $result->getBounds($document->querySelector('#grow'))[0]->width);
            $this->assertStringContainsString('Ada', AnsiUtils::stripAnsiCodes(implode("\n", $lines)));
        }
    }
}
