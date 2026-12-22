<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Illuminate\Database\Eloquent\Model;

final readonly class ExportDefinition
{
    /** @var array<string, ExportColumn> */
    public array $columns;

    /**
     * @param  class-string<Model>  $model  Its policy decides who may export.
     * @param  list<ExportColumn>  $columns
     */
    public function __construct(
        public string $label,
        public string $model,
        array $columns,
    ) {
        $this->columns = array_column($columns, null, 'name');
    }
}
