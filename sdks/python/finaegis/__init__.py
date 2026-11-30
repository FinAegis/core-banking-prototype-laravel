"""
FinAegis Python SDK

Official Python SDK for the FinAegis API.
"""

__version__ = "1.0.3"

from .client import FinAegis
from .signature import WEBHOOK_SIGNATURE_HEADER, verify_webhook_signature
from .exceptions import (
    FinAegisError,
    AuthenticationError,
    NotFoundError,
    ValidationError,
    RateLimitError,
    ServerError,
)
from .types import (
    Account,
    Transaction,
    Transfer,
    Asset,
    Basket,
    ExchangeRate,
    Webhook,
    GCUInfo,
)

__all__ = [
    "FinAegis",
    "WEBHOOK_SIGNATURE_HEADER",
    "verify_webhook_signature",
    "FinAegisError",
    "AuthenticationError",
    "NotFoundError",
    "ValidationError",
    "RateLimitError",
    "ServerError",
    "Account",
    "Transaction",
    "Transfer",
    "Asset",
    "Basket",
    "ExchangeRate",
    "Webhook",
    "GCUInfo",
]