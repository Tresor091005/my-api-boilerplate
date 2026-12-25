<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Customer\Models\Customer;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Jobs\RunImport;
use Lahatre\ImportExport\Models\ExpectedWrite;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Models\Rejection;
use Lahatre\ImportExport\Services\ImportRunner;
use Lahatre\ImportExport\Tests\Concerns\BuildsSpreadsheets;
use Lahatre\Master\Data\AddressCreateData;
use Lahatre\Master\Data\ContactCreateData;
use Lahatre\Master\Models\Address;
use Lahatre\Master\Models\Contact;
use Lahatre\Organization\Models\Organization;
use Lahatre\Tax\Tests\Concerns\InteractsWithTaxTenant;

uses(DatabaseTransactions::class, InteractsWithTaxTenant::class, BuildsSpreadsheets::class);

const CUSTOMER_IMPORT_PERMISSIONS = [
    'import_export_import.create', 'import_export_import.view',
    'customer_customer.create', 'customer_customer.update', 'customer_customer.view',
];

const CUSTOMER_MAPPING = ['reference' => ['columns' => [1]], 'name' => ['columns' => [2]], 'is_company' => ['value' => 'no']];

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    Storage::fake('local');
    $this->setUpWorkPath();
    $this->setUpTaxTenant();
    $this->authenticateTaxMember(CUSTOMER_IMPORT_PERMISSIONS);

    $this->actAs = function (array $permissions): void {
        app('auth')->forgetGuards();
        $this->authenticateTaxMember($permissions);
    };
    $this->upload = fn (UploadedFile $file): string => $this->post(
        '/v1/import-export/imports?response=resource',
        ['dataset' => 'customers', 'file' => $file],
        ['Accept' => 'application/json'],
    )->assertCreated()->json('data.id');
    $this->check = fn (string $id, array $mapping = CUSTOMER_MAPPING, string $mode = 'create_or_update', ?string $matchOn = 'reference') => $this->postJson(
        "/v1/import-export/imports/{$id}/check",
        ['mapping' => $mapping, 'match_on' => $matchOn, 'mode' => $mode],
    );
    $this->import = function (UploadedFile $file, array $mapping = CUSTOMER_MAPPING, string $mode = 'create_or_update', ?string $matchOn = 'reference'): Import {
        $id = ($this->upload)($file);
        ($this->check)($id, $mapping, $mode, $matchOn)->assertNoContent();
        $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();

        return Import::query()->findOrFail($id);
    };
    $this->customers = fn (): array => Customer::query()
        ->where('organization_id', $this->organization->id)
        ->whereNotNull('reference')
        ->orderBy('reference')
        ->pluck('name', 'reference')
        ->all();
});

