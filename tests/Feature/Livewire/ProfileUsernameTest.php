<?php

use Livewire\Livewire;
use App\Livewire\Profile;

test('a username of another user is rejected regardless of letter case', function (string $username) {
    createUser(['name' => 'Jane Doe']);
    $user = createAndLoginUser(['name' => 'Bob Customer']);

    Livewire::test(Profile::class)
        ->fillForm(['username' => $username], 'form')
        ->call('submit')
        ->assertHasFormErrors(['username' => 'unique'], 'form');

    expect($user->fresh()->username)->toBe('bob-customer');
})->with(['jane-doe', 'Jane-Doe']);

test('a free username is saved in lowercase', function () {
    $user = createAndLoginUser(['name' => 'Bob Customer']);

    Livewire::test(Profile::class)
        ->fillForm(['username' => 'Bobby'], 'form')
        ->call('submit')
        ->assertHasNoFormErrors([], 'form');

    expect($user->fresh()->username)->toBe('bobby');
});
