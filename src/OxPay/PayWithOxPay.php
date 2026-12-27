<?php

declare(strict_types=1);

namespace OxLabs\OxPayInvoiceNinja\OxPay;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use OxLabs\OxPayInvoiceNinja\OxPayClient;
use OxLabs\OxPayInvoiceNinja\OxPayPaymentDriver;
use RuntimeException;

class PayWithOxPay
{
    public function __construct(private readonly OxPayPaymentDriver $driver)
    {
    }

    /**
     * Create an OxPay invoice and return a redirect to the hosted OxPay checkout page.
     *
     * @param array<string, mixed> $data
     */
    public function paymentView(array $data): RedirectResponse
    {
        $paymentHash = $this->driver->payment_hash;
        $client = $this->driver->client;
        $currency = $client?->currency();
        $currencyCode = strtoupper((string) ($currency->code ?? ($data['currency'] ?? 'USD')));

        $amountFloat = (float) ($data['total']['amount_with_fee'] ?? $data['amount_with_fee'] ?? $data['amount'] ?? 0);
        $formattedAmount = number_format($amountFloat, 2, '.', '');

        $orderId = (string) ($paymentHash->hash ?? ($data['payment_hash'] ?? uniqid('in_', true)));
        $invoiceNumbers = $this->extractInvoiceNumbers($paymentHash);
        $title = $invoiceNumbers !== '' ? ('Invoice ' . $invoiceNumbers) : ('Payment ' . $orderId);

        $companyKey = (string) ($this->driver->company_gateway->company->company_key ?? '');
        $gatewayId = (string) ($this->driver->company_gateway->hashed_id ?? $this->driver->company_gateway->id ?? '');

        $returnUrl = url('/client/payments/process') . '?hash=' . rawurlencode($orderId) . '&gateway=oxpay';
        $cancelUrl = url('/client/invoices') . '?cancelled=1&hash=' . rawurlencode($orderId);
        $webhookUrl = url('/payment_webhook/oxpay/' . rawurlencode($companyKey) . '/' . rawurlencode($gatewayId));

        $customerEmail = '';
        $customerName = '';
        if ($client !== null) {
            $primaryContact = $client->primary_contact()->first();
            $customerEmail = (string) ($primaryContact->email ?? '');
            $customerName = trim((string) (($primaryContact->first_name ?? '') . ' ' . ($primaryContact->last_name ?? '')));
            if ($customerName === '') {
                $customerName = (string) ($client->present()->name() ?? '');
            }
        }

        $payload = [
            'amount' => $formattedAmount,
            'currency' => $currencyCode,
            'orderId' => $orderId,
            'title' => $title,
            'custodyMode' => $this->driver->getCustodyMode(),
            'returnUrl' => $returnUrl,
            'cancelUrl' => $cancelUrl,
            'webhookUrl' => $webhookUrl,
            'customer' => [
                'email' => $customerEmail,
                'name' => $customerName,
            ],
            'metadata' => [
                'platform' => OxPayClient::PLATFORM_ID,
                'pluginVersion' => OxPayClient::PLUGIN_VERSION,
                'companyKey' => $companyKey,
                'paymentHash' => $orderId,
            ],
        ];

        $invoice = $this->driver->getOxPayClient()->createInvoice($payload);
        $checkoutUrl = (string) ($invoice['checkoutUrl'] ?? '');
        $invoiceCode = (string) ($invoice['invoiceCode'] ?? '');

        if ($checkoutUrl === '' || $invoiceCode === '') {
            throw new RuntimeException('OxPay response did not include checkoutUrl and invoiceCode.');
        }

        if ($paymentHash !== null) {
            $existingData = is_object($paymentHash->data) ? (array) $paymentHash->data : (array) ($paymentHash->data ?? []);
            $existingData['oxpay_invoice_code'] = $invoiceCode;
            $existingData['oxpay_checkout_url'] = $checkoutUrl;
            $existingData['oxpay_status'] = (string) ($invoice['status'] ?? 'NEW');
            $existingData['oxpay_amount'] = $amountFloat;
            $existingData['oxpay_currency'] = $currencyCode;
            $paymentHash->data = (object) $existingData;
            $paymentHash->save();
        }

        return redirect()->away($checkoutUrl);
    }

