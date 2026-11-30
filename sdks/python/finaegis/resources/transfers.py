"""
Transfers resource for the FinAegis SDK
"""

from typing import Optional
from ..types import Transfer
from .base import Amount, BaseResource, _amount


class TransfersResource(BaseResource):
    """Manage transfers in the FinAegis platform."""
    
    def create(
        self,
        from_account: str,
        to_account: str,
        amount: Amount,
        asset_code: str = 'USD',
        reference: Optional[str] = None,
        workflow_enabled: bool = True,
        idempotency_key: Optional[str] = None
    ) -> Transfer:
        """
        Create a new transfer.
        
        The request carries an Idempotency-Key, so a retry does not create a
        second transfer. Pass idempotency_key to choose the key yourself, for
        example to repeat the same transfer safely after a restart.
        
        Args:
            from_account: Source account UUID
            to_account: Destination account UUID
            amount: Amount in major units of the asset, for example '25.50'
                for 25.50 US dollars. A string or a Decimal keeps every digit exact.
            asset_code: Asset code (default: USD)
            reference: Optional reference for the transfer
            workflow_enabled: Whether to enable workflow processing
            idempotency_key: Optional Idempotency-Key for this transfer
            
        Returns:
            Transfer object
        """
        data = {
            'from_account': from_account,
            'to_account': to_account,
            'amount': _amount(amount),
            'asset_code': asset_code,
            'workflow_enabled': workflow_enabled
        }
        if reference:
            data['reference'] = reference
            
        response = self._post('/transfers', data, idempotency_key)
        return Transfer.from_dict(response['data'])
    
    def get(self, uuid: str) -> Transfer:
        """
        Get transfer details.
        
        Args:
            uuid: Transfer UUID
            
        Returns:
            Transfer object
        """
        response = self._get(f'/transfers/{uuid}')
        return Transfer.from_dict(response['data'])