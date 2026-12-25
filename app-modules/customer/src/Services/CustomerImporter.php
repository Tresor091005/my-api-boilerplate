<?php

declare(strict_types=1);

namespace Lahatre\Customer\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lahatre\Catalog\Models\PriceLevel;
use Lahatre\Customer\Data\CustomerData;
use Lahatre\Customer\Enums\CustomerType;
use Lahatre\Customer\Models\Customer;
use Lahatre\Customer\Validation\CustomerRules;
use Lahatre\ImportExport\Contracts\ImporterInterface;
use Lahatre\ImportExport\Data\ImportContext;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\Data\ImportRow;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\Master\Enums\ContactType;
use Lahatre\Master\Models\Contact;
use Lahatre\Organization\Contracts\OrganizationInterface;
use Lahatre\Shared\Services\BusinessNumberService;

/** An unknown price level is refused, never created. A new customer without a reference receives one. */
final class CustomerImporter implements ImporterInterface
{
    private ImportContext $context;

    /** @var array<string, array<string, Customer>> By what the row key finds them with, then by id. */
    private array $customers = [];

    /** @var array<string, string> Customer id by reference in lower case, among the references of the rows. */
    private array $referenceOwners = [];

    /** @var array<string, list<PriceLevel>> By name; several currencies may use the same one. */
    private array $priceLevels = [];

    /** @var array<string, list<mixed>> */
    private array $fieldRules = [];

    public function __construct(
        private readonly CustomerService $customerService,
        private readonly CustomerContactImporter $contactImporter,
        private readonly OrganizationInterface $organizations,
    ) {}

    public function definition(): ImportDefinition
    {
        return new ImportDefinition(
            label: __('customer::messages.dataset'),
            model: Customer::class,
            matchOn: ['reference', 'phone', 'identification_number'],
            fields: [
                new ImportField('reference', __('customer::validation.attributes.reference'), isUnique: true, aliases: ['ref', 'code', 'customer code', 'code client', 'référence', 'numéro client']),
                new ImportField('name', __('customer::validation.attributes.name'), requiredToCreate: true, aliases: [
                    ['nom', 'prénom'], ['nom', 'prénoms'], ['last name', 'first name'],
                    'customer', 'customer name', 'nom', 'client', 'nom du client', 'nom et prénom', 'nom et prénoms', 'raison sociale',
                ]),
                new ImportField(
                    'is_company',
                    __('customer::validation.attributes.is_company'),
                    FieldType::Boolean,
                    requiredToCreate: true,
                    aliases: ['company', 'entreprise', 'est une entreprise', 'type', 'customer type', 'type de client'],
                    yes: ['company', 'business', 'entreprise', 'société', 'professionnel', 'pro', 'personne morale'],
                    no: ['individual', 'person', 'particulier', 'personne', 'personne physique'],
                ),
                new ImportField('identification_number', __('customer::validation.attributes.identification_number'), aliases: ['tax number', 'ifu', 'ninea', 'numéro d\'identification', 'identifiant fiscal']),
                new ImportField('phone', __('customer::validation.attributes.phone'), FieldType::Phone, aliases: ['phone number', 'mobile', 'téléphone', 'tél', 'numéro de téléphone', 'portable', 'gsm', 'whatsapp']),
                new ImportField('email', __('customer::validation.attributes.email'), aliases: ['e-mail', 'mail', 'email address', 'courriel', 'adresse email', 'adresse mail', 'adresse électronique']),
                new ImportField('address_line', __('customer::validation.attributes.address_line'), needs: ['city', 'country'], aliases: ['street', 'adresse', 'rue']),
                new ImportField('city', __('customer::validation.attributes.city'), needs: ['address_line', 'country'], aliases: ['town', 'ville']),
                new ImportField('country', __('customer::validation.attributes.country'), needs: ['address_line', 'city'], aliases: ['pays']),
                new ImportField('is_active', __('customer::validation.attributes.is_active'), FieldType::Boolean, aliases: ['actif']),
                new ImportField('price_level', __('customer::validation.attributes.price_level'), aliases: ['price list', 'niveau de prix', 'tarif']),
                new ImportField('price_level_currency', __('customer::validation.attributes.price_level_currency'), needs: ['price_level'], aliases: ['devise du niveau de prix', 'devise du tarif']),
                new ImportField('payment_due_date', __('customer::validation.attributes.payment_due_date'), FieldType::Date, aliases: ['due date', 'échéance', 'date d\'échéance']),
            ],
        );
    }

