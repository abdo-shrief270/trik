<?php

declare(strict_types=1);

use App\Support\Csv\CsvWriter;
use Modules\Analytics\Application\CsvFile;

/** Every text cell of an export, headers included, opens as text in a spreadsheet (#584 follow-up: SKUs, names). */
it('keeps every text cell that a spreadsheet would run as a formula as text', function (string $cell, string $written): void {
    expect(CsvWriter::cell($cell))->toBe($written);
})->with([
    'equals' => ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
    'plus' => ['+20 100', '\'+20 100'],
    'minus (a SKU)' => ['-SKU-1+1', '\'-SKU-1+1'],
    'at' => ['@SUM(A1)', '\'@SUM(A1)'],
    'tab' => ["\t=1", "'\t=1"],
    'carriage return' => ["\r=1", "'\r=1"],
    'after blanks' => ['  =1', "'  =1"],
    'plain' => ['SKU-1', 'SKU-1'],
    'arabic' => ['فستان', 'فستان'],
]);

it('writes numbers as numbers and escapes headers, through the shared writer', function (): void {
    expect(CsvWriter::cell(-5))->toBe('-5')->and(CsvWriter::cell(1.5))->toBe('1.5')->and(CsvWriter::cell(null))->toBe('')->and(CsvWriter::cell(true))->toBe('true');

    $csv = CsvFile::render(['sku', '=cmd'], [['sku' => '=1+1', '=cmd' => -3], ['sku' => '@x', '=cmd' => 'ok']]);
    expect(substr($csv, 0, 3))->toBe(CsvWriter::BOM)
        ->and(explode("\n", trim(substr($csv, 3))))->toBe(['sku,\'=cmd', '\'=1+1,-3', '\'@x,ok']);

    $out = fopen('php://memory', 'w+');
    CsvWriter::row($out, ['ws-1', '-Store+', 3]);
    rewind($out);
    expect(stream_get_contents($out))->toBe("ws-1,'-Store+,3\n");
});
