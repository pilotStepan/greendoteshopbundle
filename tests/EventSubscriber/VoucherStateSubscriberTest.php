<?php

namespace Greendot\EshopBundle\Tests\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Greendot\EshopBundle\EventSubscriber\VoucherStateSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\Transition;

class VoucherStateSubscriberTest extends TestCase
{
    private function subscriber(): VoucherStateSubscriber
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(fn (callable $fn) => $fn());

        return new VoucherStateSubscriber($em);
    }

    private function guard(Voucher $voucher): GuardEvent
    {
        $event = new GuardEvent($voucher, new Marking(['paid' => 1]), new Transition('use', 'paid', 'used'));
        $this->subscriber()->guardUse($event);

        return $event;
    }

    public function testUseAllowedThroughoutTheLastDay(): void
    {
        $voucher = (new Voucher())->setDateUntil(new \DateTime('today 00:00:01'));

        $this->assertFalse($this->guard($voucher)->isBlocked());
    }

    public function testUseBlockedAfterTheLastDay(): void
    {
        $voucher = (new Voucher())->setHash('abc123')->setDateUntil(new \DateTime('yesterday 23:59:59'));

        $event = $this->guard($voucher);

        $this->assertTrue($event->isBlocked());
        $messages = array_map(fn ($b) => $b->getMessage(), iterator_to_array($event->getTransitionBlockerList()));
        $this->assertStringContainsString('Platnost poukazu abc123 skončila', implode(' ', $messages));
    }

    public function testPaymentSetsExpiryToEndOfDayInAYear(): void
    {
        $voucher = new Voucher();

        $this->subscriber()->onPayment(new Event($voucher, new Marking(), new Transition('payment', 'draft', 'paid')));

        $this->assertNotNull($voucher->getDateUntil());
        $this->assertSame((new \DateTime('+12 months'))->format('Y-m-d') . ' 23:59:59', $voucher->getDateUntil()->format('Y-m-d H:i:s'));
    }
}
