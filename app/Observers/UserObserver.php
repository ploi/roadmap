<?php

namespace App\Observers;

use App\Models\User;
use Xetaio\Mentions\Models\Mention;
use App\Jobs\Items\RecalculateItemsVotes;

class UserObserver
{
    public function deleting(User $user)
    {
        dispatch(new RecalculateItemsVotes($user->items()->pluck('id')));

        // The mentions relation on the user returns the comments themselves, which belong to other users.
        Mention::query()
            ->where('recipient_type', User::class)
            ->where('recipient_id', $user->id)
            ->delete();

        $user->votes()->delete();
        $user->comments()->delete();
        $user->userSocials()->delete();
        $user->items()->update(['user_id' => null]);
    }
}
