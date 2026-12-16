<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

function registerPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Asha',
        'email' => 'asha@example.com',
        'password' => 'a-long-password',
        'password_confirmation' => 'a-long-password',
        'workspace_name' => 'Asha Studio',
    ], $overrides);
}

function makeUser(string $email = 'asha@example.com', string $password = 'a-long-password'): User
{
    return User::create(['name' => 'Asha', 'email' => $email, 'password' => $password]);
}

it('registers a user with a first workspace and gives back a token that works', function () {
    $response = $this->postJson('/api/register', registerPayload())->assertCreated();
    $token = $response->json('token');

    $this->withToken($token)->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'asha@example.com')
        ->assertJsonPath('data.workspaces.0.name', 'Asha Studio')
        ->assertJsonPath('data.workspaces.0.role', 'owner');
});

it('refuses to register an email that is already taken', function () {
    makeUser();

    $this->postJson('/api/register', registerPayload())
        ->assertStatus(422)
        ->assertJsonValidationErrors('email');
});

it('refuses a short password or one that was not confirmed', function () {
    $this->postJson('/api/register', registerPayload(['password' => 'short', 'password_confirmation' => 'short']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    $this->postJson('/api/register', registerPayload(['password_confirmation' => 'different-password']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');
});

it('never stores the password as plain text', function () {
    $this->postJson('/api/register', registerPayload())->assertCreated();

    $user = User::where('email', 'asha@example.com')->first();
    expect($user->password)->not->toBe('a-long-password')
        ->and(Hash::check('a-long-password', $user->password))->toBeTrue();
});

it('logs in with the right password and gives a token that expires', function () {
    $user = makeUser();

    $this->postJson('/api/login', ['email' => 'ASHA@example.com', 'password' => 'a-long-password'])
        ->assertOk()
        ->assertJsonStructure(['token']);

    expect($user->tokens()->count())->toBe(1)
        ->and($user->tokens()->first()->expires_at)->not->toBeNull();
});

it('gives the same answer for a wrong password and an unknown email', function () {
    makeUser();

    $wrongPassword = $this->postJson('/api/login', ['email' => 'asha@example.com', 'password' => 'nope-nope-nope']);
    $unknownEmail = $this->postJson('/api/login', ['email' => 'ghost@example.com', 'password' => 'nope-nope-nope']);

    $wrongPassword->assertStatus(422);
    $unknownEmail->assertStatus(422);
    expect($unknownEmail->json('errors.email.0'))->toBe($wrongPassword->json('errors.email.0'));
});

it('slows down someone who keeps guessing passwords', function () {
    makeUser();

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/login', ['email' => 'asha@example.com', 'password' => "wrong-guess-{$attempt}"])
            ->assertStatus(422);
    }

    $this->postJson('/api/login', ['email' => 'asha@example.com', 'password' => 'a-long-password'])
        ->assertStatus(429); // even the right password is refused while locked out
});

it('needs a token to see who you are', function () {
    $this->getJson('/api/me')->assertUnauthorized();
});

it('logout deletes only the token that was used', function () {
    $user = makeUser();
    $first = $user->createToken('laptop')->plainTextToken;
    $user->createToken('phone');

    $this->withToken($first)->postJson('/api/logout')->assertNoContent();

    expect($user->tokens()->count())->toBe(1)
        ->and($user->tokens()->first()->name)->toBe('phone');
});

it('lets a signed-in user create another workspace and become its owner', function () {
    $user = makeUser();
    Sanctum::actingAs($user);

    $this->postJson('/api/workspaces', ['name' => 'Second Studio'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Second Studio')
        ->assertJsonPath('data.role', 'owner');

    expect($user->workspaces()->count())->toBe(1);
});

it('tells the client each workspace slug, which is what the X-Workspace header needs', function () {
    $token = $this->postJson('/api/register', registerPayload())->json('token');

    $this->withToken($token)->getJson('/api/me')
        ->assertOk()
        ->assertJsonStructure(['data' => ['workspaces' => [['id', 'name', 'slug', 'role']]]]);
});