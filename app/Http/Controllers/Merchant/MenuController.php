<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\Merchant;
use App\Models\MerchantProduct;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use App\Support\Money;
use App\Support\SalesTax;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * A merchant's own product menu (ADR 0023): view it, change a product's
 * name, price or description, take it off the menu or put it back, and
 * add one. Changes apply to new redemptions only; past ones keep the name
 * and price they had. Each product has a DC sales tax category (ADR 0027),
 * starting from the merchant's default. Display only: Redemption Fraud
 * Detection checks the amount, never the items. A judge sees the demo merchant's menu, read-only.
 */
class MenuController extends Controller
{
    use ResolvesMerchant;

    /** Keeps the redeem screen short enough to use on a phone. */
    public const MAX_PRODUCTS = 12;

    public function show(Request $request): View
    {
        $merchant = $this->merchant($request);

        return view('merchant.menu', [
            'merchant' => $merchant,
            'products' => $merchant->products()->get(),
            'readOnly' => $request->user()->isReadOnly(),
            'canAdd' => $merchant->mayHaveProducts() && $merchant->products()->count() < self::MAX_PRODUCTS,
            'defaultTax' => SalesTax::defaultFor($merchant),
        ]);
    }

    public function store(Request $request, FormSubmissions $forms): Response
    {
        $merchant = $this->merchant($request);
        abort_unless($merchant->mayHaveProducts(), 403, 'Only the fictional demo merchants have menus.');

        $data = $request->validateWithBag('add', $this->rules(), $this->messages());

        return $forms->once($request, FormSubmissions::MENU_ITEM, ['merchant' => $merchant->id] + $this->fields($data), fn (FormAttempt $attempt) => $this->add($merchant, $data, $attempt));
    }

    /** @param  array<string, mixed>  $data */
    private function add(Merchant $merchant, array $data, FormAttempt $attempt): ?RedirectResponse
    {
        if ($merchant->products()->count() >= self::MAX_PRODUCTS) {
            return redirect()->to(route('merchant.menu').'#add')->with('error', 'The menu already has '.self::MAX_PRODUCTS.' products, the most it can hold. Take one off the menu or change it instead.');
        }

        DB::transaction(function () use ($merchant, $data, $attempt) {
            $product = $merchant->products()->create([
                'tax_category' => SalesTax::defaultFor($merchant),
                ...$this->fields($data),
                'is_available' => true,
                'position' => (int) $merchant->products()->max('position') + 1,
            ]);
            $attempt->finish(['id' => $product->id]);
        });

        return null;
    }

    public function update(Request $request, MerchantProduct $product): RedirectResponse
    {
        abort_unless($product->merchant_id === $this->merchant($request)->id, 403, 'That product is on another business\'s menu.');

        $data = $request->validateWithBag('product'.$product->id, $this->rules(), $this->messages());
        $product->update([...$this->fields($data), 'is_available' => $request->boolean('is_available')]);

        return redirect()->to(route('merchant.menu').'#product-'.$product->id)->with('status', $product->is_available
            ? "{$product->name} saved: ".Money::format($product->price_cents).', on the menu.'
            : "{$product->name} saved and taken off the menu. Employees won't see it until you put it back.");
    }

    /** @return array<string, list<string>> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'price' => ['required', 'regex:/^\d{1,4}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'],
            'description' => ['nullable', 'string', 'max:160'],
            // Left out, a product keeps its category (a new one gets the merchant's default).
            'tax_category' => ['nullable', Rule::in(SalesTax::categories())],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'price.regex' => 'Enter a price in dollars, like 5.75.',
            'price.not_regex' => 'Enter a price greater than zero.',
            'tax_category.in' => 'Choose one of the tax categories listed.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, price_cents: int, description: ?string, tax_category?: string}
     */
    private function fields(array $data): array
    {
        return array_filter([
            'name' => trim($data['name']),
            'price_cents' => Money::toCents($data['price']),
            'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
            'tax_category' => $data['tax_category'] ?? null,
        ], fn ($value, $key) => $key !== 'tax_category' || $value !== null, ARRAY_FILTER_USE_BOTH);
    }
}
