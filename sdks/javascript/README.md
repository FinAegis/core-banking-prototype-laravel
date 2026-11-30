# FinAegis JavaScript/TypeScript SDK

Official JavaScript/TypeScript SDK for the FinAegis API.

## Installation

```bash
npm install @finaegis/sdk
# or
yarn add @finaegis/sdk
```

## Quick Start

```typescript
import { FinAegis } from '@finaegis/sdk';

// Initialize the client
const client = new FinAegis({
  apiKey: 'your-api-key',
  environment: 'sandbox' // the public FinAegis demo; use 'production' for Zelta
});

// List accounts
const accounts = await client.accounts.list();

// Create a new account
const account = await client.accounts.create({
  user_uuid: 'user-uuid',
  name: 'My Savings Account' // accounts open empty; fund them with a deposit
});

// Make a transfer
const transfer = await client.transfers.create({
  from_account: 'account-uuid-1',
  to_account: 'account-uuid-2',
  amount: '50.25', // 50.25 US dollars, in major units
  asset_code: 'USD',
  reference: 'Payment for services'
});
```

Amounts are in major units of the asset, for example '50.25' for 50.25 US dollars, not cents. Pass them as decimal strings, because a JavaScript number cannot hold every decimal exactly. The SDK still accepts numbers. The API refuses an amount with more decimals than the asset has, such as '10.005' for USD.

### Environments

The `production` environment sends requests to the Zelta API at `https://api.zelta.app/v2`. The `sandbox` environment sends them to the public FinAegis demo at `https://finaegis.org/api/v2`. The GCU and basket endpoints are demo features, so they answer only on the demo. The `local` environment uses `http://localhost:8000/api/v2`, and `baseURL` overrides all three.

## Configuration

```typescript
const client = new FinAegis({
  apiKey: 'your-api-key',
  environment: 'production', // 'production' | 'sandbox' | 'local'
  timeout: 30000, // Request timeout in milliseconds
  maxRetries: 3 // Retries after a network error or a 5xx; 0 turns retries off
});
```

### Retries and idempotency

The SDK sends a failed request again after a network error or a 5xx answer. Every POST carries an `Idempotency-Key` header, and a retry sends the same key. The API then returns the first answer instead of running the call again, so a retried transfer moves money only once.

The SDK makes a new key for each call. Pass your own key when you may repeat the same call later, for example after your process restarts:

```typescript
await client.transfers.create(
  { from_account: 'account-uuid-1', to_account: 'account-uuid-2', amount: '100.00', asset_code: 'USD' },
  { idempotencyKey: 'order-1234-payout' }
);
```

The same key with a different body is refused with HTTP 409. A key must be a UUID, or 16 to 64 letters, digits, dashes or underscores.

## Resources

### Accounts

```typescript
// List all accounts
const accounts = await client.accounts.list({
  page: 1,
  per_page: 20
});

// Get account details
const account = await client.accounts.get('account-uuid');

// Get account balances
const balances = await client.accounts.getBalances('account-uuid');

// Deposit funds
const deposit = await client.accounts.deposit('account-uuid', '100.00', 'USD'); // 100 US dollars

// Withdraw funds
const withdrawal = await client.accounts.withdraw('account-uuid', '50.00', 'USD'); // 50 US dollars

// Freeze/unfreeze account
await client.accounts.freeze('account-uuid', 'Suspicious activity');
await client.accounts.unfreeze('account-uuid', 'Investigation completed');
```

### Transfers

```typescript
// Create a transfer
const transfer = await client.transfers.create({
  from_account: 'account-uuid-1',
  to_account: 'account-uuid-2',
  amount: '100.00', // 100 US dollars
  asset_code: 'USD',
  reference: 'Invoice #123'
});

// Get transfer details
const transferDetails = await client.transfers.get('transfer-uuid');
```

### Exchange Rates

```typescript
// Get exchange rate
const rate = await client.exchangeRates.get('USD', 'EUR');

// Convert currency
const conversion = await client.exchangeRates.convert('USD', 'EUR', '100.00');
```

### GCU demo (Global Currency Unit)

The GCU is a software demonstration. It is not issued, offered or sold to anyone, and it has no monetary value. The GCU and basket endpoints answer only on the demo API, so use the `sandbox` environment for them.

