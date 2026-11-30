# FinAegis PHP SDK

Official PHP SDK for the FinAegis API.

> **Mirror repo notice** — if you're viewing this at `github.com/FinAegis/php-sdk`, that repo is a read-only split of `sdks/php/` from the [FinAegis core banking monorepo](https://github.com/FinAegis/core-banking-prototype-laravel). Please file issues and PRs against the monorepo.

## Requirements

- PHP 8.0 or higher
- Composer

## Installation

```bash
composer require finaegis/php-sdk
```

## Quick Start

```php
<?php
require 'vendor/autoload.php';

use FinAegis\Client;

// Initialize the client
$client = new Client('your-api-key', [
    'environment' => 'sandbox'  // the public FinAegis demo; use 'production' for Zelta
]);

// List accounts
$accounts = $client->accounts->list();
foreach ($accounts->data as $account) {
    echo $account->getName() . ": $" . ($account->getBalance() / 100) . "\n";
}

// Create a new account
$account = $client->accounts->create(
    'user-uuid',
    'My Savings Account'  // accounts open empty; fund them with a deposit
);

// Make a transfer
$transfer = $client->transfers->create(
    'from-account-uuid',
    'to-account-uuid',
    '50.25',  // 50.25 US dollars, in major units
    'USD',
    'Payment for services'
);
```

Amounts are in major units of the asset, for example '50.25' for 50.25 US dollars, not cents. Pass them as decimal strings, because a PHP float cannot hold every decimal exactly. The client sends a string amount unchanged and still accepts integers and floats. The API refuses an amount with more decimals than the asset has, such as '10.005' for USD.

## Configuration

### Basic Configuration

```php
$client = new Client('your-api-key', [
    'environment' => 'production',  // 'production' | 'sandbox' | 'local'
    'timeout' => 30,               // Request timeout in seconds
    'max_retries' => 3,            // Retries after a connection error, a 5xx or a 429; 0 turns them off
    'base_url' => null,            // Custom API base URL (optional)
    'logger' => $logger            // PSR-3 compatible logger (optional)
]);
```

### Environments

The `production` environment sends requests to the Zelta API at `https://api.zelta.app/v2`. The `sandbox` environment sends them to the public FinAegis demo at `https://finaegis.org/api/v2`. The GCU and basket endpoints are demo features, so they answer only on the demo. The `local` environment uses `http://localhost:8000/api/v2`, and `base_url` overrides all three.

### Retries and Idempotency

The client sends a failed request again after a connection error, a timeout, a 5xx or a 429 answer. Every POST carries an `Idempotency-Key` header, and a retry sends the same key. The API then returns the first answer instead of running the call again, so a retried transfer moves money only once.

The client makes a new key for each call. Pass your own key when you may repeat the same call later, for example after your process restarts:

```php
$transfer = $client->transfers->create(
    'account-uuid-1',
    'account-uuid-2',
    '100.00',
    'USD',
    'Invoice #123',
    'order-1234-payout'   // Idempotency-Key
);
```

The same key with a different body is refused with HTTP 409. A key must be a UUID, or 16 to 64 letters, digits, dashes or underscores.

### Environment Variables

You can set your API key via environment variable:

```bash
export FINAEGIS_API_KEY='your-api-key'
```

Then initialize without passing the key:

```php
$client = new Client('');  // Will use FINAEGIS_API_KEY env var
```

## Resources

### Accounts

```php
// List all accounts
$accounts = $client->accounts->list($page = 1, $perPage = 20);

// Get account details
$account = $client->accounts->get('account-uuid');

// Create account
$account = $client->accounts->create(
    'user-uuid',
    'Account Name',
    0,      // Initial balance: must be 0; fund the account with a deposit
    'USD'   // Asset code
);

// Get account balances
$balances = $client->accounts->getBalances('account-uuid');

// Deposit funds
$transaction = $client->accounts->deposit(
    'account-uuid',
    '100.00',  // 100 US dollars, in major units
    'USD',
    'Deposit reference'
);

// Withdraw funds
$transaction = $client->accounts->withdraw(
    'account-uuid',
    '50.00',   // 50 US dollars, in major units
    'USD',
    'Withdrawal reference'
);

// Freeze/unfreeze account
$client->accounts->freeze('account-uuid', 'Suspicious activity');
$client->accounts->unfreeze('account-uuid', 'Investigation completed');

// Get transaction history
$transactions = $client->accounts->getTransactions('account-uuid');

// Get transfers
$transfers = $client->accounts->getTransfers('account-uuid');
```

### Transfers

```php
// Create a transfer
$transfer = $client->transfers->create(
    'from-account-uuid',
    'to-account-uuid',
    '100.00',  // 100 US dollars, in major units
    'USD',
    'Invoice #123'
);

// Get transfer details
$transfer = $client->transfers->get('transfer-uuid');

// List the transfers of one account
$transfers = $client->accounts->getTransfers('account-uuid');
```

`accounts->update()`, `accounts->close()` and `transfers->list()` are deprecated. The API has no route for them, so they always fail, and they will be removed in the next major version.

