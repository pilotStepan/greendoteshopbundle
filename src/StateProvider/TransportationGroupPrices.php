<?php

namespace Greendot\EshopBundle\StateProvider;

use ApiPlatform\Doctrine\Orm\State\CollectionProvider;
use ApiPlatform\Doctrine\Orm\State\ItemProvider;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Greendot\EshopBundle\Entity\Project\TransportationGroup;
use Greendot\EshopBundle\Repository\Project\TransportationRepository;
use Greendot\EshopBundle\Service\Price\CalculatedPricesService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class TransportationGroupPrices implements ProviderInterface
{

    public function __construct(
        #[Autowire(service: CollectionProvider::class)]
        private ProviderInterface $collectionProvider,
        #[Autowire(service: ItemProvider::class)]
        private ProviderInterface $itemProvider,
        private readonly CalculatedPricesService $calculatedPricesService,
        private readonly TransportationRepository $transportationRepository,
    ){}

    /**
     * @inheritDoc
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        if ($operation instanceof Get){
            $item = $this->itemProvider->provide($operation, $uriVariables, $context);
            if ($item instanceof TransportationGroup) {
                $this->calculateForItems([$item]);
            }
            return $item;
        }
        elseif ($operation instanceof GetCollection){
            $collection = $this->collectionProvider->provide($operation, $uriVariables, $context);
            $this->calculateForItems($collection);
            return $collection;
        }
        throw new \Exception('Unsuported operation');
    }

    /**
     * @param iterable<TransportationGroup> $transportationGroups
     */
    private function calculateForItems(iterable $transportationGroups): void
    {
        $transportations = [];
        foreach ($transportationGroups as $transportationGroup){
            foreach ($transportationGroup->getTransportations() as $transportation){
                $this->calculatedPricesService->makeCalculatedPricesService(
                    service: $transportation
                );
                $transportations[$transportation->getId()] = $transportation;
            }
        }

        $paymentTypeIds = $this->transportationRepository->findPaymentTypeIds(array_keys($transportations));
        foreach ($transportations as $id => $transportation){
            $transportation->setPaymentTypeIds($paymentTypeIds[$id] ?? []);
        }
    }
}
