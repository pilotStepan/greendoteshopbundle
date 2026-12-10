<?php

namespace Greendot\EshopBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Greendot\EshopBundle\Dto\PurchaseCheckoutInput;
use Greendot\EshopBundle\Entity\Project\Client;
use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Service\Cart\PurchaseUpdate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

class PurchaseUpdateTest extends TestCase
{
    private const CLIENT = ['name' => 'Jan', 'surname' => 'Novák', 'phone' => '+420777111222', 'mail' => 'jan@example.com'];

    public function testGuestCanSubscribeToTheNewsletter(): void
    {
        $purchase = new Purchase();

        $this->apply($purchase, agreeNewsletter: true);

        $this->assertTrue($purchase->getClient()?->isAgreeNewsletter());
    }

    #[DataProvider('choices')]
    public function testLoggedInClientCanChangeTheSubscription(bool $before, bool $choice): void
    {
        $user = (new Client())->setAgreeNewsletter($before);

        $this->apply(new Purchase(), agreeNewsletter: $choice, user: $user);

        $this->assertSame($choice, $user->isAgreeNewsletter());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function choices(): iterable
    {
        yield 'subscribe' => [false, true];
        yield 'unsubscribe' => [true, false];
    }

    public function testOmittedChoiceKeepsTheSubscription(): void
    {
        $user = (new Client())->setAgreeNewsletter(true);

        $this->apply(new Purchase(), agreeNewsletter: null, user: $user);

        $this->assertTrue($user->isAgreeNewsletter());
    }

    public function testChoiceWithoutAClientIsIgnored(): void
    {
        $purchase = new Purchase();

        $this->apply($purchase, agreeNewsletter: true, client: null);

        $this->assertNull($purchase->getClient());
    }

    /**
     * @param array<string, string>|null $client
     */
    private function apply(Purchase $purchase, ?bool $agreeNewsletter, ?Client $user = null, ?array $client = self::CLIENT): void
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);

        $input = new PurchaseCheckoutInput();
        $input->client = $client;
        $input->agreeNewsletter = $agreeNewsletter;

        (new PurchaseUpdate($this->createMock(EntityManagerInterface::class), $security, new NullLogger(), new RequestStack()))
            ->applyFromInput($input, $purchase);
    }
}
