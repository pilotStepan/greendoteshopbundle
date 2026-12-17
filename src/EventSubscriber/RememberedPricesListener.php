<?php

namespace Greendot\EshopBundle\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Greendot\EshopBundle\Repository\Project\HandlingPriceRepository;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Repository\Project\ProductProductRepository;

/**
 * Pricing a purchase remembers the rows it reads. Any write may change them, and clear() detaches them,
 * so both make the repositories query again.
 */
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final readonly class RememberedPricesListener
{
    public function __construct(
        private PriceRepository          $priceRepository,
        private ProductProductRepository $productProductRepository,
        private HandlingPriceRepository  $handlingPriceRepository,
    ) {}

    public function postFlush(): void
    {
        $this->forget();
    }

    public function onClear(): void
    {
        $this->forget();
    }

    private function forget(): void
    {
        $this->priceRepository->reset();
        $this->productProductRepository->reset();
        $this->handlingPriceRepository->reset();
    }
}
