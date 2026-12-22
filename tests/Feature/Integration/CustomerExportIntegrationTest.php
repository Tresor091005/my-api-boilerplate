<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Customer\Models\Customer;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\ImportExport\Enums\ExportStatus;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Jobs\RunExport;
use Lahatre\ImportExport\Models\Export;
use Lahatre\ImportExport\Services\ExportRunner;
use Lahatre\ImportExport\Tests\Concerns\BuildsSpreadsheets;
use Lahatre\Master\Data\AddressCreateData;
use Lahatre\Master\Data\ContactCreateData;
use Lahatre\Organization\Models\Organization;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class, BuildsSpreadsheets::class);

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    Storage::fake('local');
    $this->setUpWorkPath();
    $this->setUpTaxTenant();
    $this->authenticateTaxMember([
        'import_export_export.create', 'import_export_export.view', 'import_export_import.create', 'import_export_import.view',
        'customer_customer.view', 'customer_customer.create', 'customer_customer.update',
    ]);

    $this->actAs = function (array $permissions): void {
        app('auth')->forgetGuards();
        $this->authenticateTaxMember($permissions);
    };
    $this->customer = fn (array $attributes): Customer => Customer::factory()->create([
        'organization_id'       => $this->organization->id,
        'type'                  => 'individual',
        'identification_number' => null,
        'price_level_id'        => null,
        'payment_due_date'      => null,
        'is_active'             => true,
        ...$attributes,
    ]);
    $this->contacts = function (Customer $customer): void {
        $customer->addContacts([
            ContactCreateData::fromArray(['type' => 'phone', 'value' => '21 30 00 00']),
            ContactCreateData::fromArray(['type' => 'email', 'value' => 'akpro@example.com']),
            ContactCreateData::fromArray(['type' => 'phone', 'value' => '+229 97 00 00 01', 'is_primary' => true]),
        ]);
        $customer->addAddresses([
            AddressCreateData::fromArray(['line' => 'Dépôt', 'city' => 'Parakou', 'country' => 'Bénin']),
            AddressCreateData::fromArray(['line' => 'Rue 12', 'city' => 'Cotonou', 'country' => 'Bénin', 'is_primary' => true]),
        ]);
    };
    $this->export = fn (array $body): string => $this->postJson('/v1/import-export/exports?response=resource', ['dataset' => 'customers', ...$body])
        ->assertCreated()
        ->json('data.id');
    $this->download = fn (string $id): string => $this->get("/v1/import-export/exports/{$id}/file")->assertOk()->streamedContent();
});

