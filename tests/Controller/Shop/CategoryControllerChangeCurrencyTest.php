<?php

namespace Greendot\EshopBundle\Tests\Controller\Shop;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Greendot\EshopBundle\Controller\Shop\CategoryController;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Service\CurrencyManager;

class CategoryControllerChangeCurrencyTest extends TestCase
{
    #[DataProvider('referers')]
    public function testSetsCurrencyAndRedirects(?string $referer, string $expectedUrl): void
    {
        $currency = new Currency();
        $currencyManager = $this->createMock(CurrencyManager::class);
        $currencyManager->expects($this->once())->method('set')->with($currency);

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnMap([
            ['web_homepage', [], UrlGeneratorInterface::ABSOLUTE_PATH, '/'],
        ]);
        $container = new Container();
        $container->set('router', $router);
        $controller = new CategoryController();
        $controller->setContainer($container);

        $request = Request::create('https://shop.test/_request/changeCurrency/2');
        if ($referer !== null) {
            $request->headers->set('referer', $referer);
        }

        $response = $controller->changeCurrency($currency, $request, $currencyManager);

        $this->assertSame($expectedUrl, $response->getTargetUrl());
    }

    /** @return iterable<string, array{?string, string}> */
    public static function referers(): iterable
    {
        yield 'page of this shop' => ['https://shop.test/some-product-p?x=1', 'https://shop.test/some-product-p?x=1'];
        yield 'no referer' => [null, '/'];
        yield 'empty referer' => ['', '/'];
        yield 'another site' => ['https://evil.test/shop.test', '/'];
        yield 'malformed referer' => ['https:///', '/'];
    }
}