it('takes a workbook from upload to report: suggests, checks without writing, imports, gives the rejected rows back', function (): void {
    $wholesale = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    $dueDate = now()->addYear()->startOfDay();
    $excelDay = (int) now()->parse('1899-12-30')->diffInDays($dueDate);
    $file = $this->workbook(['Clients' => [
        1  => ['Fichier clients 2026'],
        3  => ['Code client', 'Raison sociale', 'Type de client', 'IFU', 'Actif', 'Tarif', 'Échéance', 'Notes'],
        4  => ['00012', 'Akpro SARL', 'Entreprise', 3201900123456, true, 'Wholesale', $excelDay],
        6  => [7, 'Marie Kossi', 'Particulier', null, false],
        7  => ['C3', 'Sans numéro', 'Entreprise', null, true, 'inconnu', 'demain', 'à revoir'],
        8  => ['C4', 'Double 1', 'Particulier'],
        9  => ['c4', 'Double 2', 'Particulier'],
        10 => [null, 'Sans code', 'Particulier'],
    ]]);

    $id = $this->post('/v1/import-export/imports?response=resource&fields=id,status,layout', ['dataset' => 'customers', 'file' => $file], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.layout.header_row', 3)
        ->json('data.id');
    $suggestion = $this->getJson("/v1/import-export/imports/{$id}/suggestion")->assertOk()->json('data');
    expect($suggestion)->toBe([
        'mapping' => [
            'reference'             => ['columns' => [1]],
            'name'                  => ['columns' => [2]],
            'is_company'            => ['columns' => [3]],
            'identification_number' => ['columns' => [4]],
            'is_active'             => ['columns' => [5]],
            'price_level'           => ['columns' => [6]],
            'payment_due_date'      => ['columns' => [7]],
        ],
        'match_on'   => 'reference',
        'mode'       => 'create_or_update',
        'date_order' => 'dmy',
        'based_on'   => null,
    ]);

    $this->postJson("/v1/import-export/imports/{$id}/check", $suggestion)->assertNoContent();
    $this->getJson("/v1/import-export/imports/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'checked')
        ->assertJsonPath('data.total_rows', 6)
        ->assertJsonPath('data.settled_rows', 6)
        ->assertJsonPath('data.created_count', 2)
        ->assertJsonPath('data.rejected_count', 4)
        ->assertJsonPath('data.has_rejection_file', true);
    expect(($this->customers)())->toBe([]);

    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $this->getJson("/v1/import-export/imports/{$id}")
        ->assertJsonPath('data.status', 'completed_with_errors')
        ->assertJsonPath('data.created_count', 2)
        ->assertJsonPath('data.rejected_count', 4);
    $company = Customer::query()->where('reference', '00012')->firstOrFail();
    expect(($this->customers)())->toBe(['00012' => 'Akpro SARL', '7' => 'Marie Kossi'])
        ->and($company->organization_id)->toBe($this->organization->id)
        ->and($company->type->value)->toBe('company')
        ->and($company->identification_number)->toBe('3201900123456')
        ->and($company->price_level_id)->toBe($wholesale->id)
        ->and($company->payment_due_date?->toDateString())->toBe($dueDate->toDateString())
        ->and(Customer::query()->where('reference', '7')->firstOrFail()->is_active)->toBeFalse();

    $rejections = $this->getJson("/v1/import-export/imports/{$id}/rejections")->assertOk()->json('data');
    expect(array_column($rejections, 'row_number'))->toBe([7, 8, 9, 10])
        ->and(array_column($rejections[0]['errors'], 'field'))->toBe(['payment_due_date', 'identification_number', 'price_level']);

    $rows = $this->readWorkbook($this->get("/v1/import-export/imports/{$id}/rejections/file")->assertOk()->streamedContent());
    expect($rows)->toHaveCount(5)
        ->and($rows[0])->toBe(['Code client', 'Raison sociale', 'Type de client', 'IFU', 'Actif', 'Tarif', 'Échéance', 'Notes', 'Reasons for rejection'])
        ->and(array_slice($rows[1], 0, 8))->toBe(['C3', 'Sans numéro', 'Entreprise', null, '1', 'inconnu', 'demain', 'à revoir'])
        ->and($rows[1][8])->toContain('[Price level] No price level is named "inconnu"')
        ->and(File::directories($this->workPath))->toBe([]);
});

it('shows what each row would create or change before anything is written', function (): void {
    foreach (['retail' => 'XOF', 'wholesale' => 'EUR'] as $name => $currency) {
        PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => $name, 'currency_code' => $currency]);
    }
    $known = Customer::factory()->create([
        'organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Awa', 'type' => 'individual', 'is_active' => true,
        'price_level_id'  => PriceLevel::query()->where('name', 'retail')->sole()->id,
    ]);
    $known->addContacts([ContactCreateData::fromArray(['type' => 'phone', 'value' => '97000001'])]);
    $known->addAddresses([AddressCreateData::fromArray(['line' => 'Rue 1', 'city' => 'Parakou', 'country' => 'Bénin'])]);
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C2', 'name' => 'Bio', 'type' => 'individual', 'is_active' => true]);
    $id = ($this->upload)($this->csv(
        "Code;Nom;Entreprise;IFU;Tel;Adresse;Actif;Tarif;Devise;Échéance\n"
        ."c1;Awa Bio;oui;I1;96000002;Rue 2;non;wholesale;EUR;2999-12-31\n"
        ."C3;Sossa;non;;95000003;;;;;\n"
        ."C2;Bio;non;;;;;;;\n"
        .";Sans code;non;;;;;;;\n",
    ));
    ($this->check)($id, [
        ...CUSTOMER_MAPPING,
        'is_company'            => ['columns' => [3]],
        'identification_number' => ['columns' => [4]],
        'phone'                 => ['columns' => [5]],
        'address_line'          => ['columns' => [6]],
        'city'                  => ['value' => 'Cotonou'],
        'country'               => ['value' => 'Bénin'],
        'is_active'             => ['columns' => [7]],
        'price_level'           => ['columns' => [8]],
        'price_level_currency'  => ['columns' => [9]],
        'payment_due_date'      => ['columns' => [10]],
    ])->assertNoContent();
    $preview = fn (): ?array => $this->getJson("/v1/import-export/imports/{$id}?fields=id,result_preview")->assertOk()->json('data.result_preview');
    $changes = fn (array $row): array => array_map(fn (array $change): array => [$change['from'], $change['to']], array_column($row['changes'], null, 'field'));
    [$updated, $created] = $preview();

    expect($preview())->toHaveCount(2)
        ->and([$updated['row_number'], $updated['outcome']])->toBe([2, 'updated'])
        ->and($updated['record'])->toEqual(['id' => $known->id, 'name' => 'Awa'])
        ->and($changes($updated))->toEqual([
            'name'                  => ['Awa', 'Awa Bio'],
            'is_company'            => [false, true],
            'identification_number' => [$known->identification_number, 'I1'],
            'phone'                 => ['97000001', '96000002'],
            'address_line'          => ['Rue 1', 'Rue 2'],
            'is_active'             => [true, false],
            'price_level'           => ['retail', 'wholesale'],
            'price_level_currency'  => ['XOF', 'EUR'],
            'payment_due_date'      => [null, '2999-12-31'],
        ])
        ->and([$created['row_number'], $created['outcome'], $created['record']])->toBe([3, 'created', null])
        ->and($changes($created))->toEqual([
            'reference'  => [null, 'C3'],
            'name'       => [null, 'Sossa'],
            'is_company' => [null, false],
            'phone'      => [null, '95000003'],
        ])
        ->and($known->fresh()?->name)->toBe('Awa');

    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    expect($preview())->toBeNull()
        ->and($known->fresh()?->name)->toBe('Awa Bio');
});

it('writes nothing the check did not announce when the data changed before the confirmation', function (): void {
    $customer = function (string $reference, string $name): Customer {
        $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => $reference, 'name' => $name, 'type' => 'individual']);
        $customer->addContacts([ContactCreateData::fromArray(['type' => 'phone', 'value' => '9700000'.$reference[1]])]);

        return $customer;
    };
    $known = array_map(fn (int $number): Customer => $customer("C{$number}", 'Ancien'), [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6]);
    $id = ($this->upload)($this->csv(
        "Code;Nom;Tel;Tarif\n"
        ."C1;Du fichier;;\n"
        ."C2;Ancien;;\n"
        ."C3;Du fichier;;\n"
        ."C4;Ancien;96000004;\n"
        ."C5;Du fichier;;\n"
        ."C6;Du fichier;96000006;\n"
        ."C7;Du fichier;;\n"
        ."C8;Du fichier;;gros\n"
        ."C9;Du fichier;;\n",
    ));
    ($this->check)($id, [...CUSTOMER_MAPPING, 'phone' => ['columns' => [3]], 'price_level' => ['columns' => [4]]])->assertNoContent();
    expect(Import::query()->findOrFail($id)->only(['updated_count', 'unchanged_count', 'created_count', 'rejected_count']))
        ->toBe(['updated_count' => 5, 'unchanged_count' => 1, 'created_count' => 2, 'rejected_count' => 1]);

    $known[1]->update(['name' => 'Du collègue']);
    $known[2]->update(['name' => 'Du collègue']);
    $known[3]->delete();
    $known[4]->contacts()->sole()->update(['value' => '95000004']);
    $known[5]->update(['identification_number' => 'Du collègue']);
    $known[6]->update(['name' => 'Du fichier']);
    $customer('C7', 'Du collègue');
    PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'gros', 'currency_code' => 'XOF']);
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $import = Import::query()->findOrFail($id);
    $changed = fn (int $row): array => [$row, 'This row was not imported: someone, or another row of the file, changed this data after the check. Import it again to see what it would do now.'];

    expect(($this->customers)())->toBe([
        'C1' => 'Du collègue', 'C2' => 'Du collègue', 'C4' => 'Ancien', 'C5' => 'Du fichier', 'C6' => 'Du fichier', 'C7' => 'Du collègue', 'C9' => 'Du fichier',
    ])
        ->and($known[4]->contacts()->pluck('value')->all())->toBe(['95000004'])
        ->and($known[5]->fresh()?->identification_number)->toBe('Du collègue')
        ->and($known[6]->contacts()->pluck('value')->all())->toBe(['96000006'])
        ->and($import->only(['updated_count', 'unchanged_count', 'created_count', 'rejected_count']))
        ->toBe(['updated_count' => 2, 'unchanged_count' => 0, 'created_count' => 1, 'rejected_count' => 6])
        ->and(Rejection::query()->where('import_id', $id)->orderBy('row_number')->get()->map(fn (Rejection $rejection): array => [$rejection->row_number, $rejection->errors[0]['message']])->all())
        ->toBe(array_map($changed, [2, 3, 4, 5, 8, 9]))
        ->and(ExpectedWrite::query()->where('import_id', $id)->exists())->toBeFalse();
});

