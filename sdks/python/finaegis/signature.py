"""
Webhook signature verification for the FinAegis SDK.
"""

import hashlib
import hmac
from typing import Optional, Union

#: The HTTP header that carries the signature of a webhook delivery.
WEBHOOK_SIGNATURE_HEADER = 'X-Webhook-Signature'

_PREFIX = 'sha256='


def verify_webhook_signature(
    payload: Union[str, bytes],
    signature: Optional[str],
    secret: str,
) -> bool:
    """
    Check the signature of a webhook delivery.

    The platform signs the raw request body with HMAC-SHA256 and the webhook
    secret, and sends ``X-Webhook-Signature: sha256=<hex>``. Pass the raw body
    exactly as it arrived (before any JSON parsing), the header value and the
    secret. The bare hex digest is accepted too. The comparison runs in
    constant time.

    Args:
        payload: The raw request body, as bytes or text (text is UTF-8 encoded).
        signature: The value of the X-Webhook-Signature header.
        secret: The webhook secret.

    Returns:
        True when the signature matches the body and the secret.
    """
    if not signature or not secret:
        return False

    received = signature.strip().lower()
    if received.startswith(_PREFIX):
        received = received[len(_PREFIX):]
    if not received:
        return False

    body = payload.encode('utf-8') if isinstance(payload, str) else payload
    expected = hmac.new(secret.encode('utf-8'), body, hashlib.sha256).hexdigest()

    return hmac.compare_digest(expected, received)
