<?php

declare(strict_types=1);

namespace Lahatre\Customer\Services;

use Illuminate\Support\Str;
use Lahatre\Customer\Models\Customer;
use Lahatre\ImportExport\Data\ImportRow;
use Lahatre\Master\Data\AddressCreateData;
use Lahatre\Master\Data\AddressUpdateData;
use Lahatre\Master\Data\ContactCreateData;
use Lahatre\Master\Data\ContactUpdateData;
use Lahatre\Master\Enums\ContactType;
use Lahatre\Master\Models\Contact;

/**
 * The main phone, email and address of the customer a row is about. A row replaces the main one and never
 * touches the others. The customer comes with its `contacts` and `addresses` loaded, the main ones first.
 */
final readonly class CustomerContactImporter
{
    public const array RULES = [
        'phone'        => ['string', 'max:2048'],
        'email'        => ['string', 'email', 'max:2048'],
        'address_line' => ['string', 'max:500'],
        'city'         => ['string', 'max:100'],
        'country'      => ['string', 'max:100'],
    ];

    /** Address columns by import field. */
    private const array ADDRESS = ['address_line' => 'line', 'city' => 'city', 'country' => 'country'];

    /** @return array<string, list<string>> A first address must be whole. */
    public function addressRules(ImportRow $row, ?Customer $existing): array
    {
        $isFirst = $existing === null || $existing->addresses->isEmpty();

        $missing = $isFirst && $this->givesAddress($row) ? array_filter(array_keys(self::ADDRESS), fn (string $field): bool => $row->get($field) === null) : [];

        return array_fill_keys($missing, ['required']);
    }

    /** @return array<string, string|null> By field the row would write, the value it replaces. */
    public function changes(Customer $customer, ImportRow $row): array
    {
        $replaced = [];

        foreach (array_keys($this->newContacts($customer, $row)) as $type) {
            $replaced[$type] = $this->mainContact($customer, ContactType::from($type))?->value;
        }

        foreach (array_intersect(self::ADDRESS, array_keys($this->newAddress($customer, $row))) as $field => $column) {
            $replaced[$field] = $customer->addresses->first()?->getAttribute($column);
        }

        return $replaced;
    }

    public function write(Customer $customer, ImportRow $row): void
    {
        $this->writeContacts($customer, $this->newContacts($customer, $row));
        $this->writeAddress($customer, $this->newAddress($customer, $row));
    }

    /** @param array<string, string> $values By contact type. */
    private function writeContacts(Customer $customer, array $values): void
    {
        $added = [];
        $hasPrimary = $customer->contacts->contains(fn (Contact $contact): bool => $contact->is_primary);

        foreach ($values as $type => $value) {
            $main = $this->mainContact($customer, ContactType::from($type));

            if ($main !== null) {
                $customer->updateContact($main, ContactUpdateData::fromArray(['value' => $value], ['type', 'is_primary']));

                continue;
            }

            $added[] = ContactCreateData::fromArray(['type' => $type, 'value' => $value, 'is_primary' => !$hasPrimary]);
            $hasPrimary = true;
        }

        if ($added !== []) {
            $customer->addContacts($added);
        }
    }

    /** @param array<string, string> $address */
    private function writeAddress(Customer $customer, array $address): void
    {
        $main = $customer->addresses->first();

        if ($address !== [] && $main !== null) {
            $customer->updateAddress($main, AddressUpdateData::fromArray($address, array_values(array_diff([...self::ADDRESS, 'is_primary'], array_keys($address)))));
        } elseif ($address !== []) {
            $customer->addAddresses([AddressCreateData::fromArray([...$address, 'is_primary' => true])]);
        }
    }

    /** @return array<string, string> The values to write by contact type; those the customer already has are left out. */
    private function newContacts(Customer $customer, ImportRow $row): array
    {
        $values = [];

        foreach ([ContactType::Phone, ContactType::Email] as $type) {
            $value = $row->toWrite()[$type->value] ?? null;

            if ($value !== null && !$this->isKnown($customer, $type, (string) $value)) {
                $values[$type->value] = (string) $value;
            }
        }

        return $values;
    }

    private function isKnown(Customer $customer, ContactType $type, string $value): bool
    {
        $comparable = $type === ContactType::Phone ? Str::numbers(...) : Str::lower(...);

        return $customer->contacts->contains(
            fn (Contact $contact): bool => $contact->type === $type && $comparable($contact->value) === $comparable($value),
        );
    }

    private function mainContact(Customer $customer, ContactType $type): ?Contact
    {
        return $customer->contacts->first(fn (Contact $contact): bool => $contact->type === $type);
    }

    /** @return array<string, string> The address columns that change. */
    private function newAddress(Customer $customer, ImportRow $row): array
    {
        if (!$this->givesAddress($row)) {
            return [];
        }

        $main = $customer->addresses->first();
        // a first address needs everything known; a known one only takes what the row writes
        $values = $main === null ? $row->values : $row->toWrite();
        $address = [];

        foreach (self::ADDRESS as $field => $column) {
            $value = $values[$field] ?? null;

            if ($value !== null && $value !== $main?->getAttribute($column)) {
                $address[$column] = (string) $value;
            }
        }

        return $address;
    }

    /** A city or a country chosen for the whole file only completes the addresses the file holds. */
    private function givesAddress(ImportRow $row): bool
    {
        return array_any(array_keys(self::ADDRESS), $row->hasOwn(...));
    }
}
