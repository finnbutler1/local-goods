<?php

/**
 * One-off trial for ADR 0051 (refunds, disputes and reversals made in
 * Stripe). Not part of the app and never run by it, by CI or by a deploy.
 *
 * Asks Stripe's test mode what a failed refund, a pending refund, disputes
 * (won and lost), an inquiry and a partial reversal really look
 * like, and saves the scrubbed events and objects as test fixtures.
 *
 * Safety: plain PHP and the Stripe SDK; no Laravel, no database. Reads the key
 * from STRIPE_TRIAL_SECRET only, refuses anything but sk_test_, never prints it.
 * Everything that can carry metadata is tagged lg_env=scratch,
 * lg_instance=adr51-trial and has none of the app's own keys, so local and
 * live ignore it. Cleans up what Stripe allows and lists what stays.
 */

require __DIR__.'/../vendor/autoload.php';

use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

$key = (string) getenv('STRIPE_TRIAL_SECRET');
if (! str_starts_with($key, 'sk_test_')) {
    fwrite(STDERR, "Refusing to run: STRIPE_TRIAL_SECRET must be a Stripe test secret key.\n");
    exit(1);
}
echo "Key check: a Stripe test key.\n";

$stripe = new StripeClient(['api_key' => $key, 'max_network_retries' => 1]);
$run = 'adr51-'.gmdate('Ymd-His');
$tag = ['lg_env' => 'scratch', 'lg_instance' => 'adr51-trial', 'lg_trial_run' => $run];
$started = time() - 5;
$made = [];
$payments = [];
$transfer = $account = null;

$say = fn (string $line) => print $line."\n";
$error = fn (ApiErrorException $e) => ($e->getStripeCode() ?? 'error').' (HTTP '.$e->getHttpStatus().') '.strtok((string) $e->getError()?->message, "\n");
$opt = fn (string $step) => ['idempotency_key' => "lg-trial-{$run}-{$step}"];
$soft = function (string $what, callable $fn) use ($say, $error) {
    try {
        return $fn();
    } catch (ApiErrorException $e) {
        $say("  {$what}: Stripe said no: ".$error($e));

        return null;
    }
};
$usd = fn (int $cents) => ($cents < 0 ? '-' : '').'$'.number_format(abs($cents) / 100, 2);
$balance = function () use ($stripe) {
    $b = $stripe->balance->retrieve();

    return array_sum(array_map(fn ($r) => $r->currency === 'usd' ? $r->amount : 0, [...$b->available, ...$b->pending]));
};
$pay = function (string $name, int $cents, string $method) use ($stripe, $tag, $opt, $run, $say, &$made, &$payments) {
    $pi = $stripe->paymentIntents->create(['amount' => $cents, 'currency' => 'usd', 'payment_method' => $method, 'confirm' => true,
        'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'transfer_group' => $run,
        'description' => 'Local Goods scratch trial, ADR 0051 ('.$name.')', 'metadata' => $tag], $opt('pay-'.$name));
    $made[] = ['payment', $pi->id];
    $payments[$name] = $pi;
    $say("  payment {$name}: {$pi->id} {$pi->status}");

    return $pi;
};
$refund = function (string $name, string $pi, int $cents) use ($stripe, $tag, $opt, $say, $soft, &$made) {
    $re = $soft("refund {$name}", fn () => $stripe->refunds->create(['payment_intent' => $pi, 'amount' => $cents, 'metadata' => $tag], $opt('refund-'.$name)));
    if ($re) {
        $made[] = ['refund', $re->id];
        $say("  refund {$name}: {$re->id} {$re->status}");
    }

    return $re;
};
$refundNow = fn (string $id) => $stripe->refunds->retrieve($id, ['expand' => ['balance_transaction', 'failure_balance_transaction']]);
$waitFor = function (string $what, callable $read, callable $done, int $seconds = 120) use ($say) {
    for ($end = time() + $seconds; ; sleep(4)) {
        $value = $read();
        if ($done($value) || time() > $end) {
            $say('  '.$what.': '.($done($value) ? 'yes' : 'NOT within '.$seconds.' s'));

            return $value;
        }
    }
};
$disputeOf = fn (string $pi) => $stripe->disputes->all(['payment_intent' => $pi, 'limit' => 10])->data[0] ?? null;
$txns = fn ($d) => implode('; ', array_map(fn ($t) => $t->id.' amount '.$usd($t->amount).' fee '.$usd($t->fee).' '.$t->reporting_category, $d->balance_transactions)) ?: 'none';
$objects = [];
$before = $balance();

