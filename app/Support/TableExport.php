<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV / XLSX download of a header row plus rows, with spreadsheet-formula injection guarded. */
class TableExport
{
    public const LIMIT = 5000;

    /**
     * @param  array<int,string>  $head
     * @param  array<int,array<int,mixed>>  $rows
     */
    public static function download(string $format, string $basename, string $sheetTitle, array $head, array $rows): StreamedResponse
    {
        $name = $basename.'_'.now()->format('Y-m-d').'.'.($format === 'xlsx' ? 'xlsx' : 'csv');

        return $format === 'xlsx' ? self::xlsx($head, $rows, $name, $sheetTitle) : self::csv($head, $rows, $name);
    }

    private static function csv(array $head, array $rows, string $name): StreamedResponse
    {
        return new StreamedResponse(function () use ($head, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens it correctly
            fputcsv($out, $head);
            foreach ($rows as $r) {
                fputcsv($out, array_map([self::class, 'safeCell'], $r));
            }
            fclose($out);
        }, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    private static function xlsx(array $head, array $rows, string $name, string $title): StreamedResponse
    {
        $book = new Spreadsheet;
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr($title, 0, 31));
        foreach (array_merge([$head], $rows) as $i => $row) {
            foreach (array_values($row) as $j => $value) {
                $ws->setCellValueExplicit(Coordinate::stringFromColumnIndex($j + 1).($i + 1), (string) self::safeCell($value), DataType::TYPE_STRING);
            }
        }
        $last = Coordinate::stringFromColumnIndex(count($head));
        $ws->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $ws->freezePane('A2');
        foreach (range(1, count($head)) as $i) {
            $ws->getColumnDimensionByColumn($i)->setAutoSize(true);
        }

        return new StreamedResponse(function () use ($book) {
            (new Xlsx($book))->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ]);
    }

    public static function safeCell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($value)) {
            return "'".$value;
        }

        return $value;
    }
}
