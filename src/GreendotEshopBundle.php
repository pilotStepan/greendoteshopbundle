<?php

namespace Greendot\EshopBundle;

use Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass;
use Greendot\EshopBundle\Enum\DiscountCalculationType;
use Greendot\EshopBundle\Enum\PaymentTechnicalAction;
use Greendot\EshopBundle\Service\PaymentGateway\GoPay\GoPayPaymentInstrument;
use Greendot\EshopBundle\Enum\VatCalculationType;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Yaml\Yaml;

class GreendotEshopBundle extends AbstractBundle
{
    public const MIGRATIONS_NAMESPACE = 'Greendot\EshopBundle\Migrations';

    public static function migrationsDirectory(): string
    {
        return __DIR__ . '/Migrations';
    }

    /**
     * Uses symfony-native prependExtension
     * Configured to look into config/extension/*.yaml and prepend those extensions
     * filename doesn't matter (but you should still keep the convention... )
     * What matters is the root key in yaml files which MUST specify the extension name (eg: doctrine, services) and valid config
     *
     * @param ContainerConfigurator $container
     * @param ContainerBuilder $builder
     * @return void
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $configDir = __DIR__. '/../config/extensions';
        foreach (glob($configDir. '/*.yaml') as $file) {
            $config = Yaml::parseFile($file);
            foreach ($config as $extension => $values){
                if (!$builder->hasExtension($extension)) continue;
                $builder->prependExtensionConfig($extension, $values);
            }
        }

        // Shop-table schema changes ship as bundle migrations; every tenant picks them up next to its own.
        if ($builder->hasExtension('doctrine_migrations')) {
            $builder->prependExtensionConfig('doctrine_migrations', [
                'migrations_paths' => [self::MIGRATIONS_NAMESPACE => self::migrationsDirectory()],
            ]);
        }

        parent::prependExtension($container, $builder);
    }


    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->arrayNode('global')
                    ->children()
                        ->stringNode('absolute_url')->defaultValue('https://www.example.com')->end()
                    ->end()
                ->end()
                ->arrayNode('blog')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->stringNode('slug')->defaultValue('blog')->end()
                        ->integerNode('items_per_page')->defaultValue(10)->end()
                        ->booleanNode('has_landing')->defaultValue(true)->end()
                    ->end()
                ->end()
                ->arrayNode('opening_hours')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->stringNode('timezone')
                            ->info('Decides what "today" and "open now" mean, independently of the server timezone.')
                            ->defaultValue('Europe/Prague')
                            ->validate()
                                ->ifNotInArray(\DateTimeZone::listIdentifiers())
                                ->thenInvalid('Invalid opening hours timezone %s')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('gtm')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('purchase_on_confirmation_page')->defaultValue(false)->end()
                        ->booleanNode('enhanced_conversions')->defaultValue(false)->end()
                    ->end()
                ->end()
                ->arrayNode('payment')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->stringNode('default_gateway')
                            ->defaultValue(PaymentTechnicalAction::GLOBAL_PAYMENTS->value)
                            ->validate()
                                ->ifNotInArray(array_column(PaymentTechnicalAction::cases(), 'value'))
                                ->thenInvalid('Invalid payment gateway "%s"')
                            ->end()
                        ->end()
                        ->arrayNode('gopay')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('allowed_instruments')
                                    ->info('Payment methods offered on the GoPay gateway, e.g. [PAYMENT_CARD, APPLE_PAY, GPAY]. Empty = all methods enabled for the GoID.')
                                    ->scalarPrototype()
                                        ->validate()
                                            ->ifNotInArray(array_column(GoPayPaymentInstrument::cases(), 'value'))
                                            ->thenInvalid('Invalid GoPay payment instrument %s')
                                        ->end()
                                    ->end()
                                ->end()
                                ->scalarNode('default_instrument')
                                    ->info('Payment method the GoPay gateway opens with, e.g. PAYMENT_CARD. Null = the gateway shows the method list.')
                                    ->defaultNull()
                                    ->validate()
                                        ->ifTrue(static fn ($v) => $v !== null && GoPayPaymentInstrument::tryFrom((string)$v) === null)
                                        ->thenInvalid('Invalid GoPay payment instrument %s')
                                    ->end()
                                ->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $v) => $v['default_instrument'] !== null
                                    && $v['allowed_instruments'] !== []
                                    && !in_array($v['default_instrument'], $v['allowed_instruments'], true))
                                ->thenInvalid('greendot_eshop.payment.gopay.default_instrument must be one of allowed_instruments.')
                            ->end()
                        ->end()
                        ->arrayNode('rb_bank')
                            ->children()
                                ->booleanNode('enabled')->defaultValue(false)->end()
                                ->stringNode('shopname')->defaultValue('')->end()
                                ->stringNode('account')->defaultValue('')->end()
                                ->stringNode('bank_code')->defaultValue('')->end()
                                ->stringNode('password')->defaultValue('')->end()
                            ->end()
                        ->end()
                        ->arrayNode('pay_by_square')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->stringNode('beneficiary_name')
                                    ->info('Holder of the account behind SK payment types, as the bank knows it. Empty = SK payment types keep the SPAYD QR code.')
                                    ->defaultValue('')
                                    ->validate()
                                        ->ifTrue(static fn (string $v) => mb_strlen($v) > 70)
                                        ->thenInvalid('greendot_eshop.payment.pay_by_square.beneficiary_name must be at most 70 characters, got %s')
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('parcel')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('packeta')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultValue(false)->end()
                                ->stringNode('eshop_name')->defaultValue('')->end()
                                ->stringNode('api_password')->defaultValue('')->end()
                            ->end()
                        ->end()
                        ->arrayNode('dpd')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultValue(false)->end()
                                ->stringNode('customer_id')->defaultValue('')->end()
                                ->stringNode('sender_address_id')->defaultValue('')->end()
                            ->end()
                        ->end()
                        ->arrayNode('czech_post')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->booleanNode('enabled')->defaultValue(false)->end()
                                ->stringNode('customer_id')->defaultValue('')->end()
                                ->stringNode('post_code')->defaultValue('')->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('shop')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->stringNode('default_vat_type')
                            ->defaultValue(VatCalculationType::WithVAT->value)
                            ->validate()
                                ->ifNotInArray(array_column(VatCalculationType::cases(), 'value'))
                                ->thenInvalid('Invalid VAT type "%s"')
                            ->end()
                        ->end()
                        ->stringNode('default_discount_type')
                            ->defaultValue(DiscountCalculationType::WithDiscount->value)
                            ->validate()
                                ->ifNotInArray(array_column(DiscountCalculationType::cases(), 'value'))
                                ->thenInvalid('Invalid VAT type "%s"')
                            ->end()
                        ->end()
                        ->stringNode('secondary_currency_name')->defaultValue('EUR')->end()
                        ->arrayNode('product_category_types')
                            ->info('Category type IDs whose products a category listing collects from its subtree, e.g. [3, 4]. The crawl does not descend into other types (e.g. linked articles). Empty = every subcategory.')
                            ->integerPrototype()->end()
                        ->end()
                        ->arrayNode('price')
                            ->addDefaultsIfNotSet()
                            ->children()
                                ->arrayNode('extension')
                                    ->addDefaultsIfNotSet()
                                    ->children()
                                        ->stringNode('discount_combination_strategy')
                                            ->defaultValue('sum')
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    public function getPath(): string
    {
        return dirname(__DIR__);
    }

    public function build(ContainerBuilder $container): void
    {
        /*
         * To extend the bundle to work with mongoDB and couchDB you can follow this tutorial
         * http://symfony.com/doc/current/doctrine/mapping_model_classes.html
         * */