    public function prepare(array $rows, ImportContext $context): void
    {
        $this->context = $context;
        $this->customers = $this->customersOf(array_values(array_filter(array_map(fn (ImportRow $row): ?string => $row->key, $rows), is_string(...))));
        $this->referenceOwners = $this->ownersOfReferences($rows);
        $this->fieldRules = [...CustomerRules::fields($this->organizations->today(currentOrganizationId())), ...CustomerContactImporter::RULES];
        $this->priceLevels = PriceLevel::query()
            ->where('organization_id', currentOrganizationId())
            ->get(['id', 'name', 'currency_code'])
            ->groupBy('name')
            ->map(fn ($levels): array => array_values($levels->all()))
            ->all();
    }

    public function matches(ImportRow $row): array
    {
        return $row->key === null ? [] : array_values($this->customers[$row->key] ?? []);
    }

    public function rules(ImportRow $row, ?Model $existing): array
    {
        /** @var Customer|null $existing */
        $rules = [...$this->fieldRules, ...$this->contactImporter->addressRules($row, $existing)];
        $rules['reference'][] = $this->freeReference($existing);
        $rules['price_level'] = [$this->knownPriceLevel($row)];

        if ($row->get('price_level') === null && $row->hasOwn('price_level_currency')) {
            $rules['price_level_currency'] = [fn (string $attribute, mixed $value, Closure $fail) => $fail(__('customer::validation.price_level_missing'))];
        }

        if (($row->toWrite()['is_company'] ?? $existing?->type === CustomerType::Company) === true && blank($existing?->identification_number)) {
            array_unshift($rules['identification_number'], 'required');
        }

        // a date already on the customer may be past: only a new one must be today or later
        if ($existing?->payment_due_date !== null && $existing->payment_due_date->toDateString() === $row->get('payment_due_date')) {
            unset($rules['payment_due_date']);
        }

        if ($existing?->is_walk_in === true) {
            $rules[$this->context->matchOn][] = fn (string $attribute, mixed $value, Closure $fail) => $fail(__('customer::validation.walk_in_not_importable'));
        }

        return $rules;
    }

    public function create(ImportRow $row): void
    {
        $customer = $this->customerService->create(CustomerData::fromArray([
            'is_active' => true,
            ...$this->attributes($row),
            'reference' => $row->get('reference') ?? $this->nextReference(),
        ]));
        $this->contactImporter->write($this->withoutContacts($customer), $row);
    }

    public function changes(?Model $existing, ImportRow $row): array
    {
        /** @var Customer|null $existing */
        $replaced = [];

        foreach (array_keys($existing === null ? $this->attributes($row) : $this->changedAttributes($existing, $row)) as $attribute) {
            $replaced += match ($attribute) {
                'type'             => ['is_company' => $existing === null ? null : $existing->type === CustomerType::Company],
                'price_level_id'   => $this->replacedPriceLevel($existing, $row),
                'payment_due_date' => ['payment_due_date' => $existing?->payment_due_date?->toDateString()],
                default            => [$attribute => $existing?->getAttribute($attribute)],
            };
        }

        return [...$replaced, ...$this->contactImporter->changes($existing ?? $this->withoutContacts(new Customer), $row)];
    }

    public function update(Model $existing, ImportRow $row): void
    {
        /** @var Customer $existing */
        $attributes = $this->changedAttributes($existing, $row);

        if ($attributes !== []) {
            $this->customerService->update($existing, CustomerData::fromArray($attributes, array_values(array_diff(
                ['reference', 'type', 'name', 'identification_number', 'is_active', 'price_level_id', 'payment_due_date'],
                array_keys($attributes),
            ))));
        }

        $this->contactImporter->write($existing, $row);
    }

    /** A customer who has no phone, email or address yet, so nobody looks for them. */
    private function withoutContacts(Customer $customer): Customer
    {
        return $customer->setRelation('contacts', new Collection)->setRelation('addresses', new Collection);
    }

    /**
     * Leaves out the field the customer was recognized by: it can only differ in its writing.
     *
     * @return array<string, string|bool|null>
     */
    private function changedAttributes(Customer $customer, ImportRow $row): array
    {
        $attributes = array_diff_key($this->attributes($row), [(string) $this->context->matchOn => true]);

        return array_intersect_key($attributes, (clone $customer)->fill($attributes)->getDirty());
    }

    /** @return array<string, string|null> With its currency when the row gives one: two levels may share a name. */
    private function replacedPriceLevel(?Customer $customer, ImportRow $row): array
    {
        $replaced = array_find(array_merge(...array_values($this->priceLevels)), fn (PriceLevel $level): bool => $level->id === $customer?->price_level_id);

        return [
            'price_level' => $replaced?->name,
            ...($row->get('price_level_currency') === null ? [] : ['price_level_currency' => $replaced?->currency_code]),
        ];
    }

