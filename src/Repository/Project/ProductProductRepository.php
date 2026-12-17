<?php

namespace Greendot\EshopBundle\Repository\Project;

use Greendot\EshopBundle\Entity\Project\Product;
use Greendot\EshopBundle\Entity\Project\ProductProduct;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Greendot\EshopBundle\Entity\Project\ProductVariant;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\PurchaseProductVariant;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<ProductProduct>
 *
 * @method ProductProduct|null find($id, $lockMode = null, $lockVersion = null)
 * @method ProductProduct|null findOneBy(array $criteria, array $orderBy = null)
 * @method ProductProduct[]    findAll()
 * @method ProductProduct[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ProductProductRepository extends ServiceEntityRepository implements ResetInterface
{
    /** The products that $bestLinks are for */
    private ?string $rememberedProducts = null;

    /** @var array<int, ProductProduct> child product id => its best-discounted link */
    private array $bestLinks = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProductProduct::class);
    }

    /**
     * Relations of a parent product whose child product can be loaded. The inner join lets Doctrine
     * filters (e.g. ProductActiveFilter) drop relations to hidden products; otherwise touching the
     * child proxy throws EntityNotFoundException.
     *
     * @return ProductProduct[]
     */
    public function findWithLoadableChildren(Product $parentProduct): array
    {
        return $this->createQueryBuilder('productProduct')
            ->addSelect('child', 'type')
            ->innerJoin('productProduct.childrenProduct', 'child')
            ->leftJoin('productProduct.productProductType', 'type')
            ->andWhere('productProduct.parentProduct = :parentProduct')
            ->setParameter('parentProduct', $parentProduct)
            ->getQuery()
            ->getResult();
    }

    /**
     * The best-discounted link that makes this line's product an add-on of another product in the same purchase.
     *
     * Every line of the purchase asks, so the links between all its products are queried once and remembered until
     * the products differ or RememberedPricesListener forgets them.
     */
    public function getForPurchaseProductVariant(PurchaseProductVariant $purchaseProductVariant): ?ProductProduct
    {
        $purchase = $purchaseProductVariant->getPurchase();
        $this->loadProductVariants($purchase);

        $currentProductId = $purchaseProductVariant->getProductVariant()->getProduct()->getId();
        $productIds = [$currentProductId => $currentProductId];
        foreach ($purchase->getProductVariants() as $line) {
            $productId = $line->getProductVariant()->getProduct()->getId();
            $productIds[$productId] = $productId;
        }

        if (count($productIds) === 1) {
            return null;
        }

        sort($productIds);
        $products = implode(',', $productIds);
        if ($products !== $this->rememberedProducts) {
            $this->bestLinks = $this->findBestLinksBetween($productIds);
            $this->rememberedProducts = $products;
        }

        return $this->bestLinks[$currentProductId] ?? null;
    }

    public function reset(): void
    {
        $this->rememberedProducts = null;
        $this->bestLinks = [];
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, ProductProduct> by child product id
     */
    private function findBestLinksBetween(array $productIds): array
    {
        $links = $this->createQueryBuilder('productProduct')
            ->andWhere('productProduct.childrenProduct IN (:ids)')
            ->andWhere('productProduct.parentProduct IN (:ids)')
            ->andWhere('productProduct.parentProduct != productProduct.childrenProduct')
            ->setParameter('ids', $productIds)
            ->orderBy('productProduct.discount', 'DESC')
            ->getQuery()
            ->getResult();

        $bestLinks = [];
        foreach ($links as $link) {
            $bestLinks[$link->getChildrenProduct()->getId()] ??= $link;
        }

        return $bestLinks;
    }

    /**
     * Reading a line's product loads its variant, one query each. A variant hidden by a filter stays unloaded.
     */
    private function loadProductVariants(Purchase $purchase): void
    {
        $entityManager = $this->getEntityManager();
        $ids = [];
        foreach ($purchase->getProductVariants() as $line) {
            $variant = $line->getProductVariant();
            if ($entityManager->isUninitializedObject($variant)) {
                $ids[] = $variant->getId();
            }
        }

        if (count($ids) > 1) {
            $entityManager->getRepository(ProductVariant::class)->findBy(['id' => $ids]);
        }
    }
}
