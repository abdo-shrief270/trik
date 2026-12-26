<?php

declare(strict_types=1);

namespace Modules\Selling\Http\Controllers;

use App\Support\Privacy\PersonalDataMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Selling\Application\OrderForm;
use Modules\Selling\Http\Strict;

/** The order form inside a chat (#112). */
final class OrderFormController
{
    public function show(string $conversation, OrderForm $form): JsonResponse
    {
        $start = $form->start($form->contactOf($conversation));

        return response()->json(['data' => [...$start, 'customer_phone' => PersonalDataMask::phone($start['customer_phone'])]]);
    }

    public function quote(Request $request, string $conversation, OrderForm $form): JsonResponse
    {
        $contact = $form->contactOf($conversation);

        return response()->json(['data' => $form->quote($contact, Strict::validate($request, OrderForm::rules(place: false)))])->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $conversation, OrderForm $form): JsonResponse
    {
        $contact = $form->contactOf($conversation);

        return response()->json(['data' => $form->place($conversation, $contact, Strict::validate($request, OrderForm::rules(place: true)), Strict::actor($request))], 201);
    }
}
