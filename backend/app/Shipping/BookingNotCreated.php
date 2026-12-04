<?php

namespace App\Shipping;

use RuntimeException;

/** Only use when no booking request was sent, or the carrier explicitly rejected it. */
class BookingNotCreated extends RuntimeException {}
