<?php

use App\Livewire\My;
use App\Models\Item;
use App\Models\Vote;
use Livewire\Livewire;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Changelog;

test('voted items only show items the user voted on', function (string $modelType) {
    $user = createAndLoginUser();
    $votedItem = Item::factory()->create(['title' => 'Voted item']);
    $otherItem = Item::factory()->create(['title' => 'Other item']);

    Vote::query()->forceCreate(['user_id' => $user->id, 'model_type' => Item::class, 'model_id' => $votedItem->id]);
    Vote::query()->forceCreate(['user_id' => $user->id, 'model_type' => $modelType, 'model_id' => $otherItem->id]);

    Livewire::test(My::class, ['type' => 'voted'])
        ->assertSee('Voted item')
        ->assertDontSee('Other item');
})->with([
    'vote on a comment with the same id' => Comment::class,
    'vote on a changelog with the same id' => Changelog::class,
]);

test('voted and commented items hide items that a regular user cannot open', function (string $type, UserRole $role, bool $isVisible) {
    $user = createAndLoginUser(['role' => $role]);
    $items = [
        Item::factory()->create(['title' => 'Private item', 'private' => true]),
        Item::factory()->for(Project::factory()->private())->create(['title' => 'Item in private project']),
        Item::factory()->create(['title' => 'Public item']),
    ];

    foreach ($items as $item) {
        Vote::query()->forceCreate(['user_id' => $user->id, 'model_type' => Item::class, 'model_id' => $item->id]);
        Comment::factory()->for($item)->for($user)->create();
    }

    $component = Livewire::test(My::class, ['type' => $type])->assertSee('Public item');

    foreach (['Private item', 'Item in private project'] as $title) {
        $isVisible ? $component->assertSee($title) : $component->assertDontSee($title);
    }
})->with(['voted', 'commentedOn'])->with([
    'user' => [UserRole::User, false],
    'employee' => [UserRole::Employee, true],
]);
