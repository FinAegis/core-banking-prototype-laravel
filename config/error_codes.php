<?php

/**
 * Plan B Commercial v1.3.0 error code registry.
 *
 * Every code emitted by Plan B endpoints MUST be registered here. Codes
 * must match `/^ERR_[A-Z]+_\d{3}$/` (enforced by a contract test). HTTP
 * status is mapped at this level, never inferred from the code suffix
 * (avoids the `ERR_QUOTE_410` confusion called out in the original §0.2).
 *
 * Use App\Support\ErrorResponse::make($code) to emit.
 *
 * @see docs/archive/BACKEND_HANDOVER_PLAN_B_COMMERCIAL.md §0.2 (Errors)
 * @see docs/archive/BACKEND_HANDOVER_PLAN_B_REVIEW_DELTAS.md Q15.3
 *
 * @return array<string, array{http: int, description: string}>
 */

declare(strict_types=1);

return [
    // ─── Cross-cutting (validation, idempotency, currency) ─────────────────
    'ERR_VALIDATION_001'  => ['http' => 422, 'description' => 'Idempotency-Key header is required for this endpoint.'],
    'ERR_VALIDATION_002'  => ['http' => 422, 'description' => 'Money field is malformed.'],
    'ERR_VALIDATION_003'  => ['http' => 422, 'description' => 'Idempotency-Key has invalid format.'],
    'ERR_IDEMPOTENCY_409' => ['http' => 409, 'description' => 'Same Idempotency-Key presented with a different request body.'],
    'ERR_CUR_001'         => ['http' => 400, 'description' => 'Currency must be EUR in v1.3.x.'],

    // ─── Subscription (deltas Q14, Q17) ────────────────────────────────────
    'ERR_SUB_001' => ['http' => 422, 'description' => 'Invalid receipt.'],
    'ERR_SUB_002' => ['http' => 409, 'description' => 'Already subscribed via different store.'],
    'ERR_SUB_003' => ['http' => 403, 'description' => 'Trial already used.'],
    'ERR_SUB_004' => ['http' => 422, 'description' => 'Withdrawal consent missing or stale.'],
    'ERR_SUB_005' => ['http' => 409, 'description' => 'Live incomplete checkout session for user; recovery URL provided.'],
    'ERR_SUB_006' => ['http' => 422, 'description' => 'Annual to monthly downgrade is not offered.'],
    'ERR_SUB_007' => ['http' => 409, 'description' => 'Cross-source subscription conflict — another store already has an active subscription for this user.'],
    // Slice 2 — IAP family-sharing + stale-receipt cases are emitted as
    // ERR_SUB_002 with a `conflict.kind` discriminator (family_sharing_unsupported,
    // stale_receipt) so mobile can switch on a single field. The dedicated
    // ERR_SUB_008 / ERR_SUB_009 codes were dropped 2026-05-14 after the mobile
    // contract review (subscriptionConflict.ts:14 enum is the source of truth).
    'ERR_SUB_010' => ['http' => 409, 'description' => 'Cancellation must occur at originating store (Apple/Google).'],

    // ─── Quote / Pricing (deltas Q2, Q3 — codes stay ERR_QUOTE_* per Backend-Q4) ──
    // ERR_QUOTE_* codes: used at redemption time (consumed by submit/checkout/deposit).
    // ERR_QUO_*   codes: used at quote issuance / lookup time.
    'ERR_QUOTE_001' => ['http' => 410, 'description' => 'Quote expired.'],
    'ERR_QUOTE_002' => ['http' => 409, 'description' => 'Submitted payload does not match quoted userOp hash.'],
    // Registered in companion hotfix PR fix(plan-b): error code registry #1041
    'ERR_QUO_002' => ['http' => 409, 'description' => 'Quote already consumed.'],
    // Registered in slice 3 (Pricing quote endpoint)
    'ERR_QUO_001' => ['http' => 404, 'description' => 'Quote not found.'],
    'ERR_QUO_005' => ['http' => 429, 'description' => 'Quote rate limit exceeded. Try again shortly.'],
    'ERR_QUO_006' => ['http' => 403, 'description' => 'KYC level insufficient for ramp operations.'],
    'ERR_QUO_007' => ['http' => 403, 'description' => 'Destination address is blocked.'],
    'ERR_QUO_008' => ['http' => 400, 'description' => 'Insufficient balance for swap source asset.'],

    // ─── Fee resolver ──────────────────────────────────────────────────────
    'ERR_FEE_001' => ['http' => 500, 'description' => 'Fee tier could not be resolved.'],

    // ─── Exports (deltas Q13) ─────────────────────────────────────────────
    'ERR_EXP_001' => ['http' => 429, 'description' => 'Export rate limit exceeded.'],
    'ERR_EXP_002' => ['http' => 410, 'description' => 'Export artifact has been purged.'],
    'ERR_EXP_003' => ['http' => 500, 'description' => 'Export job failed.'],

    // ─── Cue queue (slice 4) ──────────────────────────────────────────────
    'ERR_CUE_001' => ['http' => 404, 'description' => 'Cue not found or does not belong to the authenticated user.'],

    // ─── Card waitlist deposit (slice 5) ───────────────────────────────────
    'ERR_CARDS_001' => ['http' => 404, 'description' => 'User is not on the card waitlist.'],
    'ERR_CARDS_002' => ['http' => 409, 'description' => 'User already has an active card waitlist deposit.'],
    'ERR_CARDS_003' => ['http' => 404, 'description' => 'No active card waitlist deposit found to cancel.'],
    'ERR_CARDS_004' => ['http' => 409, 'description' => 'Deposit state conflict — already shipped or cancellation already in progress.'],
    'ERR_CARDS_005' => ['http' => 422, 'description' => 'Invalid return URL — not in the configured allow-list.'],
    'ERR_CARDS_006' => ['http' => 409, 'description' => 'Quote kind is not card_waitlist_deposit.'],

    // ─── FinCard cardholder / KYC (Phase 2) ────────────────────────────────
    // User-facing descriptions stay brand-neutral (no partner name) — the app
    // branches on the code and can override the copy.
    'ERR_CARDS_007' => ['http' => 403, 'description' => 'Identity verification is required before you can create a card.'],
    'ERR_CARDS_008' => ['http' => 409, 'description' => 'Your identity verification is still under review.'],
    'ERR_CARDS_009' => ['http' => 409, 'description' => 'A card profile already exists for your account.'],
    'ERR_CARDS_010' => ['http' => 422, 'description' => 'Your country is not supported for card issuance.'],
    'ERR_CARDS_011' => ['http' => 422, 'description' => 'Document upload failed or the document type is not accepted.'],
    'ERR_CARDS_012' => ['http' => 502, 'description' => 'We could not verify your details right now. Please try again later.'],

    // ─── FinCard funding (Phase 3) ─────────────────────────────────────────
    'ERR_CARDS_013' => ['http' => 502, 'description' => 'Funding is temporarily unavailable. Please try again later.'],
    'ERR_CARDS_014' => ['http' => 422, 'description' => 'That deposit coin is not supported.'],

    // ─── FinCard card lifecycle (Phase 4) ──────────────────────────────────
    'ERR_CARDS_015' => ['http' => 404, 'description' => 'Card not found.'],
    'ERR_CARDS_016' => ['http' => 502, 'description' => 'The card operation could not be completed right now. Please try again later.'],
    'ERR_CARDS_017' => ['http' => 422, 'description' => 'Insufficient balance for this operation.'],
    'ERR_CARDS_018' => ['http' => 422, 'description' => 'No card product was specified and no default is configured.'],

    // ─── Card waitlist deposit switch ──────────────────────────────────────
    'ERR_CARDS_019' => ['http' => 503, 'description' => 'Card waitlist deposits are not available.'],

    // ─── FinCard funding account precondition (open / top-up) ──────────────
    'ERR_CARDS_020' => ['http' => 409, 'description' => 'Your card account is not set up. Add funds to your card account first.'],

    // ─── API registration switch (config/registration.php) ────────────────
    // `error.reason` carries REGISTRATION_CLOSED / INVITATION_REQUIRED.
    'ERR_REG_001' => ['http' => 403, 'description' => 'New account registration is currently closed.'],
    'ERR_REG_002' => ['http' => 403, 'description' => 'Registration is by invitation only. Use the email address and link from your invitation.'],
    // Signed-in account whose email address is not verified
    // (AUTH_REQUIRE_VERIFIED_EMAIL, App\Http\Middleware\EnsureVerifiedEmail).
    // `error.reason` carries EMAIL_NOT_VERIFIED.
    'ERR_REG_003' => ['http' => 403, 'description' => 'Verify your email address before you use this account.'],

    // ─── Password sign-in switch (auth.password_login_enabled) ─────────────
    // Password login and password reset are off; sign in with the Privy
    // email code. `error.reason` carries PASSWORD_LOGIN_DISABLED or
    // PASSWORD_RESET_DISABLED.
    'ERR_AUTH_008' => ['http' => 403, 'description' => 'Signing in with a password is turned off. Sign in with the code we send to your email.'],
    'ERR_AUTH_009' => ['http' => 403, 'description' => 'This account is blocked. Contact support.'],

    // ─── Generic relayer sponsorship (SponsorshipRequestValidator) ────────
    // REST POST /api/v1/relayer/sponsor; GraphQL sponsorTransaction returns
    // the same messages as errors.
    'ERR_RELAYER_300' => ['http' => 404, 'description' => 'Transaction sponsorship is not available.'],
    'ERR_RELAYER_301' => ['http' => 403, 'description' => 'The sender must be a smart account or wallet address registered to your account on this network.'],
    'ERR_RELAYER_302' => ['http' => 422, 'description' => 'Only USDC/USDT transfers from your smart account can be sponsored.'],
    'ERR_RELAYER_303' => ['http' => 422, 'description' => 'Sponsored transactions are not available on this network.'],
    'ERR_RELAYER_304' => ['http' => 422, 'description' => 'The init code does not match the deployment data of your smart account.'],
    'ERR_RELAYER_305' => ['http' => 429, 'description' => "You've reached today's sponsored transaction limit. It resets at 00:00 UTC."],
    'ERR_RELAYER_306' => ['http' => 429, 'description' => 'Sponsored transactions are temporarily paused. Please try again later.'],

    // ─── SMS (POST /api/v1/sms/send) ───────────────────────────────────────
    'ERR_SMS_001' => ['http' => 429, 'description' => 'The daily SMS sending limit has been reached. Please try again after 00:00 UTC.'],

    // ─── Card freeze placed by staff or the issuer (owner cannot lift it) ──
    // POST /api/v1/cards/fincard/{cardId}/unfreeze.
    'ERR_CARDS_021' => ['http' => 403, 'description' => 'This card was frozen by our support team. Only they can unfreeze it.'],

    // ─── Provider-neutral card onboarding (/api/v1/cards/*) ─────────────────
    'ERR_CARDS_022' => ['http' => 403, 'description' => 'Cards are not available for your account yet.'],
    'ERR_CARDS_023' => ['http' => 422, 'description' => 'Cards are not available for this nationality or country yet.'],
    'ERR_CARDS_024' => ['http' => 409, 'description' => 'Finish the earlier steps of the card setup first.'],
    'ERR_CARDS_025' => ['http' => 409, 'description' => 'This card still holds money, so it cannot be cancelled. Spend the money on the card first.'],
    'ERR_CARDS_026' => ['http' => 409, 'description' => 'You already have a card.'],
    'ERR_CARDS_027' => ['http' => 503, 'description' => 'Top-ups are not available yet.'],
    'ERR_CARDS_028' => ['http' => 422, 'description' => 'The amount is outside the allowed range.'],
    'ERR_CARDS_029' => ['http' => 422, 'description' => 'This network is not supported for top-ups.'],
    'ERR_CARDS_030' => ['http' => 409, 'description' => 'This card cannot be topped up.'],
    'ERR_CARDS_031' => ['http' => 409, 'description' => 'Another top-up is still in progress.'],
    'ERR_CARDS_032' => ['http' => 409, 'description' => 'This top-up can no longer be changed.'],
    'ERR_CARDS_033' => ['http' => 404, 'description' => 'No verification code is waiting.'],

    // ─── Card withdrawals: money from the card back to the user's wallet ───
    'ERR_CARDS_034' => ['http' => 503, 'description' => 'Sending money from your card to your wallet is not available yet.'],
    'ERR_CARDS_035' => ['http' => 422, 'description' => 'The amount is outside the allowed range.'],
    'ERR_CARDS_036' => ['http' => 422, 'description' => 'This network is not supported for sending money to your wallet.'],
    'ERR_CARDS_037' => ['http' => 409, 'description' => 'Your wallet has no address on this network yet. Open your wallet once and try again.'],
    'ERR_CARDS_038' => ['http' => 409, 'description' => 'Money cannot be sent from this card right now.'],
    'ERR_CARDS_039' => ['http' => 409, 'description' => 'Another money transfer for your card is still in progress.'],
    'ERR_CARDS_040' => ['http' => 422, 'description' => 'The card does not hold enough money for this amount.'],
    'ERR_CARDS_041' => ['http' => 422, 'description' => 'The code is not correct.'],
    'ERR_CARDS_042' => ['http' => 410, 'description' => 'The code has expired. Ask for a new code.'],
    'ERR_CARDS_043' => ['http' => 409, 'description' => 'Too many wrong codes. Our support team will contact you.'],
    'ERR_CARDS_044' => ['http' => 429, 'description' => "You have reached today's limit for sending money from your card."],
    'ERR_CARDS_045' => ['http' => 409, 'description' => 'This wallet address was added recently. You can send money to it after the waiting time.'],
    'ERR_CARDS_046' => ['http' => 409, 'description' => 'This transfer is not waiting for a code.'],
    'ERR_CARDS_047' => ['http' => 429, 'description' => 'Please wait before asking for a new code.'],
    'ERR_CARDS_048' => ['http' => 422, 'description' => 'This card is not offered.'],
    'ERR_CARDS_049' => ['http' => 422, 'description' => 'The PIN must be 6 digits. It cannot have the same digit three times in a row, or three digits in a row that go up or down, such as 123, 890 or 321.'],
    'ERR_CARDS_050' => ['http' => 503, 'description' => 'Setting a card PIN is not available yet.'],
    'ERR_CARDS_051' => ['http' => 422, 'description' => 'This PIN was not accepted. Choose another PIN. If it happens again, contact support.'],
    'ERR_CARDS_052' => ['http' => 429, 'description' => 'You have tried to change the PIN too many times. Try again in an hour.'],

    // SEPA credit transfers
    'ERR_SEPA_001'     => ['http' => 422, 'description' => 'The IBAN is not valid.'],
    'ERR_SEPA_002'     => ['http' => 422, 'description' => 'The amount must be more than zero, with at most two decimals.'],
    'ERR_SEPA_003'     => ['http' => 422, 'description' => 'There is not enough money in the account.'],
    'ERR_SEPA_004'     => ['http' => 422, 'description' => 'This account holds no euro. SEPA payments are sent in euro only.'],
    'ERR_SEPA_005'     => ['http' => 404, 'description' => 'This payment was not found.'],
    'ERR_SEPA_006'     => ['http' => 404, 'description' => 'This account was not found.'],
    'ERR_SEPA_007'     => ['http' => 422, 'description' => 'This account is frozen, so no payment can be sent from it.'],
    'ERR_SEPA_008'     => ['http' => 422, 'description' => 'This amount is above the limit for instant payments.'],
    'ERR_SEPA_009'     => ['http' => 422, 'description' => 'The payee\'s name does not match this IBAN. Check the name, or confirm that you want to send the payment anyway.'],
    'ERR_SEPA_010'     => ['http' => 422, 'description' => 'This payment cannot be sent. Please contact support.'],
    'ERR_SEPA_011'     => ['http' => 422, 'description' => 'Payments cannot be checked right now. Please try again in a few minutes.'],
    'ERR_SEPA_012'     => ['http' => 422, 'description' => 'A SEPA payment needs the account to pay from and an Idempotency-Key header.'],
    'ERR_SEPA_013'     => ['http' => 422, 'description' => 'The payee\'s name or BIC is not valid. The name can have up to 70 characters. A BIC has 8 or 11 letters and digits.'],
    'ERR_SEPA_014'     => ['http' => 422, 'description' => 'SEPA payments are stopped for this account while a compliance check is open. Please contact support.'],
    'ERR_SEPA_015'     => ['http' => 403, 'description' => 'Complete the identity check before you use SEPA payments.'],
    'ERR_SEPA_016'     => ['http' => 403, 'description' => 'SEPA payments open for a business once we have checked its owners and managers. Please contact support to send the company documents.'],
    'ERR_SEPA_017'     => ['http' => 403, 'description' => 'Tell us the country where you live before you use SEPA payments.'],
    'ERR_SEPA_018'     => ['http' => 403, 'description' => 'SEPA payments are not available on this account. European Union rules do not allow them for citizens and residents of Russia, or for companies registered there. The rules do not apply to citizens of the European Union, the European Economic Area or Switzerland, or to people with a residence permit there. If one of these applies to you, contact support with the document.'],
    'ERR_SEPA_019'     => ['http' => 422, 'description' => 'The country where you live is already recorded. Contact support to change it.'],
    'ERR_FINVENTI_001' => ['http' => 422, 'description' => 'This kind of payment is not available.'],
    'ERR_FINVENTI_002' => ['http' => 422, 'description' => 'The creditor identifier is not valid.'],
    'ERR_FINVENTI_003' => ['http' => 422, 'description' => 'The mandate details are not valid. A mandate needs its reference of up to 35 characters, the date it was signed, and whether the collection is the first, a recurring, the last or a one-off one.'],
    'ERR_FINVENTI_004' => ['http' => 422, 'description' => 'The collection cannot settle on this date. Choose a banking day of the euro payment system, from the earliest possible day up to 14 days ahead.'],
    'ERR_FINVENTI_005' => ['http' => 422, 'description' => 'This currency cannot be sent by SWIFT from this account.'],
    'ERR_FINVENTI_006' => ['http' => 422, 'description' => 'The payee details are not complete. A SWIFT transfer needs the payee\'s name, account, country and town.'],
    'ERR_FINVENTI_007' => ['http' => 422, 'description' => 'Your address is missing. A SWIFT transfer needs the country and town from your identity check.'],
    'ERR_FINVENTI_008' => ['http' => 422, 'description' => 'This payment cannot be changed in its current state.'],
];