### Exchange Rates

```php
// List all exchange rates
$rates = $client->exchangeRates->list();

// Get specific exchange rate
$rate = $client->exchangeRates->get('USD', 'EUR');
echo "1 USD = {$rate->getRate()} EUR\n";

// Convert currency
$conversion = $client->exchangeRates->convert('USD', 'EUR', '100.00');
echo "\${$conversion['from_amount']} = €{$conversion['to_amount']}\n";

```

### GCU demo (Global Currency Unit)

The GCU is a software demonstration. It is not issued, offered or sold to anyone, and it has no monetary value. The GCU and basket endpoints answer only on the demo API, so use the `sandbox` environment for them.

```php
// Get GCU information
$gcu = $client->gcu->getInfo();

// Get real-time composition
$composition = $client->gcu->getComposition();
foreach ($composition->getComposition() as $asset) {
    echo "{$asset['asset_code']}: {$asset['percentage_of_basket']}%\n";
}

// Get value history
$history = $client->gcu->getValueHistory('7d', 'daily');

// Get active governance polls
$polls = $client->gcu->getActivePolls();

// Get demo custodian connectors
// GCU demo endpoint (simulated data; no bank partnership implied)
$banks = $client->gcu->getSupportedBanks();
```

### Webhooks

```php
// Create a webhook
$webhook = $client->webhooks->create(
    'Transaction Updates',
    'https://your-app.com/webhooks',
    ['transaction.created', 'transaction.completed'],
    ['X-Custom-Header' => 'value'],  // Optional headers
    'your-webhook-secret'             // Optional secret
);

// List webhooks
$webhooks = $client->webhooks->list();

// Get webhook details
$webhook = $client->webhooks->get('webhook-uuid');

// Update webhook
$webhook = $client->webhooks->update('webhook-uuid', [
    'name' => 'New Name',
    'is_active' => false
]);

// Delete webhook
$client->webhooks->delete('webhook-uuid');

// Get delivery history
$deliveries = $client->webhooks->getDeliveries('webhook-uuid');

// Get available events
$events = $client->webhooks->getEvents();

// Verify a webhook signature (static method; see below)
$isValid = \FinAegis\Resources\Webhooks::verifySignature(
    $rawBody,
    $signatureHeader,
    $secret
);
```

### Baskets

```php
// Get basket information
$basket = $client->baskets->get('GCU');

// Get basket value history
$history = $client->baskets->getHistory('GCU', '30d', 'daily');

// Create custom basket
$basket = $client->baskets->create(
    'MYBASKET',
    'My Custom Basket',
    ['USD' => 0.5, 'EUR' => 0.3, 'GBP' => 0.2]
);

// Compose basket units from the account's assets (demo). The amount is a whole number of basket units.
$result = $client->baskets->compose('account-uuid', 'GCU', 1000);

// Decompose basket units back into the underlying assets (demo)
$result = $client->baskets->decompose('account-uuid', 'GCU', 500);
```

## Error Handling

```php
use FinAegis\Exceptions\{
    FinAegisException,
    ValidationException,
    AuthenticationException,
    AuthorizationException,
    NotFoundException,
    RateLimitException,
    NetworkException
};

try {
    $account = $client->accounts->get('invalid-uuid');
} catch (NotFoundException $e) {
    echo "Account not found: " . $e->getMessage() . "\n";
} catch (ValidationException $e) {
    echo "Validation error: " . $e->getMessage() . "\n";
    print_r($e->getErrors());
} catch (RateLimitException $e) {
    echo "Rate limit exceeded. Retry after {$e->getRetryAfter()} seconds\n";
} catch (AuthenticationException $e) {
    echo "Authentication failed: " . $e->getMessage() . "\n";
} catch (NetworkException $e) {
    echo "Network error: " . $e->getMessage() . "\n";
} catch (FinAegisException $e) {
    echo "API error: " . $e->getMessage() . "\n";
    echo "Status code: " . $e->getStatusCode() . "\n";
}
```

## Working with Models

All API responses are wrapped in model objects that provide convenient getters:

```php
// Account model
$account = $client->accounts->get('account-uuid');
echo $account->getUuid() . "\n";
echo $account->getName() . "\n";
echo $account->getBalance() . "\n";
echo $account->getStatus() . "\n";

if ($account->isActive()) {
    echo "Account is active\n";
} elseif ($account->isFrozen()) {
    echo "Account is frozen\n";
} elseif ($account->isClosed()) {
    echo "Account is closed\n";
}

// Access raw attributes
$rawData = $account->toArray();
$jsonString = $account->toJson();
```

## Pagination

```php
// Paginated responses
$accounts = $client->accounts->list($page = 1, $perPage = 50);

echo "Page {$accounts->currentPage} of {$accounts->lastPage}\n";
echo "Total accounts: {$accounts->total}\n";

// Check if more pages exist
if ($accounts->hasMorePages()) {
    $nextPage = $client->accounts->list($accounts->currentPage + 1, $perPage);
}

// Iterate through all pages
$page = 1;
$allAccounts = [];

do {
    $response = $client->accounts->list($page, 50);
    foreach ($response->data as $account) {
        $allAccounts[] = $account;
    }
    $page++;
} while ($page <= $response->lastPage);

echo "Total accounts collected: " . count($allAccounts) . "\n";
```

