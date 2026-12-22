<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Support;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Enums\FileFormat;

/** Turns the raw text of a cell into the value of a field. */
final class CellConverter
{
    private const array YES = ['1', 'true', 'yes', 'y', 'x', 'oui', 'o', 'vrai'];

    private const array NO = ['0', 'false', 'no', 'n', 'non', 'faux'];

    /** Day 0 of Excel, which counts a 29 February 1900 that never existed. */
    private const string EXCEL_EPOCH = '1899-12-30';

    private const string EXCEL_1904_EPOCH = '1904-01-01';

    /** What a failed formula shows, in the language of the spreadsheet: #N/A, #REF!, #VALEUR!, #DIV/0! */
    private const string FORMULA_ERROR = '~^#(?:N/A|DIV/0!|\p{Lu}+[!?])$~u';

    /** Beyond, a number with decimals keeps its digits: they may be meant. */
    private const int DIGITS_WITHOUT_NOISE = 12;

    private const int LAST_EXCEL_DAY = 2_958_465;

    private const int SHORTEST_PHONE = 6;

    /** @var array<string, array<string, bool>> Texts already understood, by field. */
    private array $understood = [];

    public function __construct(
        private readonly FileFormat $format,
        private readonly DateOrder $dateOrder,
        private readonly bool $countsDaysFrom1904 = false,
    ) {}

    /** The text cleaned as the API cleans its own; null when nothing is left. */
    public static function clean(?string $cell): ?string
    {
        if ($cell === null) {
            return null;
        }

        $text = Str::sanitize($cell);

        if (preg_match('/^\'[=+\-@]/', $text) === 1) {
            $text = substr($text, 1);
        }

        return $text === '' ? null : $text;
    }

    /**
     * @param  non-empty-list<string>  $cells  Cleaned; those of several columns are joined by a space.
     * @param  array{yes?: list<string>, no?: list<string>}  $words  What the user said means yes or no, in lower case.
     * @param  Closure(string): void  $fail  Receives the reason when a text cannot be converted.
     */
    public function convert(ImportField $field, array $cells, array $words, Closure $fail): string|bool|null
    {
        foreach ($cells as $cell) {
            if (preg_match(self::FORMULA_ERROR, $cell) === 1) {
                return $this->refuse($fail, __('import-export::validation.cell.formula_error', ['error' => $cell]));
            }
        }

        return match ($field->type) {
            FieldType::Text    => $this->text($cells, $fail),
            FieldType::Phone   => $this->phone($cells, $fail),
            FieldType::Boolean => $this->understand($field, $words, $cells[0]) ?? $this->refuse($fail, __('import-export::validation.cell.boolean')),
            FieldType::Date    => $this->date($cells[0]) ?? $this->refuse($fail, __('import-export::validation.cell.date')),
        };
    }

    /**
     * Whether a text means yes or no: for the user first, then for the field, then for anyone. Null when nobody knows.
     *
     * @param  array{yes?: list<string>, no?: list<string>}  $words  In lower case.
     */
    public function understand(ImportField $field, array $words, string $text): ?bool
    {
        if (isset($this->understood[$field->name][$text])) {
            return $this->understood[$field->name][$text];
        }

        $exact = Str::lower($text);
        $word = self::word($text);
        $answer = match (true) {
            in_array($exact, $words['yes'] ?? [], true)                                    => true,
            in_array($exact, $words['no'] ?? [], true)                                     => false,
            $word !== '' && in_array($word, array_map(self::word(...), $field->yes), true) => true,
            $word !== '' && in_array($word, array_map(self::word(...), $field->no), true)  => false,
            in_array($exact, self::YES, true)                                              => true,
            in_array($exact, self::NO, true)                                               => false,
            default                                                                        => null,
        };

        if ($answer !== null) {
            $this->understood[$field->name][$text] = $answer;
        }

        return $answer;
    }

    /** The date a cell holds as `Y-m-d`, or null when it is not one. */
    public function date(string $text): ?string
    {
        if ($this->format === FileFormat::Xlsx && preg_match('/^\d{1,7}(\.\d+)?$/', $text) === 1) {
            $day = (int) $text;

            return $day >= 1 && $day <= self::LAST_EXCEL_DAY
                ? CarbonImmutable::parse($this->countsDaysFrom1904 ? self::EXCEL_1904_EPOCH : self::EXCEL_EPOCH)->addDays($day)->toDateString()
                : null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]\d{2}:\d{2}(?::\d{2})?)?$/', $text, $parts) === 1) {
            [, $year, $month, $day] = $parts;
        } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $text, $parts) === 1) {
            [, $day, $month, $year] = $this->dateOrder === DateOrder::DayFirst ? $parts : [$parts[0], $parts[2], $parts[1], $parts[3]];
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year)
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    /** @param non-empty-list<string> $cells */
    private function text(array $cells, Closure $fail): ?string
    {
        foreach ($cells as $cell) {
            // what a spreadsheet leaves of a long number shown as 3.2019E+12: its digits are lost
            if (preg_match('/^-?\d+([.,]\d+)?E\+\d+$/i', $cell) === 1) {
                return $this->refuse($fail, __('import-export::validation.cell.scientific_number'));
            }
        }

        return implode(' ', $this->format === FileFormat::Xlsx ? array_map($this->withoutBinaryNoise(...), $cells) : $cells);
    }

    /** @param non-empty-list<string> $cells */
    private function phone(array $cells, Closure $fail): ?string
    {
        $text = $this->text($cells, $fail);

        return $text !== null && strlen(ltrim(Str::numbers($text), '0')) < self::SHORTEST_PHONE
            ? $this->refuse($fail, __('import-export::validation.cell.phone'))
            : $text;
    }

    /** Excel stores 19.99 as 19.989999999999998: only a number that becomes much shorter was such noise. */
    private function withoutBinaryNoise(string $text): string
    {
        if (preg_match('/^-?(?:0|[1-9]\d*)\.\d+$/', $text) !== 1 || $this->countDigits($text) <= 15) {
            return $text;
        }

        $rounded = sprintf('%.15G', (float) $text);

        return !str_contains($rounded, 'E') && $this->countDigits($rounded) <= self::DIGITS_WITHOUT_NOISE ? $rounded : $text;
    }

    private function countDigits(string $number): int
    {
        return strlen(ltrim(str_replace(['-', '.'], '', $number), '0'));
    }

    /** Letters and digits only, without case or accents: how headers and words are compared. */
    public static function word(string $text): string
    {
        return Str::slug($text, '');
    }

    private function refuse(Closure $fail, string $reason): null
    {
        $fail($reason);

        return null;
    }
}
