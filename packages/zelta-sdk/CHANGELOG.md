# Changelog

All notable changes to `finaegis/payment-sdk` are documented here.

## [1.1.0] - 2026-12-02

### Changed (breaking)
- `autoPay` is now off by default, in `PaymentConfig` and in the Laravel config (`zelta.auto_pay`). Set it to `true` explicitly to pay 402 responses automatically.
- With `autoPay` on, a ceiling is required: `maxAmountPerPayment` for x402 (atomic units) or `maxAmountCentsPerPayment` for MPP (cents). Without one, the `ZeltaClient` constructor throws `InvalidArgumentException`.

### Added
- `allowedNetworks` and `allowedPayTo` limit which networks and recipients are paid.
- `PaymentPolicyViolationException` reports a refused payment with its amount, network, recipient and reason. It extends `PaymentRequiredException`. Nothing is signed when it is thrown.
- `PolicyAwarePaymentHandlerInterface`. The built-in x402, MPP and auto-detect handlers implement it. A custom handler must implement it to be used with `autoPay`.

### Upgrading
Code that relied on automatic payment must now set `autoPay: true` and a ceiling, for example `maxAmountPerPayment: '1000000'` for at most 1 USDC per payment.
