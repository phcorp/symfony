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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\HtmlUserAgent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ControlBaselineTest extends TestCase
{
    #[TestWith(['<input type="button" value="Go">'])]
    #[TestWith(['<input type="submit">'])]
    #[TestWith(['<input type="RESET" value="Go">'])]
    #[TestWith(['<input type="button">'])]
    #[TestWith(['<button style="overflow: hidden">Go</button>'])]
    #[TestWith(['<input value="Go">'])]
    public function testButtonsAlignByTheirText(string $control)
    {
        $result = $this->render('<style>input, button { font: 16px/16px monospace; border: 1px solid; padding: 3px 4px }</style><p>text <button>Go</button> '.$control.'</p>');
        $controls = $result->getDocument()->querySelectorAll('p > *');

        $this->assertSame($result->getBounds($controls->item(0))[0]->y, $result->getBounds($controls->item(1))[0]->y);
    }

    #[TestWith(['<select><option>a</select>', 120.0])]
    #[TestWith(['<select multiple><option>a</select>', 120.0])]
    #[TestWith(['<input type="search">', 120.0])]
    #[TestWith(['<input type="submit">', 120.0])]
    #[TestWith(['<progress></progress>', 120.0])]
    #[TestWith(['<meter></meter>', 120.0])]
    #[TestWith(['<input>', 130.0])]
    #[TestWith(['<textarea></textarea>', 130.0])]
    public function testTheWidthOfSomeControlsIncludesTheirPadding(string $control, float $width)
    {
        $result = $this->render('<style>'.HtmlUserAgent::DOCUMENT.' p > * { width: 120px; border: 1px solid; padding: 3px 4px }</style><p>'.$control.'</p>');

        $this->assertSame($width, $result->getBounds($result->getDocument()->querySelector('p > *'))[0]->width);
    }

    private function render(string $html): \Symfony\Component\HtmlRenderer\RenderingResult
    {
        return (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString('<!doctype html>'.$html, \LIBXML_NOERROR), new RenderingContext(600, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''))->render();
    }
}
