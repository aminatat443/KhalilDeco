<?php

use App\Http\Middleware\CheckBlockedIp;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Services\OrderService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    $this->withoutMiddleware(CheckBlockedIp::class);

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->timestamp('email_verified_at')->nullable();
        $table->string('password');
        $table->rememberToken();
        $table->string('role')->default('client');
        $table->unsignedBigInteger('role_id')->nullable();
        $table->boolean('is_active')->default(true);
        $table->timestamp('last_login_at')->nullable();
        $table->timestamps();
    });

    Schema::create('personal_access_tokens', function (Blueprint $table) {
        $table->id();
        $table->morphs('tokenable');
        $table->text('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
    });
});

afterEach(function () {
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('users');
});

function mockGoogleProfile(string $email = 'google@example.com'): object
{
    $profile = Mockery::mock();
    $profile->shouldReceive('getEmail')->andReturn($email);
    $profile->shouldReceive('getName')->andReturn('Google Client');
    $profile->shouldReceive('getNickname')->andReturn(null);

    $provider = Mockery::mock();
    $provider->shouldReceive('user')->andReturn($profile);

    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    return $provider;
}

test('Google callback issues a Sanctum token for the React popup only', function () {
    config(['cors.allowed_origins' => ['https://shop.example.netlify.app']]);
    $this->mock(OrderService::class, fn ($mock) => $mock->shouldReceive('syncGuestOrders')->once());
    mockGoogleProfile();

    $this->withSession(['google_frontend_auth' => true])
        ->get('/auth/google/callback')
        ->assertOk()
        ->assertViewHas('success', true)
        ->assertViewHas('targetOrigin', 'https://shop.example.netlify.app')
        ->assertViewHas('token', fn ($token) => is_string($token) && $token !== '')
        ->assertViewHas('user', fn ($user) => $user['email'] === 'google@example.com');

    $this->assertDatabaseCount('personal_access_tokens', 1);
    expect(User::where('email', 'google@example.com')->first()->last_login_at)->not->toBeNull();
});

test('legacy Google callback keeps its same-origin bridge without issuing an API token', function () {
    $this->mock(OrderService::class, fn ($mock) => $mock->shouldReceive('syncGuestOrders')->once());
    mockGoogleProfile();

    $this->withSession(['google_frontend_auth' => false])
        ->get('/auth/google/callback')
        ->assertOk()
        ->assertViewHas('success', true)
        ->assertViewHas('targetOrigin', 'http://localhost')
        ->assertViewHas('token', null)
        ->assertViewHas('user', null);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

test('Google callback refuses disabled accounts without issuing a token', function () {
    User::create([
        'name' => 'Disabled Client',
        'email' => 'disabled@example.com',
        'password' => Hash::make('password'),
        'role' => 'client',
        'is_active' => false,
        'email_verified_at' => now(),
    ]);

    $this->mock(OrderService::class, fn ($mock) => $mock->shouldNotReceive('syncGuestOrders'));
    mockGoogleProfile('disabled@example.com');

    $this->withSession(['google_frontend_auth' => true])
        ->get('/auth/google/callback')
        ->assertOk()
        ->assertViewHas('success', false)
        ->assertViewHas('message', 'Ce compte a été désactivé. Contactez un administrateur.')
        ->assertViewHas('token', null);

    $this->assertDatabaseCount('personal_access_tokens', 0);
});

test('frontend verification links are signed and return to React after validation', function () {
    config(['cors.allowed_origins' => ['https://shop.example.netlify.app']]);
    $user = User::create([
        'name' => 'Verification Client',
        'email' => 'verify@example.com',
        'password' => Hash::make('password'),
        'role' => 'client',
        'is_active' => true,
    ]);

    $verificationUrl = (new VerifyEmailNotification(true))->toMail($user)->actionUrl;
    parse_str(parse_url($verificationUrl, PHP_URL_QUERY) ?: '', $query);

    expect($query['frontend'] ?? null)->toBe('1');
    expect($query['signature'] ?? null)->not->toBeNull();

    $this->get($verificationUrl)
        ->assertRedirect('https://shop.example.netlify.app/?email_verified=1');

    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
