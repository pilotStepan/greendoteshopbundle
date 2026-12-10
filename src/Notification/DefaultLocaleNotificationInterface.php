<?php

declare(strict_types=1);

namespace Greendot\EshopBundle\Notification;

/**
 * Marks a purchase notification for the shop's staff (not the customer): PurchaseNotificationRuntime renders it
 * in the app's default locale instead of the purchase's.
 *
 * Only the translator and the template follow the locale. Translatable entities the request has already loaded
 * (product, transportation and payment names) keep the locale they were loaded in.
 */
interface DefaultLocaleNotificationInterface
{
}
