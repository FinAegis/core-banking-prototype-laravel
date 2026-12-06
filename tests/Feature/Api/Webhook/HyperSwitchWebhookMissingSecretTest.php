<?php

declare(strict_types=1);

// Without HYPERSWITCH_WEBHOOK_SECRET the webhook is refused outside local and
// testing. While HyperSwitch is switched off that is expected, so a scanner
// hitting the URL must not write an error line each time. While it is on, a
// missing secret is a real setup mistake and stays an error.
beforeEach(function (): void {
    config(['hyperswitch.webhook_secret' => '']);
    app()->detectEnvironment(fn () => 'production');
});

afterEach(function (): void {
    app()->detectEnvironment(fn () => 'testing');
});

it('refuses the webhook without an error line while HyperSwitch is off', function (): void {
    config(['hyperswitch.enabled' => false]);
    $log = Illuminate\Support\Facades\Log::spy();

    $this->postJson('/api/webhooks/hyperswitch', [])->assertStatus(401);

    $log->shouldNotHaveReceived('error');
});

it('logs an error for a missing secret while HyperSwitch is on', function (): void {
    config(['hyperswitch.enabled' => true]);
    $log = Illuminate\Support\Facades\Log::spy();

    $this->postJson('/api/webhooks/hyperswitch', [])->assertStatus(401);

    $log->shouldHaveReceived('error')->with('HyperSwitch: HYPERSWITCH_WEBHOOK_SECRET is not set; webhook refused')->once();
});
