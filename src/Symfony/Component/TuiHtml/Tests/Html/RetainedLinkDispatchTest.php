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
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedLinkDispatchTest extends TestCase
{
    #[DataProvider('densities')]
    public function testLinkQueriesDoNotActivateAndExplicitPointerDispatchReachesTheSourceAncestor(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="p">Read <a href="https://example.com">the docs</a> or <a href="/blog">the blog</a>.</p>');
        $view->getRoot()->setMediaContext(new MediaContext(40, 6)->withDensity($density));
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
            $link = $view->elementAt(0, 18);
            self::assertInstanceOf(\Dom\Element::class, $link);
            self::assertSame('a', $link->localName);
            self::assertSame('/blog', $link->getAttribute('href'));
            self::assertSame([], $followed->getArrayCopy());
            self::assertNull($session->getFocusedElement());
            self::assertNull($tui->getFocus());
            $view->getRoot()->handlePointer(0, 18, true);
            self::assertSame([[$link, '/blog']], $followed->getArrayCopy());
            self::assertSame($link, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            $tui->processRender();
            self::assertSame($paragraph, $view->elementAt(0, 1));
            $view->getRoot()->handlePointer(0, 1, true);
            self::assertSame([[$link, '/blog']], $followed->getArrayCopy());
            self::assertSame($link, $view->querySelectorAll('a')[1]);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
