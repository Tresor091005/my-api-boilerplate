<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Lahatre\ImportExport\Data\LayoutData;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Services\FileInspector;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\ImportExport\Support\SourceFile;
use Lahatre\ImportExport\Tests\Concerns\BuildsSpreadsheets;
use Lahatre\ImportExport\ViewData\Inspection;

uses(BuildsSpreadsheets::class);

beforeEach(function (): void {
    $this->setUpWorkPath();
    $this->inspect = function (UploadedFile $file, array $layout = []): Inspection {
        File::ensureDirectoryExists($this->workPath);
        File::copy($file->getRealPath(), "{$this->workPath}/source");

        return app(FileInspector::class)->inspect(SourceFile::open($this->workPath, 'source'), LayoutData::fromArray($layout));
    };
    $this->refusal = function (UploadedFile $file): ?RunFailure {
        try {
            ($this->inspect)($file);
        } catch (RunStopped $stopped) {
            return $stopped->failure;
        }

        return null;
    };
});

it('finds the table of a workbook under a title and keeps the columns without a header', function (): void {
    $inspection = ($this->inspect)($this->workbook(['Clients 2026' => [
        1 => ['Liste des clients'],
        3 => ['Code', 'Nom', null, 'Actif'],
        5 => ['C1', 'Akpro', 'hors entête', true, 'au-delà'],
        8 => ['C2', 'Bio'],
    ], "L'autre" => [1 => ['x', 'y'], 2 => ['1', '2']]]));

    expect($inspection->layout->toArray())->toBe(['sheet' => 'Clients 2026', 'header_row' => 3, 'delimiter' => null, 'days_from_1904' => false])
        ->and($inspection->sheets)->toBe(['Clients 2026', "L'autre"])
        ->and(array_column($inspection->columns, 'name'))->toBe(['Code', 'Nom', 'Column 3', 'Actif', 'Column 5'])
        ->and($inspection->preview)->toBe([
            ['row' => 5, 'cells' => ['C1', 'Akpro', 'hors entête', '1', 'au-delà']],
            ['row' => 8, 'cells' => ['C2', 'Bio', null, null, null]],
        ]);
});

it('reads the sheet and header row the user chose', function (): void {
    $file = $this->workbook(['A' => [1 => ['a', 'b'], 2 => ['1', '2']], "L'autre" => [1 => ['x', 'y'], 2 => ['1', '2'], 3 => ['3', '4']]]);
    $inspection = ($this->inspect)($file, ['sheet' => "L'autre", 'header_row' => 2]);

    expect(array_column($inspection->columns, 'name'))->toBe(['1', '2'])
        ->and($inspection->preview)->toBe([['row' => 3, 'cells' => ['3', '4']]]);
});

it('finds the delimiter of a CSV file whose texts hold another one', function (string $delimiter, string $expected): void {
    $inspection = ($this->inspect)($this->csv(implode("\r\n", array_map(
        fn (array $cells): string => implode($delimiter, $cells),
        [['Code', 'Nom', 'Ville'], ['C1', '"Akpro, Jean, fils"', 'Cotonou'], ['C2', "\"Bio\nAlice\"", 'Parakou, Nord']],
    ))));

    expect($inspection->layout->delimiter?->value)->toBe($expected)
        ->and(array_column($inspection->columns, 'name'))->toBe(['Code', 'Nom', 'Ville'])
        ->and($inspection->preview[1]['cells'])->toBe(['C2', 'Bio Alice', 'Parakou, Nord']);
})->with([[';', 'semicolon'], ["\t", 'tab'], ['|', 'pipe']]);

it('reads the accents of files that are not UTF-8', function (string $content): void {
    $inspection = ($this->inspect)($this->csv($content));

    expect(array_column($inspection->columns, 'name'))->toBe(['Référence', 'Société'])
        ->and($inspection->preview[0]['cells'])->toBe(['É1', 'Crème & Cie']);
})->with([
    'UTF-8 with a mark' => "\u{FEFF}Référence;Société\nÉ1;Crème & Cie\n",
    'Windows-1252'      => fn (): string => mb_convert_encoding("Référence;Société\nÉ1;Crème & Cie\n", 'Windows-1252', 'UTF-8'),
    'UTF-16'            => fn (): string => "\xFF\xFE".mb_convert_encoding("Référence;Société\nÉ1;Crème & Cie\n", 'UTF-16LE', 'UTF-8'),
]);

it('reads every record of a CSV file, whatever it holds', function (string $content, array $expected): void {
    $inspection = ($this->inspect)($this->csv($content), ['header_row' => 1, 'delimiter' => 'semicolon']);

    expect(array_column($inspection->preview, 'cells', 'row'))->toBe($expected);
})->with([
    'rows starting with #'       => ["Code;Nom;Ville\n#1;Paul;Cotonou\n2;Marie;#\n#3;Luc\n", [2 => ['#1', 'Paul', 'Cotonou'], 3 => ['2', 'Marie', '#'], 4 => ['#3', 'Luc', null]]],
    'a line break in a header'   => ["Code;\"Nom\nclient\"\r\n1;Paul\r\n2;Marie\r\n", [2 => ['1', 'Paul'], 3 => ['2', 'Marie']]],
    'mixed line ends'            => ["Code;Nom\r\n1;Paul\n2;Marie\r\n", [2 => ['1', 'Paul'], 3 => ['2', 'Marie']]],
    'line ends of an old Mac'    => ["Code;Nom\r1;Paul\r2;Marie\r", [2 => ['1', 'Paul'], 3 => ['2', 'Marie']]],
    'blank lines, counted'       => ["Code;Nom\n\n1;Paul\n;\n2;Marie", [3 => ['1', 'Paul'], 5 => ['2', 'Marie']]],
    'quotes inside or misplaced' => ["Code;Nom\n1;Tube 5\"\n2;\"Chez\" Paul\n3;\"dit \"\"Luc\"\"\"\n", [2 => ['1', 'Tube 5"'], 3 => ['2', 'Chez Paul'], 4 => ['3', 'dit "Luc"']]],
]);

it('refuses what holds no table it can read whole', function (string $kind, string|array $content, RunFailure $failure): void {
    config(['import-export.limits.columns' => 3]);

    expect(($this->refusal)($this->{$kind}($content)))->toBe($failure);
})->with([
    'a picture'              => ['csv', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR", RunFailure::UnreadableFile],
    'an archive of no sheet' => ['csv', "PK\x03\x04 broken", RunFailure::UnreadableFile],
    'a header alone'         => ['csv', "Code;Nom\n", RunFailure::NoRows],
    'a quote never closed'   => ['csv', "Code;Nom\n1;\"Paul\n2;Marie\n", RunFailure::UnreadableFile],
    'an empty workbook'      => ['workbook', ['A' => []], RunFailure::NoRows],
    'too many columns'       => ['csv', "a;b;c;d\n1;2;3;4\n", RunFailure::TooManyColumns],
]);

it('refuses a workbook too large once uncompressed', function (): void {
    config(['import-export.limits.uncompressed_size' => 500]);

    expect(($this->refusal)($this->workbook(['A' => [1 => ['a'], 2 => ['b']]])))->toBe(RunFailure::TooManyRows);
});
