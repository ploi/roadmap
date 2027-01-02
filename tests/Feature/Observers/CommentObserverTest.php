<?php

use App\Models\Item;
use App\Models\User;
use App\Enums\UserRole;
use App\Models\Comment;
use App\Models\Project;
use App\Notifications\MentionNotification;
use Illuminate\Support\Facades\Notification;
use App\Notifications\CommentHasReplyNotification;
use App\Notifications\Item\ItemHasNewCommentNotification;

test('a mention in a new comment is linked and notifies the mentioned user', function () {
    Notification::fake();

    $author = createUser(['name' => 'Alex Bouma']);
    $kenneth = createUser(['name' => 'Kenneth Wolfs']);

    $comment = Comment::factory()->for(Item::factory())->for($author)->create([
        'content' => 'Hey @Kenneth Wolfs',
    ]);

    expect($comment->refresh()->content)->toBe('Hey [@Kenneth Wolfs](/user/kenneth-wolfs)');

    Notification::assertSentToTimes($kenneth, MentionNotification::class, 1);
});

test('editing a comment only notifies users that are newly mentioned', function () {
    Notification::fake();

    $author = createUser(['name' => 'Alex Bouma']);
    $kenneth = createUser(['name' => 'Kenneth Wolfs']);
    $dennis = createUser(['name' => 'Dennis Smink']);

    $comment = Comment::factory()->for(Item::factory())->for($author)->create([
        'content' => 'Hey @Kenneth Wolfs',
    ]);

    $comment->refresh()->update(['content' => $comment->content . ' and @Dennis Smink']);

    expect($comment->refresh()->content)
        ->toBe('Hey [@Kenneth Wolfs](/user/kenneth-wolfs) and [@Dennis Smink](/user/dennis-smink)');

    Notification::assertSentToTimes($kenneth, MentionNotification::class, 1);
    Notification::assertSentToTimes($dennis, MentionNotification::class, 1);
});

test('replies to a private note are private at any depth', function () {
    $item = Item::factory()->create();
    $note = Comment::factory()->for($item)->for(User::factory())->create(['private' => true]);

    $reply = Comment::factory()->for($item)->for(User::factory())->create(['parent_id' => $note->id]);
    $nestedReply = Comment::factory()->for($item)->for(User::factory())->create(['parent_id' => $reply->id]);

    expect($reply->refresh()->private)->toBeTrue()
        ->and($nestedReply->refresh()->private)->toBeTrue();
});

test('replies to a public comment stay public', function () {
    $item = Item::factory()->create();
    $comment = Comment::factory()->for($item)->for(User::factory())->create();

    $reply = Comment::factory()->for($item)->for(User::factory())->create(['parent_id' => $comment->id]);

    expect($reply->refresh()->private)->toBeFalse();
});

test('mentioning yourself does not notify you', function () {
    Notification::fake();

    $author = createUser(['name' => 'Alex Bouma']);

    Comment::factory()->for(Item::factory())->for($author)->create([
        'content' => 'Note to @Alex Bouma',
    ]);

    Notification::assertNotSentTo($author, MentionNotification::class);
});

test('comments on an item that regular users cannot open only notify staff', function (Closure $item) {
    Notification::fake();

    $item = $item();
    $author = createUser(['name' => 'Alex Bouma', 'role' => UserRole::Admin]);
    $customer = createUser(['name' => 'Bob Customer']);
    $employee = createUser(['name' => 'Jane Doe', 'role' => UserRole::Employee]);

    foreach ([$customer, $employee] as $user) {
        $item->votes()->forceCreate(['user_id' => $user->id, 'subscribed' => true]);

        $comment = Comment::factory()->for($item)->for($user)->createQuietly();

        Comment::factory()->for($item)->for($author)->create([
            'parent_id' => $comment->id,
            'content' => "@{$user->username} internal answer",
        ]);
    }

    Notification::assertNothingSentTo($customer);
    Notification::assertSentTo($employee, MentionNotification::class);
    Notification::assertSentTo($employee, CommentHasReplyNotification::class);
    Notification::assertSentTo($employee, ItemHasNewCommentNotification::class);
})->with([
    'private item' => fn () => Item::factory()->create(['private' => true]),
    'item in a private project' => fn () => Item::factory()->for(Project::factory()->private())->create(),
]);

test('a comment on a public item notifies a mentioned, replied to and subscribed user', function () {
    Notification::fake();

    $item = Item::factory()->for(Project::factory())->create();
    $customer = createUser(['name' => 'Bob Customer']);
    $item->votes()->forceCreate(['user_id' => $customer->id, 'subscribed' => true]);
    $comment = Comment::factory()->for($item)->for($customer)->createQuietly();

    Comment::factory()->for($item)->for(createUser(['name' => 'Alex Bouma']))->create([
        'parent_id' => $comment->id,
        'content' => '@bob-customer answer',
    ]);

    Notification::assertSentTo($customer, MentionNotification::class);
    Notification::assertSentTo($customer, CommentHasReplyNotification::class);
    Notification::assertSentTo($customer, ItemHasNewCommentNotification::class);
});
