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
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class PointerDefaultFocusTest extends TestCase
{
    #[DataProvider('providePointerCases')]
    public function testPhysicalFocusAndClickCancellationFollowTheBrowser(array $case, string $html)
    {
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(400, 900));
        $document = $session->getDocument();
        $target = isset($case['selector']) ? $document->querySelector($case['selector']) : $document->getElementById($case['target']);
        $checkbox = $document->querySelector('#c,input[type="checkbox"]');
        if ($case['modal'] ?? false) {
            $session->showModal($document->getElementById('dlg'));
        }
        if (!($case['noInitial'] ?? false)) {
            $session->focus($document->getElementById($case['initialFocus'] ?? 'before'));
        }
        foreach (['pointerdown', 'pointerup', 'click', 'focus'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use ($case, $target, $session): void {
                if ($event->type === $case['cancel'] && ($event->target === $target || $target->contains($event->target))) {
                    $event->preventDefault();
                }
                if ($event->type === ($case['callbackType'] ?? null) && ($event->target === $target || $target->contains($event->target))) {
                    if ('focus-before' === $case['callbackAction']) {
                        $session->focus($session->getDocument()->getElementById('before'));
                    } elseif ('disable' === $case['callbackAction']) {
                        $target->setAttribute('disabled', '');
                    } elseif ('remove' === $case['callbackAction']) {
                        $target->remove();
                    } elseif ('show-modal' === $case['callbackAction']) {
                        $session->showModal($session->getDocument()->getElementById('dlg'));
                    }
                }
            });
        }
        $clicks = [];
        $session->on('click', static function (DocumentEvent $event) use ($session, $checkbox, &$clicks): void {
            $clicks[] = ['element' => $event->target, 'focused' => self::focused($session), 'checked' => $session->isChecked($checkbox)];
        });
        $point = isset($case['pointSelector']) ? $document->getElementById($case['pointSelector']) : $target;
        $bounds = $session->render()->getBounds($point)[0];
        $x = $bounds->x + ($case['offset'][0] ?? $bounds->width / 2);
        $y = $bounds->y + ($case['offset'][1] ?? $bounds->height / 2);
        $source = $document->saveHtml();
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $this->assertSame($case['expected']['down'], self::focused($session), 'Focus after the physical press.');
        if (\in_array($case['callbackAction'] ?? null, ['disable', 'remove'], true)) {
            $source = $document->saveHtml();
            $this->assertTrue('disable' === $case['callbackAction'] ? $target->hasAttribute('disabled') : !$target->isConnected);
        }
        $session->handlePointer(new PointerEvent('up', $x, $y));
        $this->assertSame($case['expected']['after'], self::focused($session));
        $this->assertSame($case['expected']['checked'], $session->isChecked($checkbox));
        foreach ($case['expected']['radios'] as [$id, $checked]) {
            $this->assertSame($checked, $session->isChecked($document->getElementById($id)));
        }
        if (!($case['focusOnly'] ?? false)) {
            $this->assertCount(\count($case['expected']['clicks']), $clicks);
            foreach ($case['expected']['clicks'] as $i => $expected) {
                if ('b' === $case['target']) {
                    $this->assertTrue($target === $clicks[$i]['element'] || $target->contains($clicks[$i]['element']));
                } else {
                    $this->assertSame($expected['target'], $clicks[$i]['element']->getAttribute('id') ?: $clicks[$i]['element']->localName);
                }
                $this->assertSame($expected['focused'], $clicks[$i]['focused']);
                $this->assertSame($expected['checked'], $clicks[$i]['checked']);
            }
        }
        if ('show-modal' === ($case['callbackAction'] ?? null)) {
            $this->assertTrue($document->getElementById('dlg')->hasAttribute('open'));
            $source = str_replace('<dialog id="dlg">', '<dialog id="dlg" open="">', $source);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function providePointerCases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/PointerDefaultFocus.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            yield $case['target'].' '.($case['cancel'] ?? 'allowed').(($case['modal'] ?? false) ? ' modal' : '').(isset($case['callbackType']) ? ' '.$case['callbackType'].' '.$case['callbackAction'] : '') => [$case, $case['literal'] ? $fixture['literalHtml'] : $fixture['html']];
        }
    }

    public function testExplicitProgrammaticActivationAndFocusKeepTheirContracts()
    {
        foreach (['p', 'b', 'c'] as $id) {
            $session = new HtmlRenderer()->createSession('<input id="before"><p id="p">Plain</p><button id="b">Button</button><input id="c" type="checkbox">', new RenderingContext(300, 200));
            $document = $session->getDocument();
            $session->focus($document->getElementById('before'));
            $during = [];
            $session->on('click', static function () use ($session, &$during): void { $during[] = self::focused($session); });
            $session->activate($document->getElementById($id));
            $this->assertSame(['before'], $during);
            $this->assertSame($id, self::focused($session));
            $session->focus($document->getElementById('p'));
            $this->assertSame('p', self::focused($session));
        }
    }

    #[DataProvider('provideReentrantFocusCases')]
    public function testPhysicalReleaseDoesNotOverwriteListenerFocus(string $type, string $id)
    {
        $session = new HtmlRenderer()->createSession('<input id="before"><button id="b">Button</button><input id="c" type="checkbox"><input id="other">', new RenderingContext(300, 200));
        $document = $session->getDocument();
        $target = $document->getElementById($id);
        $other = $document->getElementById('other');
        $session->focus($document->getElementById('before'));
        $session->on($type, static function (DocumentEvent $event) use ($session, $target, $other): void {
            if ($event->target === $target) {
                $session->focus($other);
            }
        });
        $bounds = $session->render()->getBounds($target)[0];
        $x = $bounds->x + $bounds->width / 2;
        $y = $bounds->y + $bounds->height / 2;
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $session->handlePointer(new PointerEvent('up', $x, $y));
        $this->assertSame($other, $session->getFocusedElement());
        if ('c' === $id) {
            $this->assertTrue($session->isChecked($target));
        }
    }

    public static function provideReentrantFocusCases(): iterable
    {
        foreach (['focus', 'click'] as $type) {
            foreach (['b', 'c'] as $id) {
                yield $type.' '.$id => [$type, $id];
            }
        }
    }

    #[DataProvider('provideThrowStages')]
    public function testThrowingListenersReleasePhysicalPressCapture(string $stage)
    {
        $session = new HtmlRenderer()->createSession('<style>input:active{--pressed:on}</style><input type="checkbox">', new RenderingContext(300, 200));
        $input = $session->getDocument()->querySelector('input');
        $clicks = 0;
        $session->on('click', static function () use (&$clicks): void { ++$clicks; });
        $unsubscribe = $session->on($stage, static function (): void { throw new \RuntimeException('Listener stopped the gesture.'); });
        $bounds = $session->render()->getBounds($input)[0];
        $x = $bounds->x + $bounds->width / 2;
        $y = $bounds->y + $bounds->height / 2;
        try {
            $session->handlePointer(new PointerEvent('down', $x, $y));
            $session->handlePointer(new PointerEvent('up', $x, $y));
            $this->fail('The listener must propagate its exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Listener stopped the gesture.', $e->getMessage());
        }
        $unsubscribe();
        $session->handlePointer(new PointerEvent('up', $x, $y));
        $this->assertSame('click' === $stage ? 1 : 0, $clicks);
        $this->assertSame('click' === $stage, $session->isChecked($input));
        $this->assertArrayNotHasKey('--pressed', $session->render()->getComputedStyle($input));
    }

    public static function provideThrowStages(): iterable
    {
        yield 'pointerdown' => ['pointerdown'];
        yield 'focus' => ['focus'];
        yield 'click' => ['click'];
    }

    public function testNestedProgrammaticActivationKeepsItsOwnFocusContract()
    {
        $session = new HtmlRenderer()->createSession('<input id="before"><button id="b">Button</button><input id="c" type="checkbox">', new RenderingContext(300, 200));
        $document = $session->getDocument();
        $button = $document->getElementById('b');
        $checkbox = $document->getElementById('c');
        $session->focus($document->getElementById('before'));
        $clicks = [];
        $session->on('click', static function (DocumentEvent $event) use ($session, $button, $checkbox, &$clicks): void {
            $clicks[] = [$event->target, $session->getFocusedElement()];
            if ($event->target === $button) {
                $session->activate($checkbox);
            }
        });
        $bounds = $session->render()->getBounds($button)[0];
        $x = $bounds->x + $bounds->width / 2;
        $y = $bounds->y + $bounds->height / 2;
        $session->handlePointer(new PointerEvent('down', $x, $y));
        $session->handlePointer(new PointerEvent('up', $x, $y));
        $this->assertSame([[$button, $button], [$checkbox, $button]], $clicks);
        $this->assertSame($checkbox, $session->getFocusedElement());
        $this->assertTrue($session->isChecked($checkbox));
    }

    private static function focused(RenderSession $session): ?string
    {
        $element = $session->getFocusedElement();

        return null === $element ? null : ($element->getAttribute('id') ?: $element->localName);
    }
}
