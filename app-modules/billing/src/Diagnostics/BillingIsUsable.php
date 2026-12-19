<?php

declare(strict_types=1);

namespace Lahatre\Billing\Diagnostics;

use Illuminate\Support\Facades\Schema;
use Lahatre\Billing\Models\Plan;
use Laravel\Doctor\Diagnostic;
use Laravel\Doctor\EnvironmentMode;
use Laravel\Doctor\Results\DiagnosticResult;
use Laravel\Doctor\Results\Message;

class BillingIsUsable extends Diagnostic
{
    public string $name = 'Billing is usable';

    public string $group = 'application';

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, string|Message>
     */
    protected function messages(): array
    {
        return [
            'not-required'  => 'Neither subscriptions nor entitlements are enforced, so billing is not needed.',
            'not-migrated'  => 'The billing tables do not exist yet.',
            'trial-missing' => Message::make(
                summary: 'The trial plan does not exist, so new organizations get no trial.',
                remediation: 'Run `php artisan migrate` to create it, or restore the plan marked `is_trial` if it was deleted.',
            ),
            'trial-unpublished' => Message::make(
                summary: 'The trial plan has no published version, so new organizations get no trial.',
                remediation: 'Publish a version of the trial plan from the platform plan endpoints, or leave it archived on purpose.',
            ),
            'nothing-on-sale' => Message::make(
                summary: 'Subscriptions are required but no plan is on sale, so an organization cannot subscribe.',
                remediation: 'Publish a version of at least one plan from the platform plan endpoints.',
            ),
            'entitlements-off' => Message::make(
                summary: '`billing.entitlements_enforced` is off in production, so every organization can use every feature.',
                remediation: 'Set `billing.entitlements_enforced` to true.',
            ),
            'usable' => 'The trial plan is published and a plan is on sale.',
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $subscriptionRequired = (bool) config('billing.subscription_required');
        $entitlementsEnforced = (bool) config('billing.entitlements_enforced');

        if (!$subscriptionRequired && !$entitlementsEnforced) {
            return EnvironmentMode::current()->isProduction() ? $this->warn('entitlements-off') : $this->skip('not-required');
        }

        if (!Schema::hasTable('billing_plans') || !Schema::hasTable('billing_plan_versions')) {
            return $this->skip('not-migrated');
        }

        $trialPlan = Plan::query()->where('is_trial', true)->with('currentVersion')->first();

        if ($trialPlan === null) {
            return $this->fail('trial-missing');
        }

        if ($trialPlan->currentVersion === null) {
            return $this->fail('trial-unpublished');
        }

        if ($subscriptionRequired && !Plan::query()->where('is_trial', false)->whereHas('currentVersion')->exists()) {
            return $this->warn('nothing-on-sale');
        }

        if (!$entitlementsEnforced && EnvironmentMode::current()->isProduction()) {
            return $this->warn('entitlements-off');
        }

        return $this->pass('usable');
    }
}
