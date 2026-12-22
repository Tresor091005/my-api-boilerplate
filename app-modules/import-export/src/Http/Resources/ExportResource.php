<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Lahatre\ResponseSelection\ApiResource;
use Lahatre\ResponseSelection\ResourceDefinition;

class ExportResource extends ApiResource
{
    protected static function define(ResourceDefinition $resource): void
    {
        $resource
            ->field('id')
            ->field('dataset')
            ->field('status')
            ->field('format')
            ->field('delimiter')
            ->field('columns')
            ->field('filters', columns: ['filters'], computedBy: fn (Model $export): object => (object) $export->getAttribute('filters'))
            ->field('row_count')
            ->field('size')
            ->field('has_file', columns: ['file_path'], computedBy: fn (Model $export): bool => $export->getAttribute('file_path') !== null)
            ->field('failure')
            ->field('created_by')
            ->field('completed_at')
            ->field('purged_at')
            ->field('created_at')
            ->field('updated_at');
    }
}
