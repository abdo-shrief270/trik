<?php

declare(strict_types=1);

namespace Modules\Payments\Http\Controllers;

use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Orders\Application\OrderReader;
use Modules\Payments\Application\Deposits;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** An order's deposit (#191, #192): see it, mark it received with its proof, waive it. Asking for one is Confirmation's. */
final class DepositController
{
    public function show(string $order, OrderReader $orders, Deposits $deposits): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }

        return response()->json(['data' => $deposits->latest($order)]);
    }

    public function received(Request $request, string $order, OrderReader $orders, Deposits $deposits): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }
        $data = $request->validate([
            'via' => ['required', 'in:instapay,wallet,bank,cash,other'],
            'amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            // the content decides (finfo), not the name: an image, nothing else
            'proof' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.(int) config('payments.proof_max_kb', 5120)],
        ]);
        $proof = $request->file('proof');
        if (! $proof instanceof UploadedFile) {
            throw Problem::invalid(['proof' => ['Attach the transfer\'s screenshot.']]);
        }
        $actor = (string) $request->user()?->getAuthIdentifier();
        [$deposit] = $deposits->markReceived($order, $data['via'], isset($data['amount']) ? (int) $data['amount'] : null, $proof, $data['note'] ?? null, $actor);

        return response()->json(['data' => $deposit]);
    }

    public function proof(string $order, OrderReader $orders, Deposits $deposits): StreamedResponse
    {
        $proof = $orders->find($order) === null ? null : $deposits->proof($order);
        if ($proof === null || ! Storage::disk($proof['disk'])->exists($proof['path'])) {
            throw Problem::notFound();
        }

        return Storage::disk($proof['disk'])->download($proof['path'], 'deposit-proof.'.pathinfo($proof['path'], PATHINFO_EXTENSION), [
            'Content-Type' => $proof['mime'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function waive(Request $request, string $order, OrderReader $orders, Deposits $deposits): JsonResponse
    {
        if ($orders->find($order) === null) {
            throw Problem::notFound();
        }
        $data = $request->validate(['reason' => ['required', 'string', 'min:2', 'max:500']]);

        return response()->json(['data' => $deposits->waive($order, $data['reason'], (string) $request->user()?->getAuthIdentifier())]);
    }
}
