<?php

namespace Greendot\EshopBundle\Tests\Validator;

use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Greendot\EshopBundle\Validator\Constraints\VoucherAssignableToPurchase;
use Greendot\EshopBundle\Validator\Constraints\VoucherAssignableToPurchaseValidator;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<VoucherAssignableToPurchaseValidator>
 */
class VoucherAssignableToPurchaseValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): VoucherAssignableToPurchaseValidator
    {
        return new VoucherAssignableToPurchaseValidator();
    }

    private function cart(): Purchase
    {
        $purchase = new Purchase();
        $purchase->setMarking(['cart' => 1]);

        return $purchase;
    }

    private function validateVoucher(Voucher $voucher, Purchase $purchase): void
    {
        $this->setObject($voucher);
        $this->validator->validate($purchase, new VoucherAssignableToPurchase());
    }

    public function testPaidVoucherOnItsLastDayIsValid(): void
    {
        $voucher = (new Voucher())->setState('paid')->setDateUntil(new \DateTime('today 00:00:01'));

        $this->validateVoucher($voucher, $this->cart());

        $this->assertNoViolation();
    }

    public function testExpiredVoucherSaysWhen(): void
    {
        $voucher = (new Voucher())->setState('paid')->setDateUntil(new \DateTime('2020-03-05 14:00:00'));

        $this->validateVoucher($voucher, $this->cart());

        $this->buildViolation('Platnost poukazu skončila {{ date }}.')
            ->setParameter('{{ date }}', '5. 3. 2020')
            ->assertRaised();
    }

    public function testUsedVoucher(): void
    {
        $voucher = (new Voucher())->setState('used')->setDateUntil(new \DateTime('2020-03-05'));

        $this->validateVoucher($voucher, $this->cart());

        $this->buildViolation('Poukaz už byl použitý.')->assertRaised();
    }

    public function testUnpaidVoucher(): void
    {
        $voucher = (new Voucher())->setState('not_paid');

        $this->validateVoucher($voucher, $this->cart());

        $this->buildViolation('Poukaz zatím není zaplacený.')->assertRaised();
    }

    public function testVoucherAlreadyOnAnotherPurchase(): void
    {
        $voucher = (new Voucher())->setState('paid')->setPurchaseUsed($this->cart());

        $this->validateVoucher($voucher, $this->cart());

        $this->buildViolation('Poukaz je už uplatněný v jiné objednávce.')->assertRaised();
    }

    public function testPurchaseThatIsNoLongerACart(): void
    {
        $voucher = (new Voucher())->setState('paid');

        $this->validateVoucher($voucher, new Purchase());

        $this->buildViolation('Poukaz není platný.')->assertRaised();
    }
}