    /**
     * Handle customer return from OxPay checkout by verifying current invoice state.
     *
     * Security: Always uses the server-side stored invoiceCode bound to this PaymentHash.
     * Never allows request-supplied invoiceCode to override or settle another invoice.
     *
     * @return mixed
     */
    public function paymentResponse(Request $request)
    {
        $paymentHash = $this->driver->payment_hash;
        $hashData = is_object($paymentHash?->data) ? (array) $paymentHash->data : (array) ($paymentHash?->data ?? []);
        $storedCode = trim((string) ($hashData['oxpay_invoice_code'] ?? ''));
        $requestCode = trim((string) ($request->input('invoiceCode') ?? ''));

        if ($storedCode === '') {
            return redirect()->to('/client/invoices')->with('warning', 'Missing server-side OxPay invoice reference.');
        }

        if ($requestCode !== '' && !hash_equals($storedCode, $requestCode)) {
            return redirect()->to('/client/invoices')->with('error', 'OxPay invoice reference mismatch.');
        }

        $invoice = $this->driver->getOxPayClient()->getInvoice($storedCode);
        if (!$this->isInvoiceBoundToPaymentHash($invoice, $paymentHash)) {
            return redirect()->to('/client/invoices')->with('error', 'OxPay payment verification mismatch.');
        }

        $status = strtoupper((string) ($invoice['status'] ?? ''));
        $txHash = (string) ($invoice['txHash'] ?? $invoice['transactionHash'] ?? '');

        if (in_array($status, ['PAID', 'OVERPAID'], true)) {
            $payment = $this->recordPaymentIfNotExists($invoice, $txHash);
            if ($payment !== null) {
                return redirect()->route('client.payments.show', ['payment' => $payment->hashed_id]);
            }

            return redirect()->to('/client/payments')->with('success', 'OxPay payment confirmed.');
        }

        if ($status === 'PARTIALLY_PAID') {
            return redirect()->to('/client/invoices')->with(
                'info',
                'OxPay invoice ' . $storedCode . ' is partially paid. Awaiting remaining balance.'
            );
        }

        if (in_array($status, ['EXPIRED', 'FAILED'], true)) {
            return redirect()->to('/client/invoices')->with(
                'error',
                'OxPay payment did not complete (status: ' . $status . ').'
            );
        }

        return redirect()->to('/client/invoices')->with(
            'info',
            'Your OxPay payment is pending blockchain confirmation.'
        );
    }

    /**
     * Validate that an OxPay invoice strictly belongs to the given Invoice Ninja PaymentHash
     * (matching invoiceCode, orderId/paymentHash, currency, and paid amount >= expected total).
     *
     * @param array<string, mixed> $invoice
     */
    public function isInvoiceBoundToPaymentHash(array $invoice, mixed $paymentHash): bool
    {
        if ($paymentHash === null) {
            return false;
        }

        $hashData = is_object($paymentHash->data) ? (array) $paymentHash->data : (array) ($paymentHash->data ?? []);
        $storedCode = trim((string) ($hashData['oxpay_invoice_code'] ?? ''));
        $invoiceCode = trim((string) ($invoice['invoiceCode'] ?? ''));
        if ($storedCode !== '' && ($invoiceCode === '' || !hash_equals($storedCode, $invoiceCode))) {
            return false;
        }

        $expectedHash = trim((string) ($paymentHash->hash ?? ''));
        $invoiceOrderId = trim((string) ($invoice['orderId'] ?? ($invoice['metadata']['paymentHash'] ?? '')));
        if ($expectedHash !== '' && $invoiceOrderId !== '' && !hash_equals($expectedHash, $invoiceOrderId)) {
            return false;
        }
        if ($expectedHash !== '' && $invoiceOrderId === '') {
            return false;
        }

        $expectedCurrency = strtoupper(trim((string) ($hashData['oxpay_currency'] ?? '')));
        $paidCurrency = strtoupper(trim((string) ($invoice['currency'] ?? '')));
        if ($expectedCurrency !== '' && $paidCurrency !== '' && $expectedCurrency !== $paidCurrency) {
            return false;
        }

        $expectedAmount = (float) ($hashData['oxpay_amount'] ?? ($paymentHash->fee_total ?? 0));
        if ($expectedAmount <= 0 && method_exists($paymentHash, 'invoices')) {
            foreach ($paymentHash->invoices() as $inv) {
                $expectedAmount += (float) ($inv->amount ?? 0);
            }
        }
        $paidAmount = (float) ($invoice['amount'] ?? 0);
        if ($expectedAmount > 0 && ($paidAmount <= 0 || ($paidAmount + 0.0001) < $expectedAmount)) {
            return false;
        }

        return true;
    }

