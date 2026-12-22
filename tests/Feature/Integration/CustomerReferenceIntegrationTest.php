<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Lahatre\Customer\Models\Customer;
use Lahatre\Organization\Models\Organization;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class);

beforeEach(function (): void {
    $this->setUpTaxTenant();
    $this->authenticateTaxMember(['customer_customer.create', 'customer_customer.update', 'customer_customer.view']);
    $this->create = fn (?string $reference) => $this->postJson('/v1/customer/customers?response=resource', ['name' => 'Akpro', 'type' => 'individual', 'is_active' => true, 'reference' => $reference]);
});

it('gives a customer a reference no other one of the organization has, whatever the case', function (): void {
    Customer::factory()->create(['organization_id' => Organization::factory()->create()->id, 'reference' => 'CLI-1']);
    $id = ($this->create)(' CLI-1 ')->assertCreated()->assertJsonPath('data.reference', 'CLI-1')->json('data.id');

    ($this->create)('cli-1')->assertUnprocessable()->assertJsonPath('code', 'customer.reference_taken');
    $other = ($this->create)('CLI-2')->assertCreated()->json('data.id');
    $this->patchJson("/v1/customer/customers/{$other}", ['reference' => 'Cli-1'])->assertUnprocessable()->assertJsonPath('code', 'customer.reference_taken');
    $this->patchJson("/v1/customer/customers/{$id}?response=resource", ['reference' => 'cli-1'])->assertOk()->assertJsonPath('data.reference', 'cli-1');
});

it('frees the reference of a deleted customer', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'CLI-1'])->delete();

    ($this->create)('CLI-1')->assertCreated();
});

it('leaves the reference optional, and alone when an update does not send it', function (): void {
    ($this->create)(null)->assertCreated()->assertJsonPath('data.reference', null);
    ($this->create)('  ')->assertCreated()->assertJsonPath('data.reference', null);
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'CLI-1']);

    $this->patchJson("/v1/customer/customers/{$customer->id}?response=resource", ['name' => 'Bio'])->assertOk()->assertJsonPath('data.reference', 'CLI-1');
    $this->patchJson("/v1/customer/customers/{$customer->id}?response=resource", ['reference' => null])->assertOk()->assertJsonPath('data.reference', null);
});
