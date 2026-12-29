<?php

namespace App\Services\Districts;

use App\Models\MerchantApplication;
use Closure;
use Illuminate\Validation\Rule;

/**
 * What a shop answers when it applies or corrects its answers (ADR 0058): the
 * rules, and the exact values saved and signed for. None of it but the trading
 * name, address and category ever reaches the AI.
 */
final class ApplicantAnswers
{
    public const ROLES = ['owner' => 'Owner', 'manager' => 'Manager'];

    /** The parts of the independence rule a shop answers yes or no to => the question. */
    public const YES_NO = [
        'is_franchise' => 'Is it a franchise?',
        'outside_control' => 'Is it part of a chain, or controlled by a parent company, a private-equity firm or a public company?',
        'dc_area_based' => 'Is the owner, or the company that owns it, based in the DC area?',
    ];

    /** Every answer, in the form's order, with the words the error list uses. */
    public const LABELS = [
        'business_name' => 'Trading name', 'legal_name' => 'Legal name', 'licence_number' => 'DC business license number', 'address' => 'Shop address in DC', 'category' => 'Category',
        'applicant_name' => 'Your name', 'applicant_role' => 'Your role', 'contact_email' => 'Business email', 'phone' => 'Business phone',
        'location_count' => 'Number of locations', 'is_franchise' => 'Franchise', 'outside_control' => 'Outside control', 'dc_area_based' => 'Based in the DC area',
        'independence_answer' => 'Anything else', 'statement' => 'Signed statement',
    ];

    public const NOT_A_TAX_NUMBER = 'That looks like a Social Security or tax number. Please don\'t enter those here. Use the number on your DC Basic Business License.';

    public const NO_SSN = 'Please take out the number that looks like a Social Security number. We never need it.';

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'business_name' => ['required', 'string', 'max:120'],
            'legal_name' => ['nullable', 'required_without:same_name', 'string', 'max:160'],
            'same_name' => ['nullable', 'in:1'],
            'licence_number' => ['nullable', 'required_without:no_licence', 'string', 'max:30', self::licenceRule(...)],
            'no_licence' => ['nullable', 'in:1'],
            'address' => ['required', 'string', 'max:200'],
            'category' => ['required', Rule::in(array_keys(MerchantApplication::CATEGORIES))],
            'applicant_name' => ['required', 'string', 'min:2', 'max:120'],
            'applicant_role' => ['required', Rule::in(array_keys(self::ROLES))],
            'contact_email' => ['required', 'string', 'email:rfc', 'max:254'],
            'phone' => ['required', 'string', 'max:30', self::phoneRule(...)],
            'location_count' => ['required', 'integer', 'between:1,999'],
            ...array_fill_keys(array_keys(self::YES_NO), ['required', 'in:0,1']),
            'independence_answer' => ['nullable', 'string', 'max:1000', self::noSsnRule(...)],
            'statement' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'legal_name.required_without' => 'Enter the legal name, or tick "Same as the trading name".',
            'licence_number.required_without' => 'Enter the number, or tick "I don\'t have it with me".',
            'business_name.required' => 'Enter the name on your door.',
            'address.required' => 'Enter the shop\'s street address.',
            'category.*' => 'Choose the closest category.',
            'applicant_name.required' => 'Enter your name.',
            'contact_email.required' => 'Enter an email address for the business.',
            'phone.required' => 'Enter a phone number for the business.',
            'applicant_role.*' => 'Say whether you are the owner or a manager.',
            'location_count.*' => 'Enter how many locations there are, as a number from 1.',
            'is_franchise.*' => 'Answer yes or no.', 'outside_control.*' => 'Answer yes or no.', 'dc_area_based.*' => 'Answer yes or no.',
            'statement.accepted' => 'Tick the statement to sign it. We can\'t take an application without it.',
        ];
    }

    /** @return array<string, string> the names Laravel's own messages use, in lower case */
    public static function attributes(): array
    {
        return array_map(lcfirst(...), array_diff_key(self::LABELS, ['licence_number' => 1])) + ['licence_number' => 'DC business license number'];
    }

    /**
     * The values to save, tidied. Takes a checked form, or the seed's shorter list: what wasn't asked stays empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function columns(array $data): array
    {
        $text = fn (string $key) => trim((string) ($data[$key] ?? '')) ?: null;
        $yesNo = fn (string $key) => isset($data[$key]) ? (bool) (int) $data[$key] : null;

        return [
            'business_name' => $text('business_name'),
            'legal_name' => $text('legal_name') ?? (($data['same_name'] ?? null) ? $text('business_name') : null),
            'licence_number' => ($licence = $text('licence_number')) === null ? null : self::licence($licence),
            'address' => $text('address'),
            'category' => $data['category'],
            'applicant_name' => $text('applicant_name'),
            'applicant_role' => $data['applicant_role'] ?? null,
            'contact_email' => mb_strtolower((string) $text('contact_email')),
            'phone' => ($phone = $text('phone')) === null ? null : self::phone($phone),
            'location_count' => isset($data['location_count']) ? (int) $data['location_count'] : null,
            'is_franchise' => $yesNo('is_franchise'),
            'outside_control' => $yesNo('outside_control'),
            'dc_area_based' => $yesNo('dc_area_based'),
            'independence_answer' => (string) $text('independence_answer'),
        ];
    }

    /** @return array<string, mixed> the columns of an application as they are now */
    public static function of(MerchantApplication $application): array
    {
        return $application->only(array_keys(self::columns(['category' => null])));
    }

    /** @return array<string, string> an application's answers as the form would have sent them, to fill it in again */
    public static function asTyped(MerchantApplication $application): array
    {
        $answers = self::of($application);
        // From before these questions: leave them open instead of guessing.
        $signed = $application->applicant_name !== null;

        return array_map(fn ($v) => is_bool($v) ? ($v ? '1' : '0') : (string) $v, $answers)
            + ['same_name' => '', 'no_licence' => $signed && $application->licence_number === null ? '1' : ''];
    }

    /** "4003-2680-8706" => "400326808706". A few licences have letters and keep their dash (VEB-03586). */
    public static function licence(string $typed): string
    {
        $number = mb_strtoupper((string) preg_replace('/\s+/', '', $typed));

        return preg_match('/^[\d-]+$/', $number) ? str_replace('-', '', $number) : $number;
    }

    /** Ten digits, without a leading 1. */
    public static function phone(string $typed): string
    {
        return (string) preg_replace('/^1(?=\d{10}$)/', '', (string) preg_replace('/\D/', '', $typed));
    }

    private static function licenceRule(string $attribute, mixed $value, Closure $fail): void
    {
        $number = self::licence((string) $value);
        match (true) {
            preg_match('/^\d{9}$/', $number) === 1 => $fail(self::NOT_A_TAX_NUMBER),
            preg_match('/^(?=.*\d)[A-Z0-9-]{6,20}$/', $number) !== 1 => $fail('Enter the number as it is on the license. It is usually 12 digits.'),
            default => null,
        };
    }

    private static function phoneRule(string $attribute, mixed $value, Closure $fail): void
    {
        if (preg_match('/^[\d\s().+-]+$/', (string) $value) !== 1 || preg_match('/^[2-9]\d{9}$/', self::phone((string) $value)) !== 1) {
            $fail('Enter a US phone number with its area code, like 202-555-0134.');
        }
    }

    private static function noSsnRule(string $attribute, mixed $value, Closure $fail): void
    {
        if (preg_match('/\b\d{3}[- ]\d{2}[- ]\d{4}\b/', (string) $value) === 1) {
            $fail(self::NO_SSN);
        }
    }
}