it('announces again what it would write at each check', function (): void {
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Ancien']);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Du fichier\n"));
    ($this->check)($id)->assertNoContent();
    $customer->update(['name' => 'Du collègue']);
    ($this->check)($id)->assertNoContent();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();

    expect($customer->fresh()?->name)->toBe('Du fichier');
});

it('locks the customers it is about to write, not those it only checks', function (): void {
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Akpro SARL\n"));
    $locks = function (Closure $gesture): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $gesture()->assertNoContent();
        DB::disableQueryLog();

        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'lower(reference) IN') && str_ends_with($query, 'for update')));
    };

    expect($locks(fn (): TestResponse => ($this->check)($id)))->toBe([])
        ->and($locks(fn (): TestResponse => $this->postJson("/v1/import-export/imports/{$id}/confirm")))->toHaveCount(1)
        ->and($customer->fresh()?->name)->toBe('Akpro SARL');
});

it('previews the first rows of a large file, and forgets them with it', function (): void {
    $id = ($this->upload)($this->csv("Code;Nom\n".implode('', array_map(fn (int $row): string => "C{$row};Client {$row}\n", range(1, 260)))));
    ($this->check)($id)->assertNoContent();
    $import = Import::query()->findOrFail($id);

    expect($import->created_count)->toBe(260)
        ->and(array_column($import->result_preview ?? [], 'row_number'))->toBe(range(2, 51))
        ->and(ExpectedWrite::query()->where('import_id', $id)->count())->toBe(260);

    $this->travel(31)->days();
    $this->artisan('import-export:purge')->assertSuccessful();
    expect($import->fresh()?->result_preview)->toBeNull()
        ->and(ExpectedWrite::query()->where('import_id', $id)->exists())->toBeFalse();
});

it('changes nothing when the same file is imported again', function (): void {
    $file = fn (): UploadedFile => $this->csv("Code;Nom\nC1;Akpro\nC2;Bio\n");
    ($this->import)($file());
    $id = ($this->upload)($file());
    ($this->check)($id)->assertNoContent();

    expect(Import::query()->findOrFail($id)->unchanged_count)->toBe(2)
        ->and(($this->customers)())->toBe(['C1' => 'Akpro', 'C2' => 'Bio']);
    $this->postJson("/v1/import-export/imports/{$id}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'import.gesture_not_allowed');
});

it('updates only what the file gives, whatever the case of the reference', function (): void {
    $customer = Customer::factory()->create([
        'organization_id'       => $this->organization->id,
        'reference'             => 'Cli-1',
        'name'                  => 'Akpro',
        'identification_number' => 'IFU-1',
        'payment_due_date'      => now()->subMonth()->toDateString(),
    ]);
    $import = ($this->import)(
        $this->csv("Code;Nom;IFU;Date\nCLI-1;Akpro SARL;;{$customer->payment_due_date?->format('d/m/Y')}\nC9;Inconnu;;\n"),
        ['reference' => ['columns' => [1]], 'name' => ['columns' => [2]], 'identification_number' => ['columns' => [3]], 'payment_due_date' => ['columns' => [4]]],
        'update',
    );

    expect($import->status)->toBe(ImportStatus::CompletedWithErrors)
        ->and([$import->updated_count, $import->rejected_count, $import->created_count])->toBe([1, 1, 0])
        ->and($customer->fresh()?->only(['reference', 'name', 'identification_number']))->toBe(['reference' => 'Cli-1', 'name' => 'Akpro SARL', 'identification_number' => 'IFU-1'])
        ->and(($this->customers)())->toBe(['Cli-1' => 'Akpro SARL']);
});

it('leaves known customers alone when it only creates', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $import = ($this->import)($this->csv("Code;Nom\nC1;Autre nom\nC2;Bio\n"), mode: 'create');

    expect($import->status)->toBe(ImportStatus::Completed)
        ->and([$import->skipped_count, $import->created_count])->toBe([1, 1])
        ->and(($this->customers)())->toBe(['C1' => 'Akpro', 'C2' => 'Bio']);
});

it('goes on from the last chunk after a crash, without writing a row twice or losing one', function (): void {
    config(['import-export.run.chunk_size' => 2, 'import-export.run.page_size' => 3]);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\nC2;Deux\nC3;Trois\nC4;Quatre\nC5;Cinq\n"));
    ($this->check)($id)->assertNoContent();
    $queue = Queue::fake();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $job = $queue->pushed(RunImport::class)->sole();
    $worker = (object) ['dies' => true];
    Customer::created(function (Customer $customer) use ($worker): void {
        if ($customer->reference === 'C4' && $worker->dies) {
            throw new RuntimeException('The worker died.');
        }
    });

    expect(fn () => $job->handle(app(ImportRunner::class)))->toThrow(RuntimeException::class, 'The worker died.');
    $afterCrash = Import::query()->findOrFail($id);
    expect(array_keys(($this->customers)()))->toBe(['C1', 'C2', 'C3'])
        ->and($afterCrash->created_count)->toBe(3);

    $job->failed(new RuntimeException('The worker died.'));
    $this->getJson("/v1/import-export/imports/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure', 'unexpected');
    ($this->check)($id)->assertUnprocessable()->assertJsonPath('code', 'import.gesture_not_allowed');

    $worker->dies = false;
    $this->postJson("/v1/import-export/imports/{$id}/resume")->assertNoContent();
    // the job left from before the failure must not work beside the new one
    $job->handle(app(ImportRunner::class));
    expect(($this->customers)())->toHaveCount(3);

    $queue->pushed(RunImport::class)->last()->handle(app(ImportRunner::class));
    $import = Import::query()->findOrFail($id);
    expect(array_keys(($this->customers)()))->toBe(['C1', 'C2', 'C3', 'C4', 'C5'])
        ->and($import->status)->toBe(ImportStatus::Completed)
        ->and($import->created_count)->toBe(5);
});

it('hands over to another job when its time is spent', function (): void {
    config(['import-export.run.chunk_size' => 1, 'import-export.run.seconds' => 0]);
    $import = ($this->import)($this->csv("Code;Nom\nC1;Un\nC2;Deux\nC3;Trois\n"));

    expect($import->status)->toBe(ImportStatus::Completed)
        ->and($import->created_count)->toBe(3)
        ->and(($this->customers)())->toHaveCount(3);
});

it('writes nothing more once cancelled', function (): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));
    ($this->check)($id)->assertNoContent();
    $queue = Queue::fake();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertUnprocessable();
    $this->postJson("/v1/import-export/imports/{$id}/cancel")->assertNoContent();
    $queue->pushed(RunImport::class)->sole()->handle(app(ImportRunner::class));

    expect(($this->customers)())->toBe([])
        ->and(Import::query()->findOrFail($id)->status)->toBe(ImportStatus::Cancelled);
    $this->postJson("/v1/import-export/imports/{$id}/cancel")->assertUnprocessable();
});