try {
    $say('1. Partial transfer reversal');
    $a = $pay('A', 3000, 'pm_card_bypassPending');
    $account = $stripe->v2->core->accounts->create(['dashboard' => 'none', 'display_name' => 'Local Goods scratch trial '.$run, 'contact_email' => 'scratch-trial@example.com',
        'identity' => ['country' => 'US', 'entity_type' => 'individual', 'individual' => ['given_name' => 'Demo', 'surname' => 'Owner',
            'date_of_birth' => ['day' => 1, 'month' => 1, 'year' => 1901], 'id_numbers' => [['type' => 'us_ssn', 'value' => '000000000']],
            'address' => ['line1' => 'address_full_match', 'city' => 'Washington', 'state' => 'DC', 'postal_code' => '20006', 'country' => 'US'],
            'email' => 'scratch-trial@example.com', 'phone' => '+12025550100'],
            'attestations' => ['terms_of_service' => ['account' => ['date' => gmdate('Y-m-d\TH:i:s\Z'), 'ip' => '127.0.0.1']]]],
        'defaults' => ['responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'application'],
            'profile' => ['product_description' => 'Scratch trial account for Local Goods test mode. Deleted after the trial.']],
        'configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]]],
        'metadata' => $tag], $opt('account'));
    $made[] = ['account', $account->id];
    $stripe->accounts->createExternalAccount($account->id, ['external_account' => 'btok_us_verified'], $opt('bank'));
    $waitFor('transfers on', fn () => $stripe->v2->core->accounts->retrieve($account->id, ['include' => ['configuration.recipient']]),
        fn ($x) => ($x->configuration->recipient->capabilities->stripe_balance->stripe_transfers->status ?? null) === 'active', 90);
    $transfer = $stripe->transfers->create(['amount' => 1250, 'currency' => 'usd', 'destination' => $account->id, 'transfer_group' => $run,
        'source_transaction' => $a->latest_charge, 'metadata' => $tag], $opt('transfer'));
    $made[] = ['transfer', $transfer->id];
    // No metadata, as from the Dashboard. The transfer's own tag keeps the event another environment's.
    $trr = $stripe->transfers->createReversal($transfer->id, ['amount' => 500], $opt('reversal'));
    $made[] = ['reversal', $trr->id];
    $objects['transfer-partly-reversed'] = $stripe->transfers->retrieve($transfer->id, ['expand' => ['reversals.data.balance_transaction']])->toArray();
    $say('  reversal has its own balance transaction: '.(is_string($trr->balance_transaction) ? 'yes' : 'NO'));

    $say('2. Refunds: one that fails later, one that starts pending');
    $b = $pay('B', 2000, 'pm_card_refundFail');
    if ($re = $refund('B', $b->id, 2000)) {
        $objects['refund-before-it-failed'] = $refundNow($re->id)->toArray();
        $re = $waitFor('refund B failed', fn () => $refundNow($re->id), fn ($r) => $r->status === 'failed', 240); // took 126 s on 2026-12-23
        $objects['refund-failed'] = $re->toArray();
        $say('  money out '.($re->balance_transaction?->id ?? 'none').', money back '.($re->failure_balance_transaction?->id ?? 'none'));
    }
    $f = $pay('F', 1000, 'pm_card_pendingRefund');
    if ($re = $refund('F', $f->id, 1000)) {
        $objects['refund-pending'] = ($p = $refundNow($re->id))->toArray();
        $say('  while '.$p->status.', money out: '.($p->balance_transaction?->id ?? 'none'));
        $waitFor('refund F succeeded', fn () => $refundNow($re->id), fn ($r) => $r->status === 'succeeded');
    }

    $say('3. Disputes: C lost, D won, E inquiry');
    $pay('C', 2000, 'pm_card_createDispute');
    $pay('D', 2000, 'pm_card_createDisputeProductNotReceived');
    $pay('E', 1000, 'pm_card_createDisputeInquiry');
    foreach (['C', 'D', 'E'] as $name) {
        $d = $waitFor("dispute on {$name}", fn () => $disputeOf($payments[$name]->id), fn ($x) => $x !== null);
        if ($d === null) {
            continue;
        }
        $made[] = ['dispute', $d->id];
        $objects["dispute-{$name}-opened"] = $d->toArray();
        $say("  {$name}: {$d->status}, ".$usd($d->amount).', refundable '.json_encode($d->is_charge_refundable).', metadata '.json_encode($d->metadata->toArray()).', moved: '.$txns($d));
    }
    $say('  Refund part of C while its dispute is open:');
    $refund('C', $payments['C']->id, 500);
    foreach (['C' => ['losing_evidence', 'lost'], 'D' => ['winning_evidence', 'won']] as $name => [$evidence, $end]) {
        $d = $disputeOf($payments[$name]->id);
        if ($d === null || $soft("evidence {$name}", fn () => $stripe->disputes->update($d->id, ['evidence' => ['uncategorized_text' => $evidence], 'submit' => true], $opt('evidence-'.$name))) === null) {
            continue;
        }
        $d = $waitFor("dispute {$name} {$end}", fn () => $stripe->disputes->retrieve($d->id), fn ($x) => $x->status === $end);
        $objects["dispute-{$name}-{$d->status}"] = $d->toArray();
        $say("  {$name}: {$d->status}, moved: ".$txns($d));
    }
} catch (ApiErrorException $e) {
    $say('STOPPED: '.$error($e).' (cleanup still runs)');
} catch (Throwable $e) {
    $say('STOPPED: '.get_class($e).' '.$e->getMessage().' (cleanup still runs)');
}

