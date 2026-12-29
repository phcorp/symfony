<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFragmentScrollRoomTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testScrollPaddingAndMarginsKeepTheOriginalRoom(Density $density)
    {
        $lines = implode('', \array_map(static fn (int $i) => "<p>line {$i}</p>", range(1, 12)));
        $html = '<style>#box { overflow: auto; max-height: 6; scroll-padding-top: 1 } #end { scroll-margin-top: 1 } #field { scroll-margin: 1 0 2 }</style><div id="box"><input id="first" aria-label="First">'.$lines.'<h2 id="end">The end</h2>'.$lines.'<input id="field" aria-label="Field">'.$lines.'</div>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $document = $view->getDocument();
        $before = $document->saveHtml();
        $session = $view->getSession();
        $box = $view->getById('box');
        $end = $view->getById('end');
        $field = $view->getById('field');
        $root = $view->getRoot();
        $root->setMediaContext((new MediaContext())->withDensity($density));
        $context = new RenderContext(40, 12);
        $root->render($context);
        $this->assertTrue($session->navigate('#end'));
        $root->render($context);
        $this->assertSame([0.0, 176.0], $session->getScroll($box));
        $this->assertSame($end, $session->getTarget());
        $session->focus($field);
        $root->render($context);
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame([0.0, 368.0], $session->getScroll($box));
        $this->assertSame($box, $view->getById('box'));
        $this->assertSame($before, $document->saveHtml());
    }
}
