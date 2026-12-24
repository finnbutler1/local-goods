<?php

namespace Tests\Fakes;

use App\Services\Payments\StripeGateway;
use App\Services\Payments\StripeGatewayException;
use App\Services\Payments\StripeSdkGateway;
use Closure;
use Stripe\Exception\IdempotencyException;
use Stripe\Exception\UnknownApiErrorException;

/**
 * Stripe for tests: no network. Records every call, hands out predictable
 * ids, remembers idempotency keys like Stripe does, and can be told to fail.
 */
class FakeStripeGateway implements StripeGateway
{
    /** @var list<array{0: string, 1: array}> */
    public array $calls = [];

    /** @var array<string, array> */
    public array $accounts = [];

    /** @var list<array> */
    public array $transfers = [];

    /** @var list<array> PaymentIntents Stripe "has", for reconciliation. */
    public array $paymentIntents = [];

    public array $balance = ['available' => [['amount' => 0, 'currency' => 'usd']], 'pending' => [['amount' => 0, 'currency' => 'usd']]];

    /** Next transfer fails with this (plain English), once per entry. */
    public array $transferFailures = [];

    /** @var array<string, array> */
    private array $byIdempotencyKey = [];

    private int $counter = 0;

    /** Next Checkout Session fails with this (plain English), once. */
    public ?string $checkoutFailure = null;

    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['checkout', $params];

            // Like the real API (2026-09-30): Checkout refuses payment_method_types.
            if (array_key_exists('payment_method_types', $params)) {
                throw new StripeGatewayException('Stripe refused the request (InvalidRequestException, field payment_method_types).');
            }

            if ($this->checkoutFailure !== null) {
                [$message, $this->checkoutFailure] = [$this->checkoutFailure, null];

                throw new StripeGatewayException($message);
            }
            $id = 'cs_test_'.$this->next();
            // Like the real API, retrieving a session returns its client secret (embedded) or its url (hosted) too.
            $this->sessions[$id] = ['id' => $id, 'object' => 'checkout.session', 'status' => 'open', 'ui_mode' => $params['ui_mode'] ?? 'hosted_page']
                + (($params['ui_mode'] ?? null) === 'embedded_page' ? ['client_secret' => $id.'_secret_fake'] : ['url' => 'https://checkout.stripe.test/'.$id]);

