<?php

namespace Greendot\EshopBundle\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Greendot\EshopBundle\Repository\Project\HandlingPriceRepository;
use Greendot\EshopBundle\Repository\Project\PriceRepository;
use Greendot\EshopBundle\Repository\Project\ProductProductRepository;
use Greendot\EshopBundle\Repository\Project\ReviewRepository;

/**
 * Pricing a purchase or a product list remembers the rows it reads, and the list its ratings too. Any write may
 * change them, and clear() detaches them, so both make the repositories query again.
 */
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final readonly class RememberedPricesListener
{
    public function __construct(
        private PriceRepository          $priceRepository,
        private ProductProductRepository $productProductRepository,
        private HandlingPriceRepository  $handlingPriceRepository,
        private ReviewRepository         $reviewRepository,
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
        $this->reviewRepository->reset();
    }
}
