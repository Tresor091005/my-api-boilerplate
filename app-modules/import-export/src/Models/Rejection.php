<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Database\Factories\RejectionFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * A row of the file that was not imported.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $import_id
 * @property int $row_number
 * @property list<array{field: string|null, message: string}> $errors
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @method static RejectionFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Rejection extends Model
{
    use SharedTraits;

    protected $table = 'import_export_rejections';

    protected $fillable = [
        'organization_id',
        'import_id',
        'row_number',
        'errors',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'import_id'       => 'string',
        'row_number'      => 'integer',
        'errors'          => 'array',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];
}
