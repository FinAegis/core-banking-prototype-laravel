<?php

declare(strict_types=1);

/*
 * PATCH /api/v1/users/profile lets a signed-in person change the name the app
 * shows. Only the name changes: the email and other fields are ignored.
 */

use App\Models\User;
use Laravel\Sanctum\Sanctum;

it('changes the name and returns it', function (): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => 'Marija Jonaitė'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Marija Jonaitė');

    expect($user->fresh()?->name)->toBe('Marija Jonaitė');
});

it('trims spaces and joins repeated spaces', function (): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => "  Jonas    Petraitis \t"])
        ->assertOk()
        ->assertJsonPath('data.name', 'Jonas Petraitis');

    expect($user->fresh()?->name)->toBe('Jonas Petraitis');
});

it('never changes the email', function (): void {
    $user = User::factory()->create(['name' => 'Old Name', 'email' => 'keep@example.com']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => 'New Name', 'email' => 'other@example.com'])
        ->assertOk();

    expect($user->fresh()?->email)->toBe('keep@example.com');
});

it('refuses an empty, too long or control-character name', function (mixed $name): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => $name])
        ->assertStatus(422)
        ->assertJsonValidationErrors('name');

    expect($user->fresh()?->name)->toBe('Old Name');
})->with([
    'missing'            => [null],
    'only spaces'        => ['   '],
    'too long'           => [str_repeat('a', 121)],
    'line break'         => ["Jonas\nPetraitis"],
    'direction override' => ["Jonas\u{202E}sianoJ"],
    'not a string'       => [['Jonas']],
]);

it('saves a name without invisible characters', function (): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => "Jonas\u{200B}"])->assertOk();

    expect($user->fresh()?->name)->toBe('Jonas');
});

it('accepts a name of exactly 120 characters', function (): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read', 'write', 'delete']);

    $this->patchJson('/api/v1/users/profile', ['name' => str_repeat('a', 120)])->assertOk();

    expect($user->fresh()?->name)->toBe(str_repeat('a', 120));
});

it('needs a signed-in person', function (): void {
    $this->patchJson('/api/v1/users/profile', ['name' => 'Someone'])->assertUnauthorized();
});

it('needs a token that may write', function (): void {
    $user = User::factory()->create(['name' => 'Old Name']);
    Sanctum::actingAs($user, ['read']);

    $this->patchJson('/api/v1/users/profile', ['name' => 'New Name'])->assertForbidden();

    expect($user->fresh()?->name)->toBe('Old Name');
});
