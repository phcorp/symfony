<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SelectPickerWidthTest extends TestCase
{
    public function testThePickerIsAsWideAsItsSelectBordersAndPaddingIncluded()
    {
        // Like the base-select ::picker(select) of Chrome: box-sizing: border-box; min-inline-size: anchor-size(self-inline)
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0;font:16px/16px monospace}select{width:200px}select::picker(select){padding-right:16px}</style><select><option>Apple</option><option selected>Banana</option></select>', new RenderingContext(480, 320));
        $select = $session->getDocument()->querySelector('select');
        $session->showPicker($select);
        $result = $session->render();
        $box = $result->getBounds($select)[0];
        $picker = $result->getBounds($select, 'picker')[0];
        $this->assertSame([$box->x, $box->width], [$picker->x, $picker->width]);
        $this->assertSame($box->y + $box->height, $picker->y);
    }

    public function testADropdownIsAsWideAsItsWidestOptionHiddenOrNot()
    {
        // Chrome, Menlo, appearance none, no padding or border: 14.13 cells for 14 characters, 21.13 with a hidden option of 21
        $context = new RenderingContext(480, 320, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16));
        $result = new HtmlRenderer()->render('<!doctype html><style>body{margin:0}select{font:inherit;appearance:none;padding:0;border:0}</style><select><option>E</option><option>EnglishEnglish</option></select><i>x</i>', $context);
        $this->assertSame(112.0, $result->getBounds($result->getDocument()->querySelector('select'))[0]->width);
        $this->assertSame(112.0, $result->getBounds($result->getDocument()->querySelector('i'))[0]->x);

        $result = new HtmlRenderer()->render('<!doctype html><style>body{margin:0}select{font:inherit;appearance:none;padding:0;border:0}</style><select><option>EnglishEnglish</option><option selected>E</option><option hidden>EnglishEnglishEnglish</option><option disabled>Eng</option></select>', $context);
        $this->assertSame(168.0, $result->getBounds($result->getDocument()->querySelector('select'))[0]->width);
    }

    public function testLogicalSizesOfThePickerOverrideItsMinimum()
    {
        // Chrome: with min-inline-size: 0 the picker takes its own width, 12 cells for 12ch
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0;font:16px/16px monospace}select{width:200px}select::picker(select){width:96px;min-inline-size:0}</style><select><option>Apple</option><option selected>Banana</option></select>', new RenderingContext(480, 320));
        $select = $session->getDocument()->querySelector('select');
        $session->showPicker($select);
        $this->assertSame(96.0, $session->render()->getBounds($select, 'picker')[0]->width);
    }
}
