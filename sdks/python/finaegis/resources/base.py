"""
Base resource class for all API resources
"""

import re
from decimal import Decimal
from typing import TYPE_CHECKING, Dict, Any, Optional, Union

if TYPE_CHECKING:
    from ..client import FinAegis


_DECIMAL = re.compile(r'^-?\d+(\.\d+)?$')

#: A money amount in major units of the asset. Prefer a decimal string such as
#: '25.50' or a Decimal: a float cannot hold every decimal exactly.
Amount = Union[str, Decimal, int, float]


def _amount(amount: Amount) -> Union[str, int, float]:
    """
    Prepare a money amount for the request body.

    A Decimal is sent as its exact decimal string, and a string is sent
    unchanged after a format check. Integers and floats are sent as before.
    """
    if isinstance(amount, bool):
        raise TypeError('Amount must be a number or a decimal string, not a bool')
    if isinstance(amount, Decimal):
        amount = format(amount, 'f')
    if isinstance(amount, str):
        amount = amount.strip()
        if not _DECIMAL.match(amount):
            raise ValueError(f"Amount must be a decimal number such as '25.50', got {amount!r}")
    return amount


class BaseResource:
    """Base class for all API resources."""
    
    def __init__(self, client: 'FinAegis'):
        self.client = client
    
    def _get(self, path: str, params: Optional[Dict[str, Any]] = None) -> Dict[str, Any]:
        """Make a GET request."""
        return self.client.get(path, params=params)
    
    def _post(
        self,
        path: str,
        data: Optional[Dict[str, Any]] = None,
        idempotency_key: Optional[str] = None
    ) -> Dict[str, Any]:
        """Make a POST request. The client adds an Idempotency-Key when none is given."""
        return self.client.post(path, json=data, idempotency_key=idempotency_key)
    
    def _put(self, path: str, data: Optional[Dict[str, Any]] = None) -> Dict[str, Any]:
        """Make a PUT request."""
        return self.client.put(path, json=data)
    
    def _delete(self, path: str) -> Dict[str, Any]:
        """Make a DELETE request."""
        return self.client.delete(path)