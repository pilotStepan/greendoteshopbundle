<?php

namespace Greendot\EshopBundle\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\Event;
use Symfony\Component\Workflow\Event\GuardEvent;

readonly class VoucherStateSubscriber implements EventSubscriberInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'workflow.voucher_flow.transition.payment' => ['onPayment'],
            'workflow.voucher_flow.guard.use' => ['guardUse'],
        ];
    }


    public function onPayment(Event $event): void
    {
        /** @var Voucher $voucher */
        $voucher = $event->getSubject();

        $this->entityManager->wrapInTransaction(function() use ($voucher) {
            $dateIssued = new \DateTime();
            $voucher->setDateIssued($dateIssued);
            // Valid through the whole printed day, see Voucher::isExpiredAt()
            $voucher->setDateUntil((clone $dateIssued)->modify('+12 months')->setTime(23, 59, 59));
        });
    }

    public function guardUse(GuardEvent $event): void
    {
        /** @var  Voucher $voucher */
        $voucher = $event->getSubject();

        $expiry = $voucher->getDateUntil();
        if ($expiry !== null && $voucher->isExpiredAt(new \DateTimeImmutable())) {
            $event->setBlocked(true, sprintf('Platnost poukazu %s skončila %s.', $voucher->getHash(), $expiry->format('j. n. Y')));
        }
    }
}