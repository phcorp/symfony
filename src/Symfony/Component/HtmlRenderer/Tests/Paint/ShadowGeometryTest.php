<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\ShadowGeometry;

class ShadowGeometryTest extends TestCase
{
    public function testFractionalGeometryAndLateColorAreImmutable()
    {
        $box = ['x' => .25, 'y' => -1.5, 'blur' => 2.5, 'spread' => -.75, 'color' => 'currentColor', 'inset' => true];
        $text = ['x' => -2.0, 'y' => 3.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'color-mix(in srgb, currentColor 50%, white)', 'inset' => false];
        $geometry = new ShadowGeometry([$box], [$text]);
        $this->assertSame([$box], $geometry->box);
        $this->assertSame([$text], $geometry->text);
        $box['x'] = 99.0;
        $this->assertSame(.25, $geometry->box[0]['x']);
        $this->expectException(\Error::class);
        $geometry->text[] = $text;
    }

    #[DataProvider('invalidLayers')]
    public function testRejectsInvalidUsedGeometry(array $layer, bool $text)
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShadowGeometry($text ? [] : [$layer], $text ? [$layer] : []);
    }

    public static function invalidLayers(): iterable
    {
        $layer = ['x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'red', 'inset' => false];
        foreach (['x', 'y', 'blur', 'spread'] as $field) {
            yield [array_replace($layer, [$field => \INF]), false];
            yield [array_replace($layer, [$field => \NAN]), true];
        }
        yield [array_replace($layer, ['blur' => -1.0]), false];
        yield [array_replace($layer, ['spread' => 1.0]), true];
        yield [array_replace($layer, ['inset' => true]), true];
        yield [array_replace($layer, ['x' => '1px']), false];
        yield [array_replace($layer, ['color' => new \stdClass()]), false];
        yield [array_replace($layer, ['inset' => new \stdClass()]), false];
    }

    public function testValidatedLayersDoNotRetainReferences()
    {
        $x = .25;
        $color = 'currentColor';
        $layer = ['x' => &$x, 'y' => 0.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => &$color, 'inset' => false];
        $geometry = new ShadowGeometry([$layer], [$layer]);
        $x = \INF;
        $color = str_repeat('x', 65537);
        $this->assertSame(.25, $geometry->box[0]['x']);
        $this->assertSame('currentColor', $geometry->box[0]['color']);
        $this->assertSame(.25, $geometry->text[0]['x']);
        $this->assertSame('currentColor', $geometry->text[0]['color']);
    }

    public function testNumericInputsBecomeOwnedFloatGeometry()
    {
        $layer = ['x' => 1, 'y' => -2, 'blur' => 3, 'spread' => 0, 'color' => 'red', 'inset' => false];
        $geometry = new ShadowGeometry([$layer], [$layer]);
        $this->assertSame(['x' => 1.0, 'y' => -2.0, 'blur' => 3.0, 'spread' => 0.0, 'color' => 'red', 'inset' => false], $geometry->box[0]);
        $this->assertSame($geometry->box, $geometry->text);
    }

    public function testUnexpectedObjectsCannotEnterPaintGeometry()
    {
        $owner = new \stdClass();
        $layer = ['x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'red', 'inset' => false, 'owner' => $owner];
        $this->expectException(\InvalidArgumentException::class);
        new ShadowGeometry([$layer]);
    }

    public function testMissingFieldsAreRejectedWithoutWarnings()
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShadowGeometry([['x' => 1.0]]);
    }

    public function testColorBudgetIsSharedAcrossBothKinds()
    {
        $layer = ['x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => str_repeat('x', 32768), 'inset' => false];
        $this->assertCount(1, (new ShadowGeometry([$layer], [$layer]))->text);
        $layer['color'] .= 'x';
        $this->expectException(\LengthException::class);
        new ShadowGeometry([$layer], [$layer]);
    }

    public function testCombinedLayerBudgetIsBounded()
    {
        $layer = ['x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'red', 'inset' => false];
        $this->assertCount(128, (new ShadowGeometry(array_fill(0, 128, $layer)))->box);
        $this->expectException(\LengthException::class);
        new ShadowGeometry(array_fill(0, 128, $layer), [$layer]);
    }

    public function testColorOmissionIsOwnedScalarProvenance()
    {
        $omitted = true;
        $geometry = new ShadowGeometry([['x' => 1.0, 'y' => 2.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'currentColor', 'inset' => false, 'color-omitted' => &$omitted]]);
        $omitted = false;
        $this->assertTrue($geometry->box[0]['color-omitted']);
    }

    public function testColorOmissionCannotRetainAnUnknownObject()
    {
        $this->expectException(\InvalidArgumentException::class);
        new ShadowGeometry([['x' => 1.0, 'y' => 2.0, 'blur' => 0.0, 'spread' => 0.0, 'color' => 'currentColor', 'inset' => false, 'color-omitted' => new \stdClass()]]);
    }
}
