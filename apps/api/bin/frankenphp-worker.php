<?php

/*
 * Trik's copy of Octane's FrankenPHP worker (vendor/laravel/octane/bin/frankenphp-worker.php), with one thing more: what Meta sends to Trik's own
 * address is stored before a request is built for it (MetaIntake). The Dockerfile puts it into public/. OctaneWorkerScriptTest fails when Octane
 * changes its own: bring the change here.
 */

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\FrankenPhp\FrankenPhpClient;
use Laravel\Octane\Octane;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Stream;
use Laravel\Octane\Worker;
use Modules\WhatsApp\Application\MetaIntake;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpFoundation\Response;

if ((! ($_SERVER['FRANKENPHP_WORKER'] ?? false)) || ! function_exists('frankenphp_handle_request')) {
    echo 'FrankenPHP must be in worker mode to use this script.';

    exit(1);
}

ignore_user_abort(true);

$_SERVER['APP_BASE_PATH'] = $_ENV['APP_BASE_PATH'] ?? $_SERVER['APP_BASE_PATH'] ?? __DIR__.'/..';
$_SERVER['APP_PUBLIC_PATH'] = $_ENV['APP_PUBLIC_PATH'] ?? $_SERVER['APP_PUBLIC_PATH'] ?? __DIR__;

$basePath = require $_SERVER['APP_BASE_PATH'].'/vendor/laravel/octane/bin/bootstrap.php';

/*
|--------------------------------------------------------------------------
| Start The Octane Worker
|--------------------------------------------------------------------------
|
| Next we will start the Octane worker, which is a long running process to
| handle incoming requests to the application. This worker will be used
| by FrankenPHP to serve an entire Laravel application at high speed.
|
*/

$frankenPhpClient = new FrankenPhpClient;

try {
    $worker = tap(new Worker(
        new ApplicationFactory($basePath), $frankenPhpClient
    ))->boot();
} catch (Throwable $e) {
    try {
        $container = Container::getInstance();

        if ($container && $container->bound(ExceptionHandler::class)) {
            $container->make(ExceptionHandler::class)
                ->renderForConsole(new ConsoleOutput, $e);
        } else {
            Stream::throwable($e);
        }
    } catch (Throwable) {
        Stream::throwable($e);
    }

    exit(1);
}

$requestCount = 0;
$debugMode = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? 'false';
$maxRequests = $_ENV['MAX_REQUESTS'] ?? $_SERVER['MAX_REQUESTS'] ?? 1000;
$requestMaxExecutionTime = $_ENV['REQUEST_MAX_EXECUTION_TIME'] ?? $_SERVER['REQUEST_MAX_EXECUTION_TIME'] ?? null;

if (PHP_OS_FAMILY === 'Linux' && ! is_null($requestMaxExecutionTime)) {
    set_time_limit((int) $requestMaxExecutionTime);
}

// a request had the worker's services (database, queue, log…) for itself, and left them with an application that is gone
$lent = false;

// true once the delivery is stored and answered; for everything else the request goes its usual way
$takeIn = static function () use ($worker, &$lent): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_SERVER['REQUEST_URI'] ?? '') !== MetaIntake::PATH) {
        return false;
    }
    $app = null;
    try { // all of it: also when an update of Octane took away what is used here, the usual way answers
        $app = $worker->application();
        if ($lent) { // given back as Octane gives them to the next request, only to the worker's own application
            $back = new RequestReceived($app, $app, $app->make('request'));
            foreach (Octane::prepareApplicationForNextOperation() as $listener) {
                $app->make($listener)->handle($back);
            }
            $lent = false;
        }
        // `artisan down`: Laravel says so. A transaction somebody left open: what is stored in it isn't stored. Of a body that is too large no more is
        // read than it takes to see that
        if (is_file($app->storagePath('framework/down')) || $app->make('db')->transactionLevel() !== 0
            || ! $app->make(MetaIntake::class)->take((string) file_get_contents('php://input', length: MetaIntake::largest() + 1), (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''))) {
            return false;
        }
    } catch (Throwable $e) {
        rescue(static fn () => report($e), report: false);

        return false; // the usual way tries again
    } finally {
        $app?->forgetScopedInstances();
    }
    foreach (['Content-Type' => 'application/json', 'Cache-Control' => 'no-cache, private', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer', 'Cross-Origin-Resource-Policy' => 'same-site'] as $name => $value) {
        header("{$name}: {$value}");
    }
    echo '{"ok":true}';

    return true;
};

try {
    $handleRequest = static function () use ($worker, $frankenPhpClient, $debugMode, $takeIn, &$requestCount, &$lent) {
        if ($takeIn()) {
            $requestCount -= .9; // it leaves next to nothing behind: a new worker after ten times as many

            return;
        }
        $lent = true;
        try {
            [$request, $context] = $frankenPhpClient->marshalRequest(new RequestContext);

            $worker->handle($request, $context);
        } catch (Throwable $e) {
            if ($worker) {
                report($e);
            }

            $response = new Response(
                $debugMode === 'true' ? (string) $e : 'Internal Server Error',
                500,
                [
                    'Status' => '500 Internal Server Error',
                    'Content-Type' => 'text/plain',
                ],
            );

            $response->send();

            Stream::shutdown($e);
        }
    };

    while ($requestCount < $maxRequests && @frankenphp_handle_request($handleRequest)) {
        $requestCount++;

        $worker->operationReleased();
    }
} finally {
    $worker?->terminate();

    gc_collect_cycles();
}
