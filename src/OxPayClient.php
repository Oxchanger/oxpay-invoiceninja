<?php

declare(strict_types=1);

namespace OxLabs\OxPayInvoiceNinja;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

class OxPayClient
{
    public const DEFAULT_API_URL = 'https://oxwallet.app';
    public const PLATFORM_ID = 'invoiceninja';
    public const PLUGIN_VERSION = '1.0.0';

    private string $apiUrl;
    private string $apiKey;
    private string $webhookSecret;
    private Client $httpClient;

    public function __construct(
        string $apiKey,
        string $webhookSecret,
        string $apiUrl = self::DEFAULT_API_URL,
        ?Client $httpClient = null
    ) {
        $trimmedUrl = trim($apiUrl);
        $this->apiUrl = rtrim($trimmedUrl !== '' ? $trimmedUrl : self::DEFAULT_API_URL, '/');
        $this->apiKey = trim($apiKey);
        $this->webhookSecret = trim($webhookSecret);
        $this->httpClient = $httpClient ?? new Client(['timeout' => 25.0]);
    }

    public function getApiUrl(): string
    {
        return $this->apiUrl;
    }

    /**
     * Create an OxPay invoice via POST {api_url}/v1/pay/invoices.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createInvoice(array $payload): array
    {
        $endpoint = $this->apiUrl . '/v1/pay/invoices';

        try {
            $response = $this->httpClient->post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-OxPay-Key' => $this->apiKey,
                ],
                'json' => $payload,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('OxPay createInvoice network error: ' . $e->getMessage(), 0, $e);
        }

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('OxPay createInvoice returned invalid JSON (HTTP %d).', $statusCode));
        }

        if ($statusCode >= 400 || empty($decoded['ok']) || !isset($decoded['invoice']) || !is_array($decoded['invoice'])) {
            $errorMsg = $decoded['error'] ?? $decoded['message'] ?? ('HTTP ' . $statusCode);
            throw new RuntimeException('OxPay createInvoice failed: ' . $errorMsg);
        }

        return $decoded['invoice'];
    }

    /**
     * Retrieve an OxPay invoice via GET {api_url}/v1/pay/invoices/{invoiceCode}.
     *
     * @return array<string, mixed>
     */
    public function getInvoice(string $invoiceCode): array
    {
        $cleanCode = trim($invoiceCode);
        if ($cleanCode === '') {
            throw new RuntimeException('OxPay invoiceCode must not be empty.');
        }

        $endpoint = $this->apiUrl . '/v1/pay/invoices/' . rawurlencode($cleanCode);

        try {
            $response = $this->httpClient->get($endpoint, [
                'headers' => [
                    'Accept' => 'application/json',
                    'X-OxPay-Key' => $this->apiKey,
                ],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('OxPay getInvoice network error: ' . $e->getMessage(), 0, $e);
        }

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('OxPay getInvoice returned invalid JSON (HTTP %d).', $statusCode));
        }

        if ($statusCode >= 400 || empty($decoded['ok']) || !isset($decoded['invoice']) || !is_array($decoded['invoice'])) {
            $errorMsg = $decoded['error'] ?? $decoded['message'] ?? ('HTTP ' . $statusCode);
            throw new RuntimeException('OxPay getInvoice failed: ' . $errorMsg);
        }

        return $decoded['invoice'];
    }

    /**
     * Verify HMAC-SHA256 webhook signature in constant time using hash_equals.
     *
     * Canonical payload: "{$timestamp}.{$rawBody}"
     */
    public function verifyWebhookSignature(?string $timestamp, string $rawBody, ?string $signature): bool
    {
        if ($this->webhookSecret === '' || $timestamp === null || trim($timestamp) === '' || $signature === null || trim($signature) === '') {
            return false;
        }

        $signedPayload = trim($timestamp) . '.' . $rawBody;
        $expected = hash_hmac('sha256', $signedPayload, $this->webhookSecret);

        return hash_equals(strtolower($expected), strtolower(trim($signature)));
    }
}
