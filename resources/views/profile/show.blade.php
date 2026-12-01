<x-app-layout title="Profile">
    <div class="page">
        <div class="page-head">
            <div>
                <h1>Profile</h1>
                <p>Your details, sign-in security and your data.</p>
            </div>
        </div>
        <div>
            @if (Laravel\Fortify\Features::canUpdateProfileInformation())
                @livewire('profile.update-profile-information-form')

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::updatePasswords()))
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.update-password-form')
                </div>

                <x-section-border />
            @endif

            @if (Laravel\Fortify\Features::canManageTwoFactorAuthentication())
                <div class="mt-10 sm:mt-0">
                    @livewire('profile.two-factor-authentication-form')
                </div>

                <x-section-border />
            @endif

            <div class="mt-10 sm:mt-0">
                @livewire('profile.logout-other-browser-sessions-form')
            </div>

            <x-section-border />

            <div class="mt-10 sm:mt-0">
                <x-action-section>
                    <x-slot name="title">{{ __('Your data') }}</x-slot>
                    <x-slot name="description">{{ __('A copy of what Dot.Tasks holds about you.') }}</x-slot>
                    <x-slot name="content">
                        <div class="max-w-xl text-sm text-[var(--muted)]">
                            {{ __('Your profile, your teams and roles, the tasks you made or hold, your comments and your notification choices, as one JSON file.') }}
                        </div>
                        <div class="mt-5">
                            <a class="btn" href="{{ route('profile.data-export') }}" download>{{ __('Download my data') }}</a>
                        </div>
                    </x-slot>
                </x-action-section>
            </div>

            @if (Laravel\Jetstream\Jetstream::hasAccountDeletionFeatures())
                <x-section-border />

                <div class="mt-10 sm:mt-0">
                    @livewire('profile.delete-user-form')
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
