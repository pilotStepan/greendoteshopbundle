<?php

namespace Greendot\EshopBundle\Tests\App\Factory;

use Greendot\EshopBundle\Entity\Project\Producer;
use Zenstruck\Foundry\Persistence\PersistentProxyObjectFactory;

/**
 * @extends PersistentProxyObjectFactory<Producer>
 */
final class ProducerFactory extends PersistentProxyObjectFactory
{
    public static function class(): string
    {
        return Producer::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'name' => self::faker()->company(),
            'title' => self::faker()->company(),
            'slug' => self::faker()->slug(),
            'isMenu' => false,
        ];
    }
}