    /**
     * Idempotently create an Invoice Ninja payment record for a paid OxPay invoice.
     * Enforces both per-PaymentHash idempotency and global transaction_reference uniqueness
     * so a single paid OxPay invoice/txHash can never settle multiple invoices.
     *
     * @param array<string, mixed> $invoice
     * @return mixed
     */
    public function recordPaymentIfNotExists(array $invoice, string $txHash = '')
    {
        $invoiceCode = trim((string) ($invoice['invoiceCode'] ?? ''));
        $status = strtoupper((string) ($invoice['status'] ?? 'PAID'));
        $cleanTx = trim($txHash);
        $reference = $cleanTx !== '' ? $cleanTx : $invoiceCode;

        $paymentHash = $this->driver->payment_hash;
        if ($paymentHash === null || !$this->isInvoiceBoundToPaymentHash($invoice, $paymentHash)) {
            return null;
        }

        if (!empty($paymentHash->payment_id)) {
            return $paymentHash->payment;
        }

        // Global cross-invoice uniqueness guard: reject if this txHash or invoiceCode already settled another payment.
        if (class_exists(\App\Models\Payment::class) && ($reference !== '' || $invoiceCode !== '')) {
            $refs = array_values(array_unique(array_filter([$reference, $invoiceCode], static fn ($v) => $v !== '')));
            if (!empty($refs)) {
                $query = \App\Models\Payment::whereIn('transaction_reference', $refs);
                if (!empty($paymentHash->company_id)) {
                    $query->where('company_id', $paymentHash->company_id);
                }
                $existing = $query->first();
                if ($existing !== null) {
                    return null;
                }
            }
        }

        $amount = (float) ($invoice['amount'] ?? ($paymentHash->fee_total ?? 0));
        if ($amount <= 0 && method_exists($paymentHash, 'invoices')) {
            foreach ($paymentHash->invoices() as $inv) {
                $amount += (float) ($inv->amount ?? 0);
            }
        }

        $paymentData = [
            'payment_type' => 1,
            'amount' => $amount,
            'transaction_reference' => $reference,
            'gateway_type_id' => 1,
            'private_notes' => sprintf(
                'OxPay payment confirmed (%s). Invoice: %s | TxHash: %s',
                $status,
                $invoiceCode,
                $cleanTx !== '' ? $cleanTx : 'n/a'
            ),
        ];

        if (method_exists($this->driver, 'createPayment')) {
            return $this->driver->createPayment($paymentData);
        }

        return null;
    }

    private function extractInvoiceNumbers(mixed $paymentHash): string
    {
        if ($paymentHash === null || !method_exists($paymentHash, 'invoices')) {
            return '';
        }

        $numbers = [];
        foreach ($paymentHash->invoices() as $inv) {
            if (!empty($inv->invoice_number)) {
                $numbers[] = (string) $inv->invoice_number;
            }
        }

        return implode(', ', $numbers);
    }
}