    /** @return array<string, string|bool|null> The customer fields the row writes. */
    private function attributes(ImportRow $row): array
    {
        $values = $row->toWrite();
        $attributes = array_intersect_key($values, array_flip(['reference', 'name', 'identification_number', 'is_active', 'payment_due_date']));

        if (isset($values['is_company'])) {
            $attributes['type'] = $values['is_company'] === true ? CustomerType::Company->value : CustomerType::Individual->value;
        }

        if (isset($values['price_level'])) {
            $attributes['price_level_id'] = $this->matchingPriceLevels($row)[0]->id;
        }

        return $attributes;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, array<string, Customer>>
     */
    private function customersOf(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $customers = Customer::query()
            ->where('organization_id', currentOrganizationId())
            ->when(
                $this->context->matchOn === 'phone',
                fn (Builder $query): Builder => $query->whereIn('id', $this->ownersOfPhones($keys)),
                fn (Builder $query): Builder => $query->whereRaw("lower({$this->context->matchOn}) IN (".$this->placeholders($keys).')', $keys),
            )
            ->when($this->context->writes, fn (Builder $query): Builder => $query->orderBy('id')->lockForUpdate())
            ->with(['contacts', 'addresses'])
            ->get();
        $found = [];

        foreach ($customers as $customer) {
            foreach ($this->keysOf($customer) as $key) {
                $found[$key][$customer->id] = $customer;
            }
        }

        return $found;
    }

    /**
     * Read apart from the customers: joined to them, PostgreSQL may compare every phone once per customer.
     *
     * @param  list<string>  $keys
     * @return list<string> Ids of the customers with one of these phones.
     */
    private function ownersOfPhones(array $keys): array
    {
        return array_values(Contact::query()
            ->where('organization_id', currentOrganizationId())
            ->where('contactable_type', new Customer()->getMorphClass())
            ->where('type', ContactType::Phone)
            ->whereRaw("regexp_replace(value, '[^0-9]', '', 'g') IN (".$this->placeholders($keys).')', $keys)
            ->distinct()
            ->pluck('contactable_id')
            ->all());
    }

    /** @return list<string> */
    private function keysOf(Customer $customer): array
    {
        return match ($this->context->matchOn) {
            'phone' => array_values($customer->contacts
                ->filter(fn (Contact $contact): bool => $contact->type === ContactType::Phone)
                ->map(fn (Contact $contact): string => Str::numbers($contact->value))
                ->all()),
            default => [Str::lower((string) $customer->getAttribute((string) $this->context->matchOn))],
        };
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return array<string, string>
     */
    private function ownersOfReferences(array $rows): array
    {
        $references = array_values(array_filter(array_map(fn (ImportRow $row): string => Str::lower((string) $row->get('reference')), $rows)));

        return $references === [] ? [] : Customer::query()
            ->where('organization_id', currentOrganizationId())
            ->whereRaw('lower(reference) IN ('.$this->placeholders($references).')', $references)
            ->get(['id', 'reference'])
            ->mapWithKeys(fn (Customer $customer): array => [Str::lower((string) $customer->reference) => $customer->id])
            ->all();
    }

    /** @param list<string> $values */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /** The organization, or a row to come, may already use some of the next numbers. */
    private function nextReference(): string
    {
        do {
            $reference = BusinessNumberService::next('customer');
        } while ($this->context->fileHolds('reference', $reference) || Customer::query()
            ->where('organization_id', currentOrganizationId())
            ->whereRaw('lower(reference) = ?', [Str::lower($reference)])
            ->exists());

        return $reference;
    }

    /** @return Closure(string, mixed, Closure(string): mixed): void */
    private function freeReference(?Customer $existing): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($existing): void {
            $owner = $this->referenceOwners[Str::lower((string) $value)] ?? null;

            if ($owner !== null && $owner !== $existing?->id) {
                $fail(__('customer::exceptions.reference_taken'));
            }
        };
    }

    /** @return Closure(string, mixed, Closure(string): mixed): void */
    private function knownPriceLevel(ImportRow $row): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($row): void {
            match (count($this->matchingPriceLevels($row))) {
                0       => $fail(__('customer::validation.price_level_unknown', ['name' => (string) $value])),
                1       => null,
                default => $fail(__('customer::validation.price_level_ambiguous', ['name' => (string) $value])),
            };
        };
    }

    /** @return list<PriceLevel> */
    private function matchingPriceLevels(ImportRow $row): array
    {
        $currency = $row->get('price_level_currency');
        $levels = $this->priceLevels[Str::normalize((string) $row->get('price_level'))] ?? [];

        return $currency === null
            ? $levels
            : array_values(array_filter($levels, fn (PriceLevel $level): bool => $level->currency_code === Str::toUpper((string) $currency)));
    }
}
