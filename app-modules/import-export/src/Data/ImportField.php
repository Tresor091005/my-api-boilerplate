<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Data;

use Lahatre\ImportExport\Enums\FieldType;

final readonly class ImportField
{
    /**
     * @param  bool  $isUnique  Two records never share its value.
     * @param  list<string>  $needs  Fields without which a creation cannot use this one.
     * @param  list<string|list<string>>  $aliases  Other headers that mean this field; a list is several columns to join.
     * @param  list<string>  $yes  Words of a Boolean field that mean yes, besides the usual ones.
     * @param  list<string>  $no
     */
    public function __construct(
        public string $name,
        public string $label,
        public FieldType $type = FieldType::Text,
        public bool $requiredToCreate = false,
        public bool $isUnique = false,
        public array $needs = [],
        public array $aliases = [],
        public array $yes = [],
        public array $no = [],
    ) {}
}
