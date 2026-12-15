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

final class TextareaColsPreferenceTest extends TestCase
{
    public function testRowsUseTheHtmlIntegerPrefix()
    {
        $session = new HtmlRenderer()->createSession('<textarea rows="3e2"></textarea><textarea rows="3"></textarea>', new RenderingContext(320, 160));
        [$a, $b] = $session->getDocument()->querySelectorAll('textarea');
        $result = $session->render();

        $this->assertSame($result->getBounds($b)[0]->height, $result->getBounds($a)[0]->height);
    }

    #[DataProvider('provideSizes')]
    public function testHtmlColsIsAnIntrinsicPreferenceWithoutInjectingComputedWidth(string $value, int $characters)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}textarea{font:16px/16px monospace;border:0;padding:0}</style><textarea id="field"></textarea>');
        $textarea = $document->querySelector('#field');
        $textarea->setAttribute('cols', $value);
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $result = $session->render();
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($textarea, $document->querySelector('#field'));
        $this->assertSame($source, $document->saveHtml());
        $this->assertArrayNotHasKey('width', $result->getComputedStyle($textarea));
        $this->assertSame(8. * $characters, $result->getBounds($textarea)[0]->width);
    }

    public static function provideSizes(): iterable
    {
        foreach (['30' => 30, '10' => 10, '+10' => 10, ' 10' => 10, "\t+10junk" => 10, '10x' => 10, '10.5' => 10, '00010' => 10, '0' => 20, '-10' => 20, '-0' => 20, '+0' => 20, '' => 20, '0x10' => 20, '١٠' => 20, '2147483648' => 20, '99999999999999999999999999999999999999999' => 20, '1000000' => 1000000, '2147483647' => 2147483647] as $value => $expected) {
            yield 'size '.(string) $value => [(string) $value, $expected];
        }
    }

    public function testAuthoredDimensionsAndContentSizingHaveTheirExistingPrecedence()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>html,body{margin:0}textarea{font:16px/16px monospace;border:0;padding:0}'
            .'#auto{width:auto}#wide{width:30ch}#limits{min-width:12ch;max-width:15ch}#grow{field-sizing:content}'
            .'</style><textarea id="auto" cols="10"></textarea><textarea id="wide" cols="10"></textarea>'
            .'<textarea id="limits" cols="10"></textarea><textarea id="grow" cols="10">Ada</textarea>',
        );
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
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>textarea{font:16px/16px monospace;border:0;padding:0}</style><textarea cols="10"></textarea>', new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $textarea = $session->getDocument()->querySelector('textarea');
        foreach (['10' => 80., '12' => 96., '0' => 160., '10x' => 80.] as $size => $expected) {
            $textarea->setAttribute('cols', (string) $size);
            $result = $session->render();
            $this->assertSame($textarea, $session->getDocument()->querySelector('textarea'));
            $this->assertSame($expected, $result->getBounds($textarea)[0]->width);
            $this->assertArrayNotHasKey('width', $result->getComputedStyle($textarea));
        }
    }

    public function testBogusInputTypeAttributesCannotChangeTextareaPreference()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>textarea{font:16px/16px monospace;border:0;padding:0;width:auto}</style>'
            .'<textarea id="normal" cols="10">Ada</textarea>'
            .'<textarea id="submit" cols="10" type="submit">Ada</textarea>'
            .'<textarea id="checkbox" cols="10" type="checkbox">Ada</textarea>',
            new RenderingContext(1000, 100, null, null, null, new FontStyle('monospace', 16, 16), [], ''),
        );
        $result = $session->render();
        foreach (['normal', 'submit', 'checkbox'] as $id) {
            $element = $session->getDocument()->querySelector('#'.$id);
            $this->assertSame(80., $result->getBounds($element)[0]->width);
            $this->assertSame('auto', $result->getComputedStyle($element)['width']);
        }
    }
}
