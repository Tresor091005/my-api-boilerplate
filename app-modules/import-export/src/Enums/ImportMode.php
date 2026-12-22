<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum ImportMode: string
{
    case Create = 'create';
    case Update = 'update';
    case CreateOrUpdate = 'create_or_update';

    public function creates(): bool
    {
        return $this !== self::Update;
    }

    public function updates(): bool
    {
        return $this !== self::Create;
    }
}
