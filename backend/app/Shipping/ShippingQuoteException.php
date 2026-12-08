<?php

namespace App\Shipping;

use RuntimeException;

/** Only deliberately authored, customer-safe delivery failures belong here. */
class ShippingQuoteException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $carrier = null,
    ) {
        parent::__construct($message);
    }
}
