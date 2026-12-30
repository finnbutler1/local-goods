<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use App\Models\SignInEmailChange;
use App\Services\Auth\PaymentProof;
use App\Services\Auth\SignInEmailChanges;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The page a person opens from their new address, signed out, when Local
 * Goods is asked to move their sign-in (ADR 0061): two recent payments, to
 * prove who they are. It names nobody, no employer and no address, and says
 * only right or wrong. The link works like an invite link: the page posts the
 * part after #, and the session keeps the number and a fingerprint, not the token.
 */
class SignInMoveController extends Controller
{
    private const KEY = 'sign_in_move';

    public const WRONG = 'Those two payments don\'t match what we have. Check the shop, the day and the exact amount of each.';

    public const OVER = 'That link doesn\'t work any more. Nothing has moved, and any credits stay safe in the wallet. Write to us if you need help.';

    public function __construct(private SignInEmailChanges $changes) {}

    public function link(): View
    {
        return view('sign-in-move.open');
    }

    public function open(Request $request): RedirectResponse
    {
        $change = $this->changes->forLink($request->validate(['link' => ['required', 'string', 'max:500']])['link']);
        if ($change === null || ! $change->isByLocalGoods()) {
            return redirect()->route('sign-in-move')->with('error', self::OVER);
        }
        $request->session()->put(self::KEY, [$change->id, hash('sha256', $change->token_hash)]);

        return redirect()->route('sign-in-move.show');
    }

    public function show(Request $request): View|RedirectResponse
    {
        $change = $this->current($request);
        if ($change === null) {
            return redirect()->route('sign-in-move')->with('error', self::OVER);
        }

        return view('sign-in-move.show', [
            'proved' => $change->proved_at !== null,
            'triesLeft' => SignInEmailChanges::TRIES - $change->failed_proofs,
            // Every shop that ever took a payment here is public already; the list says nothing about this person.
            'shops' => Merchant::orderBy('name')->pluck('name', 'id'),
            'count' => PaymentProof::NEEDED,
        ]);
    }

    public function prove(Request $request): RedirectResponse
    {
        $change = $this->current($request);
        if ($change === null) {
            return redirect()->route('sign-in-move')->with('error', self::OVER);
        }
        $rules = $messages = [];
        foreach (range(1, PaymentProof::NEEDED) as $n) {
            $rules += ["shop_{$n}" => ['required', 'integer', Rule::exists('merchants', 'id')], "day_{$n}" => ['required', 'date_format:Y-m-d'], "amount_{$n}" => ['required', 'regex:/^\\$?\d{1,4}(\.\d{2})?$/']];
            $messages += ["shop_{$n}.*" => 'Choose the shop.', "day_{$n}.*" => 'Choose the day.', "amount_{$n}.*" => 'Enter the exact amount, like 6.50.'];
        }
        $data = $request->validate($rules, $messages);
        try {
            $right = $this->changes->prove($change, collect(range(1, PaymentProof::NEEDED))->map(fn (int $n) => [
                'shop' => (int) $data["shop_{$n}"], 'day' => $data["day_{$n}"], 'cents' => Money::toCents(ltrim($data["amount_{$n}"], '$')),
            ])->all());
        } catch (InvalidArgumentException) {
            $right = false;
        }
        if ($right) {
            return redirect()->route('sign-in-move.show')->with('status', 'Thank you. That matches.');
        }

        // The answers aren't put back in the form or the session.
        return $change->refresh()->isOpen()
            ? redirect()->route('sign-in-move.show')->withErrors(['payments' => self::WRONG])
            : redirect()->route('sign-in-move')->with('error', self::OVER);
    }

    private function current(Request $request): ?SignInEmailChange
    {
        [$id, $print] = $request->session()->get(self::KEY, [0, '']);
        $change = SignInEmailChange::find($id);

        return $change !== null && $change->isByLocalGoods() && $change->isOpen() && $change->token_hash !== null
            && hash_equals(hash('sha256', $change->token_hash), $print) ? $change : null;
    }
}
