<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\Route;
use STS\FilamentImpersonate\Facades\Impersonation;

test('an admin stays signed in as the impersonated user and can return to their own account', function () {
    $admin = createUser(['role' => UserRole::Admin, 'password' => bcrypt('admin-password')]);
    $user = createUser(['password' => bcrypt('user-password')]);

    Route::get('impersonate-test', fn () => Impersonation::enter(auth()->user(), $user, 'web'))->middleware('web');

    $this->post(route('login'), ['email' => $admin->email, 'password' => 'admin-password']);
    $this->get(route('profile'))->assertOk();

    $this->get('impersonate-test')->assertOk();
    auth()->forgetGuards();
    $this->get(route('profile'))->assertOk();
    $this->assertAuthenticatedAs($user);

    $this->get(route('filament-impersonate.leave'))->assertRedirect();
    auth()->forgetGuards();
    $this->get(route('profile'))->assertOk();
    $this->assertAuthenticatedAs($admin);
});
