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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ControlContentSizeTest extends TestCase
{
    private const STYLE = '<!doctype html><style>html,body{margin:0}input,textarea,select{font:16px/16px monospace;border:1px solid;padding:3px 4px}</style>';

    #[DataProvider('provideControls')]
    public function testBoxSizingDoesNotChangeTheDefaultSizeOfAControl(string $control, ?float $width, float $height, string $container = '<div>%s</div>')
    {
        foreach (['content-box', 'border-box'] as $sizing) {
            $bounds = $this->bounds('<style>*{box-sizing:'.$sizing.'}</style>'.\sprintf($container, $control));

            $this->assertSame($height, $bounds->height, $sizing);
            if (null !== $width) {
                $this->assertSame($width, $bounds->width, $sizing);
            }
        }
    }

    public static function provideControls(): iterable
    {
        yield 'empty input' => ['<input id="control">', 170., 24.];
        yield 'input' => ['<input id="control" size="10" value="Ada">', 90., 24.];
        yield 'auto input' => ['<input id="control" style="width:auto;height:auto">', 170., 24.];
        yield 'block input' => ['<input id="control" style="display:block">', 170., 24.];
        yield 'color input' => ['<input id="control" type="color">', 66., 24.];
        yield 'color input with a size' => ['<input id="control" type="color" size="30" value="#2563eb">', 66., 24.];
        yield 'textarea' => ['<textarea id="control" rows="3" cols="10"></textarea>', 90., 56.];
        yield 'list' => ['<select id="control" multiple size="3"><option>a<option>b</select>', null, 56.];
        yield 'flex item' => ['<input id="control" size="10">', 90., 24., '<div style="display:flex;align-items:start">%s</div>'];
        yield 'column flex item' => ['<textarea id="control" rows="3" cols="10"></textarea>', 90., 56., '<div style="display:flex;flex-direction:column;align-items:start">%s</div>'];
        yield 'grid item' => ['<textarea id="control" rows="3" cols="10"></textarea>', 90., 56., '<div style="display:grid;justify-items:start">%s</div>'];
        yield 'shrink-to-fit container' => ['<input id="control" size="10">', 90., 24., '<div style="float:left">%s</div>'];
    }

    public function testBoxSizingAppliesToTheSizesOfTheAuthor()
    {
        $bounds = $this->bounds('<input id="control" style="box-sizing:border-box;width:100px;height:30px">');
        $this->assertSame([100., 30.], [$bounds->width, $bounds->height]);

        $bounds = $this->bounds('<textarea id="control" rows="3" style="box-sizing:border-box;width:100%;max-height:40px"></textarea>');
        $this->assertSame([1000., 40.], [$bounds->width, $bounds->height]);

        $bounds = $this->bounds('<textarea id="control" rows="1" cols="1" style="box-sizing:border-box;min-width:60px;min-height:50px"></textarea>');
        $this->assertSame([60., 50.], [$bounds->width, $bounds->height]);
    }

    private function bounds(string $html): Rect
    {
        $session = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString(self::STYLE.$html), new RenderingContext(1000, 400, null, null, null, new FontStyle('monospace', 16, 16), [], ''));

        return $session->render()->getBounds($session->getDocument()->getElementById('control'))[0];
    }
}
