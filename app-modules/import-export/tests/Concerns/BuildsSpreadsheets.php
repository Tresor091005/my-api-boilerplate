<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Tests\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Lahatre\ImportExport\Support\DuckDb;
use ZipArchive;

trait BuildsSpreadsheets
{
    protected string $workPath;

    protected function setUpWorkPath(): void
    {
        $this->workPath = sys_get_temp_dir().'/import-export-'.Str::uuid7();
        config(['import-export.work_path' => $this->workPath]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->workPath));
    }

    /**
     * An Excel workbook as Excel writes it: numbers, dates (day numbers) and yes/no as raw values, texts as texts.
     *
     * @param  array<string, array<int, list<string|int|float|bool|null>>>  $sheets  Rows by Excel row number, by sheet name.
     */
    public function workbook(array $sheets, string $name = 'customers.xlsx', bool $countsDaysFrom1904 = false): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $archive = new ZipArchive;
        $archive->open($path, ZipArchive::OVERWRITE);
        $index = '';
        $relations = '';
        $types = '';
        $position = 0;

        foreach ($sheets as $sheet => $rows) {
            $position++;
            $xml = '';

            foreach ($rows as $number => $cells) {
                $xml .= "<row r=\"{$number}\">";

                foreach ($cells as $column => $value) {
                    $reference = chr(65 + $column).$number;
                    $xml .= match (true) {
                        $value === null   => '',
                        is_string($value) => "<c r=\"{$reference}\" t=\"inlineStr\"><is><t>".htmlspecialchars($value, ENT_XML1).'</t></is></c>',
                        is_bool($value)   => "<c r=\"{$reference}\" t=\"b\"><v>".(int) $value.'</v></c>',
                        default           => "<c r=\"{$reference}\"><v>{$value}</v></c>",
                    };
                }

                $xml .= '</row>';
            }

            $archive->addFromString("xl/worksheets/sheet{$position}.xml", "<?xml version=\"1.0\" encoding=\"UTF-8\"?><worksheet xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\"><sheetData>{$xml}</sheetData></worksheet>");
            $index .= '<sheet name="'.htmlspecialchars($sheet, ENT_XML1 | ENT_QUOTES)."\" sheetId=\"{$position}\" r:id=\"rId{$position}\"/>";
            $relations .= "<Relationship Id=\"rId{$position}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$position}.xml\"/>";
            $types .= "<Override PartName=\"/xl/worksheets/sheet{$position}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
        }

        $archive->addFromString('[Content_Types].xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Types xmlns=\"http://schemas.openxmlformats.org/package/2006/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml\"/>{$types}</Types>");
        $archive->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $archive->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.($countsDaysFrom1904 ? '<workbookPr date1904="1"/>' : '')."<sheets>{$index}</sheets></workbook>");
        $archive->addFromString('xl/_rels/workbook.xml.rels', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\">{$relations}</Relationships>");
        $archive->close();

        return new UploadedFile($path, $name, test: true);
    }

    public function csv(string $content, string $name = 'customers.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** @return list<list<string|null>> Every row of a workbook, as raw texts. */
    public function readWorkbook(string $content): array
    {
        $directory = sys_get_temp_dir().'/read-'.Str::uuid7();
        File::ensureDirectoryExists($directory);
        File::put("{$directory}/file.xlsx", $content);

        try {
            return array_column(app(DuckDb::class)->query(
                $directory,
                'SELECT list_value(*COLUMNS(*)) AS cells FROM read_xlsx('.DuckDb::literal("{$directory}/file.xlsx").', all_varchar = true, header = false, stop_at_empty = false)',
                excel: true,
            ), 'cells');
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
