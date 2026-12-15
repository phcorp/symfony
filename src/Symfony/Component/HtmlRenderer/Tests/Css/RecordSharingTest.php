<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\RecordSharing;

final class RecordSharingTest extends TestCase
{
    public function testIdenticalRecordsAreShared()
    {
        $sharing = new RecordSharing();

        $this->assertNull($sharing->share(['computed' => ['color' => 'red']], []));
        $this->assertSame([['computed' => ['color' => 'red']], []], $sharing->share(['computed' => ['color' => 'red']], []));
        $this->assertNull($sharing->share(['computed' => ['color' => 'red']], ['before' => ['content' => '"a"']]));
    }

    public function testRecordsHoldingObjectsOrReferencesAreNotKept()
    {
        $sharing = new RecordSharing();
        $object = new \stdClass();
        $value = 'red';
        $reference = ['computed' => ['color' => &$value]];

        $this->assertNull($sharing->share(['computed' => ['object' => $object]], []));
        $this->assertNull($sharing->share(['computed' => ['object' => $object]], []));
        $this->assertNull($sharing->share($reference, []));
        $this->assertNull($sharing->share($reference, []));
    }

    public function testSharingStopsAfterSixteenMisses()
    {
        $sharing = new RecordSharing();
        for ($i = 0; $i < 15; ++$i) {
            $sharing->share(['computed' => ['order' => (string) $i]], []);
        }
        $this->assertNotNull($sharing->share(['computed' => ['order' => '0']], []));

        $sharing->share(['computed' => ['order' => '15']], []);
        $this->assertNull($sharing->share(['computed' => ['order' => '0']], []));
    }
}
