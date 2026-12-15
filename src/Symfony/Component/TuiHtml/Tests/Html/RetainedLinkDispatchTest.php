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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedLinkDispatchTest extends TestCase
{
    use DensitiesTrait;

    #[DataProvider('densities')]
    public function testLinkQueriesDoNotActivateAndExplicitPointerDispatchReachesTheSourceAncestor(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="p">Read <a href="https://example.com">the docs</a> or <a href="/blog">the blog</a>.</p>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $tui = new Tui(null, new VirtualTerminal(40, 6));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $paragraph = $view->getById('p');
            $session = $view->getSession();
            $followed = new \ArrayObject();
            $session->on('link', static function (DocumentEvent $event) use ($followed): void {
                $followed->append([$event->target, $event->data['href']]);
            }, $paragraph);
            $link = $view->getElementAt(0, 18);
            $this->assertInstanceOf(\Dom\Element::class, $link);
            $this->assertSame('a', $link->localName);
            $this->assertSame('/blog', $link->getAttribute('href'));
            $this->assertSame([], $followed->getArrayCopy());
            $this->assertNull($session->getFocusedElement());
            $this->assertNull($tui->getFocus());
            $view->getRoot()->handlePointerAt(0, 18, true);
            $this->assertSame([[$link, '/blog']], $followed->getArrayCopy());
            $this->assertSame($link, $session->getFocusedElement());
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $tui->processRender();
            $this->assertSame($paragraph, $view->getElementAt(0, 1));
            $view->getRoot()->handlePointerAt(0, 1, true);
            $this->assertSame([[$link, '/blog']], $followed->getArrayCopy());
            $this->assertSame($link, $view->querySelectorAll('a')[1]);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
