<?php

namespace App\Services\Payments;

use RuntimeException;

/**
 * A message from Stripe that could not be saved because something else in it
 * clashes with a saved record, twice in a row (ADR 0057). Nothing was saved:
 * Stripe is asked to send it again, and an alert says so.
 */
class StripeMessageClash extends RuntimeException {}