it('stops when the member lost their role, or the right to write customers, before the job ran', function (Closure $withdraw): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));
    ($this->check)($id)->assertNoContent();
    $queue = Queue::fake();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $withdraw(MemberRole::query()->where('organization_id', $this->organization->id)->firstOrFail());
    $queue->pushed(RunImport::class)->sole()->handle(app(ImportRunner::class));
    $import = Import::query()->findOrFail($id);

    expect(($this->customers)())->toBe([])
        ->and($import->status)->toBe(ImportStatus::Failed)
        ->and($import->failure)->toBe(RunFailure::AccessRevoked);
})->with([
    'role withdrawn'   => [fn (MemberRole $memberRole) => $memberRole->update(['is_active' => false])],
    'right taken back' => [fn (MemberRole $memberRole) => $memberRole->role?->revokePermission('customer_customer.create')],
]);

it('needs a right on imports and a right on customers', function (array $permissions): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));
    ($this->actAs)($permissions);

    $this->post('/v1/import-export/imports', ['dataset' => 'customers', 'file' => $this->csv("Code;Nom\nC1;Un\n")], ['Accept' => 'application/json'])->assertForbidden();
    ($this->check)($id)->assertForbidden();
    $this->postJson("/v1/import-export/imports/{$id}/cancel")->assertForbidden();
})->with([
    'no right on imports'         => [['customer_customer.create', 'customer_customer.update']],
    'no right on customers'       => [['import_export_import.create']],
    'right to see customers only' => [['import_export_import.create', 'customer_customer.view']],
]);

it('refuses to update customers to a member who may only create them', function (): void {
    ($this->actAs)(['import_export_import.create', 'customer_customer.create']);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));

    ($this->check)($id)->assertForbidden();
    ($this->check)($id, mode: 'create')->assertNoContent();
});

it('hides the imports of another organization, and of data the member may not see', function (): void {
    $foreign = Import::factory()->create(['organization_id' => Organization::factory()->create()->id]);
    $own = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));

    $this->getJson("/v1/import-export/imports/{$foreign->id}")->assertForbidden();
    $this->postJson("/v1/import-export/imports/{$foreign->id}/cancel")->assertForbidden();
    expect(array_column($this->getJson('/v1/import-export/imports')->assertOk()->json('data'), 'id'))->toBe([$own]);

    ($this->actAs)(['import_export_import.view']);
    $this->getJson("/v1/import-export/imports/{$own}")->assertForbidden();
    $this->getJson("/v1/import-export/imports/{$own}/rejections")->assertForbidden();
    expect($this->getJson('/v1/import-export/imports')->assertOk()->json('data'))->toBe([]);
});

it('refuses a mapping that cannot recognize or create a customer', function (array $changes, string $error): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));

    $this->postJson("/v1/import-export/imports/{$id}/check", array_replace(['mapping' => CUSTOMER_MAPPING, 'match_on' => 'reference', 'mode' => 'create_or_update'], $changes))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($error);
})->with([
    'recognized by a field not mapped'    => [['match_on' => 'phone'], 'mapping.phone'],
    'recognized by one value for all'     => [['mapping' => [...CUSTOMER_MAPPING, 'reference' => ['value' => 'C1']]], 'mapping.reference.value'],
    'recognized by a name'                => [['match_on' => 'name'], 'match_on'],
    'updates without recognizing anybody' => [['match_on' => null], 'match_on'],
    'no name'                             => [['mapping' => array_diff_key(CUSTOMER_MAPPING, ['name' => true])], 'mapping.name'],
    'nothing tells companies apart'       => [['mapping' => array_diff_key(CUSTOMER_MAPPING, ['is_company' => true])], 'mapping.is_company'],
    'an address without its country'      => [['mapping' => [...CUSTOMER_MAPPING, 'address_line' => ['columns' => [2]], 'city' => ['value' => 'Cotonou']]], 'mapping.country'],
    'a column not in the file'            => [['mapping' => [...CUSTOMER_MAPPING, 'reference' => ['columns' => [9]]]], 'mapping.reference.columns.0'],
    'the same column twice'               => [['mapping' => [...CUSTOMER_MAPPING, 'name' => ['columns' => [2, 2]]]], 'mapping.name.columns.0'],
    'two columns for a yes or no'         => [['mapping' => [...CUSTOMER_MAPPING, 'is_company' => ['columns' => [1, 2]]]], 'mapping.is_company.columns'],
    'a word meaning both yes and no'      => [['mapping' => [...CUSTOMER_MAPPING, 'is_company' => ['columns' => [2], 'words' => ['yes' => ['PRO'], 'no' => ['PRO']]]]], 'mapping.is_company.words.yes.0'],
    'neither a column nor a value'        => [['mapping' => [...CUSTOMER_MAPPING, 'phone' => []]], 'mapping.phone'],
    'a field that does not exist'         => [['mapping' => [...CUSTOMER_MAPPING, 'is_walk_in' => ['columns' => [2]]]], 'mapping'],
]);

