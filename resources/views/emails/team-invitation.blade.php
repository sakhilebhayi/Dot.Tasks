@component('mail::message')
# {{ __('Join :team on Dot.Tasks', ['team' => $invitation->team->name]) }}

{{ __(':team uses Dot.Tasks to plan and track its work, and you have been asked to join.', ['team' => $invitation->team->name]) }}

@if (Laravel\Fortify\Features::enabled(Laravel\Fortify\Features::registration()))
{{ __('New to Dot.Tasks? Create your account first, then come back to this email and accept.') }}

@component('mail::button', ['url' => route('register')])
{{ __('Create your account') }}
@endcomponent

{{ __('Already have an account? Accept here:') }}
@else
{{ __('Sign in with your InfoDot account and accept:') }}
@endif

@component('mail::button', ['url' => $acceptUrl])
{{ __('Accept the invitation') }}
@endcomponent

{{ __('Not expecting this? You can ignore it: nothing happens unless you accept.') }}
@endcomponent
