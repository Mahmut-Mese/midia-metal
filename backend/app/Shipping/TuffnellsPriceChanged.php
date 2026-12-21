<?php

namespace App\Shipping;

/** A definite rejection. Do not resubmit the customer's stale freight quote. */
class TuffnellsPriceChanged extends BookingNotCreated
{
    public function __construct(public readonly ?int $newTotalPence)
    {
        parent::__construct('Tuffnells changed its price and did not book this consignment. Review the price in your Tuffnells account. Check other carriers separately.');
    }
}