$say('4. Cleanup');
if ($transfer) {
    $t = $stripe->transfers->retrieve($transfer->id);
    if ($t->amount > $t->amount_reversed && ($r = $soft('reverse the rest', fn () => $stripe->transfers->createReversal($t->id, ['amount' => $t->amount - $t->amount_reversed], $opt('reversal-rest'))))) {
        $made[] = ['reversal', $r->id];
    }
}
foreach ($payments as $name => $pi) {
    $charge = $stripe->charges->retrieve($pi->latest_charge);
    if ($charge->amount > $charge->amount_refunded) {
        $refund('cleanup-'.$name, $pi->id, $charge->amount - $charge->amount_refunded);
    }
}
if ($account) {
    $say('  account '.($soft('delete account', fn () => $stripe->accounts->delete($account->id)) ? 'deleted' : 'NOT deleted'));
}

$say('5. Events (waiting 20 s)');
sleep(20);
$ids = array_merge(array_column($made, 1), array_map(fn ($p) => $p->latest_charge, array_values($payments)));
$events = [];
foreach ($stripe->events->all(['created' => ['gte' => $started], 'limit' => 100])->autoPagingIterator() as $event) {
    $o = $event->data->object;
    if (preg_match('/^(refund\.|charge\.dispute|transfer\.)/', $event->type)
        && (in_array($o->id ?? null, $ids, true) || in_array($o->payment_intent ?? null, $ids, true))) {
        $events[] = $event->toArray();
    }
}
$events = array_reverse($events);
foreach ($events as $e) {
    $o = $e['data']['object'];
    $say('  '.gmdate('H:i:s', $e['created']).' '.str_pad($e['type'], 34).($o['status'] ?? '-').'  '.$o['id']);
}

// Scrub: ids become fake_<prefix>_<n>, the same id always the same one.
$map = [];
$scrub = function ($value) use (&$scrub, &$map, $run) {
    if (is_array($value)) {
        foreach ($value as $k => $v) {
            $value[$k] = $v !== null && in_array($k, ['client_secret', 'receipt_email', 'receipt_url', 'receipt_number', 'email', 'idempotency_key', 'fingerprint', 'last4', 'authorization_code',
                'network_transaction_id', 'network_reason_code', 'reference', 'exp_month', 'exp_year', 'evidence', 'name', 'request'], true) ? 'fake-removed' : $scrub($v);
        }

        return $value;
    }

    // A full closure: an arrow function would copy the map, and every id would become the same one.
    return is_string($value) ? preg_replace_callback('/\b([a-z]{2,6})_(?=[a-z]*[0-9A-Z])[A-Za-z0-9]{8,}\b/', function ($m) use (&$map) {
        return $m[1] === 'fake' ? $m[0] : ($map[$m[0]] ??= 'fake_'.$m[1].'_'.(count($map) + 1));
    }, str_replace($run, 'fake-run', $value)) : $value;
};
$dir = __DIR__.'/../tests/Fixtures/stripe/dashboard';
is_dir($dir) || mkdir($dir, 0755, true);
$save = fn (string $file, array $what) => file_put_contents("{$dir}/{$file}.json", json_encode($scrub($what), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
foreach ($events as $n => $e) {
    $save(sprintf('event-%02d-%s', $n + 1, str_replace('.', '-', $e['type'])), $e);
}
foreach ($objects as $name => $o) {
    $save('object-'.$name, $o);
}
$say('  saved '.count($events).' events and '.count($objects).' objects, scrubbed');

$say('6. What was made, and how it is now');
foreach ($made as [$kind, $id]) {
    $say('  '.$kind.' '.$id.': '.($soft($id, fn () => match ($kind) {
        'payment' => (fn ($c) => 'refunded '.$usd($c->amount_refunded).' of '.$usd($c->amount).($c->disputed ? ', disputed' : ''))($stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge),
        'refund' => $stripe->refunds->retrieve($id)->status,
        'dispute' => $stripe->disputes->retrieve($id)->status,
        'transfer' => (fn ($t) => 'reversed '.$usd($t->amount_reversed).' of '.$usd($t->amount))($stripe->transfers->retrieve($id)),
        default => 'done',
    }) ?? '?'));
}
$say('Test balance before '.$usd($before).', after '.$usd($now = $balance()).', change '.$usd($now - $before));
