<?php

namespace Greendot\EshopBundle\Validator\Constraints;

use Greendot\EshopBundle\Entity\Project\Purchase;
use Greendot\EshopBundle\Entity\Project\Voucher;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\ConstraintValidator;
use Greendot\EshopBundle\Workflow\PurchaseWorkflowContract as PWC;

/**
 * Reports one violation, the first reason the voucher can't go on the purchase, so the customer reads why.
 */
final class VoucherAssignableToPurchaseValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof VoucherAssignableToPurchase) {
            throw new UnexpectedTypeException($constraint, VoucherAssignableToPurchase::class);
        }

        if (null === $value) return;

        if (!$value instanceof Purchase) {
            throw new UnexpectedTypeException($value, Purchase::class);
        }

        /** @var Voucher $voucher */
        $voucher = $this->context->getObject();

        if ($voucher->getPurchaseUsed() !== null && $voucher->getPurchaseUsed() !== $value) {
            $this->context->buildViolation($constraint->usedElsewhereMessage)->addViolation();
            return;
        }

        if ($voucher->getState() === 'used') {
            $this->context->buildViolation($constraint->usedMessage)->addViolation();
            return;
        }

        $expiry = $voucher->getDateUntil();
        if ($expiry !== null && $voucher->isExpiredAt(new \DateTimeImmutable())) {
            $this->context->buildViolation($constraint->expiredMessage)
                ->setParameter('{{ date }}', $expiry->format('j. n. Y'))
                ->addViolation();
            return;
        }

        if ($voucher->getState() !== 'paid') {
            $this->context->buildViolation($constraint->notPaidMessage)->addViolation();
            return;
        }

        if (!$value->hasPlace(PWC::S_CART->value)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
