<?php

declare(strict_types=1);

namespace OxLabs\OxPayInvoiceNinja;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use OxLabs\OxPayInvoiceNinja\OxPay\WebhookHandler;

class OxPayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OxPayClient::class, function ($app) {
            return new OxPayClient(
                (string) config('oxpay.api_key', ''),
                (string) config('oxpay.webhook_secret', ''),
                (string) config('oxpay.api_url', OxPayClient::DEFAULT_API_URL)
            );
        });
    }

    public function boot(): void
    {
        $this->registerRoutes();
    }

    protected function registerRoutes(): void
    {
        Route::middleware(['api'])->group(function () {
            Route::post('/payment_webhook/oxpay/{company_key?}/{company_gateway_id?}', function (
                Request $request,
                ?string $company_key = null,
                ?string $company_gateway_id = null
            ) {
                $handler = $this->app->make(WebhookHandler::class);
                return $handler->handle($request, $company_key, $company_gateway_id);
            })->name('oxpay.invoiceninja.webhook');
        });
    }
}
