<?php

namespace App\Support;

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\EmailValidation;

/**
 * What Laravel's "email" rule asks, in our forms and Fortify's alike
 * (bound in AppServiceProvider): a plain address first (PlainEmail), then
 * the package's own check. A new form gets it by using the "email" rule.
 */
class PlainEmailValidator extends EmailValidator
{
    public function isValid(string $email, EmailValidation $emailValidation): bool
    {
        return PlainEmail::is($email) && parent::isValid($email, $emailValidation);
    }
}
