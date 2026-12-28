<?php

namespace App\Http\Requests;

use App\Support\PlainEmail;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest;

/** Fortify's sign-in form, with a longest email address. Any other wrong address gets the usual "don't match" answer. */
class SignInRequest extends LoginRequest
{
    /** @return array<string, mixed> */
    public function rules()
    {
        return [Fortify::username() => ['required', 'string', 'max:'.PlainEmail::MAX_LENGTH]] + parent::rules();
    }
}
