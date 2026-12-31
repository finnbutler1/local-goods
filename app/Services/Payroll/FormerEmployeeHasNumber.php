<?php

namespace App\Services\Payroll;

use RuntimeException;

/** Someone who left still holds this payroll number: HR is asked first, and told nothing about who. */
class FormerEmployeeHasNumber extends RuntimeException {}
