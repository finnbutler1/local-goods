<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Models\MerchantChangeRequest;
use App\Services\Districts\ApplicantAnswers;
use App\Services\Districts\ShopChanges;
use App\Services\Forms\FormAttempt;
use App\Services\Forms\FormSubmissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shop Details (ADR 0058): what we have about the shop, and asking for a new
 * name or address. Nothing changes until a person approves. A judge sees the
 * demo shop's page read-only, without its legal name or license number.
 */
class ShopDetailsController extends Controller
{
    use ResolvesMerchant;

    public function show(Request $request): View
    {
        $merchant = $this->merchant($request);
        $requests = MerchantChangeRequest::where('merchant_id', $merchant->id)->latest('id')->get();

        return view('merchant.details', [
            'merchant' => $merchant,
            'readOnly' => $request->user()->isReadOnly(),
            'refusal' => ShopChanges::refusalFor($request->user(), $merchant),
            'open' => $requests->first(fn (MerchantChangeRequest $r) => $r->isOpen()),
            'past' => $requests->reject(fn (MerchantChangeRequest $r) => $r->isOpen()),
        ]);
    }

    public function store(Request $request, ShopChanges $changes, FormSubmissions $forms): Response
    {
        $merchant = $this->merchant($request);
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(MerchantChangeRequest::KINDS))]])['kind'];
        $data = $request->validateWithBag($kind, ShopChanges::rules($kind), ApplicantAnswers::messages() + [
            'name.required' => 'Enter the name on your door.', 'legal_name.required' => 'Enter the legal name.', 'licence_number.required' => 'Enter the number on your license.',
        ], ['name' => 'trading name', 'legal_name' => 'legal name', 'licence_number' => 'license number']);

        return $forms->once($request, FormSubmissions::SHOP_CHANGE, ['merchant' => $merchant->id, 'kind' => $kind] + $data,
            function (FormAttempt $attempt) use ($changes, $merchant, $request, $kind, $data) {
                try {
                    $changes->request($merchant, $request->user(), $kind, $data, $attempt);
                } catch (InvalidArgumentException $e) {
                    return redirect()->to(route('merchant.details').'#change-'.$kind)->withInput()->with('error', $e->getMessage());
                }

                return null;
            });
    }

    public function withdraw(Request $request, MerchantChangeRequest $merchantChangeRequest, ShopChanges $changes): RedirectResponse
    {
        abort_unless($merchantChangeRequest->merchant_id === $this->merchant($request)->id, 404);
        $back = redirect()->route('merchant.details');

        try {
            $changes->withdraw($merchantChangeRequest, $request->user());
        } catch (InvalidArgumentException $e) {
            return $back->with('error', $e->getMessage());
        }

        return $back->with('status', 'Withdrawn. Nothing about your shop changed.');
    }
}
