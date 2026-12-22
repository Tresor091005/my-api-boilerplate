<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Database\Factories\ExportFactory;
use Lahatre\ImportExport\Enums\Delimiter;
use Lahatre\ImportExport\Enums\ExportStatus;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $dataset
 * @property ExportStatus $status
 * @property FileFormat $format
 * @property Delimiter|null $delimiter
 * @property list<string> $columns
 * @property array<string, mixed> $filters
 * @property int|null $row_count
 * @property int|null $size
 * @property string|null $file_path
 * @property RunFailure|null $failure
 * @property string|null $created_by
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @method static ExportFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Export extends Model
{
    use SharedTraits;

    protected $table = 'import_export_exports';

    protected $attributes = [
        'status' => 'pending',
    ];

    protected $fillable = [
        'organization_id',
        'dataset',
        'format',
        'delimiter',
        'columns',
        'filters',
        'created_by',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'dataset'         => 'string',
        'status'          => ExportStatus::class,
        'format'          => FileFormat::class,
        'delimiter'       => Delimiter::class,
        'columns'         => 'array',
        'filters'         => 'array',
        'row_count'       => 'integer',
        'size'            => 'integer',
        'file_path'       => 'string',
        'failure'         => RunFailure::class,
        'created_by'      => 'string',
        'completed_at'    => 'immutable_datetime',
        'purged_at'       => 'immutable_datetime',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];
}
