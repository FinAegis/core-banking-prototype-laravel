import * as crypto from 'crypto';

/** The HTTP header that carries the signature of a webhook delivery. */
export const WEBHOOK_SIGNATURE_HEADER = 'X-Webhook-Signature';

const PREFIX = 'sha256=';

/**
 * Checks the signature of a webhook delivery.
 *
 * The platform signs the raw request body with HMAC-SHA256 and the webhook
 * secret, and sends `X-Webhook-Signature: sha256=<hex>`. Pass the raw body
 * exactly as it arrived (before any JSON parsing), the header value and the
 * secret. The comparison runs in constant time.
 */
export function verifyWebhookSignature(
  payload: string | Buffer,
  signature: string | null | undefined,
  secret: string
): boolean {
  if (typeof signature !== 'string' || signature === '' || !secret) {
    return false;
  }

  let received = signature.trim();
  if (received.toLowerCase().startsWith(PREFIX)) {
    received = received.slice(PREFIX.length);
  }
  received = received.toLowerCase();

  const expected = crypto.createHmac('sha256', secret).update(payload).digest('hex');

  if (received.length !== expected.length) {
    return false;
  }

  return crypto.timingSafeEqual(Buffer.from(received, 'utf8'), Buffer.from(expected, 'utf8'));
}
