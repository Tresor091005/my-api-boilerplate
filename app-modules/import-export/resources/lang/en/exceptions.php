<?php

declare(strict_types=1);

return [
    'dataset_already_registered' => 'This dataset is already registered.',
    'dataset_not_exportable'     => 'This data cannot be exported.',
    'dataset_not_importable'     => 'This data cannot be imported.',
    'export_file_unavailable'    => 'This export has no file to download: it is not finished, it failed, or its file has expired.',
    'file_not_stored'            => 'The file could not be saved. Try again.',
    'file_refused'               => [
        'access_revoked'   => 'You no longer have access to this data.',
        'no_rows'          => 'No row was found under the column headers.',
        'too_many_columns' => 'The file has more than :columns columns.',
        'too_many_rows'    => 'The file is too large: :rows rows at most.',
        'unexpected'       => 'The file could not be read. Try again.',
        'unreadable_file'  => 'The file cannot be read. Send a CSV file or an Excel workbook (.xlsx) without a password.',
    ],
    'import_gesture_not_allowed' => 'The import does not allow this in its current status.',
    'rejection_file_unavailable' => 'This import has no file of rejected rows.',
];