```typescript
// Get GCU composition
const composition = await client.gcu.getComposition();

// Get value history
const history = await client.gcu.getValueHistory({
  period: '7d',
  interval: 'daily'
});

// Get active governance polls
const polls = await client.gcu.getActivePolls();
```

### Webhooks

```typescript
// Create a webhook
const webhook = await client.webhooks.create({
  name: 'Transaction Updates',
  url: 'https://your-app.com/webhooks',
  events: ['transaction.created', 'transaction.completed'],
  secret: 'your-webhook-secret'
});

// List webhook deliveries
const deliveries = await client.webhooks.getDeliveries('webhook-uuid');
```

## Error Handling

```typescript
import { FinAegisError } from '@finaegis/sdk';

try {
  const account = await client.accounts.get('invalid-uuid');
} catch (error) {
  if (error instanceof FinAegisError) {
    console.error('API Error:', error.message);
    console.error('Status Code:', error.statusCode);
    
    if (error.isNotFoundError()) {
      // Handle 404 errors
    } else if (error.isAuthError()) {
      // Handle authentication errors
    } else if (error.isValidationError()) {
      // Handle validation errors
      console.error('Validation errors:', error.data);
    }
  }
}
```

## TypeScript Support

This SDK is written in TypeScript and provides full type definitions for all API responses.

```typescript
import { Account, Transfer, CreateAccountParams } from '@finaegis/sdk';

// All types are available for import
const createAccount = async (params: CreateAccountParams): Promise<Account> => {
  const response = await client.accounts.create(params);
  return response.data;
};
```

## Advanced Usage

### Custom Requests

```typescript
// Make custom API requests
const customResponse = await client.request({
  method: 'GET',
  path: '/custom-endpoint',
  params: { key: 'value' }
});
```

### Webhook Signature Verification

Each webhook delivery carries an `X-Webhook-Signature` header with the value `sha256=<hex>`. The hex part is the HMAC-SHA256 of the raw request body, keyed with the webhook secret. The SDK checks it for you with `verifyWebhookSignature`, which compares in constant time and returns false instead of throwing on a malformed header.

Check the raw body exactly as it arrived. A body that was parsed and serialized again may differ by a single byte, and then the signature no longer matches.

```typescript
import express from 'express';
import { verifyWebhookSignature } from '@finaegis/sdk';

const app = express();

app.post('/webhooks', express.raw({ type: 'application/json' }), (req, res) => {
  const signature = req.header('x-webhook-signature');

  if (!verifyWebhookSignature(req.body, signature, process.env.WEBHOOK_SECRET!)) {
    return res.status(401).send('Invalid signature');
  }

  const event = JSON.parse(req.body.toString('utf8'));
  console.log(`Received ${event.event} event`);
  res.sendStatus(200);
});
```

`Webhooks.verifySignature(payload, signature, secret)` does the same check.

## Examples

### Complete Payment Flow

```typescript
// amountCents is the amount in cents, for example 2550 for 25.50 US dollars.
async function processPayment(fromAccountId: string, toAccountId: string, amountCents: number) {
  try {
    // Balances come back in minor units (cents for USD), so compare integers.
    const balances = await client.accounts.getBalances(fromAccountId);
    const usdBalance = balances.data.balances.find(b => b.asset_code === 'USD');
    
    if (!usdBalance || usdBalance.balance < amountCents) {
      throw new Error('Insufficient balance');
    }
    
    // The transfer amount goes in major units, as a decimal string.
    const amount = `${Math.trunc(amountCents / 100)}.${String(amountCents % 100).padStart(2, '0')}`;
    
    const transfer = await client.transfers.create({
      from_account: fromAccountId,
      to_account: toAccountId,
      amount,
      asset_code: 'USD',
      reference: `Payment on ${new Date().toISOString()}`
    });
    
    console.log('Transfer completed:', transfer.data.uuid);
    return transfer.data;
  } catch (error) {
    console.error('Payment failed:', error);
    throw error;
  }
}
```

## License

This SDK is licensed under the Apache License 2.0. The full text is in the [LICENSE](LICENSE) file.