it('refuses a file it cannot read and keeps nothing of it', function (): void {
    $this->post('/v1/import-export/imports', ['dataset' => 'customers', 'file' => $this->csv("PK\x03\x04 broken", 'customers.xlsx')], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'import.file_refused')
        ->assertJsonPath('context.reason', 'unreadable_file');

    expect(Import::query()->where('organization_id', $this->organization->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('fails the check of a file with too many rows', function (): void {
    config(['import-export.limits.rows' => 2]);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\nC2;Deux\nC3;Trois\n"));
    ($this->check)($id)->assertNoContent();

    $this->getJson("/v1/import-export/imports/{$id}")->assertJsonPath('data.status', 'failed')->assertJsonPath('data.failure', 'too_many_rows');
});

it('reads the file again with another layout and forgets the check', function (): void {
    $id = ($this->upload)($this->workbook(['Vide' => [1 => ['a', 'b'], 2 => ['1', '2']], 'Clients' => [1 => ['Code', 'Nom'], 2 => ['C1', 'Un']]]));
    ($this->check)($id)->assertNoContent();

    $this->putJson("/v1/import-export/imports/{$id}/layout?response=resource&fields=status,layout,columns,mapping,created_count", ['sheet' => 'Clients'])
        ->assertOk()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.layout.sheet', 'Clients')
        ->assertJsonPath('data.columns.1.name', 'Nom')
        ->assertJsonPath('data.mapping', null)
        ->assertJsonPath('data.created_count', 0);
    $this->putJson("/v1/import-export/imports/{$id}/layout", ['sheet' => 'Absente'])->assertJsonValidationErrors('sheet');
});

it('deletes the file, the preview and the rejected rows after the retention, and keeps the counters', function (): void {
    $import = ($this->import)($this->csv("Code;Nom\nC1;Un\n;Sans code\n"));
    expect(Storage::disk('local')->allFiles())->toHaveCount(3);
    $this->artisan('import-export:purge')->assertSuccessful();
    expect($import->fresh()?->purged_at)->toBeNull();

    $this->travel(31)->days();
    $this->artisan('import-export:purge')->assertSuccessful();
    $purged = $import->fresh();

    expect(Storage::disk('local')->allFiles())->toBe([])
        ->and($purged?->purged_at)->not->toBeNull()
        ->and($purged?->preview)->toBeNull()
        ->and($purged?->created_count)->toBe(1)
        ->and($purged?->status)->toBe(ImportStatus::CompletedWithErrors)
        ->and(Rejection::query()->where('import_id', $import->id)->exists())->toBeFalse();
});

it('never lets a failed formula replace a name', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $import = ($this->import)($this->workbook(['A' => [1 => ['Code', 'Nom'], 2 => ['C1', '#N/A'], 3 => ['C2', 'Bio']]]));

    expect($import->rejected_count)->toBe(1)
        ->and(($this->customers)())->toBe(['C1' => 'Akpro', 'C2' => 'Bio']);
});

it('reads the dates of a workbook counting from 1904', function (): void {
    $dueDate = now()->addYear()->startOfDay();
    $day = (int) now()->parse('1904-01-01')->diffInDays($dueDate);
    $file = $this->workbook(['A' => [1 => ['Code', 'Nom', 'Date'], 2 => ['C1', 'Un', $day]]], countsDaysFrom1904: true);
    ($this->import)($file, [...CUSTOMER_MAPPING, 'payment_due_date' => ['columns' => [3]]]);

    expect(Customer::query()->where('reference', 'C1')->firstOrFail()->payment_due_date?->toDateString())->toBe($dueDate->toDateString());
});

it('recognizes a reference the API would, whatever invisible character surrounds it', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $import = ($this->import)($this->csv("Code;Nom\nC1\u{200E};Akpro SARL\n"));

    expect($import->updated_count)->toBe(1)->and(($this->customers)())->toBe(['C1' => 'Akpro SARL']);
});

it('rejects a price level deleted while the import runs, and a currency given alone', function (): void {
    config(['import-export.run.chunk_size' => 1]);
    $level = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    Customer::created(fn (Customer $customer) => $customer->reference === 'C1' ? $level->delete() : null);
    $import = ($this->import)(
        $this->csv("Code;Nom;Tarif;Devise\nC1;Un;wholesale;\nC2;Deux;wholesale;\nC3;Trois;;XOF\n"),
        [...CUSTOMER_MAPPING, 'price_level' => ['columns' => [3]], 'price_level_currency' => ['columns' => [4]]],
    );

    expect(($this->customers)())->toBe(['C1' => 'Un'])
        ->and(Rejection::query()->where('import_id', $import->id)->orderBy('row_number')->get()->map(fn (Rejection $rejection): array => array_column($rejection->errors, 'field'))->all())
        ->toBe([['price_level'], ['price_level_currency']]);
});

it('checks a hundred rows with as many queries as ten', function (string $matchOn): void {
    $rows = fn (int $count): string => "Code;Nom;Téléphone;IFU\n".implode('', array_map(fn (int $row): string => "C{$row};Client {$row};".(97000000 + $row).";I{$row}\n", range(1, $count)));
    $mapping = [...CUSTOMER_MAPPING, 'phone' => ['columns' => [3]], 'identification_number' => ['columns' => [4]]];
    ($this->import)($this->csv($rows(100)), $mapping);
    $count = function (int $size) use ($rows, $mapping, $matchOn): int {
        $id = ($this->upload)($this->csv($rows($size)));
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->check)($id, $mapping, matchOn: $matchOn)->assertNoContent();
        DB::disableQueryLog();
        expect(Import::query()->findOrFail($id)->unchanged_count)->toBe($size);

        return count(DB::getQueryLog());
    };
    $count(1);

    expect($count(100))->toBe($count(10));
})->with(['reference', 'phone', 'identification_number']);

it('stops staging a file whose text exceeds the limit', function (): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;".str_repeat('x', 100)."\n"));
    config(['import-export.limits.uncompressed_size' => 50]);
    ($this->check)($id)->assertNoContent();

    expect(Import::query()->findOrFail($id)->failure)->toBe(RunFailure::TooManyRows)
        ->and(File::directories($this->workPath))->toBe([]);
});

it('leaves no staged row on the machine after a cancellation', function (): void {
    config(['import-export.run.seconds' => 0, 'import-export.run.chunk_size' => 1]);
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\nC2;Deux\n"));
    $queue = Queue::fake();
    ($this->check)($id)->assertNoContent();
    $queue->pushed(RunImport::class)->sole()->handle(app(ImportRunner::class));
    expect(File::directories($this->workPath))->toHaveCount(1);
    $this->postJson("/v1/import-export/imports/{$id}/cancel")->assertNoContent();
    $queue->pushed(RunImport::class)->last()->handle(app(ImportRunner::class));

    expect(File::directories($this->workPath))->toBe([]);
});

