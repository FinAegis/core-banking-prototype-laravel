# FinAegis Python SDK

Official Python SDK for the FinAegis API.

## Installation

```bash
pip install finaegis
```

## Quick Start

```python
from finaegis import FinAegis

# Initialize the client
client = FinAegis(
    api_key='your-api-key',
    environment='sandbox'  # the public FinAegis demo; use 'production' for Zelta
)

# List accounts
accounts = client.accounts.list()
for account in accounts.data:
    print(f"{account.name}: ${account.balance / 100:.2f}")

# Create a new account
account = client.accounts.create(
    user_uuid='user-uuid',
    name='My Savings Account'  # accounts open empty; fund them with a deposit
)

# Make a transfer
transfer = client.transfers.create(
    from_account='account-uuid-1',
    to_account='account-uuid-2',
    amount='50.25',  # 50.25 US dollars, in major units
    asset_code='USD',
    reference='Payment for services'
)
```

Amounts are in major units of the asset, for example '50.25' for 50.25 US dollars, not cents. Pass the amount as a string or a `Decimal` to keep every digit exact. The client still accepts integers and floats. The API refuses an amount with more decimals than the asset has, such as '10.005' for USD.

## Configuration

### Basic Configuration

```python
client = FinAegis(
    api_key='your-api-key',
    environment='production',  # 'production' | 'sandbox' | 'local'
    timeout=30,  # Request timeout in seconds
    max_retries=3  # Retries after a connection error, a timeout, a 429 or a 5xx; 0 turns them off
)
```

### Environments

The `production` environment sends requests to the Zelta API at `https://api.zelta.app/v2`. The `sandbox` environment sends them to the public FinAegis demo at `https://finaegis.org/api/v2`. The GCU and basket endpoints are demo features, so they answer only on the demo. The `local` environment uses `http://localhost:8000/api/v2`, and `base_url` overrides all three.

### Environment Variables

You can also set your API key via environment variable:

```bash
export FINAEGIS_API_KEY='your-api-key'
```

Then initialize without passing the key:

```python
client = FinAegis(environment='sandbox')
```

## Resources

### Accounts

```python
# List all accounts
accounts = client.accounts.list(page=1, per_page=20)

# Get account details
account = client.accounts.get('account-uuid')

# Get account balances
balances = client.accounts.get_balances('account-uuid')

# Deposit funds
deposit = client.accounts.deposit('account-uuid', '100.00', 'USD')  # 100 US dollars

# Withdraw funds
withdrawal = client.accounts.withdraw('account-uuid', '50.00', 'USD')  # 50 US dollars

# Freeze/unfreeze account
client.accounts.freeze('account-uuid', 'Suspicious activity')
client.accounts.unfreeze('account-uuid', 'Investigation completed')

# Get transaction history
transactions = client.accounts.get_transactions('account-uuid')
```

### Transfers

```python
# Create a transfer
transfer = client.transfers.create(
    from_account='account-uuid-1',
    to_account='account-uuid-2',
    amount='100.00',  # 100 US dollars
    asset_code='USD',
    reference='Invoice #123'
)

# Get transfer details
transfer_details = client.transfers.get('transfer-uuid')
```

### Exchange Rates

```python
# Get exchange rate
rate = client.exchange_rates.get('USD', 'EUR')
print(f"1 USD = {rate.rate} EUR")

# Convert currency
conversion = client.exchange_rates.convert('USD', 'EUR', '100.00')
print(f"${conversion['from_amount']} = €{conversion['to_amount']}")

```

### GCU demo (Global Currency Unit)

> The Global Currency Unit (GCU) is a software demonstration and a reference implementation built with FinAegis. It is not issued, offered or sold to anyone, and it has no monetary value. The GCU and basket endpoints answer only on the demo API, so use the `sandbox` environment for them.

```python
# Get GCU composition
composition = client.gcu.get_composition()
for asset in composition.composition:
    print(f"{asset.asset_code}: {asset.percentage_of_basket}%")

# Get value history
history = client.gcu.get_value_history(period='7d', interval='daily')

# Get active governance polls
polls = client.gcu.get_active_polls()
```

### Webhooks

```python
# Create a webhook
webhook = client.webhooks.create(
    name='Transaction Updates',
    url='https://your-app.com/webhooks',
    events=['transaction.created', 'transaction.completed'],
    secret='your-webhook-secret'
)

# List webhook deliveries
deliveries = client.webhooks.get_deliveries(webhook.uuid)

# Get available events
events = client.webhooks.get_events()
```

### Baskets

```python
# Get basket information
basket = client.baskets.get('GCU')

# Get basket value history
history = client.baskets.get_history('GCU', period='30d')

# Create a custom basket
basket = client.baskets.create(
    code='MYBASKET',
    name='My Custom Basket',
    composition={'USD': 0.5, 'EUR': 0.3, 'GBP': 0.2}
)

# Compose and decompose basket units (demo). The amount is a whole number of basket units.
client.baskets.compose('account-uuid', 'GCU', 1000)
client.baskets.decompose('account-uuid', 'GCU', 500)
```

## Error Handling

