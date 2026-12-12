<?php

namespace App\Providers;

use App\Models\Label;
use App\Models\TaskField;
use App\Models\TaskList;
use App\Models\TaskRule;
use App\Models\TaskStatus;
use App\Models\TaskTemplate;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Observers\AuditedSetup;
use App\Services\AuditLog;
use App\Services\InfoDot\TasksSummary;
use App\Services\InfoDot\TasksWorkReceiver;
use App\Support\EssentialCron;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Contracts\WorkReceiver;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Jetstream\Events\TeamMemberAdded;
use Laravel\Jetstream\Events\TeamMemberRemoved;
use Laravel\Jetstream\Events\TeamMemberUpdated;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Work contract 0.4: InfoDot process steps become tasks here (POST /api/connect/v1/work).
        $this->app->bind(WorkReceiver::class, TasksWorkReceiver::class);
        $this->app->bind(SummaryProvider::class, TasksSummary::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        EssentialCron::listen();

        foreach ([Label::class, TaskField::class, TaskList::class, TaskRule::class, TaskStatus::class, TaskTemplate::class] as $model) {
            $model::observe(AuditedSetup::class);
        }
        Event::listen(TeamMemberAdded::class, fn ($event) => AuditLog::record($event->team, 'member', 'Added '.$event->user->name.' to the team'));
        Event::listen(TeamMemberRemoved::class, fn ($event) => AuditLog::record($event->team, 'member', 'Removed '.$event->user->name.' from the team'));
        Event::listen(TeamMemberUpdated::class, fn ($event) => AuditLog::record($event->team, 'member', 'Changed the role of '.$event->user->name.' to '.($event->user->teamRole($event->team)?->name ?? 'a new role')));

        // EA-4 (A-05): the company's name, and an invitation ending (accepted or cancelled: the row is gone either way).
        Team::updated(function (Team $team) {
            if ($team->wasChanged('name') && ! $team->personal_team) {
                AuditLog::record($team, 'changed', 'Renamed the team from "'.$team->getOriginal('name').'" to "'.$team->name.'"');
            }
        });
        TeamInvitation::deleted(fn (TeamInvitation $invitation) => AuditLog::record($invitation->team_id, 'member', 'The invitation for '.$invitation->email.' ended (accepted or cancelled)'));

        // EA-4 (A-03): who signed in, who was refused, who signed out, and security changes to an account, from where.
        Event::listen(Login::class, fn (Login $event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'signin', $event->user->name.' signed in') : null);
        Event::listen(Logout::class, fn (Logout $event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'signin', $event->user->name.' signed out') : null);
        Event::listen(Failed::class, function (Failed $event) {
            if ($event->user instanceof User && ($team = $event->user->currentTeam ?? $event->user->allTeams()->first())) {
                AuditLog::record($team, 'signin', 'A sign-in to the account of '.$event->user->name.' was refused', 'Unknown person');
            }
        });
        Event::listen(TwoFactorAuthenticationEnabled::class, fn ($event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'security', $event->user->name.' turned on two-factor sign-in') : null);
        Event::listen(TwoFactorAuthenticationConfirmed::class, fn ($event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'security', $event->user->name.' confirmed two-factor sign-in') : null);
        Event::listen(TwoFactorAuthenticationDisabled::class, fn ($event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'security', $event->user->name.' turned off two-factor sign-in') : null);
        Event::listen(PasswordUpdatedViaController::class, fn ($event) => $event->user instanceof User ? AuditLog::forPerson($event->user, 'security', $event->user->name.' changed their password') : null);

        // /up answered 200 whenever PHP booted, even with the database down. The framework dispatches DiagnosingHealth
        // before it renders the page: a failing query turns the answer into a 500 (the exception text is never shown).
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));

        $by = fn (Request $request) => $request->user()?->getAuthIdentifier() ?? $request->ip();
        // Every page and form of the signed-in app.
        RateLimiter::for('app', fn (Request $request) => Limit::perMinute(300)->by('app:'.$by($request)));
        // Livewire's round trips: every click and keystroke that talks to the server, and dragging is many of them.
        RateLimiter::for('livewire', fn (Request $request) => Limit::perMinute(900)->by('lw:'.$by($request)));

        Livewire::setUpdateRoute(fn ($handle) => Route::post('/livewire/update', $handle)->middleware(['web', 'throttle:livewire']));
    }
}
