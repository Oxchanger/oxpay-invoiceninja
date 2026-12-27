<?php

declare(strict_types=1);

namespace OxLabs\OxPayInvoiceNinja\OxPay;

use App\Models\CompanyGateway;
use App\Models\PaymentHash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OxLabs\OxPayInvoiceNinja\OxPayClient;
use OxLabs\OxPayInvoiceNinja\OxPayPaymentDriver;

class WebhookHandler
{
    /**
     * Entry point for Laravel route `/payment_webhook/oxpay/{company_key?}/{company_gateway_id?}`.
     */
    public function handle(
        Request $request,
        ?string $companyKey = null,
        ?string $companyGatewayId = null
    ): JsonResponse {
        $gateway = $this->resolveCompanyGateway($companyKey, $companyGatewayId);
        if ($gateway === null) {
            $client = new OxPayClient(
                (string) config('oxpay.api_key', ''),
                (string) config('oxpay.webhook_secret', ''),
                (string) config('oxpay.api_url', OxPayClient::DEFAULT_API_URL)
            );

            return $this->processSignedWebhook($request, $client, null);
        }

        $driver = new OxPayPaymentDriver($gateway);
        $driver->init();

        return $this->handleWithDriver($request, $driver);
    }

    /**
     * Process an OxPay webhook with an initialized OxPayPaymentDriver.
     */
    public function handleWithDriver(Request $request, OxPayPaymentDriver $driver): JsonResponse
    {
        return $this->processSignedWebhook($request, $driver->getOxPayClient(), $driver);
    }

