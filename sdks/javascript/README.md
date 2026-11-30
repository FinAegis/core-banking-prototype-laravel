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
  environment: 'sandbox' // or 'production'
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
  amount: 50.25, // 50.25 US dollars, in major units
  asset_code: 'USD',
  reference: 'Payment for services'
});
```

Amounts are in major units of the asset, for example 50.25 for 50.25 US dollars, not cents. The API refuses an amount with more decimals than the asset has, such as 10.005 for USD.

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
  { from_account: 'account-uuid-1', to_account: 'account-uuid-2', amount: 100, asset_code: 'USD' },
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
const deposit = await client.accounts.deposit('account-uuid', 100, 'USD'); // 100 US dollars

// Withdraw funds
const withdrawal = await client.accounts.withdraw('account-uuid', 50, 'USD'); // 50 US dollars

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
  amount: 100, // 100 US dollars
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
const conversion = await client.exchangeRates.convert('USD', 'EUR', 100);
```

### GCU demo (Global Currency Unit)

The GCU is a software demonstration — it is not issued, offered or sold to anyone and has no monetary value.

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

```typescript
import crypto from 'crypto';

function verifyWebhookSignature(payload: string, signature: string, secret: string): boolean {
  const expectedSignature = crypto
    .createHmac('sha256', secret)
    .update(payload)
    .digest('hex');
  
  return crypto.timingSafeEqual(
    Buffer.from(signature),
    Buffer.from(expectedSignature)
  );
}
```

## Examples

### Complete Payment Flow

```typescript
async function processPayment(fromAccountId: string, toAccountId: string, amount: number) {
  try {
    // Check sender balance
    const balances = await client.accounts.getBalances(fromAccountId);
    const usdBalance = balances.data.balances.find(b => b.asset_code === 'USD');
    
    if (!usdBalance || parseFloat(usdBalance.available_balance) < amount) {
      throw new Error('Insufficient balance');
    }
    
    // Create transfer
    const transfer = await client.transfers.create({
      from_account: fromAccountId,
      to_account: toAccountId,
      amount, // in US dollars; the API takes major units, not cents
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
