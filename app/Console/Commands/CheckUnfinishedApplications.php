<?php

namespace App\Console\Commands;

use App\Models\Merchant;
use App\Models\MerchantApplication;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * How many shops are still joining when their application is deleted (the
 * date in config('retention.applications_promised_until'), promised on
 * /privacy)? Read-only: it writes nothing, never asks Stripe, and prints
 * counts only, never a shop's name or email.
 */
class CheckUnfinishedApplications extends Command
{
    protected $signature = 'applications:check-unfinished';

    protected $description = 'Read-only: count shops still joining whose application the promised deletion removes';

    public function handle(): int
    {
        $last = Carbon::parse(config('retention.applications_promised_until'), DatabaseSeeder::TIMEZONE);
        $due = MerchantApplication::where('is_sample', false)->where('created_at', '<', $last->copy()->addDay()->startOfDay()->utc());

        $this->line('Applications sent on or before '.$last->format('F j, Y').' (DC time), samples left out: '.(clone $due)->count().'.');
        $this->line('Of those, still setting up Stripe payouts: '.(clone $due)->where('status', MerchantApplication::STRIPE_ONBOARDING)->count().'. These shops can finish after the deletion.');
        $this->line('Of those, approved but never signed in: '.(clone $due)->where('status', MerchantApplication::BID_APPROVED)->count().'. These have no shop or login yet, so they would need to apply again.');
        $this->line('Of those, still waiting for a decision: '.(clone $due)->whereIn('status', [MerchantApplication::APPLIED, MerchantApplication::ELIGIBILITY_CHECKED])->count().'. These would need to apply again.');
        $this->line('Shops still setting up whose application is already deleted: '
            .Merchant::settingUp()->whereNotIn('id', MerchantApplication::whereNotNull('merchant_id')->select('merchant_id'))->count().'.');
        $this->line('Read-only: nothing was changed.');

        return self::SUCCESS;
    }
}
