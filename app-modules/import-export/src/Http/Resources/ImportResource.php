<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

class ImportResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('dataset')
            ->field('status')
            ->field('original_name')
            ->field('format')
            ->field('size')
            ->field('layout')
            ->field('sheets')
            ->field('columns')
            ->field('preview', default: false)
            ->field('mapping')
            ->field('match_on')
            ->field('mode')
            ->field('date_order')
            ->field('total_rows')
            ->field('settled_rows', columns: ['created_count', 'updated_count', 'unchanged_count', 'skipped_count', 'rejected_count'], computedBy: function (Model $import): int {
                /** @var Import $import */
                return $import->settledRows();
            })
            ->field('created_count')
            ->field('updated_count')
            ->field('unchanged_count')
            ->field('skipped_count')
            ->field('rejected_count')
            ->field('result_preview', default: false)
            ->field('has_rejection_file', columns: ['rejections_path'], computedBy: fn (Model $import): bool => $import->getAttribute('rejections_path') !== null)
            ->field('failure')
            ->field('created_by')
            ->field('confirmed_at')
            ->field('confirmed_by')
            ->field('cancelled_at')
            ->field('cancelled_by')
            ->field('completed_at')
            ->field('purged_at')
            ->field('created_at')
            ->field('updated_at');
    }
}
