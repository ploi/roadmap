<div>
    <h3 class="mb-3">{{ trans('items.create') }}</h3>

    @if(!auth()->check())
        <div class="text-primary-500 hover:text-primary-700">
            <a href="{{ route('login', ['intended' => route('projects.boards.show', [$project, $board])]) }}">{{ trans('items.login_to_submit_item') }}</a>
        </div>
    @elseif(auth()->user()->needsToVerifyEmail())
        <div class="text-primary-500 hover:text-primary-700">
            <a href="{{ route('verification.notice') }}">{{ trans('auth.verify-notice') }}</a>
        </div>
    @else
        <form wire:submit="submit" class="space-y-5">
            {{ $this->form }}

            <x-filament::button wire:click="submit">
                {{ trans('items.create') }}
            </x-filament::button>
        </form>
    @endif
</div>