## Advanced Usage

### Custom Logger

```php
use Monolog\Logger;
use Monolog\Handler\StreamHandler;

$logger = new Logger('finaegis');
$logger->pushHandler(new StreamHandler('finaegis.log', Logger::DEBUG));

$client = new Client('your-api-key', [
    'environment' => 'production',
    'logger' => $logger
]);
```

### Custom Requests

```php
// Make custom API requests
$response = $client->request('GET', '/custom-endpoint', [
    'query' => ['key' => 'value']
]);

$response = $client->request('POST', '/custom-endpoint', [
    'json' => ['data' => 'value']
]);
```

### Webhook Signature Verification

Each webhook delivery carries an `X-Webhook-Signature` header with the value `sha256=<hex>`. The hex part is the HMAC-SHA256 of the raw request body, keyed with the webhook secret. `Webhooks::verifySignature()` checks it in constant time and returns false for a missing or malformed header.

Check the raw body exactly as it arrived, before you decode it.

```php
use FinAegis\Resources\Webhooks;

// In your webhook handler
$payload = file_get_contents('php://input');
$signature = $_SERVER[Webhooks::SIGNATURE_SERVER_KEY] ?? null;  // HTTP_X_WEBHOOK_SIGNATURE

if (!Webhooks::verifySignature($payload, $signature, 'your-secret')) {
    http_response_code(401);
    exit('Invalid signature');
}

// Process webhook
$data = json_decode($payload, true);
echo "Received {$data['event']} event\n";
```

## Examples

### Complete Payment Flow

```php
function processPayment($client, $fromAccountId, $toAccountId, $amountUsd) {
    try {
        // Balances come back in cents; the transfer amount goes in dollars.
        // $amountUsd is a decimal string such as '25.50'.
        $amountCents = (int) bcmul($amountUsd, '100', 0);
        
        // Check sender balance
        $balances = $client->accounts->getBalances($fromAccountId);
        $usdBalance = null;
        
        foreach ($balances['data']['balances'] as $balance) {
            if ($balance['asset_code'] === 'USD') {
                $usdBalance = $balance;
                break;
            }
        }
        
        if (!$usdBalance || $usdBalance['balance'] < $amountCents) {
            throw new \Exception("Insufficient balance");
        }
        
        // Create transfer
        $transfer = $client->transfers->create(
            $fromAccountId,
            $toAccountId,
            $amountUsd,
            'USD',
            "Payment on " . date('Y-m-d H:i:s')
        );
        
        echo "Transfer completed: {$transfer->getUuid()}\n";
        return $transfer;
        
    } catch (\Exception $e) {
        echo "Payment failed: " . $e->getMessage() . "\n";
        throw $e;
    }
}
```

### Monitor Account Activity

```php
function monitorAccountActivity($client, $accountId) {
    // Get recent transactions
    $transactions = $client->accounts->getTransactions($accountId, 1, 10);
    
    echo "Recent transactions for account {$accountId}:\n";
    foreach ($transactions->data as $tx) {
        $sign = $tx->getType() === 'deposit' ? '+' : '-';
        $amount = $tx->getAmount() / 100;
        echo "{$tx->created_at}: {$sign}\${$amount} - {$tx->getStatus()}\n";
    }
    
    // Get recent transfers
    $transfers = $client->accounts->getTransfers($accountId, 1, 10);
    
    echo "\nRecent transfers:\n";
    foreach ($transfers->data as $transfer) {
        $amount = $transfer->getAmount() / 100;
        if ($transfer->getFromAccount() === $accountId) {
            echo "{$transfer->created_at}: Sent \${$amount} to {$transfer->getToAccount()}\n";
        } else {
            echo "{$transfer->created_at}: Received \${$amount} from {$transfer->getFromAccount()}\n";
        }
    }
}
```

### Currency Exchange

```php
function exchangeCurrency($client, $accountId, $fromCurrency, $toCurrency, $amount) {
    // Get exchange rate
    $rate = $client->exchangeRates->get($fromCurrency, $toCurrency);
    echo "Exchange rate: 1 {$fromCurrency} = {$rate->getRate()} {$toCurrency}\n";
    
    // Calculate conversion
    $conversion = $client->exchangeRates->convert($fromCurrency, $toCurrency, $amount);
    echo "Converting {$amount} {$fromCurrency} = {$conversion['to_amount']} {$toCurrency}\n";
    
    // Perform the exchange (assuming you have an exchange endpoint)
    // This is just an example - actual implementation may vary
    return $conversion;
}
```

## Testing

```bash
# Run tests
composer test

# Run static analysis
composer phpstan

# Run code style checks
composer phpcs

# Fix code style issues
composer phpcbf
```

## License

This SDK is licensed under the Apache License 2.0. The full text is in the [LICENSE](LICENSE) file.
