<?php

declare(strict_types=1);

return [
    'attributes' => [
        'address_line'          => 'Address',
        'city'                  => 'City',
        'country'               => 'Country',
        'email'                 => 'Email',
        'identification_number' => 'Identification number',
        'is_active'             => 'Active',
        'is_company'            => 'Is a company',
        'name'                  => 'Name',
        'payment_due_date'      => 'Payment due date',
        'phone'                 => 'Phone',
        'price_level'           => 'Price level',
        'price_level_currency'  => 'Price level currency',
        'reference'             => 'Reference',
        'type'                  => 'Type',
    ],
    'company_identification_required' => 'The identification number is required for company customers.',
    'price_level_ambiguous'           => 'Several price levels are named ":name". Give their currency too.',
    'price_level_missing'             => 'Give the name of the price level too: a currency alone does not tell which one.',
    'price_level_unknown'             => 'No price level is named ":name", or not in the currency given. Create it first.',
    'walk_in_not_importable'          => 'This customer is the one counter sales use: an import cannot change it.',
];
