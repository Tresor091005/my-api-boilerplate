<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Lahatre\ImportExport\Database\Factories\ImportFactory;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Enums\ImportStatus;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $dataset
 * @property ImportStatus $status
 * @property string $original_name
 * @property FileFormat $format
 * @property int $size
 * @property string|null $file_path
 * @property array{sheet: string|null, header_row: int, delimiter: string|null, days_from_1904: bool} $layout
 * @property list<string> $sheets
 * @property list<array{position: int, name: string}> $columns
 * @property list<array{row: int, cells: list<string|null>}>|null $preview
 * @property array<string, array{columns?: list<int>, value?: string, words?: array{yes: list<string>, no: list<string>}}>|null $mapping
 * @property string|null $match_on
 * @property ImportMode|null $mode
 * @property DateOrder|null $date_order
 * @property int $run
 * @property CarbonImmutable|null $run_at
 * @property string|null $run_by
 * @property int $position
 * @property int|null $total_rows
 * @property int $created_count
 * @property int $updated_count
 * @property int $unchanged_count
 * @property int $skipped_count
 * @property int $rejected_count
 * @property list<array{row_number: int, outcome: string, record: array{id: string, name: string}|null, changes: list<array{field: string, from: string|bool|null, to: string|bool|null}>}>|null $result_preview
 * @property string|null $rejections_path
 * @property RunFailure|null $failure
 * @property string|null $created_by
 * @property CarbonImmutable|null $confirmed_at
 * @property string|null $confirmed_by
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancelled_by
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 *
 * @method static ImportFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Import extends Model
{
    use SharedTraits;

    protected $table = 'import_export_imports';

    protected $attributes = [
        'status'          => 'draft',
        'run'             => 0,
        'position'        => 0,
        'created_count'   => 0,
        'updated_count'   => 0,
        'unchanged_count' => 0,
        'skipped_count'   => 0,
        'rejected_count'  => 0,
    ];

    protected $fillable = [
        'organization_id',
        'dataset',
        'original_name',
        'format',
        'size',
        'file_path',
        'layout',
        'sheets',
        'columns',
        'preview',
        'created_by',
    ];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'dataset'         => 'string',
        'status'          => ImportStatus::class,
        'original_name'   => 'string',
        'format'          => FileFormat::class,
        'size'            => 'integer',
        'file_path'       => 'string',
        'layout'          => 'array',
        'sheets'          => 'array',
        'columns'         => 'array',
        'preview'         => 'array',
        'mapping'         => 'array',
        'match_on'        => 'string',
        'mode'            => ImportMode::class,
        'date_order'      => DateOrder::class,
        'run'             => 'integer',
        'run_at'          => 'immutable_datetime',
        'run_by'          => 'string',
        'position'        => 'integer',
        'total_rows'      => 'integer',
        'created_count'   => 'integer',
        'updated_count'   => 'integer',
        'unchanged_count' => 'integer',
        'skipped_count'   => 'integer',
        'rejected_count'  => 'integer',
        'result_preview'  => 'array',
        'rejections_path' => 'string',
        'failure'         => RunFailure::class,
        'created_by'      => 'string',
        'confirmed_at'    => 'immutable_datetime',
        'confirmed_by'    => 'string',
        'cancelled_at'    => 'immutable_datetime',
        'cancelled_by'    => 'string',
        'completed_at'    => 'immutable_datetime',
        'purged_at'       => 'immutable_datetime',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
    ];

    /** @return HasMany<Rejection, $this> */
    public function rejections(): HasMany
    {
        return $this->hasMany(Rejection::class, 'import_id');
    }

    /** Whether the check found something to write. */
    public function hasRowsToWrite(): bool
    {
        return $this->created_count + $this->updated_count > 0;
    }

    public function settledRows(): int
    {
        return $this->created_count + $this->updated_count + $this->unchanged_count + $this->skipped_count + $this->rejected_count;
    }

    /** A new run starts from the first row, with nothing counted. */
    public function startOver(): void
    {
        $this->position = 0;
        $this->total_rows = null;
        $this->created_count = 0;
        $this->updated_count = 0;
        $this->unchanged_count = 0;
        $this->skipped_count = 0;
        $this->rejected_count = 0;
        $this->result_preview = null;
        $this->rejections_path = null;
        $this->failure = null;
    }
}
