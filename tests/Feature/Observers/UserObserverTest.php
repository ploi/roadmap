<?php

use App\Models\Item;
use App\Models\Comment;
use Xetaio\Mentions\Models\Mention;

test('deleting a user removes their mentions but keeps the comments of others', function () {
    $author = createUser(['name' => 'Alex Bouma']);
    $kenneth = createUser(['name' => 'Kenneth Wolfs']);
    $dennis = createUser(['name' => 'Dennis Smink']);

    $comment = Comment::factory()->for(Item::factory())->for($author)->create([
        'content' => 'Hey @Kenneth Wolfs and @Dennis Smink',
    ]);

    $kenneth->delete();

    expect($comment->fresh())->not->toBeNull()
        ->and(Mention::query()->pluck('recipient_id')->all())->toEqual([$dennis->id]);
});
