<?php

declare(strict_types=1);

return [
    'cell' => [
        'boolean'           => 'This is neither yes nor no. Write yes or no, or say which one it means.',
        'date'              => 'This is not a date. Write it as YYYY-MM-DD.',
        'formula_error'     => 'The cell shows :error: its formula fails. Correct it, or type the value.',
        'phone'             => 'This is not a phone number.',
        'scientific_number' => 'The spreadsheet shortened this number and lost its digits. Format the column as text and type it again.',
    ],
    'mapping' => [
        'match_column_required' => 'Choose the column holding ":field": it tells which record each row is about.',
        'match_required'        => 'Choose what records are recognized by: it is required to update them.',
        'needed_by'             => 'Choose a column or a value for ":field": ":other" cannot be recorded without it.',
        'required_to_create'    => 'Choose a column or a value for ":field": it is required to create records.',
    ],
    'row' => [
        'changed_since_check' => 'This row was not imported: someone, or another row of the file, changed this data after the check. Import it again to see what it would do now.',
        'key_ambiguous'       => 'Several records have this ":field", so nothing tells which one to update.',
        'key_missing'         => '":field" is empty, so nothing tells which record this row is about.',
        'key_repeated'        => 'Several rows of the file have the same ":field".',
        'key_unknown'         => 'No record has this ":field".',
        'refused_by_database' => 'This row conflicts with existing data. Check it and import it again.',
        'several_phones'      => 'This cell holds several phone numbers. Keep the one to recognize the record by.',
    ],
];
