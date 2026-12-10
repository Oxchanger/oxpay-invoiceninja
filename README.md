# oxlabs/oxpay-invoiceninja

Official native **Invoice Ninja v5** payment driver package (`oxlabs/oxpay-invoiceninja`) for **OxPay by OxWallet / OxLabs** ([https://oxwallet.app/oxpay](https://oxwallet.app/oxpay)).

Repository: `https://github.com/Oxchanger/oxpay-invoiceninja`

## Features

- Native Laravel / Invoice Ninja v5 `BaseDriver` extension (`OxPayPaymentDriver`) + `OxPayServiceProvider` auto-discovery.
- Creates hosted OxPay crypto invoices via `POST {api_url}/v1/pay/invoices` (`X-OxPay-Key`).
- Verifies invoice state on return via `GET {api_url}/v1/pay/invoices/{invoiceCode}`.
- Constant-time HMAC-SHA256 webhook verification (`hash_hmac` + `hash_equals`) over `"{$timestamp}.{$rawBody}"`.
- Responds to `webhook.test` with HTTP `200` `{"ok": true, "message": "OxPay Invoice Ninja webhook verified"}`.
- Records payments idempotently on `PAID` / `OVERPAID` (storing `txHash`), records pending partial payment notes on `PARTIALLY_PAID`, and marks pending sessions expired/failed on `EXPIRED` / `FAILED`.

## Installation

```bash
composer require oxlabs/oxpay-invoiceninja
```

Laravel package auto-discovery registers `OxLabs\OxPayInvoiceNinja\OxPayServiceProvider` automatically.

## Configuration

Configure the OxPay gateway credentials in Invoice Ninja (or via `.env` / `config/oxpay.php`):

- **API Base URL (`apiUrl`)**: `https://oxwallet.app`
- **API Key (`apiKey`)**: Your OxPay merchant API key
- **Webhook Secret (`webhookSecret`)**: Your OxPay HMAC-SHA256 webhook signing secret
- **Custody Mode (`custodyMode`)**: `""` (default), `"non_custodial"`, or `"custodial"`

Register the webhook URL in OxPay Dashboard:

`https://<your-invoiceninja-domain>/payment_webhook/oxpay/{company_key}/{company_gateway_id}`

## License

MIT License. Copyright (c) 2026 OxWallet / OxLabs.
