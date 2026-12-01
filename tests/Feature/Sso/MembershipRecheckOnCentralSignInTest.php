<?php

namespace Tests\Feature\Sso;

use App\Models\Team;
use App\Models\User;
use App\Sso\TasksProvisioner;
use Dot\SsoClient\Tests\Support\FakeIdp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** EA-1 S-02: the central (OIDC) sign-in re-checks each company membership with InfoDot, failing safe. */
class MembershipRecheckOnCentralSignInTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = '5f0c3d4e-1111-4a2b-9c3d-000000000001';

    private const COMPANY = '5f0c3d4e-2222-4a2b-9c3d-000000000002';

    private const URL = 'https://infodot.test/api/ecosystem/companies/*';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ecosystem.infodot.secret' => 'platform-secret',
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
        ]);
    }

    /** @return array{0: User, 1: Team} */
    private function memberOfCompany(string $role = 'editor'): array
    {
        $owner = User::factory()->withPersonalTeam()->create();
        $company = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $person = User::factory()->withPersonalTeam()->create();
        $person->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $company->users()->attach($person, ['role' => $role]);
        $person->switchTeam($company);

        return [$person->fresh(), $company];
    }

    private function answer(mixed $member): void
    {
        Http::fake([self::URL => Http::response(['contract' => 2, 'company' => ['uuid' => self::COMPANY, 'personal' => false], 'platforms' => [], 'member' => $member])]);
    }

    public function test_someone_removed_at_infodot_loses_the_company_on_central_sign_in(): void
    {
        [$person, $company] = $this->memberOfCompany();
        $this->answer(null);

        app(TasksProvisioner::class)->afterSignIn($person, ['sub' => self::PERSON, 'email' => $person->email, 'name' => $person->name]);

        $this->assertFalse($person->fresh()->belongsToTeam($company));
        $this->assertNotSame($company->id, $person->fresh()->current_team_id);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'member='.self::PERSON) && $request->hasHeader('Authorization', 'Bearer platform-secret'));
    }

    public function test_a_demotion_at_infodot_is_applied(): void
    {
        [$person, $company] = $this->memberOfCompany('admin');
        $this->answer(['role' => 'viewer']);

        app(TasksProvisioner::class)->afterSignIn($person, ['sub' => self::PERSON, 'email' => $person->email, 'name' => $person->name]);

        $this->assertSame('viewer', $person->fresh()->teamRole($company)->key);
    }

    public function test_infodot_unreachable_changes_nothing_and_does_not_throw(): void
    {
        [$person, $company] = $this->memberOfCompany();
        Http::fake([self::URL => fn () => throw new ConnectionException('down')]);

        app(TasksProvisioner::class)->afterSignIn($person, ['sub' => self::PERSON, 'email' => $person->email, 'name' => $person->name]);

        $this->assertTrue($person->fresh()->belongsToTeam($company));
        $this->assertSame('editor', $person->fresh()->teamRole($company)->key);
    }

    public function test_an_older_infodot_without_the_member_answer_changes_nothing(): void
    {
        [$person, $company] = $this->memberOfCompany();
        Http::fake([self::URL => Http::response(['company' => ['uuid' => self::COMPANY], 'platforms' => []])]);

        app(TasksProvisioner::class)->afterSignIn($person, ['sub' => self::PERSON, 'email' => $person->email, 'name' => $person->name]);

        $this->assertTrue($person->fresh()->belongsToTeam($company));
    }

    public function test_the_whole_oidc_sign_in_applies_the_recheck(): void
    {
        [$person, $company] = $this->memberOfCompany();
        $person->forceFill(['email_verified_at' => now()])->save();
        $idp = (new FakeIdp)->install();
        config(['dotsso.provisioner' => TasksProvisioner::class, 'dotsso.enabled' => true]);
        Mail::fake();
        $this->answer(null);

        $response = $this->get('/sso/login')->assertRedirect();
        $authorize = FakeIdp::authorizeParams($response->headers->get('Location'));
        $code = $idp->approve($authorize, ['sub' => self::PERSON, 'email' => $person->email, 'name' => $person->name]);
        $this->get('/sso/callback?'.http_build_query(['code' => $code, 'state' => $authorize['state']]))->assertRedirect();

        $this->assertAuthenticatedAs($person);
        $this->assertFalse($person->fresh()->belongsToTeam($company));
    }
}
