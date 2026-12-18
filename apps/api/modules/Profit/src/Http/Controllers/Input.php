<?php

declare(strict_types=1);

namespace Modules\Profit\Http\Controllers;

use App\Support\Http\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** Small shared input rules of the profit endpoints. */
final class Input
{
    public const array DAY = ['date_format:Y-m-d', 'after:2015-01-01', 'before:2100-01-01'];

    public const array CURRENCY = ['string', 'size:3', 'regex:/^[A-Z]{3}$/'];

    public static function userId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : null;
    }

    public static function today(string $timezone): string
    {
        return CarbonImmutable::now($timezone)->toDateString();
    }

    /** The uploaded CSV's text: a file field `file` (text/csv or plain text), within the size limit. */
    public static function csv(Request $request): string
    {
        $request->validate(['file' => ['required', 'file', 'max:'.max(1, (int) config('profit.csv_max_kb', 4096)), 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel,text/x-csv']]);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw Problem::invalid(['file' => ['Upload a CSV file.']]);
        }
        $contents = (string) file_get_contents($file->getRealPath());
        $lines = substr_count($contents, "\n");
        if ($lines > (int) config('profit.csv_max_rows', 20000) + 1) {
            throw Problem::unprocessable('csv-too-large', 'The file has too many rows.', ['max_rows' => (int) config('profit.csv_max_rows', 20000)]);
        }

        return $contents;
    }
}