        parent::build($container);
        $ormCompilerClass = 'Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\DoctrineOrmMappingsPass';

        if (class_exists($ormCompilerClass)) {

            $namespaces = ['GreendotEshopBundle',];
            $directories = [
                realpath(__DIR__ . '/Entity'),
            ];
            $managerParameters = array();
            $enabledParameter = false;
            $aliasMap = [];
            $container->addCompilerPass(
                DoctrineOrmMappingsPass::createAttributeMappingDriver(
                    $namespaces,
                    $directories,
                    $managerParameters,
                    $enabledParameter,
                    $aliasMap,
                    true,
                )
            );
        }


    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // load an XML, PHP or YAML file
        $container->import('../config/services.yaml');

        $absoluteUrl = $config['global']['absolute_url'] ?? 'https://www.example.com';
        $builder->setParameter(
            'greendot_eshop.global.absolute_url',
            $absoluteUrl
        );
        $builder->setParameter(
            'greendot_eshop.blog.has_landing',
            $config['blog']['has_landing']
        );
        $builder->setParameter(
            'greendot_eshop.blog.slug',
            $config['blog']['slug']
        );
        $builder->setParameter(
            'greendot_eshop.blog.items_per_page',
            $config['blog']['items_per_page']
        );
        $builder->setParameter(
            'greendot_eshop.shop.default_vat_type',
            $config['shop']['default_vat_type']
        );
        $builder->setParameter(
            'greendot_eshop.shop.default_discount_type',
            $config['shop']['default_discount_type']
        );

