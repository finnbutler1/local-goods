<?php

namespace App\Services\Districts;

use Illuminate\Validation\ValidationException;

/** The shop is suspended or closed (ADR 0058). Its own class, so a pay code never takes it for "not enough credits". */
class ShopNotTakingSales extends ValidationException {}
