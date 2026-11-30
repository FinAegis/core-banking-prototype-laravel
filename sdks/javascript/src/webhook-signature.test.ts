import * as crypto from 'crypto';
import { verifyWebhookSignature, WEBHOOK_SIGNATURE_HEADER } from './webhook-signature';
import { Webhooks } from './resources/webhooks';

const secret = 'whsec_test_secret';
const payload = '{"event":"transfer.completed","data":{"uuid":"t-1","amount":"25.00"}}';

/** Builds the header value the platform sends: `sha256=` and the hex HMAC. */
function platformSignature(body: string, key: string): string {
  return 'sha256=' + crypto.createHmac('sha256', key).update(body).digest('hex');
}

describe('verifyWebhookSignature', () => {
  it('names the header the platform sends', () => {
    expect(WEBHOOK_SIGNATURE_HEADER).toBe('X-Webhook-Signature');
  });

  it('accepts the sha256=<hex> header the platform sends', () => {
    expect(verifyWebhookSignature(payload, platformSignature(payload, secret), secret)).toBe(true);
  });

  it('accepts the raw body as a Buffer', () => {
    expect(verifyWebhookSignature(Buffer.from(payload), platformSignature(payload, secret), secret)).toBe(true);
  });

  it('accepts the bare hex digest too', () => {
    const bare = platformSignature(payload, secret).slice('sha256='.length);
    expect(verifyWebhookSignature(payload, bare, secret)).toBe(true);
  });

  it('refuses a changed body', () => {
    const signature = platformSignature(payload, secret);
    expect(verifyWebhookSignature(payload.replace('25.00', '2500.00'), signature, secret)).toBe(false);
  });

  it('refuses a signature made with another secret', () => {
    expect(verifyWebhookSignature(payload, platformSignature(payload, 'other'), secret)).toBe(false);
  });

  it('returns false instead of throwing when the lengths differ', () => {
    expect(verifyWebhookSignature(payload, 'sha256=abc', secret)).toBe(false);
  });

  it('returns false for a missing header or secret', () => {
    expect(verifyWebhookSignature(payload, undefined, secret)).toBe(false);
    expect(verifyWebhookSignature(payload, '', secret)).toBe(false);
    expect(verifyWebhookSignature(payload, platformSignature(payload, secret), '')).toBe(false);
  });

  it('is also available as Webhooks.verifySignature', () => {
    expect(Webhooks.verifySignature(payload, platformSignature(payload, secret), secret)).toBe(true);
  });
});
