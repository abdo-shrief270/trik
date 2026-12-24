<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Commerce\Http\Controllers\ShopifyPageController;

// The document Shopify opens inside its admin. The edge serves it as `/` and `/confirmation` of the embedded pages' own host
// (infra/edge/Caddyfile); the API's host answers 404, there and here.
Route::get('shopify-page/{page?}', [ShopifyPageController::class, 'page'])->where('page', 'confirmation')->middleware('throttle:120,1')->name('commerce.shopify-page.document');
