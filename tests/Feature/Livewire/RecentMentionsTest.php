<?php

use App\Models\Item;
use Livewire\Livewire;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Project;
use App\Livewire\RecentMentions;

test('recent mentions show public comments but hide private notes from regular users', function () {
    $author = createUser(['name' => 'Alex Bouma', 'role' => UserRole::Admin]);
    $item = Item::factory()->create();
    createAndLoginUser(['name' => 'Bob Customer']);

    Comment::factory()->for($item)->for($author)->create(['content' => '@bob-customer public answer']);
    Comment::factory()->for($item)->for($author)->create(['content' => '@bob-customer secret note', 'private' => true]);

    Livewire::test(RecentMentions::class)
        ->assertSee('public answer')
        ->assertDontSee('secret note');
});

test('recent mentions show private notes to staff', function (UserRole $role) {
    $author = createUser(['name' => 'Alex Bouma', 'role' => UserRole::Admin]);
    createAndLoginUser(['name' => 'Jane Doe', 'role' => $role]);

    Comment::factory()->for(Item::factory())->for($author)->create([
        'content' => '@jane-doe secret note',
        'private' => true,
    ]);

    Livewire::test(RecentMentions::class)->assertSee('secret note');
})->with([
    'admin' => UserRole::Admin,
    'employee' => UserRole::Employee,
]);

test('recent mentions hide comments on items a regular user cannot open', function (Closure $item) {
    $author = createUser(['name' => 'Alex Bouma', 'role' => UserRole::Admin]);
    createAndLoginUser(['name' => 'Bob Customer']);

    Comment::factory()->for($item())->for($author)->create(['content' => '@bob-customer internal answer']);

    Livewire::test(RecentMentions::class)->assertDontSee('internal answer');
})->with([
    'private item' => fn () => Item::factory()->create(['private' => true]),
    'item in a private project' => fn () => Item::factory()->for(Project::factory()->private())->create(),
]);
