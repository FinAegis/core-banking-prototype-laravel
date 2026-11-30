"""
What the client puts on the wire: the full URL, including the /v2 prefix of
the base URL, the User-Agent and money amounts.
"""

import json
import re
from decimal import Decimal

import pytest

import finaegis
from finaegis import FinAegis


class RecordingSession:
    """Stands in for requests.Session and records each request."""

    def __init__(self):
        self.calls = []
        self.headers = {}

    def request(self, method, url, **kwargs):
        self.calls.append({'method': method, 'url': url, **kwargs})
        return FakeResponse()


class FakeResponse:
    status_code = 200
    ok = True
    headers = {}
    content = b'{"data": {"uuid": "t-1"}}'

    def json(self):
        # Enough fields for both the Transfer and the Transaction model.
        return {'data': {'id': 't-1', 'uuid': 't-1', 'account_uuid': 'a', 'type': 'deposit',
                         'from_account': 'a', 'to_account': 'b', 'amount': '25.50',
                         'asset_code': 'USD', 'status': 'pending', 'created_at': '2026-11-30T10:00:00Z'}}


def client_with(**kwargs):
    client = FinAegis(api_key='test', max_retries=0, **kwargs)
    client.session = RecordingSession()
    return client


def test_sandbox_is_the_public_finaegis_demo():
    client = client_with(environment='sandbox')

    client.get('/gcu/composition')

    assert client.base_url == 'https://finaegis.org/api/v2'
    assert client.session.calls[0]['url'] == 'https://finaegis.org/api/v2/gcu/composition'


def test_production_paths_keep_the_v2_prefix():
    client = client_with()

    client.get('/transfers/t-1')

    assert client.session.calls[0]['url'] == 'https://api.zelta.app/v2/transfers/t-1'


@pytest.mark.parametrize('base_url', ['https://bank.example.test/api/v2', 'https://bank.example.test/api/v2/'])
def test_a_custom_base_url_keeps_its_path(base_url):
    client = client_with(base_url=base_url)

    client.get('accounts')

    assert client.session.calls[0]['url'] == 'https://bank.example.test/api/v2/accounts'


def test_user_agent_carries_the_package_version():
    client = FinAegis(api_key='test')

    assert client.session.headers['User-Agent'] == f'FinAegis-Python-SDK/{finaegis.__version__}'
    assert finaegis.__version__ == '1.0.3'


def test_setup_py_reads_the_same_version():
    import pathlib

    setup_py = (pathlib.Path(__file__).parent.parent / 'setup.py').read_text()
    assert 'version=version' in setup_py
    assert re.search(r'^__version__ = "1\.0\.3"$', (pathlib.Path(finaegis.__file__)).read_text(), re.M)


def test_sends_a_decimal_string_amount_unchanged():
    client = client_with()

    client.transfers.create('acc-1', 'acc-2', '25.50', 'USD')

    assert client.session.calls[0]['json']['amount'] == '25.50'
    # requests serialises the body with json.dumps; the string survives as is.
    assert '"amount": "25.50"' in json.dumps(client.session.calls[0]['json'])


def test_sends_a_decimal_as_its_exact_string():
    client = client_with()

    client.accounts.deposit('acc-1', Decimal('100.10'), 'USD')

    assert client.session.calls[0]['json']['amount'] == '100.10'


def test_refuses_an_amount_that_is_not_a_decimal_number():
    client = client_with()

    with pytest.raises(ValueError):
        client.accounts.withdraw('acc-1', '1e3', 'USD')

    assert client.session.calls == []