    private function processSignedWebhook(
        Request $request,
        OxPayClient $client,
        ?OxPayPaymentDriver $driver
    ): JsonResponse {
        $rawBody = (string) $request->getContent();
        $headerEvent = trim((string) $request->header('X-OxPay-Event', ''));
        $timestamp = trim((string) $request->header('X-OxPay-Timestamp', ''));
        $signature = trim((string) $request->header('X-OxPay-Signature', ''));

        if (!$client->verifyWebhookSignature($timestamp, $rawBody, $signature)) {
            Log::warning('OxPay Invoice Ninja webhook rejected: invalid HMAC-SHA256 signature.');

            return response()->json([
                'ok' => false,
                'error' => 'Invalid OxPay webhook signature',
            ], 401);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid JSON payload',
            ], 400);
        }

        $eventName = $headerEvent !== '' ? $headerEvent : trim((string) ($payload['event'] ?? ''));
        if ($eventName === 'webhook.test') {
            return response()->json([
                'ok' => true,
                'message' => 'OxPay Invoice Ninja webhook verified',
            ], 200);
        }

        $invoice = isset($payload['invoice']) && is_array($payload['invoice']) ? $payload['invoice'] : [];
        $invoiceCode = trim((string) ($invoice['invoiceCode'] ?? ''));
        $status = strtoupper(trim((string) ($invoice['status'] ?? '')));
        $orderId = trim((string) ($invoice['orderId'] ?? ($invoice['metadata']['paymentHash'] ?? '')));
        $txHash = trim((string) ($invoice['txHash'] ?? $invoice['transactionHash'] ?? $payload['txHash'] ?? ''));

        if ($orderId === '') {
            return response()->json([
                'ok' => false,
                'error' => 'Missing invoice orderId / paymentHash',
            ], 400);
        }

        $paymentHash = class_exists(PaymentHash::class)
            ? PaymentHash::where('hash', $orderId)->first()
            : null;

        if ($paymentHash === null) {
            Log::warning('OxPay Invoice Ninja webhook: PaymentHash not found.', [
                'orderId' => $orderId,
                'invoiceCode' => $invoiceCode,
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Payment session not found',
            ], 404);
        }

        $hashData = is_object($paymentHash->data) ? (array) $paymentHash->data : (array) ($paymentHash->data ?? []);
        $storedCode = trim((string) ($hashData['oxpay_invoice_code'] ?? ''));
        if ($storedCode !== '' && $invoiceCode !== '' && !hash_equals($storedCode, $invoiceCode)) {
            Log::warning('OxPay Invoice Ninja webhook rejected: invoiceCode mismatch.', [
                'orderId' => $orderId,
                'expectedInvoiceCode' => $storedCode,
                'receivedInvoiceCode' => $invoiceCode,
            ]);

            return response()->json([
                'ok' => false,
                'error' => 'Invoice reference mismatch',
            ], 409);
        }

        $previousStatus = strtoupper((string) ($hashData['oxpay_status'] ?? ''));
        $hashData['oxpay_invoice_code'] = $storedCode !== '' ? $storedCode : $invoiceCode;
        $hashData['oxpay_status'] = $status;
        if ($txHash !== '') {
            $hashData['oxpay_tx_hash'] = $txHash;
        }

        if (in_array($status, ['PAID', 'OVERPAID'], true)) {
            // Idempotent payment recording with strict invoice binding (invoiceCode, orderId, amount, currency)
            if (empty($paymentHash->payment_id) && $driver !== null) {
                $driver->setPaymentHash($paymentHash);
                if (isset($paymentHash->fee_invoice) && $paymentHash->fee_invoice?->client !== null) {
                    $driver->setClient($paymentHash->fee_invoice->client);
                }
                $payAction = new PayWithOxPay($driver);
                if (!$payAction->isInvoiceBoundToPaymentHash($invoice, $paymentHash)) {
                    Log::warning('OxPay Invoice Ninja webhook rejected: invoice binding mismatch.', [
                        'orderId' => $orderId,
                        'invoiceCode' => $invoiceCode,
                    ]);

                    return response()->json([
                        'ok' => false,
                        'error' => 'Invoice binding verification failed',
                    ], 409);
                }
                $payment = $payAction->recordPaymentIfNotExists($invoice, $txHash);
                if ($payment !== null && isset($payment->id)) {
                    $paymentHash->payment_id = $payment->id;
                }
            }
            $hashData['oxpay_note'] = sprintf(
                'Paid (%s). Invoice: %s, TxHash: %s',
                $status,
                $invoiceCode,
                $txHash !== '' ? $txHash : 'n/a'
            );
            $paymentHash->data = (object) $hashData;
            $paymentHash->save();
        } elseif ($status === 'PARTIALLY_PAID') {
            $hashData['oxpay_note'] = sprintf(
                'Partially paid invoice %s. Awaiting remaining balance.',
                $invoiceCode
            );
            $paymentHash->data = (object) $hashData;
            $paymentHash->save();
            Log::info('OxPay invoice partially paid.', ['orderId' => $orderId, 'invoiceCode' => $invoiceCode]);
        } elseif (in_array($status, ['EXPIRED', 'FAILED'], true)) {
            if (!in_array($previousStatus, ['PAID', 'OVERPAID'], true) && empty($paymentHash->payment_id)) {
                $hashData['oxpay_note'] = sprintf(
                    'OxPay invoice %s ended with status %s.',
                    $invoiceCode,
                    $status
                );
                $paymentHash->data = (object) $hashData;
                $paymentHash->save();
            }
        }

        return response()->json(['ok' => true], 200);
    }

    private function resolveCompanyGateway(?string $companyKey, ?string $companyGatewayId): mixed
    {
        if (!class_exists(CompanyGateway::class)) {
            return null;
        }

        if ($companyGatewayId !== null && $companyGatewayId !== '') {
            $gateway = CompanyGateway::find($companyGatewayId);
            if ($gateway !== null) {
                return $gateway;
            }
        }

        if ($companyKey !== null && $companyKey !== '') {
            return CompanyGateway::whereHas('company', function ($query) use ($companyKey) {
                $query->where('company_key', $companyKey);
            })->first();
        }

        return null;
    }
}