            return $this->sessions[$id];
        });
    }

    /** Next test payment fails with this (plain English), once: [message, definite = true]. */
    public ?array $testPaymentFailure = null;

    public function createTestPayment(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['test_payment', $params];

            // Like the real API (2026-09-30): PaymentIntents refuse payment_method_types,
            // and confirming with automatic methods needs a return_url or no redirects.
            if (array_key_exists('payment_method_types', $params)) {
                throw new StripeGatewayException('Stripe refused the request (InvalidRequestException). Stripe says: The `payment_method_types` parameter is no longer supported.');
            }
            if (($params['confirm'] ?? false) && ($params['automatic_payment_methods']['allow_redirects'] ?? null) !== 'never' && ! isset($params['return_url'])) {
                throw new StripeGatewayException('Stripe refused the request (InvalidRequestException). Stripe says: a return_url is required when confirming with redirect-based payment methods.');
            }

            if ($this->testPaymentFailure !== null) {
                [[$message, $definite], $this->testPaymentFailure] = [$this->testPaymentFailure + [1 => true], null];

                throw new StripeGatewayException($message, definite: $definite);
            }

            $n = $this->next();

            return $this->paymentIntents[] = [
                'id' => 'pi_test_'.$n, 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => $params['amount'],
                'amount_received' => $params['amount'], 'currency' => $params['currency'], 'latest_charge' => 'ch_test_'.$n,
                'transfer_group' => $params['transfer_group'] ?? null, 'metadata' => $params['metadata'] ?? [], 'created' => time(),
            ];
        });
    }

    /** @var array<string, array> Checkout Sessions made, by id, with their status. */
    public array $sessions = [];

    /** Next retrieve or expire fails with this (plain English), once. */
    public ?string $sessionFailure = null;

    /** The employer paid in this session (as when Stripe completes it). */
    public function completeSession(string $id): void
    {
        $this->sessions[$id]['status'] = 'complete';
    }

    public function retrieveCheckoutSession(string $sessionId): array
    {
        $this->calls[] = ['checkout.retrieve', ['id' => $sessionId]];
        $this->failSessionCallIfTold();

        return $this->sessions[$sessionId] ?? throw new StripeGatewayException('Stripe refused the request (InvalidRequestException, No such checkout.session).');
    }

    public function expireCheckoutSession(string $sessionId): array
    {
        $this->calls[] = ['checkout.expire', ['id' => $sessionId]];
        $this->failSessionCallIfTold();

        // Like the real API: only an open session can be expired.
        if (($this->sessions[$sessionId]['status'] ?? null) !== 'open') {
            throw new StripeGatewayException('Stripe refused the request (InvalidRequestException, session is not open).');
        }

        $this->sessions[$sessionId]['status'] = 'expired';

        return $this->sessions[$sessionId];
    }

    private function failSessionCallIfTold(): void
    {
        if ($this->sessionFailure !== null) {
            [$message, $this->sessionFailure] = [$this->sessionFailure, null];

            throw new StripeGatewayException($message);
        }
    }

    /**
     * If set, account creation raises this as a PHP user warning, exactly as
     * stripe-php 22 does for a "Stripe-Notice" response header.
     */
    public ?string $accountNotice = null;

    public function createExpressAccount(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['account', $params];

            if ($this->accountNotice !== null) {
                trigger_error($this->accountNotice, E_USER_WARNING);
            }
            $id = 'acct_test_'.$this->next();

            return $this->accounts[$id] = self::v2Account($id, 'restricted', waitingOnMerchant: true);
        });
    }

    /** Like Stripe: transfers active at once; payouts wait for a bank account. */
    public function createDemoAccount(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['demo_account', $params];
            $id = 'acct_test_'.$this->next();

            $account = self::v2Account($id, 'active', waitingOnMerchant: false);
            $account['dashboard'] = 'none';
            $account['configuration']['recipient']['capabilities']['stripe_balance']['payouts']['status'] = 'restricted';
            $account['requirements']['entries'] = [['awaiting_action_from' => 'user', 'description' => 'external_account', 'errors' => []]];

            return $this->accounts[$id] = $account;
        });
    }

    /** Like Stripe (trial of 2026-10-30): with no bank account, transfers are active and payouts restricted. */
    public function createOperatingAccount(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['operating_account', $params];
            $id = 'acct_test_'.$this->next();

            $account = self::v2Account($id, 'active', waitingOnMerchant: false);
            $account['dashboard'] = 'none';
            $account['configuration']['recipient']['capabilities']['stripe_balance']['payouts']['status'] = 'restricted';
            $account['requirements']['entries'] = [['awaiting_action_from' => 'user', 'description' => 'external_account', 'errors' => []]];

            return $this->accounts[$id] = $account;
        });
    }

    public function addTestBankAccount(string $accountId, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, ['account' => $accountId], function () use ($accountId) {
            $this->calls[] = ['bank_account', ['account' => $accountId]];
            $this->accounts[$accountId] ?? throw new StripeGatewayException('No such account.');
            $this->accounts[$accountId] = ['dashboard' => 'none'] + self::v2Account($accountId, 'active', waitingOnMerchant: false);

            return ['id' => 'ba_test_'.$this->next(), 'object' => 'bank_account', 'account' => $accountId];
        });
    }

    public function createAccountLink(string $accountId, string $refreshUrl, string $returnUrl): array
    {
        $this->calls[] = ['account_link', compact('accountId', 'refreshUrl', 'returnUrl')];

        return ['url' => 'https://connect.stripe.test/setup/'.$accountId];
    }

    public function retrieveAccount(string $accountId): array
    {
        $this->calls[] = ['retrieve_account', ['id' => $accountId]];

        return $this->accounts[$accountId] ?? throw new StripeGatewayException('No such account.');
    }

    /** Pretends the merchant finished Stripe's onboarding form. */
    public function completeOnboarding(string $accountId): array
    {
        return $this->accounts[$accountId] = self::v2Account($accountId, 'active', waitingOnMerchant: false);
    }

    /** An Accounts v2 account as Stripe returns it with configuration.recipient and requirements included. */
    public static function v2Account(string $id, string $transfers, bool $waitingOnMerchant): array
    {
        return [
            'id' => $id,
            'object' => 'v2.core.account',
            'dashboard' => 'express',
            'configuration' => ['recipient' => ['applied' => true, 'capabilities' => ['stripe_balance' => [
                'stripe_transfers' => ['status' => $transfers, 'status_details' => []],
                'payouts' => ['status' => $transfers, 'status_details' => []],
            ]]]],
            'requirements' => ['entries' => $waitingOnMerchant
                ? [['awaiting_action_from' => 'user', 'description' => 'business_details', 'errors' => []]]
                : []],
        ];
    }

    public function createTransfer(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['transfer', $params];

            if ($this->transferFailures !== []) {
                [$message, $definite] = array_shift($this->transferFailures) + [1 => true];

                throw new StripeGatewayException($message, definite: $definite);
            }

            return $this->transfers[] = $params + ['id' => 'tr_test_'.$this->next(), 'object' => 'transfer', 'created' => time(), 'reversed' => false];
        });
    }

    /** Next reversal / refund fails with this, once per entry: [message, definite = true]. */
    public array $reversalFailures = [];

    public array $refundFailures = [];

    /** @var list<array> Refunds Stripe "has", for reconciliation and webhooks. */
    public array $refunds = [];

    /** @var list<array> Disputes Stripe "has" (ADR 0051). */
    public array $disputes = [];

    /** @var list<array> Payouts from the platform balance to a bank that Stripe "has" (ADR 0051). */
    public array $payouts = [];

    /** Status the next refunds come back with (Stripe test mode: succeeded). */
    public string $refundStatus = 'succeeded';

    /**
     * Like Stripe (trial of 2026-10-24): the reversal is added to the
     * transfer's reversals list, newest first, with its metadata, and
     * amount_reversed adds up. Refuses more than is left on the transfer.
     */
    public function reverseTransfer(string $transferId, array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, ['transfer' => $transferId] + $params, function () use ($transferId, $params) {
            $this->calls[] = ['reversal', ['transfer' => $transferId] + $params];
            $this->failIfTold($this->reversalFailures);

            $index = array_search($transferId, array_column($this->transfers, 'id'), true);
            if ($index === false) {
                throw new StripeGatewayException('Stripe refused the request (resource_missing). Stripe says: No such transfer.');
            }
            $transfer = &$this->transfers[$index];
            $transfer['amount_reversed'] ??= 0;
            if ($params['amount'] > $transfer['amount'] - $transfer['amount_reversed']) {
                throw new StripeGatewayException('Stripe refused the request (parameter_invalid_integer, field amount). Stripe says: Amount is greater than the transfer amount left.');
            }

            $id = 'trr_test_'.$this->next();
            $reversal = ['id' => $id, 'object' => 'transfer_reversal', 'amount' => $params['amount'], 'currency' => 'usd', 'balance_transaction' => 'txn_'.$id,
                'transfer' => $transferId, 'metadata' => $params['metadata'] ?? [], 'created' => time()];
            $transfer['amount_reversed'] += $params['amount'];
            $transfer['reversed'] = $transfer['amount_reversed'] === $transfer['amount'];
            $data = $transfer['reversals']['data'] ?? [];
            array_unshift($data, $reversal);
            $transfer['reversals'] = ['object' => 'list', 'data' => $data, 'total_count' => count($data)];

            return $reversal;
        });
    }

    public function createRefund(array $params, string $idempotencyKey): array
    {
        return $this->remember($idempotencyKey, $params, function () use ($params) {
            $this->calls[] = ['refund', $params];
            $this->failIfTold($this->refundFailures);

            return $this->refunds[] = ['id' => 're_test_'.$this->next(), 'object' => 'refund', 'amount' => $params['amount'], 'currency' => 'usd',
                'payment_intent' => $params['payment_intent'], 'status' => $this->refundStatus, 'metadata' => $params['metadata'] ?? [], 'created' => time()];
        });
    }

    public function findTransfers(string $transferGroup): array
    {
        $this->lookup('transfers', $transferGroup);

        return array_values(array_filter($this->transfers, fn (array $t) => ($t['transfer_group'] ?? null) === $transferGroup));
    }

    public function findReversals(string $transferId): array
    {
        $this->lookup('reversals', $transferId);

        return $this->transfer($transferId)['reversals']['data'] ?? [];
    }

    public function findRefunds(string $paymentIntentId): array
    {
        $this->lookup('refunds', $paymentIntentId);

        return array_values(array_filter($this->refunds, fn (array $r) => $r['payment_intent'] === $paymentIntentId));
    }

    private function lookup(string $what, string $for): void
    {
        $this->calls[] = ['lookup', ['what' => $what, 'for' => $for]];
        if ($this->lookupFailures > 0) {
            $this->lookupFailures--;

            throw new StripeGatewayException('Could not reach Stripe. Nothing was lost; it will be tried again.', definite: false);
        }
    }

    public function listRefunds(int $since, int $max = 300): array
    {
        return $this->refunds;
    }

    /** The transfer Stripe "has" with this id, as a webhook would carry it. */
    public function transfer(string $id): array
    {
        return collect($this->transfers)->firstWhere('id', $id) ?? throw new StripeGatewayException('No such transfer.');
    }

    private function failIfTold(array &$failures): void
    {
        if ($failures !== []) {
            [$message, $definite] = array_shift($failures) + [1 => true];

            throw new StripeGatewayException($message, definite: $definite);
        }
    }

    /** Stripe can't be read this many times: the account balance, as at the end of a reconciliation. */
    public int $balanceFailures = 0;

    public function retrieveBalance(): array
    {
        if ($this->balanceFailures > 0) {
            $this->balanceFailures--;
            throw new StripeGatewayException('Stripe could not be reached (fake).', definite: false);
        }
        $this->calls[] = ['balance', []];

        return $this->balance;
    }

    /** Next account balance read fails with this (plain English), once. */
    public ?string $accountBalanceFailure = null;

    /** @var array<string, int> a connected account's balance in cents, when set; otherwise worked out from the transfers. */
    public array $accountBalances = [];

    /** A connected account's balance: what was transferred to it, less what was reversed. All available, as in the trial. */
    public function retrieveAccountBalance(string $accountId): array
    {
        $this->calls[] = ['account_balance', ['account' => $accountId]];
        $this->accounts[$accountId] ?? throw new StripeGatewayException('No such account.');
        if ($this->accountBalanceFailure !== null) {
            [$message, $this->accountBalanceFailure] = [$this->accountBalanceFailure, null];

            throw new StripeGatewayException($message);
        }

        $cents = $this->accountBalances[$accountId] ?? array_sum(array_map(fn (array $t) => $t['amount'] - ($t['amount_reversed'] ?? 0),
            array_filter($this->transfers, fn (array $t) => ($t['destination'] ?? null) === $accountId)));

        return ['object' => 'balance', 'available' => [['amount' => $cents, 'currency' => 'usd']], 'pending' => [['amount' => 0, 'currency' => 'usd']]];
    }

    public function retrievePaymentIntent(string $paymentIntentId): array
    {
        $this->lookup('payment', $paymentIntentId);

        return collect($this->paymentIntents)->firstWhere('id', $paymentIntentId) ?? ['id' => $paymentIntentId, 'object' => 'payment_intent', 'metadata' => []];
    }

    public function retrieveDispute(string $disputeId): array
    {
        $this->lookup('dispute', $disputeId);

        return collect($this->disputes)->firstWhere('id', $disputeId) ?? throw new StripeGatewayException('No such dispute: '.$disputeId, definite: true);
    }

    public function listPaymentIntents(int $since, int $max = 300): array
    {
        return $this->paymentIntents;
    }

    public function listDisputes(int $since, int $max = 300): array
    {
        return $this->disputes;
    }

    public function listPayouts(int $since, int $max = 300): array
    {
        return $this->payouts;
    }

    public function listTransfers(int $since, int $max = 300): array
    {
        return $this->transfers;
    }

    /** @return list<array> the params of every call of this kind */
    public function callsOf(string $kind): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->calls, fn ($c) => $c[0] === $kind)));
    }

    /** @var list<string> every idempotency key used, in order */
    public array $idempotencyKeys = [];

    /** @var array<string, array> the params each key was first used with */
    private array $paramsByIdempotencyKey = [];

    /**
     * Runs once, after Stripe has acted on the next transfer, reversal or
     * refund but before that request gets its answer: the moment another
     * request can arrive. Stripe answers that one "in use" for the same key.
     */
    public ?Closure $beforeAnswer = null;

    /** Stripe acts on this many requests whose answers never arrive (a lost connection). */
    public int $loseAnswers = 0;

    /** @var array<string, true> keys of requests still being worked on */
    private array $inProgress = [];

    /**
     * Like Stripe: a reused key replays its answer, but only for exactly the
     * same params; a key whose first request is still running is refused
     * with HTTP 409. The errors go through the real gateway's own reading.
     */
    private function remember(string $key, array $params, callable $make): array
    {
        $this->idempotencyKeys[] = $key;

        if (isset($this->inProgress[$key])) {
            $body = ['error' => ['type' => 'invalid_request_error', 'code' => 'idempotency_key_in_use', 'message' => 'There is currently another in-progress request using this key.']];

            throw StripeSdkGateway::failure(UnknownApiErrorException::factory($body['error']['message'], 409, json_encode($body), $body, [], 'idempotency_key_in_use'));
        }

        if (isset($this->byIdempotencyKey[$key])) {
            if ($this->paramsByIdempotencyKey[$key] !== $params) {
                $body = ['error' => ['type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters they were first used with.']];

                throw StripeSdkGateway::failure(IdempotencyException::factory($body['error']['message'], 400, json_encode($body), $body));
            }

            return $this->byIdempotencyKey[$key];
        }

        $this->inProgress[$key] = true;
        try {
            $answer = $make();
            [$meanwhile, $this->beforeAnswer] = [$this->beforeAnswer, null];
            if ($meanwhile !== null) {
                $meanwhile($answer);
            }
        } finally {
            unset($this->inProgress[$key]);
        }

        $this->paramsByIdempotencyKey[$key] = $params;
        $this->byIdempotencyKey[$key] = $answer;

        if ($this->loseAnswers > 0) {
            $this->loseAnswers--;

            throw new StripeGatewayException('Could not reach Stripe. Nothing was lost; it will be tried again.', definite: false);
        }

        return $answer;
    }

    /** This many lookups of what Stripe has fail (a lost connection). */
    public int $lookupFailures = 0;

    /** Like Stripe after a day or so: idempotency keys are forgotten; the objects are not. */
    public function forgetKeys(): void
    {
        $this->byIdempotencyKey = $this->paramsByIdempotencyKey = [];
    }

    private function next(): string
    {
        return str_pad((string) ++$this->counter, 4, '0', STR_PAD_LEFT);
    }
}
