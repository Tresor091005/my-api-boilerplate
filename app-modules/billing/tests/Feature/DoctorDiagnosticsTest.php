<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Lahatre\Billing\Diagnostics\BillingFeatureGrantsMatchCode;
use Lahatre\Billing\Diagnostics\BillingIsUsable;
use Lahatre\Billing\Enums\PlanVersionStatus;
use Lahatre\Billing\Models\Plan;
use Lahatre\Billing\Models\PlanVersion;
use Lahatre\Billing\Models\PlanVersionFeature;
use Lahatre\Master\Models\Currency;
use Laravel\Doctor\Facades\Doctor;
use Laravel\Doctor\Results\Status;

uses(RefreshDatabase::class);

it('registers the billing diagnostics', function (): void {
    expect(Doctor::registered())
        ->toContain(BillingFeatureGrantsMatchCode::class)
        ->toContain(BillingIsUsable::class);
});

it('fails when a plan grants a feature the code no longer declares', function (): void {
    expect(app(BillingFeatureGrantsMatchCode::class)->check()->status)->toBe(Status::Pass);

    Currency::query()->firstOrCreate(['code' => 'USD'], ['symbol' => '$', 'precision' => 2]);
    PlanVersionFeature::factory()->create(['feature_key' => 'catalog.removed_feature']);
    $result = app(BillingFeatureGrantsMatchCode::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('billing-feature-grants-match-code.mismatched');
});

it('skips the billing check when neither subscriptions nor entitlements are enforced', function (): void {
    config(['billing.subscription_required' => false, 'billing.entitlements_enforced' => false]);

    expect(app(BillingIsUsable::class)->check()->status)->toBe(Status::Skip);
});

it('fails when the trial plan is missing', function (): void {
    config(['billing.subscription_required' => true]);
    Plan::query()->where('is_trial', true)->forceDelete();

    $result = app(BillingIsUsable::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->code)->toBe('billing-is-usable.trial-missing');
});

it('fails when the trial plan has no published version', function (): void {
    config(['billing.subscription_required' => true]);
    PlanVersion::query()->update(['status' => PlanVersionStatus::Archived]);

    expect(app(BillingIsUsable::class)->check()->code)->toBe('billing-is-usable.trial-unpublished');
});

it('warns when subscriptions are required and no plan is on sale', function (): void {
    config(['billing.subscription_required' => true]);

    $result = app(BillingIsUsable::class)->check();

    expect($result->status)->toBe(Status::Warn)
        ->and($result->code)->toBe('billing-is-usable.nothing-on-sale');
});

it('passes when the trial plan is published and a plan is on sale', function (): void {
    config(['billing.subscription_required' => true, 'billing.entitlements_enforced' => true]);
    PlanVersion::factory()->create(['status' => PlanVersionStatus::Published, 'published_at' => now()]);

    expect(app(BillingIsUsable::class)->check()->status)->toBe(Status::Pass);
});

it('warns in production when entitlements are not enforced', function (): void {
    app()['env'] = 'production';
    config(['billing.subscription_required' => true, 'billing.entitlements_enforced' => false]);
    PlanVersion::factory()->create(['status' => PlanVersionStatus::Published, 'published_at' => now()]);

    $result = app(BillingIsUsable::class)->check();

    expect($result->status)->toBe(Status::Warn)
        ->and($result->code)->toBe('billing-is-usable.entitlements-off');
});
