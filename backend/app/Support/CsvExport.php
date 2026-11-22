<?php

namespace App\Support;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams report rows as a CSV download that opens correctly in Excel (UTF-8 BOM).
 *
 * Cells that start with =, +, -, @, tab or carriage return are prefixed with an apostrophe,
 * so text typed by users (names, reasons, emails) can never run as a spreadsheet formula
 * (CSV/formula injection).
 */
class CsvExport
{
    /**
     * @param  list<string>  $headings
     * @param  Closure(Closure(array<int, mixed>): void): void  $rows  receives a `write` callback and calls it once per row
     */
    public static function download(string $filename, array $headings, Closure $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $headings, escape: '');

            $rows(function (array $row) use ($output): void {
                fputcsv($output, array_map(self::cell(...), $row), escape: '');
            });

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        $text = (string) $value;

        if ($text !== '' && ! is_int($value) && ! is_float($value) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    /**
     * A file name such as "dineai-activity-logs-2026-11-22.csv".
     */
    public static function filename(string $report): string
    {
        return 'dineai-'.$report.'-'.now()->timezone('Asia/Manila')->format('Y-m-d').'.csv';
    }
}
