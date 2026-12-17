<?php

namespace Greendot\EshopBundle\Tests\Entity;

use Greendot\EshopBundle\Entity\Project\Voucher;
use PHPUnit\Framework\TestCase;

class VoucherTest extends TestCase
{
    public function testWithoutExpiryNeverExpires(): void
    {
        $this->assertFalse((new Voucher())->isExpiredAt(new \DateTimeImmutable('2099-01-01')));
    }

    /**
     * The printed date is the last valid day: a voucher bought at 12:35 must not stop working at 12:35 on that day.
     */
    public function testValidThroughTheWholeLastDay(): void
    {
        $voucher = (new Voucher())->setDateUntil(new \DateTime('2026-12-08 12:35:32'));

        $this->assertFalse($voucher->isExpiredAt(new \DateTimeImmutable('2026-12-08 00:00:00')));
        $this->assertFalse($voucher->isExpiredAt(new \DateTimeImmutable('2026-12-08 23:59:59')));
        $this->assertTrue($voucher->isExpiredAt(new \DateTimeImmutable('2026-12-09 00:00:00')));
    }

    public function testMidnightExpiryStillCoversThatDay(): void
    {
        $voucher = (new Voucher())->setDateUntil(new \DateTime('2026-12-31 00:00:00'));

        $this->assertFalse($voucher->isExpiredAt(new \DateTimeImmutable('2026-12-31 18:00:00')));
        $this->assertTrue($voucher->isExpiredAt(new \DateTimeImmutable('2027-01-01 00:00:01')));
    }
}
