<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InputSizePreferenceTest extends TestCase
{
    #[DataProvider('provideSizes')]
    public function testHtmlSizeIsAnIntrinsicPreferenceWithoutInjectingComputedWidth(string $value, int $characters)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}input{font:16px/16px monospace;border:0;padding:0}</style><input id="field">');
        $input = $document->querySelector('#field');
        $input->setAttribute('size', $value);
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $result = $session->render();
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($input, $document->querySelector('#field'));
        $this->assertSame($source, $document->saveHtml());
        $this->assertArrayNotHasKey('width', $result->getComputedStyle($input));
        $this->assertSame(8. * $characters, $result->getBounds($input)[0]->width);
    }

    public static function provideSizes(): iterable
    {
        foreach (['10' => 10, '+10' => 10, ' 10' => 10, "\t+10junk" => 10, '10x' => 10, '10.5' => 10, '00010' => 10, '0' => 20, '-10' => 20, '-0' => 20, '+0' => 20, '' => 20, '0x10' => 20, '١٠' => 20, '2147483648' => 20, '99999999999999999999999999999999999999999' => 20, '1000000' => 1000000, '2147483647' => 2147483647] as $value => $expected) {
            yield 'size '.(string) $value => [(string) $value, $expected];
        }
    }

    public function testEligibleTextStatesAndUnknownFallbackUseSizeButOtherStatesKeepTheirPriorGeometry()
    {
        foreach (['text', 'search', 'tel', 'url', 'email', 'password', 'unknown', 'TEXT', 'number', 'checkbox', 'radio', 'range', 'color', 'file', 'date', 'button', 'submit', 'reset'] as $type) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}input{font:16px/16px monospace;border:0;padding:0}</style><input id="a" type="'.$type.'" size="10"><input id="b" type="'.$type.'">');
            $session = (new HtmlRenderer())->createSession($document, new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $result = $session->render();
            $a = $result->getBounds($document->querySelector('#a'))[0];
            $b = $result->getBounds($document->querySelector('#b'))[0];
            if (\in_array(strtolower($type), ['text', 'search', 'tel', 'url', 'email', 'password', 'unknown'], true)) {
                $this->assertSame(80., $a->width, $type);
                $this->assertSame(160., $b->width, $type);
            } else {
                $this->assertSame($b->width, $a->width, $type);
                $this->assertSame($b->height, $a->height, $type);
            }
        }
    }

    public function testAuthoredDimensionsAndContentSizingHaveTheirExistingPrecedence()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}input{font:16px/16px monospace;border:0;padding:0}#auto{width:auto}#wide{width:30ch}#limits{min-width:12ch;max-width:15ch}#grow{field-sizing:content}</style><input id="auto" size="10"><input id="wide" size="10"><input id="limits" size="10"><input id="grow" size="10" value="Ada">');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $result = $session->render();
        foreach (['auto' => 80., 'wide' => 240., 'limits' => 96., 'grow' => 24.] as $id => $width) {
            $this->assertSame($width, $result->getBounds($document->querySelector('#'.$id))[0]->width, $id);
        }
        $this->assertSame('auto', $result->getComputedStyle($document->querySelector('#auto'))['width']);
        $this->assertSame('30ch', $result->getComputedStyle($document->querySelector('#wide'))['width']);
    }

    public function testMutatingTheHintRecomputesTheSameNativeOwnerWithoutMakingItCssWidth()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>input{font:16px/16px monospace;border:0;padding:0}</style><input size="10">', new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $input = $session->getDocument()->querySelector('input');
        foreach (['10' => 80., '12' => 96., '0' => 160., '10x' => 80.] as $size => $expected) {
            $input->setAttribute('size', (string) $size);
            $result = $session->render();
            $this->assertSame($input, $session->getDocument()->querySelector('input'));
            $this->assertSame($expected, $result->getBounds($input)[0]->width);
            $this->assertArrayNotHasKey('width', $result->getComputedStyle($input));
        }
    }
}
