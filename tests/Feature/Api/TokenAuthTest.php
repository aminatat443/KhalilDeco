<?php

use App\Enums\Role;
use App\Http\Middleware\CheckBlockedIp;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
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

test('a valid login issues a bearer token that can be revoked', function () {
    User::create([
        'name' => 'Test Client',
        'email' => 'test@example.com',
        'password' => Hash::make('password'),
        'email_verified_at' => now(),
        'role' => Role::Client,
        'is_active' => true,
    ]);

    $login = $this->postJson('/api/auth/login', [
        'email' => 'test@example.com',
        'password' => 'password',
    ])->assertOk()
        ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'name', 'email', 'role', 'isStaff']]);

    $token = $login->json('token');

    $this->withToken($token)
        ->getJson('/api/auth/me')
        ->assertOk()
        ->assertJsonPath('user.email', 'test@example.com');

    $this->withToken($token)->postJson('/api/auth/logout')->assertOk();

    $this->assertDatabaseCount('personal_access_tokens', 0);
    Auth::forgetGuards();
    $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
});

test('an unverified client cannot obtain an API token', function () {
    User::create([
        'name' => 'Unverified Client',
        'email' => 'unverified@example.com',
        'password' => Hash::make('password'),
        'email_verified_at' => null,
        'role' => Role::Client,
        'is_active' => true,
    ]);

    $this->postJson('/api/auth/login', [
        'email' => 'unverified@example.com',
        'password' => 'password',
    ])->assertUnprocessable()
        ->assertJsonPath('unverified_email', 'unverified@example.com');
});
