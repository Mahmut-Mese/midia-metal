<?php

use App\Http\Middleware\EnsureAdminUser;
use App\Http\Middleware\EnsureCustomerUser;
use App\Http\Middleware\SecureAdminTransport;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UseAdminTokenCookie;
use App\Http\Middleware\UseCustomerTokenCookie;
use Dotenv\Dotenv;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Env;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            SecureAdminTransport::class
        );
        $middleware->trimStrings(except: ['new_password', 'new_password_confirmation']);
        $middleware->encryptCookies(except: [
            'admin_token',
            'customer_token',
        ]);
        $middleware->prependToGroup('api', [
            UseAdminTokenCookie::class,
            UseCustomerTokenCookie::class,
        ]);
        $middleware->redirectGuestsTo(function (Request $request) {
            return $request->expectsJson() || $request->is('api/*')
                ? null
                : '/login';
        });
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'admin.cookie' => UseAdminTokenCookie::class,
            'customer.cookie' => UseCustomerTokenCookie::class,
            'admin.only' => EnsureAdminUser::class,
            'customer.only' => EnsureCustomerUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['challenge', 'code', 'activation_code', 'new_password', 'new_password_confirmation']);
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $exception) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();

// A developer can fill one private sandbox file. Hosted environments only use their own Laravel settings.
$app->afterBootstrapping(LoadEnvironmentVariables::class, static function (Application $app): void {
    if ($app->configurationIsCached() || env('APP_ENV') !== 'local' || env('EBAY_UK_ENVIRONMENT', 'sandbox') !== 'sandbox') {
        return;
    }
    $file = dirname($app->basePath()).'/ebay-sandbox.env.local';
    if (! is_file($file)) {
        return;
    }
    try {
        $settings = Dotenv::parse(file_get_contents($file));
    } catch (Throwable) {
        throw new RuntimeException('Check the format of ebay-sandbox.env.local.');
    }
    if (($settings['EBAY_UK_ENVIRONMENT'] ?? null) !== 'sandbox') {
        throw new RuntimeException('The local eBay file must specify sandbox.');
    }
    foreach ($settings as $key => $value) {
        if (str_starts_with($key, 'EBAY_UK_') || $key === 'CHANNEL_ACCOUNT_CHECKS_ENABLED') {
            Env::getRepository()->set($key, $value ?? '');
        }
    }
});

return $app;
