"""
Webhook signature verification.

The platform sends ``X-Webhook-Signature: sha256=<hex>``, the HMAC-SHA256 of
the raw body keyed with the webhook secret.
"""

import hashlib
import hmac

from finaegis import WEBHOOK_SIGNATURE_HEADER, verify_webhook_signature
from finaegis.resources.webhooks import WebhooksResource

SECRET = 'whsec_test_secret'
PAYLOAD = '{"event":"transfer.completed","data":{"uuid":"t-1","amount":"25.00"}}'


def platform_signature(payload: str, secret: str) -> str:
    """The header value as the platform builds it (WebhookService::generateSignature)."""
    return 'sha256=' + hmac.new(secret.encode(), payload.encode(), hashlib.sha256).hexdigest()


def test_names_the_header_the_platform_sends():
    assert WEBHOOK_SIGNATURE_HEADER == 'X-Webhook-Signature'


def test_accepts_the_sha256_prefixed_header():
    assert verify_webhook_signature(PAYLOAD, platform_signature(PAYLOAD, SECRET), SECRET)


def test_accepts_the_raw_body_as_bytes():
    assert verify_webhook_signature(PAYLOAD.encode(), platform_signature(PAYLOAD, SECRET), SECRET)


def test_accepts_the_bare_hex_digest():
    bare = platform_signature(PAYLOAD, SECRET)[len('sha256='):]
    assert verify_webhook_signature(PAYLOAD, bare, SECRET)


def test_refuses_a_changed_body():
    signature = platform_signature(PAYLOAD, SECRET)
    assert not verify_webhook_signature(PAYLOAD.replace('25.00', '2500.00'), signature, SECRET)


def test_refuses_a_signature_made_with_another_secret():
    assert not verify_webhook_signature(PAYLOAD, platform_signature(PAYLOAD, 'other'), SECRET)


def test_refuses_a_missing_or_malformed_signature_or_secret():
    assert not verify_webhook_signature(PAYLOAD, None, SECRET)
    assert not verify_webhook_signature(PAYLOAD, '', SECRET)
    assert not verify_webhook_signature(PAYLOAD, 'sha256=', SECRET)
    assert not verify_webhook_signature(PAYLOAD, 'sha256=abc', SECRET)
    assert not verify_webhook_signature(PAYLOAD, platform_signature(PAYLOAD, SECRET), '')


def test_is_also_available_on_the_webhooks_resource():
    assert WebhooksResource.verify_signature(PAYLOAD, platform_signature(PAYLOAD, SECRET), SECRET)
