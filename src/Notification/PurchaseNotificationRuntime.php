<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Notification;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Service\PurchaseLocaleResolver;
use Greendot\EshopBundle\Doctrine\DoctrineFiltersConfigNames;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The environment purchase notifications are rendered in: the purchase's locale (the app's default locale for a
 * DefaultLocaleNotificationInterface handler), with the product/variant active filters off (an order may contain
 * products hidden since). Shared by sending and previewing.
 */
final readonly class PurchaseNotificationRuntime
{
    public function __construct(
        private PurchaseLocaleResolver $purchaseLocaleResolver,
        private LocaleSwitcher         $localeSwitcher,
        private EntityManagerInterface $entityManager,
        #[Autowire('%kernel.default_locale%')]
        private string                 $defaultLocale,
    ) {}

    /**
     * @template T
     *
     * @param object        $handler  the notification handler the callback runs; decides the locale
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(Purchase $purchase, object $handler, callable $callback): mixed
    {
        $locale = $handler instanceof DefaultLocaleNotificationInterface
            ? $this->defaultLocale
            : $this->purchaseLocaleResolver->resolve($purchase);
        $disabledFilters = $this->disableActiveFilters();

        try {
            return $this->localeSwitcher->runWithLocale($locale, $callback);
        } finally {
            foreach ($disabledFilters as $filter) {
                $this->entityManager->getFilters()->enable($filter);
            }
        }
    }

    /**
     * @return string[] names of the filters that were enabled and got disabled
     */
    private function disableActiveFilters(): array
    {
        $filters = $this->entityManager->getFilters();
        $disabled = [];

        foreach ([
            DoctrineFiltersConfigNames::ProductActiveFilter,
            DoctrineFiltersConfigNames::ProductVariantActiveFilter,
        ] as $filter) {
            if ($filters->isEnabled($filter->value)) {
                $filters->disable($filter->value);
                $disabled[] = $filter->value;
            }
        }

        return $disabled;
    }
}