it('exports the customers of the organization to a workbook', function (): void {
    $wholesale = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    ($this->contacts)(($this->customer)(['reference' => '00012', 'name' => 'Akpro SARL', 'type' => 'company', 'identification_number' => '3201900123456', 'price_level_id' => $wholesale->id, 'payment_due_date' => '2027-03-31']));
    ($this->customer)(['reference' => null, 'name' => 'Bio', 'is_active' => false]);
    ($this->customer)(['name' => 'Comptoir', 'is_walk_in' => true]);
    ($this->customer)(['name' => 'Supprimé'])->delete();
    Customer::factory()->create(['organization_id' => Organization::factory()->create()->id, 'name' => 'Voisin']);

    $id = ($this->export)(['format' => 'xlsx']);
    $this->getJson("/v1/import-export/exports/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.row_count', 2)
        ->assertJsonPath('data.has_file', true);

    expect($this->readWorkbook(($this->download)($id)))->toBe([
        ['Reference', 'Name', 'Is a company', 'Identification number', 'Phone', 'Email', 'Address', 'City', 'Country', 'Active', 'Price level', 'Price level currency', 'Payment due date'],
        ['00012', 'Akpro SARL', '1', '3201900123456', '+229 97 00 00 01', 'akpro@example.com', 'Rue 12', 'Cotonou', 'Bénin', '1', 'wholesale', 'XOF', '46477.0'],
        [null, 'Bio', '0', null, null, null, null, null, null, '0', null, null, null],
    ])->and(File::directories($this->workPath))->toBe([]);
});

it('exports the asked columns of the asked customers to a CSV file Excel opens', function (): void {
    ($this->customer)(['reference' => 'C1', 'name' => 'Épicerie; "Chez Léa"', 'type' => 'company', 'identification_number' => 'IFU-1']);
    ($this->customer)(['reference' => 'C2', 'name' => 'Marie']);
    ($this->customer)(['reference' => 'C3', 'name' => 'Fermé', 'type' => 'company', 'identification_number' => 'IFU-2', 'is_active' => false]);

    $id = ($this->export)(['format' => 'csv', 'delimiter' => 'semicolon', 'columns' => ['name', 'reference'], 'filters' => ['type' => 'company', 'is_active' => true]]);

    expect(($this->download)($id))->toBe("\u{FEFF}Name;Reference\r\n\"Épicerie; \"\"Chez Léa\"\"\";C1\r\n");
});

it('never writes a text a spreadsheet would run as a formula', function (): void {
    ($this->customer)(['reference' => '=1+1', 'name' => '=HYPERLINK("http://example.test")']);
    ($this->customer)(['reference' => '-5', 'name' => '@SUM(A1)']);
    $id = ($this->export)(['format' => 'csv', 'delimiter' => 'comma', 'columns' => ['reference', 'name']]);
    $lines = array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_slice(explode("\r\n", trim(($this->download)($id))), 1));

    expect(array_filter(array_merge(...$lines), fn (?string $cell): bool => preg_match('/^[=+\-@\t\r]/', (string) $cell) === 1))->toBe([]);
});

it('takes its own files back without changing a customer', function (string $format, string $extension): void {
    PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'EUR']);
    $wholesale = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    ($this->customer)(['reference' => '00012', 'name' => 'Akpro, SARL', 'type' => 'company', 'identification_number' => '0320190012345', 'price_level_id' => $wholesale->id, 'payment_due_date' => '2026-02-03']);
    ($this->customer)(['reference' => '=C2', 'name' => '+Marie Kossi', 'is_active' => false]);
    ($this->contacts)(Customer::query()->where('reference', '=C2')->firstOrFail());
    $export = ($this->export)(['format' => $format]);
    $path = tempnam(sys_get_temp_dir(), 'export');
    File::put($path, ($this->download)($export));

    $id = $this->post('/v1/import-export/imports?response=resource', ['dataset' => 'customers', 'file' => new UploadedFile($path, "customers.{$extension}", test: true)], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $suggestion = $this->getJson("/v1/import-export/imports/{$id}/suggestion")->assertOk()->json('data');
    expect($suggestion['mapping'])->toHaveCount(13);
    $this->postJson("/v1/import-export/imports/{$id}/check", $suggestion)->assertNoContent();

    $this->getJson("/v1/import-export/imports/{$id}")
        ->assertJsonPath('data.status', 'checked')
        ->assertJsonPath('data.rejected_count', 0)
        ->assertJsonPath('data.unchanged_count', 2);
})->with([['xlsx', 'xlsx'], ['csv', 'csv']]);

it('exports an empty file when there is no customer', function (string $format): void {
    $id = ($this->export)(['format' => $format, 'columns' => ['name']]);

    $this->getJson("/v1/import-export/exports/{$id}")->assertJsonPath('data.status', 'completed')->assertJsonPath('data.row_count', 0);
    expect(($this->download)($id))->not->toBe('');
})->with(['xlsx', 'csv']);

it('keeps the line of a customer whose only exported column is empty', function (string $format): void {
    ($this->customer)(['reference' => null]);
    ($this->customer)(['reference' => 'C2']);
    $content = ($this->download)(($this->export)(['format' => $format, 'columns' => ['reference']]));

    expect($format === 'csv' ? substr_count($content, "\r\n") : count($this->readWorkbook($content)))->toBe(3);
})->with(['xlsx', 'csv']);

