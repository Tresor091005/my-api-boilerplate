<?php

declare(strict_types=1);

namespace Lahatre\Customer\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lahatre\Customer\Enums\CustomerType;
use Lahatre\Customer\Models\Customer;
use Lahatre\ImportExport\Contracts\ExporterInterface;
use Lahatre\ImportExport\Data\ExportColumn;
use Lahatre\ImportExport\Data\ExportDefinition;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\Master\Enums\ContactType;
use Lahatre\Master\Models\Contact;

/** The columns are the fields of CustomerImporter, so the file can be corrected and imported back. */
final readonly class CustomerExporter implements ExporterInterface
{
    public function definition(): ExportDefinition
    {
        return new ExportDefinition(
            label: __('customer::messages.dataset'),
            model: Customer::class,
            columns: [
                new ExportColumn('reference', __('customer::validation.attributes.reference')),
                new ExportColumn('name', __('customer::validation.attributes.name')),
                new ExportColumn('is_company', __('customer::validation.attributes.is_company'), FieldType::Boolean),
                new ExportColumn('identification_number', __('customer::validation.attributes.identification_number')),
                new ExportColumn('phone', __('customer::validation.attributes.phone')),
                new ExportColumn('email', __('customer::validation.attributes.email')),
                new ExportColumn('address_line', __('customer::validation.attributes.address_line')),
                new ExportColumn('city', __('customer::validation.attributes.city')),
                new ExportColumn('country', __('customer::validation.attributes.country')),
                new ExportColumn('is_active', __('customer::validation.attributes.is_active'), FieldType::Boolean),
                new ExportColumn('price_level', __('customer::validation.attributes.price_level')),
                new ExportColumn('price_level_currency', __('customer::validation.attributes.price_level_currency')),
                new ExportColumn('payment_due_date', __('customer::validation.attributes.payment_due_date'), FieldType::Date),
            ],
        );
    }

    public function filterRules(): array
    {
        return [
            'type'      => ['string', 'in:individual,company'],
            'is_active' => ['boolean'],
        ];
    }

    public function query(array $filters): Builder
    {
        return Customer::query()
            ->where('organization_id', currentOrganizationId())
            ->where('is_walk_in', false)
            ->when(isset($filters['type']), fn (Builder $query): Builder => $query->where('type', $filters['type']))
            ->when(isset($filters['is_active']), fn (Builder $query): Builder => $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN)))
            ->with(['priceLevel', 'contacts', 'addresses']);
    }

    public function row(Model $record): array
    {
        /** @var Customer $record */
        $address = $record->addresses->first();

        return [
            'reference'             => $record->reference,
            'name'                  => $record->name,
            'is_company'            => $record->type === CustomerType::Company,
            'identification_number' => $record->identification_number,
            'phone'                 => $this->mainContact($record, ContactType::Phone),
            'email'                 => $this->mainContact($record, ContactType::Email),
            'address_line'          => $address?->line,
            'city'                  => $address?->city,
            'country'               => $address?->country,
            'is_active'             => $record->is_active,
            'price_level'           => $record->priceLevel?->name,
            'price_level_currency'  => $record->priceLevel?->currency_code,
            'payment_due_date'      => $record->payment_due_date,
        ];
    }

    private function mainContact(Customer $customer, ContactType $type): ?string
    {
        return $customer->contacts->first(fn (Contact $contact): bool => $contact->type === $type)?->value;
    }
}
