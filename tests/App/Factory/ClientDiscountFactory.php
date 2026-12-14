<?php

namespace Greendot\EshopBundle\Tests\App\Factory;

use Greendot\EshopBundle\Entity\Project\ClientDiscount;
use Zenstruck\Foundry\Persistence\PersistentProxyObjectFactory;

/**
 * @extends PersistentProxyObjectFactory<ClientDiscount>
 */
final class ClientDiscountFactory extends PersistentProxyObjectFactory
{
    public static function class(): string
    {
        return ClientDiscount::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'discount' => 10.0,
            'dateStart' => new \DateTime('-1 day'),
            'hash' => bin2hex(random_bytes(8)),
            'isUsed' => false,
        ];
    }
}
