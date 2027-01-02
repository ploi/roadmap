<?php

use App\Models\Item;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\Project;
use Illuminate\Support\Facades\Notification;
use App\Notifications\Item\ItemUpdatedNotification;

function createSubscriber(Item $item, array $attributes = []): User
{
    $subscriber = createUser($attributes);

    $item->votes()->forceCreate(['user_id' => $subscriber->id, 'subscribed' => true]);

    return $subscriber;
}

test('subscribers are notified when an item they can open changes', function () {
    Notification::fake();

    $item = Item::factory()->for(Project::factory())->create()->fresh();
    $subscriber = createSubscriber($item);

    $item->update(['pinned' => true]);

    Notification::assertSentToTimes($subscriber, ItemUpdatedNotification::class, 1);
});

test('only staff subscribers are notified about an item that regular users cannot open', function (Closure $changes) {
    Notification::fake();

    $item = Item::factory()->for(Project::factory())->create()->fresh();
    $subscriber = createSubscriber($item);
    $employee = createSubscriber($item, ['role' => UserRole::Employee]);

    // Load the current project, a moved item must be checked against its new project.
    $item->load('project')->update($changes());

    Notification::assertNotSentTo($subscriber, ItemUpdatedNotification::class);
    Notification::assertSentToTimes($employee, ItemUpdatedNotification::class, 1);
})->with([
    'made private' => fn () => ['private' => true],
    'moved to a private project' => fn () => ['project_id' => Project::factory()->private()->create()->id],
]);
