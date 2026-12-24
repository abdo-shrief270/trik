<?php

declare(strict_types=1);

namespace Modules\Confirmation\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Confirmation\Application\SettingsWriter;
use Modules\Confirmation\Infrastructure\Models\ConfirmationRun;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;
use Modules\Orders\Application\OrderReader;

final class ConfirmationController
{
    public function settings(): JsonResponse
    {
        return response()->json(['data' => ConfirmationSettings::current()->toApi()]);
    }

    public function updateSettings(Request $request, SettingsWriter $writer): JsonResponse
    {
        return response()->json(['data' => $writer->save($request->validate(SettingsWriter::rules()))]);
    }

    /** Where the order's confirmation stands. */
    public function forOrder(string $order, OrderReader $orders): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }

        $run = ConfirmationRun::query()->where('order_id', $order)->first();

        return response()->json(['data' => $run?->toApi()]);
    }
}
