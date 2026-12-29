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
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ButtonLabelTest extends TestCase
{
    #[DataProvider('provideTallButtons')]
    public function testTheLabelIsInTheMiddleOfTheButton(string $html, float $height)
    {
        $result = $this->render($html);
        $button = $result->getBounds($result->getDocument()->querySelector('button, input'))[0];
        $label = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']))[0];

        $this->assertSame($height, $button->height);
        $this->assertSame($button->y + $button->height / 2, $label['y'] + $label['height'] / 2);
    }

    public static function provideTallButtons(): iterable
    {
        yield 'height' => ['<button style="height: 50px">Go</button>', 50.0];
        yield 'minimum height' => ['<button style="min-height: 50px">Go</button>', 50.0];
        yield 'height and minimum height' => ['<button style="height: 40px; min-height: 60px">Go</button>', 60.0];
        yield 'input' => ['<input type="submit" value="Go" style="height: 50px">', 50.0];
        yield 'block' => ['<button style="display: block; height: 50px">Go</button>', 50.0];
        yield 'positioned' => ['<button style="position: absolute; top: 10px; height: 50px">Go</button>', 50.0];
        yield 'stretched in a flex row' => ['<div style="display: flex; height: 80px"><button>Go</button></div>', 80.0];
        yield 'stretched with a minimum height' => ['<div style="display: flex; height: 80px"><button style="min-height: 50px">Go</button></div>', 80.0];
        yield 'stretched in a grid' => ['<div style="display: grid; grid-template-rows: 80px"><button>Go</button></div>', 80.0];
        yield 'stretched in a grid up to its maximum height' => ['<div style="display: grid; grid-template-rows: 80px"><button style="max-height: 40px">Go</button></div>', 40.0];
        yield 'stretched in a flex row up to its maximum height' => ['<div style="display: flex; height: 80px"><button style="max-height: 40px">Go</button></div>', 40.0];
        yield 'grown in a flex column' => ['<div style="display: flex; flex-direction: column; height: 80px"><button style="flex: 1">Go</button></div>', 80.0];
    }

    public function testALabelTallerThanTheButtonStartsAtItsTop()
    {
        $result = $this->render('<button style="height: 30px">a<br>b<br>c</button>');

        $this->assertSame(4.0, $result->getDisplayList()->getOperations()[1]['y']);
    }

    #[TestWith(['display: block', 24.0])]
    #[TestWith(['display: flow-root', 24.0])]
    #[TestWith(['display: flex', 24.0])]
    #[TestWith(['display: grid', 24.0])]
    #[TestWith(['display: block; width: 100px', 100.0])]
    #[TestWith(['display: block; min-width: 60px', 60.0])]
    #[TestWith(['display: block; width: 100%', 400.0])]
    #[TestWith(['position: absolute; left: 0; right: 0', 400.0])]
    public function testABlockButtonFitsItsLabel(string $style, float $width)
    {
        $result = $this->render('<button style="'.$style.'">Go</button>');

        $this->assertSame($width, $result->getBounds($result->getDocument()->querySelector('button'))[0]->width);
    }

    #[TestWith(['<div style="display: flex; flex-direction: column"><button>Go</button></div>'])]
    #[TestWith(['<div style="display: grid"><button>Go</button></div>'])]
    public function testAButtonIsStretchedAsAnItem(string $html)
    {
        $result = $this->render($html);

        $this->assertSame(400.0, $result->getBounds($result->getDocument()->querySelector('button'))[0]->width);
    }

    public function testABlockButtonIsCenteredByItsMargins()
    {
        $result = $this->render('<button style="display: block; margin: 0 auto">Go</button>');

        $this->assertSame(188.0, $result->getBounds($result->getDocument()->querySelector('button'))[0]->x);
    }

    #[TestWith(['<button style="position: relative; height: 100px; width: 100px"><span style="position: absolute">T</span>Go</button>'])]
    #[TestWith(['<div style="display: flex; height: 100px"><button style="position: relative; width: 100px"><span style="position: absolute">T</span>Go</button></div>'])]
    public function testAnAbsolutelyPositionedChildAtItsStaticPositionMovesWithTheLabel(string $html)
    {
        $texts = array_column(array_filter($this->render($html)->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'y', 'text');

        $this->assertSame($texts['Go'], $texts['T']);
        $this->assertGreaterThan(40.0, $texts['Go']);
    }

    public function testAVerticalButtonIsNotCenteredAlongItsInlineAxis()
    {
        $result = $this->render('<button style="writing-mode: vertical-rl; height: 200px; width: 80px">Go</button>');
        $button = $result->getBounds($result->getDocument()->querySelector('button'))[0];
        $label = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']))[0];

        $this->assertLessThan($button->y + 50, $label['y']);
    }

    private function render(string $html): RenderingResult
    {
        return (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString('<!doctype html><style>button, input { box-sizing: border-box; font: 16px/16px monospace; border: 1px solid; padding: 3px }</style><body>'.$html, \LIBXML_NOERROR), new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''))->render();
    }
}