it('fails an import whose job was lost, so it can be resumed', function (): void {
    $id = ($this->upload)($this->csv("Code;Nom\nC1;Un\n"));
    ($this->check)($id)->assertNoContent();
    $queue = Queue::fake();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();
    $this->artisan('import-export:fail-stalled')->assertSuccessful();
    expect(Import::query()->findOrFail($id)->status)->toBe(ImportStatus::Importing);

    $this->travel(3)->hours();
    $this->artisan('import-export:fail-stalled')->assertSuccessful();
    $this->getJson("/v1/import-export/imports/{$id}")->assertJsonPath('data.status', 'failed');
    $this->postJson("/v1/import-export/imports/{$id}/resume")->assertNoContent();
    $queue->pushed(RunImport::class)->last()->handle(app(ImportRunner::class));

    expect(($this->customers)())->toBe(['C1' => 'Un']);
});

it('takes a file whose name is not UTF-8, and keeps no file it cannot record', function (): void {
    $upload = fn (): TestResponse => $this->post('/v1/import-export/imports', ['dataset' => 'customers', 'file' => $this->csv("Code;Nom\nC1;Un\n", "clients_\xE9.csv")], ['Accept' => 'application/json']);
    $upload()->assertNoContent();
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);

    Import::creating(fn () => throw new RuntimeException('The database is down.'));
    $upload()->assertServerError();
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('joins columns, learns the words of the file and completes empty cells', function (): void {
    $import = ($this->import)(
        $this->csv("Nom;Prénoms;Genre;Actif\nKossi;Marie;PART;x\nAkpro SARL;;Pro+;\nSossa;Jean;???;\n"),
        [
            'name'                  => ['columns' => [1, 2]],
            'is_company'            => ['columns' => [3], 'words' => ['yes' => ['PRO+'], 'no' => ['part']]],
            'identification_number' => ['value' => 'à compléter'],
            'is_active'             => ['columns' => [4], 'value' => 'non'],
        ],
        'create',
        null,
    );

    expect(Customer::query()->whereNotNull('reference')->orderBy('name')->get()->map(fn (Customer $customer): array => [$customer->name, $customer->type->value, $customer->is_active])->all())
        ->toBe([['Akpro SARL', 'company', false], ['Kossi Marie', 'individual', true]])
        ->and(array_column(Rejection::query()->where('import_id', $import->id)->sole()->errors, 'field'))->toBe(['is_company']);
});

it('completes new customers with a value chosen for the file, without changing known ones', function (): void {
    $level = PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'EUR']);
    $company = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro', 'type' => 'company', 'identification_number' => 'I1', 'is_active' => false]);
    $company->addAddresses([AddressCreateData::fromArray(['line' => 'Rue 1', 'city' => 'Parakou', 'country' => 'Togo'])]);
    $withoutAddress = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C2', 'name' => 'Bio']);
    $file = fn (): UploadedFile => $this->csv("Code;Nom;Adresse;Ville;Tarif\nC1;Akpro SARL;Rue 9;;wholesale\nC2;Bio;Rue 2;;\nC3;Sossa;Rue 3;Ouidah;\n");
    $mapping = [
        ...CUSTOMER_MAPPING,
        'is_active'            => ['value' => 'oui'],
        'address_line'         => ['columns' => [3]],
        'city'                 => ['columns' => [4], 'value' => 'Cotonou'],
        'country'              => ['value' => 'Bénin'],
        'price_level'          => ['columns' => [5]],
        'price_level_currency' => ['value' => 'XOF'],
    ];
    $address = fn (string $reference): array => Customer::query()->where('reference', $reference)->sole()->addresses()->sole()->only(['line', 'city', 'country']);
    $import = ($this->import)($file(), $mapping);

    expect([$import->updated_count, $import->created_count, $import->rejected_count])->toBe([2, 1, 0])
        ->and($company->fresh()?->only(['name', 'type', 'is_active', 'price_level_id']))->toBe(['name' => 'Akpro SARL', 'type' => $company->type, 'is_active' => false, 'price_level_id' => $level->id])
        ->and($address('C1'))->toBe(['line' => 'Rue 9', 'city' => 'Parakou', 'country' => 'Togo'])
        ->and($address('C2'))->toBe(['line' => 'Rue 2', 'city' => 'Cotonou', 'country' => 'Bénin'])
        ->and($address('C3'))->toBe(['line' => 'Rue 3', 'city' => 'Ouidah', 'country' => 'Bénin']);

    // with nothing to create, a value can only be meant for the known customers
    ($this->import)($this->csv("Code\nC2\n"), ['reference' => ['columns' => [1]], 'is_active' => ['value' => 'non']], 'update');
    expect($withoutAddress->fresh()?->is_active)->toBeFalse();
});

it('judges a known customer on what the row writes, not on the values meant for new ones', function (): void {
    PriceLevel::factory()->create(['organization_id' => $this->organization->id, 'name' => 'wholesale', 'currency_code' => 'XOF']);
    foreach (['C1', 'C2'] as $reference) {
        Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => $reference, 'name' => 'Ancien']);
    }
    $id = ($this->upload)($this->csv("Code;Nom;Genre;IFU;Devise\nC1;Akpro;Entreprise;;\nC2;Bio;Particulier;;EUR\nC3;Sossa;Entreprise;;XOF\n"));
    ($this->check)($id, [
        ...CUSTOMER_MAPPING,
        'is_company'            => ['columns' => [3]],
        'identification_number' => ['columns' => [4], 'value' => 'à compléter'],
        'price_level'           => ['value' => 'wholesale'],
        'price_level_currency'  => ['columns' => [5]],
    ])->assertNoContent();
    $counts = fn (): array => Import::query()->findOrFail($id)->only(['updated_count', 'created_count', 'rejected_count']);
    $checked = $counts();
    $this->postJson("/v1/import-export/imports/{$id}/confirm")->assertNoContent();

    expect($checked)->toBe(['updated_count' => 1, 'created_count' => 1, 'rejected_count' => 1])
        ->and($counts())->toBe($checked)
        ->and(($this->customers)())->toBe(['C1' => 'Ancien', 'C2' => 'Bio', 'C3' => 'Sossa'])
        ->and(array_column(Rejection::query()->where('import_id', $id)->sole()->errors, 'field'))->toBe(['identification_number']);
});

