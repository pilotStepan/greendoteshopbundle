<?php

namespace Greendot\EshopBundle\Tests\App\Factory;

use Greendot\EshopBundle\Entity\Project\Consent;
use Zenstruck\Foundry\Persistence\PersistentProxyObjectFactory;

/**
 * @extends PersistentProxyObjectFactory<Consent>
 */
final class ConsentFactory extends PersistentProxyObjectFactory
{
    public static function class(): string
    {
        return Consent::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'name' => 'Terms and conditions',
            'isRequired' => false,
        ];
    }
}
