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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFragmentEndpointTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testTheOriginalVerticalSourceKeepsItsRequestedAndFinalRowTwenty(Density $density, bool $reduced)
    {
        $lines = implode('', \array_map(static fn (int $i) => "<p>line {$i}</p>", range(1, 20)));
        $html = '<style>#box { overflow: auto; max-height: 4; scroll-behavior: smooth } p, h2 { margin: 0 }</style><div id="box">'.$lines.'<h2 id="end">The end</h2>'.$lines.'</div>';
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $session = $view->getSession();
        $box = $view->getById('box');
        $requested = [];
        $session->on('scroll', static function ($event) use (&$requested, $box): void {
            if ($event->target === $box) {
                $requested[] = $event->data;
            }
        });
        $target = $view->getById('end');
        $widget = $view->getRoot();
        $widget->setMediaContext((new MediaContext())->withDensity($density)->withReducedMotion($reduced));
        $context = new RenderContext(40, 10);
        $widget->render($context);
        $this->assertTrue($session->navigate('#end'));
        $this->assertSame([['x' => 0.0, 'y' => 320.0]], $requested);
        $this->assertSame([0.0, $reduced ? 320.0 : 0.0], $session->getScroll($box));
        if (!$reduced) {
            $session->advance(.075);
            $widget->render($context);
            $this->assertSame([0.0, 240.0], $session->getScroll($box));
            $session->advance(.1);
        }
        $physical = $widget->render($context);
        $buffer = new ScreenBuffer(40, 10);
        $buffer->write("\033[H".implode("\r\n", $physical));
        $this->assertSame('The end', trim(explode("\n", $buffer->getScreen())[0], ' │┃'));
        $this->assertSame(320.0, $session->render()->getScrollGeometry($box)->offsetY);
        $this->assertFalse($session->isAnimating());
        $this->assertCount(1, $requested);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($box, $view->getById('box'));
        $this->assertSame($target, $session->getTarget());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield [$density, false];
            yield [$density, true];
        }
    }
}