```python
from finaegis import FinAegisError, ValidationError, NotFoundError, RateLimitError

try:
    account = client.accounts.get('invalid-uuid')
except NotFoundError as e:
    print(f"Account not found: {e}")
except ValidationError as e:
    print(f"Validation error: {e}")
    print(f"Errors: {e.errors}")
except RateLimitError as e:
    print(f"Rate limit exceeded. Retry after {e.retry_after} seconds")
except FinAegisError as e:
    print(f"API error: {e}")
    print(f"Status code: {e.status_code}")
```

## Type Hints

The SDK provides comprehensive type hints for all methods and responses:

```python
from finaegis import FinAegis, Account, Transfer
from typing import List

def get_high_value_accounts(client: FinAegis, min_balance_cents: int) -> List[Account]:
    """Get all accounts whose balance, in cents, is at least the threshold."""
    accounts = client.accounts.list()
    return [
        account for account in accounts.data
        if account.balance >= min_balance_cents
    ]
```

## Webhook Signature Verification

Each webhook delivery carries an `X-Webhook-Signature` header with the value `sha256=<hex>`. The hex part is the HMAC-SHA256 of the raw request body, keyed with the webhook secret. `verify_webhook_signature()` checks it with `hmac.compare_digest` and returns False for a missing or malformed header.

Check the raw body exactly as it arrived, before you decode it.

```python
import json

from flask import Flask, request
from finaegis import verify_webhook_signature

app = Flask(__name__)

@app.route('/webhooks', methods=['POST'])
def handle_webhook():
    payload = request.get_data()  # raw bytes
    signature = request.headers.get('X-Webhook-Signature', '')
    
    if not verify_webhook_signature(payload, signature, 'your-secret'):
        return 'Invalid signature', 401
    
    # Process webhook
    data = json.loads(payload)
    print(f"Received {data['event']} event")
    
    return 'OK', 200
```

## Advanced Usage

### Custom Requests

```python
# Make custom API requests
response = client.request(
    method='GET',
    path='/custom-endpoint',
    params={'key': 'value'}
)
```

### Pagination

```python
# Iterate through all pages
page = 1
all_accounts = []

while True:
    response = client.accounts.list(page=page, per_page=50)
    all_accounts.extend(response.data)
    
    if page >= response.last_page:
        break
    
    page += 1

print(f"Total accounts: {len(all_accounts)}")
```

### Retry Configuration

```python
# Custom retry configuration
client = FinAegis(
    api_key='your-api-key',
    max_retries=5,  # Increase retries
    timeout=60      # Increase timeout
)
```

### Retries and Idempotency

The client sends a failed request again after a connection error, a timeout, a 5xx or a 429 answer. Every POST carries an `Idempotency-Key` header, and a retry sends the same key. The API then returns the first answer instead of running the call again, so a retried transfer moves money only once.

The client makes a new key for each call. Pass your own key when you may repeat the same call later, for example after your process restarts:

```python
transfer = client.transfers.create(
    from_account='account-uuid-1',
    to_account='account-uuid-2',
    amount='100.00',
    asset_code='USD',
    idempotency_key='order-1234-payout',
)
```

The same key with a different body is refused with HTTP 409. A key must be a UUID, or 16 to 64 letters, digits, dashes or underscores.

## Examples

### Complete Payment Flow

```python
from datetime import datetime
from decimal import Decimal

def process_payment(client: FinAegis, from_account_id: str, to_account_id: str, amount_usd: str):
    """Process a payment between two accounts."""
    try:
        # Balances come back in cents; the transfer amount goes in dollars.
        amount_cents = int(Decimal(amount_usd) * 100)
        
        # Check sender balance
        balances = client.accounts.get_balances(from_account_id)
        usd_balance = next(
            (b for b in balances['balances'] if b['asset_code'] == 'USD'),
            None
        )
        
        if not usd_balance or usd_balance['balance'] < amount_cents:
            raise ValueError("Insufficient balance")
        
        # Create transfer
        transfer = client.transfers.create(
            from_account=from_account_id,
            to_account=to_account_id,
            amount=str(amount_usd),
            asset_code='USD',
            reference=f"Payment on {datetime.now().isoformat()}"
        )
        
        print(f"Transfer completed: {transfer.uuid}")
        return transfer
        
    except Exception as e:
        print(f"Payment failed: {e}")
        raise
```

### Monitoring Account Activity

```python
def monitor_account_activity(client: FinAegis, account_id: str):
    """Monitor recent account activity."""
    # Get recent transactions
    transactions = client.accounts.get_transactions(account_id, per_page=10)
    
    print(f"Recent transactions for account {account_id}:")
    for tx in transactions.data:
        sign = '+' if tx.type == 'deposit' else '-'
        print(f"{tx.created_at}: {sign}${tx.amount / 100:.2f} - {tx.status}")
    
    # Get recent transfers
    transfers = client.accounts.get_transfers(account_id, per_page=10)
    
    print(f"\nRecent transfers:")
    for transfer in transfers.data:
        if transfer.from_account == account_id:
            print(f"{transfer.created_at}: Sent ${transfer.amount / 100:.2f} to {transfer.to_account}")
        else:
            print(f"{transfer.created_at}: Received ${transfer.amount / 100:.2f} from {transfer.from_account}")
```

## License

This SDK is licensed under the Apache License 2.0. The full text is in the [LICENSE](LICENSE) file.
