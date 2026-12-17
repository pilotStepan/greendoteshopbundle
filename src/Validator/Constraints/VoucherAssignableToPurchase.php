<?php
namespace Greendot\EshopBundle\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

#[\Attribute]
class VoucherAssignableToPurchase extends Constraint
{
    /** The purchase is no longer a cart. */
    public string $message = 'Poukaz není platný.';
    public string $usedElsewhereMessage = 'Poukaz je už uplatněný v jiné objednávce.';
    public string $usedMessage = 'Poukaz už byl použitý.';
    public string $expiredMessage = 'Platnost poukazu skončila {{ date }}.';
    public string $notPaidMessage = 'Poukaz zatím není zaplacený.';
}
