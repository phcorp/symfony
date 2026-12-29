<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedBorderCascadeTest extends TestCase
{
    public function testExpandedBorderAndMarginsKeepTheirComputedAndUsedValues()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><div style="border:1px solid;margin:10px;margin-left:20px;flex-grow:initial"></div>', new RenderingContext(640, 480));
        $div = $session->getDocument()->querySelector('div');
        $first = $session->render();
        $style = $first->getComputedStyle($div);
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $this->assertSame('1px', $style['border-'.$edge.'-width']);
            $this->assertSame('solid', $style['border-'.$edge.'-style']);
        }
        $this->assertSame('10px', $style['margin-top']);
        $this->assertSame('20px', $style['margin-left']);
        $this->assertSame('10px', $style['margin-right']);
        $this->assertArrayNotHasKey('flex-grow', $style);
        $resolver = new StyleResolver();
        $resolver->resolve($session->getDocument(), 640, 480);
        $this->assertSame('initial', $resolver->getCascadeRecord($div)['declarations']['flex-grow']['value']);
        $this->assertSame(2.0, $first->getBounds($div)[0]->height);
        $this->assertSame($first, $session->render());
        $div->setAttribute('style', 'border:1px solid;margin:10px;margin-left:30px;flex-grow:initial');
        $changed = $session->render();
        $this->assertNotSame($first, $changed);
        $this->assertSame('30px', $changed->getComputedStyle($div)['margin-left']);
        $this->assertSame(2.0, $changed->getBounds($div)[0]->height);
        $this->assertSame($div, $session->getDocument()->querySelector('div'));
    }

    #[DataProvider('omittedColors')]
    public function testOmittedShorthandColorsResetEarlierDeclarations(string $css)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><p>text</p>');
        $source = $document->saveHtml();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 640, 480);
        $p = $document->querySelector('p');
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $this->assertSame('#000000', $styles[$p]['border-'.$edge.'-color']);
            $this->assertSame('2px', $styles[$p]['border-'.$edge.'-width']);
            $this->assertSame('dashed', $styles[$p]['border-'.$edge.'-style']);
        }
        $record = $resolver->getCascadeRecord($p);
        $this->assertTrue($record['declarations']['border-top-color']['implicit']);
        $this->assertSame('red', $record['declarations']['border-top-color']['explicit-candidate'][0]);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testExplicitCurrentColorKeepsItsOwnCascadeProvenance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:blue;border-color:red;border:1px solid currentColor}</style><p>text</p>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 640, 480);
        $p = $document->querySelector('p');
        foreach (['top', 'right', 'bottom', 'left'] as $edge) {
            $this->assertSame('blue', $styles[$p]['border-'.$edge.'-color']);
        }
        $record = $resolver->getCascadeRecord($p);
        $this->assertFalse($record['declarations']['border-top-color']['implicit']);
        $this->assertNull($record['declarations']['border-top-color']['explicit-candidate']);
    }

    #[DataProvider('nativeScenes')]
    public function testComputedBordersMatchChrome(array $scene, array $reference)
    {
        [$width, $height] = $reference['viewport'];
        $session = new HtmlRenderer()->createSession($scene['html'], new RenderingContext($width, $height));
        $element = $session->getDocument()->querySelector($scene['selector']);
        $result = $session->render();
        $style = $result->getComputedStyle($element);
        foreach ($reference['styles'] as $property => $expected) {
            if ('flex-grow' === $property || 'expanded' !== $scene['name'] && str_starts_with($property, 'margin-')) {
                continue;
            }
            $actual = $style[$property];
            if (str_ends_with($property, '-color')) {
                $actual = match ($actual) {
                    '#000000' => 'rgb(0, 0, 0)',
                    'blue' => 'rgb(0, 0, 255)',
                    default => $actual,
                };
            }
            $this->assertSame($expected, $actual, $property);
        }
        if ('flex initial' === $scene['name']) {
            $this->assertSame((float) $reference['width'], $result->getBounds($element)[0]->width);
        }
        if ('expanded' === $scene['name']) {
            $this->assertSame((float) $reference['height'], $result->getBounds($element)[0]->height);
        }
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/BorderCascadeNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $index => $record) {
            yield $record['name'].' '.$index => [$scenes[$record['name']], $record];
        }
    }

    public static function omittedColors(): iterable
    {
        yield 'source order' => ['p{border-color:red;border:1px solid;border:2px dashed}'];
        yield 'important' => ['p{border-color:red!important;border:1px solid!important;border:2px dashed!important}'];
        yield 'layers' => ['@layer base{p{border-color:red}}p{border:1px solid;border:2px dashed}'];
    }
}