        $builder->setParameter(
            'greendot_eshop.gtm.purchase_on_confirmation_page',
            $config['gtm']['purchase_on_confirmation_page'] ?? false
        );
        $builder->setParameter(
            'greendot_eshop.gtm.enhanced_conversions',
            $config['gtm']['enhanced_conversions'] ?? false
        );
        $builder->setParameter('greendot_eshop.opening_hours.timezone', $config['opening_hours']['timezone'] ?? 'Europe/Prague');

        $builder->setParameter(
            'greendot_eshop.payment.default_gateway',
            $config['payment']['default_gateway'] ?? PaymentTechnicalAction::GLOBAL_PAYMENTS->value
        );
        $builder->setParameter('greendot_eshop.payment.gopay.allowed_instruments', $config['payment']['gopay']['allowed_instruments'] ?? []);
        $builder->setParameter('greendot_eshop.payment.gopay.default_instrument', $config['payment']['gopay']['default_instrument'] ?? null);

        $rbBankConfig = $config['payment']['rb_bank'] ?? [];
        $builder->setParameter('greendot_eshop.payment.rb_bank.enabled', $rbBankConfig['enabled'] ?? false);
        $builder->setParameter('greendot_eshop.payment.rb_bank.shopname', $rbBankConfig['shopname'] ?? '');
        $builder->setParameter('greendot_eshop.payment.rb_bank.account', $rbBankConfig['account'] ?? '');
        $builder->setParameter('greendot_eshop.payment.rb_bank.bank_code', $rbBankConfig['bank_code'] ?? '');
        $builder->setParameter('greendot_eshop.payment.rb_bank.password', $rbBankConfig['password'] ?? '');

        $builder->setParameter('greendot_eshop.payment.pay_by_square.beneficiary_name', $config['payment']['pay_by_square']['beneficiary_name'] ?? '');

        $secondaryCurrencyName = $config['shop']['secondary_currency_name'] ?? 'EUR';
        $builder->setParameter(
            'greendot_eshop.shop.secondary_currency_name',
            $secondaryCurrencyName
        );

        $builder->setParameter(
            'greendot_eshop.shop.product_category_types',
            $config['shop']['product_category_types'] ?? []
        );

        $builder->setParameter(
            'greendot_eshop.shop.price.extension.discount_combination_strategy',
            $config['shop']['price']['extension']['discount_combination_strategy'],
        );

        $packetaConfig = $config['parcel']['packeta'] ?? [];
        $builder->setParameter('greendot_eshop.parcel.packeta.enabled',      $packetaConfig['enabled']       ?? false);
        $builder->setParameter('greendot_eshop.parcel.packeta.eshop_name',   $packetaConfig['eshop_name']   ?? '');
        $builder->setParameter('greendot_eshop.parcel.packeta.api_password',             $packetaConfig['api_password']   ?? '');

        $dpdConfig = $config['parcel']['dpd'] ?? [];
        $builder->setParameter('greendot_eshop.parcel.dpd.enabled',            $dpdConfig['enabled']            ?? false);
        $builder->setParameter('greendot_eshop.parcel.dpd.customer_id',        $dpdConfig['customer_id']        ?? '');
        $builder->setParameter('greendot_eshop.parcel.dpd.sender_address_id',  $dpdConfig['sender_address_id']  ?? '');

        $czechPostConfig = $config['parcel']['czech_post'] ?? [];
        $builder->setParameter('greendot_eshop.parcel.czech_post.enabled',     $czechPostConfig['enabled']      ?? false);
        $builder->setParameter('greendot_eshop.parcel.czech_post.customer_id', $czechPostConfig['customer_id']  ?? '');
        $builder->setParameter('greendot_eshop.parcel.czech_post.post_code',   $czechPostConfig['post_code']    ?? '');
    }
}