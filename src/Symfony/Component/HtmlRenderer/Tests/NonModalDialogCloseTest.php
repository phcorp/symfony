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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class NonModalDialogCloseTest extends TestCase
{
    #[DataProvider('browserCases')]
    public function testCloseRequestsFollowObservedOpeningOrder(array $case, int $width, int $height, int $density)
    {
        $session = (new HtmlRenderer())->createSession($case['html'].'<style>dialog:modal{--close-test-modal:yes}</style>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $density]));
        $document = $session->getDocument();
        $source = $this->normalizedSource($document);
        $identities = iterator_to_array($document->querySelectorAll('dialog'));
        $events = [];
        foreach (['cancel', 'close'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void {
                $events[] = [$event->type, $event->target->getAttribute('id')];
            });
        }
        $this->open($session, $case['name']);
        $this->assertSame($case['before'], $this->state($session));
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertSame($case['after'], $this->state($session));
        $this->assertSame($case['events'], $events);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($identities, iterator_to_array($document->querySelectorAll('dialog')));
        $this->assertSame($source, $this->normalizedSource($document));
    }

    public static function browserCases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/nonmodal-close-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $density) {
                foreach ($fixture['cases'] as $case) {
                    yield $case['name'].' '.$width.' '.$density => [$case, $width, $height, $density];
                }
            }
        }
    }

    #[DataProvider('pointerCases')]
    public function testLightDismissPreservesThePointerTargetAndOpeningOrder(array $case, int $width, int $height, int $density)
    {
        $session = (new HtmlRenderer())->createSession($case['html'].'<style>dialog:modal{--close-test-modal:yes}</style>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $density]));
        $document = $session->getDocument();
        $source = $this->normalizedSource($document);
        $events = [];
        $clicks = [];
        foreach (['cancel', 'close'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void {
                $events[] = [$event->type, $event->target->getAttribute('id')];
            });
        }
        $session->on('click', static function (DocumentEvent $event) use (&$clicks): void {
            $clicks[] = $event->target->id ?: ($event->target->closest('dialog')->id ?? $event->target->tagName);
        });
        $this->open($session, $case['name']);
        $this->assertSame($case['before'], $this->state($session));
        [$downX, $downY] = $this->point($session, $case['targets'][0]);
        [$upX, $upY] = $this->point($session, $case['targets'][1]);
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $downX, $downY));
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $upX, $upY));
        $this->assertSame($case['after'], $this->state($session));
        $this->assertSame($case['events'], $events);
        if (null !== $case['clickTargets']) {
            $this->assertSame($case['clickTargets'], $clicks);
        }
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $this->normalizedSource($document));
    }

    public static function pointerCases(): iterable
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/nonmodal-close-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $density) {
                foreach ($fixture['pointerCases'] as $case) {
                    yield $case['name'].' '.$width.' '.$density => [$case, $width, $height, $density];
                }
            }
        }
    }

    public function testAPointerReleaseRequiresAPressAndCannotDismissTwice()
    {
        $session = (new HtmlRenderer())->createSession('<p id="page">Page</p><dialog closedby="any" style="position:absolute;top:100px;left:100px;width:100px;height:80px"><button>A</button></dialog>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $session->show($dialog);
        [$x, $y] = $this->point($session, 'page');
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        $this->assertTrue($dialog->hasAttribute('open'));
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $x, $y));
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        $this->assertFalse($dialog->hasAttribute('open'));
        $session->show($dialog);
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        $this->assertTrue($dialog->hasAttribute('open'));
    }

    public function testClosingListenerCannotActivateTheDetachedPointerTarget()
    {
        $session = (new HtmlRenderer())->createSession('<p id="page">Page</p><dialog closedby="any" style="position:absolute;top:100px;left:100px;width:100px;height:80px"><button>A</button></dialog>', new RenderingContext(390, 844));
        $document = $session->getDocument();
        $dialog = $document->querySelector('dialog');
        $page = $document->getElementById('page');
        $session->show($dialog);
        $clicks = [];
        $session->on('click', static function (DocumentEvent $event) use (&$clicks): void {
            $clicks[] = $event->target;
        });
        $session->on('close', static function () use ($page): void {
            $page->remove();
        }, $dialog);
        [$x, $y] = $this->point($session, 'page');
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('down', $x, $y));
        $session->handlePointer(new \Symfony\Component\HtmlRenderer\Event\PointerEvent('up', $x, $y));
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertFalse($session->containsElement($page));
        $this->assertSame([], $clicks);
    }

    public function testObservedNativeOpenMutationsKeepTheirFrameOrder()
    {
        $session = (new HtmlRenderer())->createSession('<dialog id="default"><button>D</button></dialog><dialog id="any" closedby="any"><button>A</button></dialog>', new RenderingContext(390, 844));
        $default = $session->getDocument()->getElementById('default');
        $any = $session->getDocument()->getElementById('any');
        $any->setAttribute('open', '');
        $session->render();
        $default->setAttribute('open', '');
        $session->render();
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertTrue($default->hasAttribute('open'));
        $this->assertTrue($any->hasAttribute('open'));
    }

    public function testInertDialogReopeningKeepsItsOrderWithoutTextMeasurement()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                throw new \LogicException('An inert close request must not require text layout.');
            }
        };
        $session = (new HtmlRenderer())->createSession('<dialog id="default" inert><button>D</button></dialog><dialog id="any" closedby="any" inert><button>A</button></dialog>', new RenderingContext(390, 844, $metrics));
        $default = $session->getDocument()->getElementById('default');
        $any = $session->getDocument()->getElementById('any');
        $session->show($any);
        $session->show($default);
        $any->removeAttribute('open');
        $session->show($any);
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertTrue($default->hasAttribute('open'));
        $this->assertFalse($any->hasAttribute('open'));
    }

    public function testAnAttributeOpenedDialogReceivesEscapeBeforeAnotherFrame()
    {
        $session = (new HtmlRenderer())->createSession('<dialog closedby="any">Open</dialog>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $dialog->setAttribute('open', '');
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertFalse($dialog->hasAttribute('open'));
    }

    public function testClosedAndDetachedDialogsNoLongerBlockAnEarlierRequest()
    {
        foreach ([false, true] as $detach) {
            $session = (new HtmlRenderer())->createSession('<dialog id="any" closedby="any"><button>A</button></dialog><dialog id="last"><button>B</button></dialog>', new RenderingContext(390, 844));
            $any = $session->getDocument()->getElementById('any');
            $last = $session->getDocument()->getElementById('last');
            $session->show($any);
            $session->show($last);
            if ($detach) {
                $last->remove();
            } else {
                $last->removeAttribute('open');
            }
            $session->render();
            $session->handleKey(new KeyboardEvent('Escape'));
            $this->assertFalse($any->hasAttribute('open'));
        }
    }

    public function testAnImperativeReopeningMovesAnAttributeClosedDialogToTheFront()
    {
        $session = (new HtmlRenderer())->createSession('<dialog id="any" closedby="any"><button>A</button></dialog><dialog id="last"><button>B</button></dialog>', new RenderingContext(390, 844));
        $any = $session->getDocument()->getElementById('any');
        $last = $session->getDocument()->getElementById('last');
        $session->show($any);
        $session->show($last);
        $any->removeAttribute('open');
        $session->show($any);
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertFalse($any->hasAttribute('open'));
        $this->assertTrue($last->hasAttribute('open'));
    }

    public function testChangedClosePolicyIsReadWhenTheRequestArrives()
    {
        $session = (new HtmlRenderer())->createSession('<dialog closedby="any"><button>A</button></dialog>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $session->show($dialog);
        $dialog->setAttribute('closedby', 'none');
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertTrue($dialog->hasAttribute('open'));
        $dialog->setAttribute('closedby', 'closerequest');
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertFalse($dialog->hasAttribute('open'));
    }

    public function testAPopoverClosingListenerCanRemoveTheDialogBeingOpened()
    {
        $session = (new HtmlRenderer())->createSession('<div popover>Popup</div><dialog><button>A</button></dialog>', new RenderingContext(390, 844));
        $popover = $session->getDocument()->querySelector('[popover]');
        $dialog = $session->getDocument()->querySelector('dialog');
        $session->showPopover($popover);
        $session->on('toggle', static function (DocumentEvent $event) use ($dialog): void {
            if ('closed' === $event->data['newState']) {
                $dialog->remove();
            }
        }, $popover);
        $session->show($dialog);
        $this->assertFalse($session->containsElement($dialog));
        $this->assertNull($session->getFocusedElement());
        $this->assertSame([], $session->render()->getBounds($dialog));
    }

    public function testARecomputedFrameReleasesDetachedDialogWrappers()
    {
        $session = (new HtmlRenderer())->createSession('<dialog><button>A</button></dialog>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $session->show($dialog);
        $session->focus(null);
        $reference = \WeakReference::create($dialog);
        $dialog->remove();
        unset($dialog);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testAHiddenPopoverNoLongerConsumesTheDialogsCloseRequest()
    {
        $session = (new HtmlRenderer())->createSession('<dialog closedby="any"><button>A</button></dialog><div popover>Popup</div>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $popover = $session->getDocument()->querySelector('[popover]');
        $session->show($dialog);
        $session->showPopover($popover);
        $session->hidePopover($popover);
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertSame([], $session->render()->getBounds($popover));
    }

    public function testAPickerClosesBeforeTheEarlierDialog()
    {
        $session = (new HtmlRenderer())->createSession('<dialog closedby="any"><button>A</button></dialog><select><option>One</option></select>', new RenderingContext(390, 844));
        $dialog = $session->getDocument()->querySelector('dialog');
        $select = $session->getDocument()->querySelector('select');
        $session->show($dialog);
        $session->showPicker($select);
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertFalse($dialog->hasAttribute('open'));
    }

    private function open(RenderSession $session, string $mode): void
    {
        $document = $session->getDocument();
        $any = $document->getElementById('any');
        $default = $document->getElementById('default');
        switch ($mode) {
            case 'initial-any-then-default':
                $session->show($default);
                break;
            case 'two-any':
            case 'inert-show-both':
            case 'show-both':
                $session->show($any);
                $session->show($default);
                break;
            case 'inside-any':
            case 'outside-to-inside':
            case 'inside-to-outside':
            case 'inert-show-any':
            case 'show-any':
                $session->show($any);
                break;
            case 'attribute-any':
                $any->setAttribute('open', '');
                break;
            case 'inert-show-reverse':
            case 'show-reverse':
                $session->show($default);
                $session->show($any);
                break;
            case 'initial-both':
                break;
            case 'show-any-canceled':
                $session->on('cancel', static function (DocumentEvent $event): void {
                    $event->preventDefault();
                }, $any);
                $session->show($any);
                break;
            case 'modal-any':
                $session->showModal($any);
                break;
            case 'modal-default':
                $session->showModal($default);
                break;
            case 'modal-none':
                $session->showModal($document->getElementById('none'));
                break;
            case 'modal-after-nonmodal':
                $session->show($any);
                $session->showModal($default);
                break;
            case 'inside-modal-with-nonmodal':
            case 'nonmodal-after-modal-any':
            case 'nonmodal-after-modal':
                $session->showModal($default);
                $session->show($any);
                break;
            case 'popover-inside':
            case 'popover-outside':
            case 'popover-after-nonmodal':
                $session->show($any);
                $session->showPopover($document->getElementById('popup'));
                break;
            case 'nonmodal-after-popover':
                $session->showPopover($document->getElementById('popup'));
                $session->show($any);
                break;
            default:
                $this->fail('Unknown reference action '.$mode);
        }
    }

    private function state(RenderSession $session): array
    {
        $result = $session->render();
        $dialogs = [];
        foreach ($session->getDocument()->querySelectorAll('dialog') as $dialog) {
            $dialogs[$dialog->id] = ['open' => $dialog->hasAttribute('open'), 'modal' => 'yes' === ($result->getComputedStyle($dialog)['--close-test-modal'] ?? null)];
        }
        $popup = $session->getDocument()->getElementById('popup');

        return ['dialogs' => $dialogs, 'popover' => null !== $popup && [] !== $result->getBounds($popup)];
    }

    private function normalizedSource(\Dom\HTMLDocument $document): string
    {
        $copy = $document->cloneNode(true);
        $this->assertInstanceOf(\Dom\HTMLDocument::class, $copy);
        foreach ($copy->querySelectorAll('dialog[open]') as $dialog) {
            $dialog->removeAttribute('open');
        }

        return $copy->saveHtml();
    }

    private function point(RenderSession $session, string $target): array
    {
        $element = $session->getDocument()->querySelector(match ($target) {
            'any-content' => '#any p',
            'default-content' => '#default p',
            'popup' => '#popup',
            default => '#page',
        });
        $this->assertNotNull($element);
        $bounds = $session->render()->getBounds($element);
        $this->assertCount(1, $bounds);
        $rect = $bounds[0];

        return [$rect->x + min(4., $rect->width / 2), $rect->y + min(4., $rect->height / 2)];
    }
}