it('keeps the first of two rows that contradict each other about one customer, recognized by two phones', function (): void {
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $customer->addContacts([ContactCreateData::fromArray(['type' => 'phone', 'value' => '97000001']), ContactCreateData::fromArray(['type' => 'phone', 'value' => '97000002'])]);
    $mapping = ['phone' => ['columns' => [1]], 'name' => ['columns' => [2]], 'email' => ['columns' => [3]], 'is_company' => ['value' => 'no']];
    $import = ($this->import)($this->csv("Tel;Nom;Email\n97000001;Akpro SARL;un@example.com\n97000002;Akpro;deux@example.com\n97000003;Bio;\n"), $mapping, matchOn: 'phone');

    expect($customer->fresh()?->name)->toBe('Akpro SARL')
        ->and($customer->contacts()->where('type', 'email')->pluck('value')->all())->toBe(['un@example.com'])
        ->and(($this->customers)())->toBe(['C1' => 'Akpro SARL', 'CLI-000001' => 'Bio'])
        ->and(Rejection::query()->where('import_id', $import->id)->pluck('row_number')->all())->toBe([3]);

    $agreeing = ($this->import)($this->csv("Tel;Nom;Email\n97000001;Akpro SA;\n97000002;Akpro SA;trois@example.com\n"), $mapping, matchOn: 'phone');
    expect([$agreeing->updated_count, $agreeing->rejected_count])->toBe([2, 0])
        ->and($customer->contacts()->where('type', 'email')->pluck('value')->all())->toBe(['trois@example.com']);
});

it('creates customers nobody can recognize and gives each a free code', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'cli-000002', 'name' => 'Ancien']);
    $mapping = ['name' => ['columns' => [1]], 'reference' => ['columns' => [2]], 'is_company' => ['value' => 'no']];
    $import = ($this->import)($this->csv("Nom;Code\nUn;\nDeux;\nTrois;Z9\nQuatre;CLI-000002\nCinq;Z8\nSix;z8\nSept;CLI-000003\n"), $mapping, 'create', null);

    expect(($this->customers)())->toBe(['CLI-000001' => 'Un', 'CLI-000003' => 'Sept', 'CLI-000004' => 'Deux', 'Z9' => 'Trois', 'cli-000002' => 'Ancien'])
        ->and($import->rejected_count)->toBe(3)
        ->and(array_column(Rejection::query()->where('import_id', $import->id)->orderBy('row_number')->firstOrFail()->errors, 'message'))->toBe(['Another customer already has this reference.']);
});

it('recognizes a customer by any of their phones, whatever separates the digits', function (): void {
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1', 'name' => 'Akpro']);
    $customer->addContacts([
        ContactCreateData::fromArray(['type' => 'email', 'value' => 'akpro@example.com', 'is_primary' => true]),
        ContactCreateData::fromArray(['type' => 'phone', 'value' => '+229 21 30 00 00']),
        ContactCreateData::fromArray(['type' => 'phone', 'value' => '+229 97 00 00 01']),
    ]);
    $import = ($this->import)(
        $this->csv("Tel;Nom\n(229) 97-00-00-01;Akpro SARL\n97000001;Bio\n"),
        ['phone' => ['columns' => [1]], 'name' => ['columns' => [2]], 'is_company' => ['value' => 'no']],
        matchOn: 'phone',
    );

    expect([$import->updated_count, $import->created_count])->toBe([1, 1])
        ->and(($this->customers)())->toBe(['C1' => 'Akpro SARL', 'CLI-000001' => 'Bio'])
        ->and($customer->contacts()->pluck('value')->all())->toBe(['akpro@example.com', '+229 21 30 00 00', '+229 97 00 00 01']);
});

it('rejects a phone several customers or several rows have, and a cell with several phones', function (): void {
    foreach (['C1', 'C2'] as $reference) {
        Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => $reference])
            ->addContacts([ContactCreateData::fromArray(['type' => 'phone', 'value' => '97000001'])]);
    }

    $import = ($this->import)(
        $this->csv("Tel;Nom\n97000001;Lequel\n97000002;Un\n97 00 00 02;Deux\n97000003 / 97000004;Trois\nnéant;Quatre\n;Cinq\n97000009;Six\n"),
        ['phone' => ['columns' => [1]], 'name' => ['columns' => [2]], 'is_company' => ['value' => 'no']],
        matchOn: 'phone',
    );

    expect([$import->created_count, $import->updated_count])->toBe([1, 0])
        ->and(Rejection::query()->where('import_id', $import->id)->orderBy('row_number')->get()->map(fn (Rejection $rejection): string => $rejection->errors[0]['message'])->all())->toBe([
            'Several records have this "Phone", so nothing tells which one to update.',
            'Several rows of the file have the same "Phone".',
            'Several rows of the file have the same "Phone".',
            'This cell holds several phone numbers. Keep the one to recognize the record by.',
            'This is not a phone number.',
            '"Phone" is empty, so nothing tells which record this row is about.',
        ]);
});

it('keeps the identification number that recognized nobody', function (): void {
    $file = fn (): UploadedFile => $this->csv("IFU;Nom\nI1;Akpro SARL\n");
    $mapping = ['identification_number' => ['columns' => [1]], 'name' => ['columns' => [2]], 'is_company' => ['value' => 'oui']];
    expect(($this->import)($file(), $mapping, matchOn: 'identification_number')->created_count)->toBe(1);
    $id = ($this->upload)($file());
    ($this->check)($id, $mapping, matchOn: 'identification_number')->assertNoContent();

    expect(Import::query()->findOrFail($id)->unchanged_count)->toBe(1);
});

it('recognizes a customer by their identification number and then writes their code', function (): void {
    $customer = Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => null, 'name' => 'Akpro', 'identification_number' => 'ifu-1']);
    Customer::factory()->create(['organization_id' => Organization::factory()->create()->id, 'identification_number' => 'IFU-1']);
    ($this->import)(
        $this->csv("IFU;Nom;Code\nIFU-1;Akpro SARL;C1\n"),
        ['identification_number' => ['columns' => [1]], 'name' => ['columns' => [2]], 'reference' => ['columns' => [3]]],
        'update',
        'identification_number',
    );

    expect($customer->fresh()?->only(['reference', 'name', 'identification_number']))->toBe(['reference' => 'C1', 'name' => 'Akpro SARL', 'identification_number' => 'ifu-1']);
});