it('needs a right on exports and the right to see customers', function (array $permissions): void {
    $id = ($this->export)(['format' => 'xlsx']);
    ($this->actAs)($permissions);

    $this->postJson('/v1/import-export/exports', ['dataset' => 'customers', 'format' => 'xlsx'])->assertForbidden();
    $this->get("/v1/import-export/exports/{$id}/file", ['Accept' => 'application/json'])->assertForbidden();
})->with([
    'no right on exports'   => [['customer_customer.view']],
    'no right on customers' => [['import_export_export.create', 'import_export_export.view']],
]);

it('hides the exports of another organization', function (): void {
    $foreign = Export::factory()->create(['organization_id' => Organization::factory()->create()->id]);
    $own = ($this->export)(['format' => 'xlsx']);

    $this->getJson("/v1/import-export/exports/{$foreign->id}")->assertForbidden();
    $this->get("/v1/import-export/exports/{$foreign->id}/file", ['Accept' => 'application/json'])->assertForbidden();
    expect(array_column($this->getJson('/v1/import-export/exports')->assertOk()->json('data'), 'id'))->toBe([$own]);
});

it('writes no file for a member whose role was withdrawn meanwhile', function (): void {
    $queue = Queue::fake();
    $id = ($this->export)(['format' => 'xlsx']);
    $this->get("/v1/import-export/exports/{$id}/file", ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('code', 'export.file_unavailable');
    MemberRole::query()->where('organization_id', $this->organization->id)->firstOrFail()->update(['is_active' => false]);
    $queue->pushed(RunExport::class)->sole()->handle(app(ExportRunner::class));
    $export = Export::query()->findOrFail($id);

    expect($export->status)->toBe(ExportStatus::Failed)
        ->and($export->failure)->toBe(RunFailure::AccessRevoked)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('fails an export whose job was lost', function (): void {
    Queue::fake();
    $id = ($this->export)(['format' => 'xlsx']);
    $this->travel(3)->hours();
    $this->artisan('import-export:fail-stalled')->assertSuccessful();

    expect(Export::query()->findOrFail($id)->status)->toBe(ExportStatus::Failed);
});

it('refuses an unknown column, filter or dataset', function (array $body, string $error): void {
    $this->postJson('/v1/import-export/exports', ['dataset' => 'customers', 'format' => 'xlsx', ...$body])->assertUnprocessable()->assertJsonValidationErrors($error);
})->with([
    'column'  => [['columns' => ['is_walk_in']], 'columns.0'],
    'filter'  => [['filters' => ['organization_id' => 'x']], 'filters'],
    'value'   => [['filters' => ['type' => 'x']], 'filters.type'],
    'dataset' => [['dataset' => 'users'], 'dataset'],
]);

it('deletes the file after the retention', function (): void {
    $id = ($this->export)(['format' => 'csv']);
    $this->travel(8)->days();
    $this->artisan('import-export:purge')->assertSuccessful();

    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and(Export::query()->findOrFail($id)->purged_at)->not->toBeNull();
    $this->get("/v1/import-export/exports/{$id}/file", ['Accept' => 'application/json'])->assertUnprocessable();
});

it('shows the member what they may import and export', function (): void {
    $customers = $this->getJson('/v1/import-export/datasets')->assertOk()->json('data.0');
    expect($customers['key'])->toBe('customers')
        ->and($customers['import']['modes'])->toBe(['create', 'update', 'create_or_update'])
        ->and($customers['import']['match_on'])->toBe(['reference', 'phone', 'identification_number'])
        ->and($customers['import']['fields'][2])->toBe(['name' => 'is_company', 'label' => 'Is a company', 'type' => 'boolean', 'required_to_create' => true, 'needs' => [], 'joins_columns' => false])
        ->and(array_column($customers['export']['columns'], 'name'))->toContain('reference', 'price_level');

    ($this->actAs)(['customer_customer.view', 'customer_customer.create', 'import_export_export.create']);
    expect($this->getJson('/v1/import-export/datasets')->assertOk()->json('data.0.import'))->toBeNull();
    ($this->actAs)(['customer_customer.view', 'customer_customer.create']);
    expect($this->getJson('/v1/import-export/datasets')->assertOk()->json('data'))->toBe([]);
});
