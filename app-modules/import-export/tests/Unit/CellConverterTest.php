<?php

declare(strict_types=1);

use Lahatre\ImportExport\Data\ImportField;
use Lahatre\ImportExport\Enums\DateOrder;
use Lahatre\ImportExport\Enums\FieldType;
use Lahatre\ImportExport\Enums\FileFormat;
use Lahatre\ImportExport\Support\CellConverter;

function convertCell(string $text, FieldType $type, FileFormat $format = FileFormat::Csv, DateOrder $order = DateOrder::DayFirst): string|bool|null
{
    $refusal = null;
    $value = new CellConverter($format, $order)->convert(
        new ImportField('field', 'Field', $type, yes: ['société'], no: ['particulier']),
        [$text],
        ['yes' => ['s.a.r.l.', 'non'], 'no' => ['+']],
        function (string $message) use (&$refusal): void {
            $refusal = $message;
        },
    );

    return $refusal === null ? $value : 'refused';
}

it('cleans a cell without losing its text', function (?string $cell, ?string $expected): void {
    expect(CellConverter::clean($cell))->toBe($expected);
})->with([
    'nothing'                    => [null, null],
    'only spaces'                => [" \u{00A0} ", null],
    'spaces and line breaks'     => ["  Boutique \n\u{00A0} Soleil ", 'Boutique Soleil'],
    'leading zeros'              => ['00123', '00123'],
    'quote protecting a formula' => ["'+229 97 00 00 01", '+229 97 00 00 01'],
    'apostrophe of a name'       => ["'t Hoekje", "'t Hoekje"],
    'invisible characters'       => ["C1\u{200E}", 'C1'],
    'nothing visible'            => ["\u{00AD}", null],
]);

it('reads dates as the user wrote them', function (string $text, string $expected, FileFormat $format = FileFormat::Csv, DateOrder $order = DateOrder::DayFirst): void {
    expect(convertCell($text, FieldType::Date, $format, $order))->toBe($expected);
})->with([
    'ISO'                          => ['2026-04-03', '2026-04-03'],
    'ISO with a time'              => ['2026-04-03 10:30:00', '2026-04-03'],
    'day first'                    => ['03/04/2026', '2026-04-03'],
    'month first'                  => ['03/04/2026', '2026-03-04', FileFormat::Csv, DateOrder::MonthFirst],
    'dots'                         => ['3.4.2026', '2026-04-03'],
    'Excel day number'             => ['46024', '2026-01-02', FileFormat::Xlsx],
    'Excel day number with a time' => ['46024.60416666667', '2026-01-02', FileFormat::Xlsx],
    'a number in a CSV file'       => ['46024', 'refused'],
    'a day that does not exist'    => ['31/02/2026', 'refused'],
    'a word'                       => ['demain', 'refused'],
]);

it('reads yes and no in the words of the user, then of the field, then of anyone', function (string $text, string|bool $expected): void {
    expect(convertCell($text, FieldType::Boolean))->toBe($expected);
})->with([
    'usual yes'                => ['Oui', true],
    'usual no'                 => ['0', false],
    'a cross'                  => ['X', true],
    'word of the field'        => ['SOCIETE', true],
    'other word of the field'  => ['Particulier', false],
    'word of the user'         => ['S.A.R.L.', true],
    'sign of the user'         => ['+', false],
    'the user decides over us' => ['Non', true],
    'unknown word'             => ['peut-être', 'refused'],
    'unknown sign'             => ['-', 'refused'],
]);

it('takes any text holding a phone number', function (string $text, string $expected): void {
    expect(convertCell($text, FieldType::Phone))->toBe($expected);
})->with([
    ['+229 97 00 00 01', '+229 97 00 00 01'],
    ['97000001 / 95000002', '97000001 / 95000002'],
    ['néant', 'refused'],
    ['000000', 'refused'],
    ['2.2997E+11', 'refused'],
]);

it('refuses a long number whose digits the spreadsheet lost', function (string $text): void {
    expect(convertCell($text, FieldType::Text))->toBe('refused');
})->with(['3.2019E+12', '3,2019E+12', '1E+20']);

it('refuses what a failed formula shows', function (string $text, FieldType $type): void {
    expect(convertCell($text, $type, FileFormat::Xlsx))->toBe('refused');
})->with([
    ['#N/A', FieldType::Text],
    ['#DIV/0!', FieldType::Text],
    ['#NOM?', FieldType::Text],
    ['#REF!', FieldType::Date],
]);

it('takes a text that only starts like a failed formula', function (): void {
    expect(convertCell('#12 Rue du Lac !', FieldType::Text))->toBe('#12 Rue du Lac !');
});

it('counts days from 1904 when the workbook does', function (): void {
    $converter = new CellConverter(FileFormat::Xlsx, DateOrder::DayFirst, countsDaysFrom1904: true);

    expect($converter->date('44562'))->toBe('2026-01-02');
});

it('keeps the digits of a text that looks like a number', function (string $text): void {
    expect(convertCell($text, FieldType::Text, FileFormat::Xlsx))->toBe($text);
})->with(['0012345678901.0012345', '12345678901234567.89', '0001.123456789012', '1.23456789012345']);

it('drops the binary noise of numbers in an Excel file only', function (): void {
    expect(convertCell('19.989999999999998', FieldType::Text, FileFormat::Xlsx))->toBe('19.99')
        ->and(convertCell('99.99999999999999999', FieldType::Text, FileFormat::Xlsx))->toBe('100')
        ->and(convertCell('19.989999999999998', FieldType::Text))->toBe('19.989999999999998');
});
