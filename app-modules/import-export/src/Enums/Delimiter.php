<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Enums;

enum Delimiter: string
{
    case Semicolon = 'semicolon';
    case Comma = 'comma';
    case Tab = 'tab';
    case Pipe = 'pipe';

    public function character(): string
    {
        return match ($this) {
            self::Semicolon => ';',
            self::Comma     => ',',
            self::Tab       => "\t",
            self::Pipe      => '|',
        };
    }
}
