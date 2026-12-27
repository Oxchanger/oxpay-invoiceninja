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

<!-- oxpay-seo-links-v1 -->
## Merchant Resources & Comparisons

- **Simple Flat Pricing (0% Direct Non-Custodial, 0.5% flat Vault):** [OxPay Merchant Hub](https://oxwallet.app/oxpay?utm_source=github&utm_campaign=plugin_invoiceninja)
- **Migrating from Custodial Gateways:** [OxPay vs Cryptomus & NOWPayments (No-KYC Comparison)](https://oxwallet.app/cryptomus-alternative?utm_source=github&utm_campaign=plugin_invoiceninja)
- **No-Code Invoices & Telegram Billing:** [Hosted Crypto Payment Links (`/paylink`)](https://oxwallet.app/crypto-payment-links?utm_source=github&utm_campaign=plugin_invoiceninja)
- **Instant Multi-Chain Swaps (USDT, BTC, XMR, TON, SOL):** [No-KYC Crypto Swap](https://oxwallet.app/no-kyc-crypto-swap?utm_source=github&utm_campaign=plugin_invoiceninja)
- **All 25 Official MIT Plugins:** [Oxchanger/oxpay-plugins](https://github.com/Oxchanger/oxpay-plugins)

## License

MIT License. Copyright (c) 2026 OxWallet / OxLabs.
