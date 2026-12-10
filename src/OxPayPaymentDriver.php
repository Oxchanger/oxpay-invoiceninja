<?php

declare(strict_types=1);

namespace OxLabs\OxPayInvoiceNinja;

use App\PaymentDrivers\BaseDriver;
use Illuminate\Http\Request;
use OxLabs\OxPayInvoiceNinja\OxPay\PayWithOxPay;
use OxLabs\OxPayInvoiceNinja\OxPay\WebhookHandler;

/**
 * Contract for OxPay Invoice Ninja v5 gateway drivers.
 */
interface OxPayDriverInterface
{
    public function init(): self;

    /** @return array<string, mixed> */
    public function authorizeView(array $data);

    /** @return mixed */
    public function authorizeResponse(Request $request);

    /** @return mixed */
    public function processPaymentView(array $data);

    /** @return mixed */
    public function processPaymentResponse(Request $request);

    /** @return mixed */
    public function processWebhookRequest(Request $request, mixed $payment = null);
}

/**
 * Native Invoice Ninja v5 Payment Driver for OxPay by OxWallet / OxLabs.
 */
class OxPayPaymentDriver extends BaseDriver implements OxPayDriverInterface
{
    public $refundable = false;
    public $token_billing = false;
    public $can_authorise_credit_card = false;

    public static $methods = [
        'crypto' => PayWithOxPay::class,
    ];

    protected ?OxPayClient $oxPayClient = null;

    public function init(): self
    {
        $apiUrl = (string) ($this->company_gateway->getConfigField('apiUrl') ?: OxPayClient::DEFAULT_API_URL);
        $apiKey = (string) ($this->company_gateway->getConfigField('apiKey') ?: '');
        $webhookSecret = (string) ($this->company_gateway->getConfigField('webhookSecret') ?: '');

        $this->oxPayClient = new OxPayClient($apiKey, $webhookSecret, $apiUrl);

        return $this;
    }

    public function getOxPayClient(): OxPayClient
    {
        if ($this->oxPayClient === null) {
            $this->init();
        }

        return $this->oxPayClient;
    }

    public function getCustodyMode(): string
    {
        $mode = trim((string) ($this->company_gateway->getConfigField('custodyMode') ?: ''));
        if (in_array($mode, ['', 'non_custodial', 'custodial'], true)) {
            return $mode;
        }

        return '';
    }

    /**
     * Required configuration fields displayed in Invoice Ninja gateway settings.
     *
     * @return array<string, string>
     */
    public static function getConfigFields(): array
    {
        return [
            'apiUrl' => OxPayClient::DEFAULT_API_URL,
            'apiKey' => '',
            'webhookSecret' => '',
            'custodyMode' => '',
        ];
    }

    public function setPaymentMethod($payment_method_id): self
    {
        $this->payment_method = new PayWithOxPay($this);

        return $this;
    }

    public function authorizeView(array $data)
    {
        return $this->processPaymentView($data);
    }

    public function authorizeResponse(Request $request)
    {
        return $this->processPaymentResponse($request);
    }

    public function processPaymentView(array $data)
    {
        $this->init();
        $handler = new PayWithOxPay($this);

        return $handler->paymentView($data);
    }

    public function processPaymentResponse(Request $request)
    {
        $this->init();
        $handler = new PayWithOxPay($this);

        return $handler->paymentResponse($request);
    }

    public function processWebhookRequest(Request $request, mixed $payment = null)
    {
        $this->init();
        $webhookHandler = new WebhookHandler();

        return $webhookHandler->handleWithDriver($request, $this);
    }

    public function gatewayTypes(): array
    {
        return [
            'crypto',
        ];
    }
}
