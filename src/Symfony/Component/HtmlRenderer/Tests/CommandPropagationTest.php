<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class CommandPropagationTest extends TestCase
{
    #[DataProvider('nativeActions')]
    public function testCommandCancellationMatchesChromeWithoutDisablingPropagationControl(array $scene)
    {
        [$width, $height, $dpr] = $scene['viewport'];
        $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.file_get_contents(__DIR__.'/Fixtures/OriginalPopover.html'));
        $probe = $document->createElement('style');
        $probe->textContent = 'dialog{--retained-modal:no}dialog:modal{--retained-modal:yes}';
        $document->head->appendChild($probe);
        $source = $document->saveHtml();
        $dialog = $document->getElementById('d');
        $session = new HtmlRenderer()->createSession($document, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $events = [];
        $session->on('command', static function (DocumentEvent $event) use ($scene, &$events): void {
            if ('stopPropagation' === $scene['action']) {
                $event->stopPropagation();
            } elseif ('preventDefault' === $scene['action']) {
                $event->preventDefault();
            }
            $events[] = [$event->type, $event->target->id, $event->data['command'], $event->data['source']->id, $event->isDefaultPrevented()];
        }, $dialog);
        $observed = 0;
        $session->on('command', static function () use (&$observed): void { ++$observed; });
        $session->activate($document->getElementById('o'));
        $this->assertSame($scene['open'], $dialog->hasAttribute('open'));
        $this->assertSame($scene['modal'] ? 'yes' : 'no', $session->render()->getComputedStyle($dialog)['--retained-modal']);
        $expected = \array_map(static fn (array $event): array => [$event['type'], $event['target'], $event['command'], $event['source'], $event['defaultPrevented']], $scene['events']);
        $this->assertSame($expected, $events);
        $this->assertSame('stopPropagation' === $scene['action'] ? 0 : 1, $observed);
        $this->assertSame($dialog, $document->getElementById('d'));
        $copy = $document->cloneNode(true);
        $this->assertInstanceOf(\Dom\HTMLDocument::class, $copy);
        $copy->querySelector('#d')->removeAttribute('open');
        $this->assertSame($source, $copy->saveHtml());
    }

    public static function nativeActions(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/Fixtures/PopoverCommandNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['records'] as $scene) {
            yield $scene['action'].' '.implode('x', $scene['viewport']) => [$scene];
        }
    }
}
