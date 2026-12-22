<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Lahatre\ImportExport\Data\ImportDefinition;
use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Enums\ImportMode;
use Lahatre\ImportExport\Models\Import;
use Lahatre\ImportExport\Registries\DatasetRegistry;

/**
 * `mapping` gives each field `columns` of the file, a `value` for the rows where they are empty, or both.
 * `match_on` is the field records are recognized by; null creates one per row, even on a second import of the file.
 */
final class ImportCheckRequest extends FormRequest
{
    private const int JOINED_COLUMNS = 5;

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $definition = $this->definition();
        $rules = [
            'mapping'    => ['required', 'array:'.implode(',', array_keys($definition->fields))],
            'match_on'   => ['present', 'nullable', 'string', Rule::in($definition->matchOn)],
            'mode'       => ['required', Rule::enum(ImportMode::class)],
            'date_order' => [Rule::enum(DateOrder::class)],
        ];

        foreach (array_intersect_key($definition->fields, $this->array('mapping')) as $name => $field) {
            $rules = [...$rules, ...$this->sourceRules("mapping.{$name}", $field, tellsRowsApart: $field->isUnique || $name === $this->input('match_on'))];
        }

        return $rules;
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $fields = $this->definition()->fields;
            $mapping = $this->array('mapping');
            $matchOn = $this->input('match_on');
            $mode = ImportMode::from($this->string('mode')->value());

            if ($matchOn !== null && !isset($mapping[$matchOn]['columns'])) {
                $validator->errors()->add("mapping.{$matchOn}", __('import-export::validation.mapping.match_column_required', ['field' => $fields[$matchOn]->label]));
            }

            if ($matchOn === null && $mode->updates()) {
                $validator->errors()->add('match_on', __('import-export::validation.mapping.match_required'));
            }

            foreach ($mode->creates() ? $fields : [] as $name => $field) {
                if ($field->requiredToCreate && !isset($mapping[$name])) {
                    $validator->errors()->add("mapping.{$name}", __('import-export::validation.mapping.required_to_create', ['field' => $field->label]));
                }

                foreach (isset($mapping[$name]) ? array_diff($field->needs, array_keys($mapping)) : [] as $needed) {
                    $validator->errors()->add("mapping.{$needed}", __('import-export::validation.mapping.needed_by', ['field' => $fields[$needed]->label, 'other' => $field->label]));
                }
            }
        }];
    }

    /** @return array<string, list<mixed>> */
    private function sourceRules(string $path, ImportField $field, bool $tellsRowsApart): array
    {
        $isBoolean = $field->type === FieldType::Boolean;

        return [
            $path               => ['required', $isBoolean ? 'array:columns,value,words' : 'array:columns,value'],
            "{$path}.columns"   => ["required_without:{$path}.value", 'list', 'min:1', 'max:'.($field->type->joinsColumns() ? self::JOINED_COLUMNS : 1)],
            "{$path}.columns.*" => ['integer', 'distinct', Rule::in(array_column($this->import()->columns, 'position'))],
            "{$path}.value"     => $tellsRowsApart ? ['prohibited'] : ['string', 'max:500'],
            ...$isBoolean ? [
                "{$path}.words"       => ['array:yes,no'],
                "{$path}.words.yes"   => ['list', 'max:100'],
                "{$path}.words.no"    => ['list', 'max:100'],
                "{$path}.words.yes.*" => ['string', 'max:200', Rule::notIn(array_filter($this->array("{$path}.words.no"), is_string(...)))],
                "{$path}.words.no.*"  => ['string', 'max:200'],
            ] : [],
        ];
    }

    private function import(): Import
    {
        /** @var Import */
        return $this->route('import');
    }

    private function definition(): ImportDefinition
    {
        return app(DatasetRegistry::class)->importer($this->import()->dataset)->definition();
    }
}
