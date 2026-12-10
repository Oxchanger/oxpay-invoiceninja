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
            $paymentHash->data = (object) $existingData;
            $paymentHash->save();
        }

        return redirect()->away($checkoutUrl);
    }

    /**
     * Handle customer return from OxPay checkout by verifying current invoice state.
     *
     * @return mixed
     */
    public function paymentResponse(Request $request)
    {
        $paymentHash = $this->driver->payment_hash;
        $hashData = is_object($paymentHash?->data) ? (array) $paymentHash->data : (array) ($paymentHash?->data ?? []);
        $invoiceCode = (string) ($request->input('invoiceCode') ?? ($hashData['oxpay_invoice_code'] ?? ''));

        if ($invoiceCode === '') {
            return redirect()->to('/client/invoices')->with('warning', 'Missing OxPay invoice reference.');
        }

        $invoice = $this->driver->getOxPayClient()->getInvoice($invoiceCode);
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
                'OxPay invoice ' . $invoiceCode . ' is partially paid. Awaiting remaining balance.'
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
     * Idempotently create an Invoice Ninja payment record for a paid OxPay invoice.
     *
     * @param array<string, mixed> $invoice
     * @return mixed
     */
    public function recordPaymentIfNotExists(array $invoice, string $txHash = '')
    {
        $invoiceCode = (string) ($invoice['invoiceCode'] ?? '');
        $status = strtoupper((string) ($invoice['status'] ?? 'PAID'));
        $reference = $txHash !== '' ? $txHash : $invoiceCode;

        $paymentHash = $this->driver->payment_hash;
        if ($paymentHash !== null && !empty($paymentHash->payment_id)) {
            return $paymentHash->payment;
        }

        $amount = (float) ($invoice['amount'] ?? ($paymentHash->fee_total ?? 0));
        if ($amount <= 0 && $paymentHash !== null && method_exists($paymentHash, 'invoices')) {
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
                $txHash !== '' ? $txHash : 'n/a'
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
