<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Database\Factories\ExpectedWriteFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * What the check announced a row of the file would write: its import may write nothing else.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $import_id
 * @property int $row_number
 * @property list<string> $changes See RowResult::fingerprints().
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @method static ExpectedWriteFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ExpectedWrite extends Model
{
    use SharedTraits;

    protected $table = 'import_export_expected_writes';

    protected $fillable = [
        'organization_id',
        'import_id',
        'row_number',
        'changes',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'import_id'       => 'string',
        'row_number'      => 'integer',
        'changes'         => 'array',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];
}
