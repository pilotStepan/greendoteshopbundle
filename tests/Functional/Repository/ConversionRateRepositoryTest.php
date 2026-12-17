<?php

namespace Greendot\EshopBundle\Tests\Functional\Repository;

use Greendot\EshopBundle\Entity\Project\ConversionRate;
use Greendot\EshopBundle\Entity\Project\Currency;
use Greendot\EshopBundle\Repository\Project\ConversionRateRepository;
use Greendot\EshopBundle\Tests\App\ApiTestCase;
use Greendot\EshopBundle\Tests\App\Factory\CurrencyFactory;

/**
 * Every price asks for the rate. The tests change the table behind Doctrine's back: the old rate coming back
 * means the answer was remembered, the new one means the database was asked.
 */
class ConversionRateRepositoryTest extends ApiTestCase
{
    private ConversionRateRepository $repository;
    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = $this->getEntityManager()->getRepository(ConversionRate::class);
        $this->currency = CurrencyFactory::createOne(['isDefault' => false])->object();
        $this->addRate($this->currency, 0.04, '2020-01-01 00:00:00');
    }

    public function testRateIsQueriedOnceForTheSameSecond(): void
    {
        self::assertSame(0.04, $this->rate('2026-01-01 12:00:00.100000'));
        $this->deleteRates();

        self::assertSame(0.04, $this->rate('2026-01-01 12:00:00.900000'));
    }

    public function testRateThatStartsApplyingLaterIsPickedUp(): void
    {
        $this->addRate($this->currency, 0.05, '2026-01-01 12:00:01');

        self::assertSame(0.04, $this->rate('2026-01-01 12:00:00'));
        self::assertSame(0.05, $this->rate('2026-01-01 12:00:01'));
        self::assertSame(0.04, $this->rate('2025-01-01 00:00:00'), 'An older order keeps the rate of its date');
    }

    public function testCurrenciesAreKeptApart(): void
    {
        $other = CurrencyFactory::createOne(['isDefault' => false])->object();
        $this->addRate($other, 1.0, '2020-01-01 00:00:00');

        self::assertSame(0.04, $this->rate('2026-01-01 12:00:00'));
        self::assertSame(1.0, $this->repository->getByDate($other, new \DateTime('2026-01-01 12:00:00'))?->getRate());
        self::assertSame(0.04, $this->repository->getByDate((int) $this->currency->getId(), new \DateTime('2026-01-01 12:00:00'))?->getRate());
    }

    public function testMissingRateIsRememberedToo(): void
    {
        $this->deleteRates();
        self::assertNull($this->rate('2026-01-01 12:00:00'));
        $this->addRate($this->currency, 0.05, '2020-01-01 00:00:00');

        self::assertNull($this->rate('2026-01-01 12:00:00'));
    }

    public function testDetachedRateIsNotReturned(): void
    {
        $date = new \DateTime('2026-01-01 12:00:00');
        $this->repository->getByDate($this->currency, $date);
        $this->getEntityManager()->clear();

        $rate = $this->repository->getByDate((int) $this->currency->getId(), $date);

        self::assertNotNull($rate);
        self::assertTrue($this->getEntityManager()->contains($rate));
    }

    public function testResetForgetsRates(): void
    {
        $this->rate('2026-01-01 12:00:00');
        $this->deleteRates();

        // What a messenger worker does between messages
        self::getContainer()->get('services_resetter')->reset();

        self::assertNull($this->rate('2026-01-01 12:00:00'));
    }

    public function testSavedRateAppliesImmediately(): void
    {
        $this->rate('2026-01-01 12:00:00');

        $rate = (new ConversionRate())
            ->setCurrency($this->currency)
            ->setRate(0.05)
            ->setCreated(new \DateTime())
            ->setValidFrom(new \DateTime('2025-01-01'));
        $this->repository->save($rate, true);

        self::assertSame(0.05, $this->rate('2026-01-01 12:00:00'));
    }

    private function rate(string $date): ?float
    {
        return $this->repository->getByDate($this->currency, new \DateTime($date))?->getRate();
    }

    private function addRate(Currency $currency, float $rate, string $validFrom): void
    {
        $this->getEntityManager()->getConnection()->insert('conversion_rate', [
            'currency_id' => $currency->getId(),
            'rate' => $rate,
            'valid_from' => $validFrom,
            'created' => $validFrom,
        ]);
    }

    private function deleteRates(): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('DELETE FROM conversion_rate');
    }
}
