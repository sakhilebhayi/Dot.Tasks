<x-action-section>
    <x-slot name="title">
        {{ __('Delete Account') }}
    </x-slot>

    <x-slot name="description">
        {{ __('Permanently delete your account.') }}
    </x-slot>

    <x-slot name="content">
        <div class="max-w-xl text-sm text-[var(--muted)]">
            {{ __('Your account, your private Inbox and any team you own are deleted for good. Boards you made on other teams pass to that team\'s owner, and your comments stay, shown as from a former member. Download your data first if you want a copy.') }}
        </div>

        <div class="mt-5">
            <x-danger-button wire:click="confirmUserDeletion" wire:loading.attr="disabled">
                {{ __('Delete Account') }}
            </x-danger-button>
        </div>

        <!-- Delete User Confirmation Modal -->
        <x-dialog-modal wire:model.live="confirmingUserDeletion">
            <x-slot name="title">
                {{ __('Delete Account') }}
            </x-slot>

            <x-slot name="content">
                @php $byEmail = \App\Livewire\Profile\DeleteUserForm::confirmsWithEmail(auth()->user()); @endphp
                @if ($byEmail)
                    {{ __('Are you sure you want to delete your account? You sign in through InfoDot, so type your email address to confirm. This cannot be undone.') }}

                    <div class="mt-4" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.confirmEmail.focus(), 250)">
                        <x-input type="email" class="mt-1 block w-3/4"
                                    autocomplete="off"
                                    aria-label="{{ __('Your email address') }}"
                                    placeholder="{{ __('Your email address') }}"
                                    x-ref="confirmEmail"
                                    wire:model="confirmEmail"
                                    wire:keydown.enter="deleteUser" />

                        <x-input-error for="confirmEmail" class="mt-2" />
                    </div>
                @else
                    {{ __('Are you sure you want to delete your account? Please enter your password to confirm. This cannot be undone.') }}

                    <div class="mt-4" x-data="{}" x-on:confirming-delete-user.window="setTimeout(() => $refs.password.focus(), 250)">
                        <x-input type="password" class="mt-1 block w-3/4"
                                    autocomplete="current-password"
                                    aria-label="{{ __('Password') }}"
                                    placeholder="{{ __('Password') }}"
                                    x-ref="password"
                                    wire:model="password"
                                    wire:keydown.enter="deleteUser" />

                        <x-input-error for="password" class="mt-2" />
                    </div>
                @endif
            </x-slot>

            <x-slot name="footer">
                <x-secondary-button wire:click="$toggle('confirmingUserDeletion')" wire:loading.attr="disabled">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-danger-button class="ms-3" wire:click="deleteUser" wire:loading.attr="disabled">
                    {{ __('Delete Account') }}
                </x-danger-button>
            </x-slot>
        </x-dialog-modal>
    </x-slot>
</x-action-section>
