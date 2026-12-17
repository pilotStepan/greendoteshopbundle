<?php

namespace Greendot\EshopBundle\Tests\App\Factory;

use Greendot\EshopBundle\Entity\Project\Branch;
use Zenstruck\Foundry\Persistence\PersistentProxyObjectFactory;

/**
 * @extends PersistentProxyObjectFactory<Branch>
 */
final class BranchFactory extends PersistentProxyObjectFactory
{
    public static function class(): string
    {
        return Branch::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'name' => 'Branch',
            'providerId' => bin2hex(random_bytes(8)),
            'active' => true,
            'transportation' => TransportationFactory::new(),
        ];
    }
}
