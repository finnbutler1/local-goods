<?php

namespace App\Services;

use RuntimeException;

/** Raising a payment limit without the admin's own password (ADR 0053). Nothing was changed. */
class PaymentLimitPasswordNeeded extends RuntimeException {}
