<?php

namespace App\Services\Payments;

/**
 * Wraps any StripeGateway so no Stripe notice or user warning raised during
 * a call can escape it (StripeNotices). Bound around the real SDK gateway in
 * AppServiceProvider, and around the fake in tests.
 */
class NoticeSafeStripeGateway implements StripeGateway
{
    public function __construct(private StripeGateway $inner) {}

    public function createCheckoutSession(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('checkout.create', fn () => $this->inner->createCheckoutSession($params, $idempotencyKey));
    }

    public function createTestPayment(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('payment_intents.create', fn () => $this->inner->createTestPayment($params, $idempotencyKey));
    }

    public function retrieveCheckoutSession(string $sessionId): array
    {
        return StripeNotices::quietly('checkout.retrieve', fn () => $this->inner->retrieveCheckoutSession($sessionId));
    }

    public function expireCheckoutSession(string $sessionId): array
    {
        return StripeNotices::quietly('checkout.expire', fn () => $this->inner->expireCheckoutSession($sessionId));
    }

    public function createExpressAccount(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('accounts.create', fn () => $this->inner->createExpressAccount($params, $idempotencyKey));
    }

    public function createDemoAccount(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('accounts.create', fn () => $this->inner->createDemoAccount($params, $idempotencyKey));
    }

    public function createOperatingAccount(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('accounts.create', fn () => $this->inner->createOperatingAccount($params, $idempotencyKey));
    }

    public function addTestBankAccount(string $accountId, string $idempotencyKey): array
    {
        return StripeNotices::quietly('external_accounts.create', fn () => $this->inner->addTestBankAccount($accountId, $idempotencyKey));
    }

    public function createAccountLink(string $accountId, string $refreshUrl, string $returnUrl): array
    {
        return StripeNotices::quietly('account_links.create', fn () => $this->inner->createAccountLink($accountId, $refreshUrl, $returnUrl));
    }

    public function retrieveAccount(string $accountId): array
    {
        return StripeNotices::quietly('accounts.retrieve', fn () => $this->inner->retrieveAccount($accountId));
    }

    public function createTransfer(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('transfers.create', fn () => $this->inner->createTransfer($params, $idempotencyKey));
    }

    public function reverseTransfer(string $transferId, array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('transfers.reversals.create', fn () => $this->inner->reverseTransfer($transferId, $params, $idempotencyKey));
    }

    public function createRefund(array $params, string $idempotencyKey): array
    {
        return StripeNotices::quietly('refunds.create', fn () => $this->inner->createRefund($params, $idempotencyKey));
    }

    public function findTransfers(string $transferGroup): array
    {
        return StripeNotices::quietly('transfers.find', fn () => $this->inner->findTransfers($transferGroup));
    }

    public function findReversals(string $transferId): array
    {
        return StripeNotices::quietly('transfers.reversals.find', fn () => $this->inner->findReversals($transferId));
    }

    public function findRefunds(string $paymentIntentId): array
    {
        return StripeNotices::quietly('refunds.find', fn () => $this->inner->findRefunds($paymentIntentId));
    }

    public function listRefunds(int $since, int $max = 300): array
    {
        return StripeNotices::quietly('refunds.list', fn () => $this->inner->listRefunds($since, $max));
    }

    public function retrieveBalance(): array
    {
        return StripeNotices::quietly('balance.retrieve', fn () => $this->inner->retrieveBalance());
    }

    public function retrieveAccountBalance(string $accountId): array
    {
        return StripeNotices::quietly('balance.retrieve', fn () => $this->inner->retrieveAccountBalance($accountId));
    }

    public function retrievePaymentIntent(string $paymentIntentId): array
    {
        return StripeNotices::quietly('payment_intents.retrieve', fn () => $this->inner->retrievePaymentIntent($paymentIntentId));
    }

    public function retrieveDispute(string $disputeId): array
    {
        return StripeNotices::quietly('disputes.retrieve', fn () => $this->inner->retrieveDispute($disputeId));
    }

    public function listPaymentIntents(int $since, int $max = 300): array
    {
        return StripeNotices::quietly('payment_intents.list', fn () => $this->inner->listPaymentIntents($since, $max));
    }

    public function listDisputes(int $since, int $max = 300): array
    {
        return StripeNotices::quietly('disputes.list', fn () => $this->inner->listDisputes($since, $max));
    }

    public function listPayouts(int $since, int $max = 300): array
    {
        return StripeNotices::quietly('payouts.list', fn () => $this->inner->listPayouts($since, $max));
    }

    public function listTransfers(int $since, int $max = 300): array
    {
        return StripeNotices::quietly('transfers.list', fn () => $this->inner->listTransfers($since, $max));
    }
}