it('writes the main phone, email and address, and leaves the others alone', function (): void {
    $mapping = [...CUSTOMER_MAPPING, 'phone' => ['columns' => [3]], 'email' => ['columns' => [4]], 'address_line' => ['columns' => [5]], 'city' => ['value' => 'Cotonou'], 'country' => ['value' => 'Bénin']];
    $file = fn (string $row): UploadedFile => $this->csv("Code;Nom;Tel;Email;Adresse\n{$row}\n");
    ($this->import)($file('C1;Un;97000001;un@example.com;Rue 12'), $mapping);
    $customer = Customer::query()->where('reference', 'C1')->firstOrFail();
    $contacts = fn (): array => $customer->contacts()->get()->map(fn (Contact $contact): array => [$contact->type->value, $contact->value, $contact->is_primary])->all();
    $addresses = fn (): array => $customer->addresses()->get()->map(fn (Address $address): array => [$address->line, $address->city, $address->country, $address->is_primary])->all();
    expect($contacts())->toBe([['phone', '97000001', true], ['email', 'un@example.com', false]])
        ->and($addresses())->toBe([['Rue 12', 'Cotonou', 'Bénin', true]]);

    $customer->addContacts([ContactCreateData::fromArray(['type' => 'phone', 'value' => '95000005'])]);
    $customer->addAddresses([AddressCreateData::fromArray(['line' => 'Dépôt', 'city' => 'Parakou', 'country' => 'Bénin'])]);
    $same = ($this->upload)($file('C1;Un;95 00 00 05;UN@example.com;'));
    ($this->check)($same, $mapping)->assertNoContent();
    expect(Import::query()->findOrFail($same)->unchanged_count)->toBe(1)
        ->and(($this->import)($file('C1;Un;+229 97000001;deux@example.com;Rue 13'), $mapping)->updated_count)->toBe(1)
        ->and($contacts())->toBe([['phone', '+229 97000001', true], ['email', 'deux@example.com', false], ['phone', '95000005', false]])
        ->and($addresses())->toBe([['Rue 13', 'Cotonou', 'Bénin', true], ['Dépôt', 'Parakou', 'Bénin', false]])
        ->and(($this->import)($file('C1;Un;96000006;;'), $mapping)->updated_count)->toBe(1)
        ->and($contacts()[0])->toBe(['phone', '96000006', true]);
});

it('takes an address only when the file gives one, and only whole', function (): void {
    $import = ($this->import)(
        $this->csv("Code;Nom;Adresse;Ville\nC1;Un;;\nC2;Deux;;Cotonou\nC3;Trois;Rue 3;Porto-Novo\n"),
        [...CUSTOMER_MAPPING, 'address_line' => ['columns' => [3]], 'city' => ['columns' => [4]], 'country' => ['value' => 'Bénin']],
    );

    expect(($this->customers)())->toBe(['C1' => 'Un', 'C3' => 'Trois'])
        ->and(Address::query()->where('organization_id', $this->organization->id)->pluck('city')->all())->toBe(['Porto-Novo'])
        ->and(array_column(Rejection::query()->where('import_id', $import->id)->sole()->errors, 'field'))->toBe(['address_line']);
});

it('remembers how the last file was read, even when its columns moved', function (): void {
    Customer::factory()->create(['organization_id' => $this->organization->id, 'reference' => 'C1']);
    $words = ['yes' => ['pro'], 'no' => ['part']];
    ($this->import)($this->csv("Code;Nom;Prénom;Genre;Note\nC1;Kossi;Marie;PART;a\n"), ['name' => ['columns' => [3, 2]], 'is_company' => ['columns' => [4], 'words' => $words], 'reference' => ['columns' => [1]]], 'update');
    $suggest = fn (string $header): array => $this->getJson('/v1/import-export/imports/'.($this->upload)($this->csv("{$header}\n".preg_replace('/[^;]+/', 'x', $header)."\n")).'/suggestion')->assertOk()->json('data');

    expect($suggest('GENRE;Prénom;Nom;Code'))->toMatchArray([
        'mapping'  => ['name' => ['columns' => [2, 3]], 'is_company' => ['words' => $words, 'columns' => [1]], 'reference' => ['columns' => [4]]],
        'match_on' => 'reference',
        'mode'     => 'update',
        'based_on' => Import::query()->whereNotNull('confirmed_at')->sole()->id,
    ])->and($suggest('Nom;Prénom;Tel;Ville'))->toMatchArray([
        'mapping'  => ['name' => ['columns' => [1, 2]], 'phone' => ['columns' => [3]], 'city' => ['columns' => [4]]],
        'match_on' => 'phone',
        'mode'     => 'create_or_update',
        'based_on' => null,
    ]);

    ($this->import)($this->csv("Client;Tel\nBio;97000001\n"), ['name' => ['columns' => [1]], 'phone' => ['columns' => [2], 'value' => '90000000'], 'is_company' => ['value' => 'no']], 'create', null);
    expect($suggest('Tel;Client'))->toMatchArray(['match_on' => 'phone', 'mode' => 'create_or_update']);
    $this->postJson('/v1/import-export/imports/'.Import::query()->latest('id')->firstOrFail()->id.'/check', $suggest('Tel;Client'))->assertNoContent();

    Import::query()->whereNotNull('confirmed_at')->update(['organization_id' => Organization::factory()->create()->id]);
    expect($suggest('GENRE;Prénom;Nom;Code')['based_on'])->toBeNull();
});

it('lists the words of a column and those it understands', function (): void {
    $id = ($this->upload)($this->csv("Code;Genre\nC1;PRO\nC2;pro\nC3;Mixte\nC4;Mixte\nC5;Mixte\nC6;Particulier\nC7;\n"));
    $words = fn (string $query) => $this->getJson("/v1/import-export/imports/{$id}/words?{$query}");

    $words('field=is_company&column=2')->assertOk()->assertExactJson(['data' => [
        'words' => [
            ['text' => 'Mixte', 'rows' => 3, 'means' => null],
            ['text' => 'PRO', 'rows' => 2, 'means' => true],
            ['text' => 'Particulier', 'rows' => 1, 'means' => false],
        ],
        'is_complete' => true,
    ]]);
    $words('field=name&column=9')->assertJsonValidationErrors(['field', 'column']);
    expect(File::directories($this->workPath))->toBe([]);

    ($this->actAs)(['import_export_import.create', 'customer_customer.view']);
    $words('field=is_company&column=2')->assertForbidden();
    $this->getJson("/v1/import-export/imports/{$id}/suggestion")->assertForbidden();
});
