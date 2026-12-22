<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Illuminate\Database\Eloquent\Model;

final readonly class ImportDefinition
{
    /** @var array<string, ImportField> */
    public array $fields;

    /**
     * @param  class-string<Model>  $model  Its policy decides who may import.
     * @param  list<string>  $matchOn  Text or Phone fields that can tell which record a row is about, the surest first.
     * @param  list<ImportField>  $fields
     * @param  string  $nameAttribute  Attribute of the model that tells a member which record it is.
     */
    public function __construct(
        public string $label,
        public string $model,
        public array $matchOn,
        array $fields,
        public string $nameAttribute = 'name',
    ) {
        $this->fields = array_column($fields, null, 'name');
    }

    /** @return array<string, string> */
    public function labels(): array
    {
        return array_map(fn (ImportField $field): string => $field->label, $this->fields);
    }
}
