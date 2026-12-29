<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class StickyPositionTest extends TestCase
{
    #[DataProvider('provideBrowserControls')]
    public function testUsedStickyPlacementKeepsItsFlowExtentAndSourceOwnership(string $html, array $actions, array $expected, string $hit)
    {
        $context = new RenderingContext(300, 300, null, null, null, null, [], '');
        $renderer = new HtmlRenderer();
        $session = $renderer->createSession($html, $context);
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $first = $session->render();
        $port = $document->getElementById('port');
        $initial = $first->getScrollGeometry($port);
        $offsets = [];
        if (isset($actions['show'])) {
            $session->showPopover($document->getElementById($actions['show']));
        }
        $sequence = $actions['sequence'] ?? \array_map(static fn (string $id, array $offset): array => [$id, ...$offset], array_keys(array_filter($actions, static fn ($value, $key): bool => 'show' !== $key, \ARRAY_FILTER_USE_BOTH)), array_values(array_filter($actions, static fn ($value, $key): bool => 'show' !== $key, \ARRAY_FILTER_USE_BOTH)));
        foreach ($sequence as [$id, $x, $y]) {
            $owner = $document->getElementById($id);
            $session->scroll($owner, $x, $y);
            $offsets[$id] = [$x, $y];
            $session->render();
        }
        $result = $session->render();
        $this->assertSame($result, $session->render());
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($source, $document->saveHtml());
        $scroll = $result->getScrollGeometry($port);
        $this->assertSame([$initial->maxX, $initial->maxY], [$scroll->maxX, $scroll->maxY]);
        foreach ($expected as $id => $bounds) {
            $node = $document->getElementById($id);
            $actual = $result->getBounds($node)[0];
            $this->assertSame($bounds, [$actual->x, $actual->y, $actual->width, $actual->height], $id);
        }
        $this->assertSame($document->getElementById($hit), $result->getElementAt(10, 10));
        $fresh = $renderer->createSession($html, $context);
        $freshDocument = $fresh->getDocument();
        if (isset($actions['show'])) {
            $fresh->showPopover($freshDocument->getElementById($actions['show']));
        }
        foreach ($offsets as $id => [$x, $y]) {
            $fresh->scroll($freshDocument->getElementById($id), $x, $y);
        }
        foreach ($expected as $id => $bounds) {
            $actual = $fresh->render()->getBounds($freshDocument->getElementById($id))[0];
            $this->assertSame($bounds, [$actual->x, $actual->y, $actual->width, $actual->height], 'fresh '.$id);
        }
    }

    public function testAuthoredPrivateHintCannotInventAUsedStickyState()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#fake{container-type:scroll-state;-renderer-stuck:top}span{color:green}@container scroll-state(stuck:top){span{color:red}}</style><div id=fake><span>X</span></div>', new RenderingContext(200, 200, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $this->assertSame('green', $session->render()->getComputedStyle($document->querySelector('span'))['color']);
    }

    public static function provideBrowserControls(): iterable
    {
        yield 'top' => ['<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}</style><div id=port><div id=sticky></div><div id=tail></div></div>', ['port' => [0.0, 48.0]], ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0]], 'sticky'];
        yield 'both-axes' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#sticky{left:0}</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [48.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0]],
            'sticky',
        ];
        yield 'auto-insets' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#sticky{top:auto}</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, -48.0, 20.0, 20.0]],
            'tail',
        ];
        yield 'containing-end' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><div id=port><div id=bound style="height:60px"><div id=sticky></div></div><div id=tail>'
                .'</div></div>',
            ['port' => [0.0, 48.0]],
            [
                'port' => [0.0, 0.0, 80.0, 80.0],
                'sticky' => [0.0, -8.0, 20.0, 20.0],
                'bound' => [0.0, -48.0, 80.0, 60.0],
            ],
            'sticky',
        ];
        yield 'nested-port' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#inner{height:80px;width:80px;overflow:auto}</style><div id=port>'
                .'<div style="height:20px"></div><div id=inner><div id=sticky></div><div id=tail></div></div>'
                .'<div id=tail></div></div>',
            ['inner' => [0.0, 48.0], 'port' => [0.0, 10.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 10.0, 20.0, 20.0], 'inner' => [0.0, 10.0, 80.0, 80.0]],
            'sticky',
        ];
        yield 'percentage' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#sticky{top:10%}</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 8.0, 20.0, 20.0]],
            'sticky',
        ];
        yield 'fixed-absolute' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><div id=port><div id=sticky>'
                .'<div id=absolute style="position:absolute;top:0;width:5px;height:5px;background:red"></div>'
                .'<div id=fixed style="position:fixed;top:10px;width:5px;height:5px;background:lime"></div></div>'
                .'<div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            [
                'port' => [0.0, 0.0, 80.0, 80.0],
                'sticky' => [0.0, 0.0, 20.0, 20.0],
                'absolute' => [0.0, 0.0, 5.0, 5.0],
                'fixed' => [0.0, 10.0, 5.0, 5.0],
            ],
            'sticky',
        ];
        yield 'top-layer' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><div id=port><div id=sticky>'
                .'<div id=layer popover style="position:fixed;inset:auto;top:5px;left:5px;margin:0;padding:0;border:0;'
                .'width:5px;height:5px"></div></div><div id=tail></div></div>',
            ['show' => 'layer', 'port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0], 'layer' => [5.0, 5.0, 5.0, 5.0]],
            'sticky',
        ];
        yield 'zero-scroll' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 0.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0]],
            'sticky',
        ];
        yield 'scrolled-back' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['sequence' => [['port', 0.0, 48.0], ['port', 0.0, 0.0]]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0]],
            'sticky',
        ];
        yield 'fitting-hidden' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#inner{height:60px;overflow:hidden}</style><div id=port><div id=inner><div id=sticky>'
                .'</div><div style="height:20px"></div></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            [
                'port' => [0.0, 0.0, 80.0, 80.0],
                'sticky' => [0.0, -48.0, 20.0, 20.0],
                'inner' => [0.0, -48.0, 80.0, 60.0],
            ],
            'inner',
        ];
        yield 'fitting-auto' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#inner{height:60px;overflow:auto}</style><div id=port><div id=inner><div id=sticky>'
                .'</div><div style="height:20px"></div></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            [
                'port' => [0.0, 0.0, 80.0, 80.0],
                'sticky' => [0.0, -48.0, 20.0, 20.0],
                'inner' => [0.0, -48.0, 80.0, 60.0],
            ],
            'inner',
        ];
        yield 'logical-block-rtl' => [
            '<!doctype html><style>html,body{margin:0;padding:0}'
                .'#port{direction:rtl;width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:auto;inset-block-start:0;width:20px;height:20px;background:blue}'
                .'#tail{width:200px;height:200px}</style><div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [60.0, 0.0, 20.0, 20.0]],
            'tail',
        ];
        yield 'logical-inline-vertical' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:auto;writing-mode:vertical-rl;inset-inline-start:0;width:20px;'
                .'height:20px;background:blue}#tail{width:200px;height:200px}</style><div id=port><div id=sticky>'
                .'</div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 20.0, 20.0]],
            'sticky',
        ];
        yield 'bottom' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#sticky{top:auto;bottom:0}</style><div id=port><div id=lead style="height:140px">'
                .'</div><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 60.0, 20.0, 20.0]],
            'lead',
        ];
        yield 'margin-containing-end' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;margin:10px 0;width:20px;height:20px;background:blue}'
                .'#tail{width:200px;height:200px}</style><div id=port><div id=bound style="height:60px">'
                .'<div id=sticky></div></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            [
                'port' => [0.0, 0.0, 80.0, 80.0],
                'sticky' => [0.0, -8.0, 20.0, 20.0],
                'bound' => [0.0, -38.0, 80.0, 60.0],
            ],
            'sticky',
        ];
        yield 'oversize-ltr' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#port{direction:ltr}#sticky{width:100px;height:100px;left:0;right:0;bottom:0}</style>'
                .'<div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [0.0, 0.0, 100.0, 100.0]],
            'sticky',
        ];
        yield 'oversize-rtl' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#port{direction:rtl}#sticky{width:100px;height:100px;left:0;right:0;bottom:0}</style>'
                .'<div id=port><div id=sticky></div><div id=tail></div></div>',
            ['port' => [0.0, 48.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [-20.0, 0.0, 100.0, 100.0]],
            'sticky',
        ];
        yield 'right' => [
            '<!doctype html><style>html,body{margin:0;padding:0}#port{width:80px;height:80px;overflow:auto}'
                .'#sticky{position:sticky;top:0;width:20px;height:20px;background:blue}#tail{width:200px;height:200px}'
                .'</style><style>#line{width:200px;display:flex}#line>*{flex-shrink:0}#lead{width:140px}'
                .'#sticky{top:auto;right:0}</style><div id=port><div id=line><div id=lead></div><div id=sticky></div>'
                .'</div><div id=tail></div></div>',
            ['port' => [48.0, 0.0]],
            ['port' => [0.0, 0.0, 80.0, 80.0], 'sticky' => [60.0, 0.0, 20.0, 20.0]],
            'lead',
        ];
    }
}
