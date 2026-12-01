<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\CreatesApplication;
use Tests\Feature\Concerns\CreatesForecastFixtures;

class P2SecurityBaselineTest extends TestCase
{
    use CreatesApplication;
    use CreatesForecastFixtures;

    private const FIXTURE_PASSWORD = 'Password!12345';

    protected function setUp(): void
    {
        parent::setUp();

        $database = config('database.connections.mysql.database');
        if (config('database.default') !== 'mysql'
            || !is_string($database)
            || ($database !== 'prime_forecast_v3_test' && !preg_match('/^qa_p2_[a-f0-9]{12}$/D', $database))
            || DB::getPdo()->query('SELECT DATABASE()')->fetchColumn() !== $database) {
            throw new \RuntimeException('P2 tests require a dedicated Prime Forecast MySQL test database.');
        }

        DB::beginTransaction();
        $this->beforeApplicationDestroyed(static function (): void {
            DB::rollBack();
        });
    }

    public static function roles(): array
    {
        return [
            'Admin' => ['admin', 1],
            'Team Admin' => ['teamadmin', 2],
            'Sales' => ['user', 3],
        ];
    }

    public function test_admin_can_view_edit_transfer_and_soft_delete_a_project(): void
    {
        $admin = $this->createQaUser(1);
        $team = $this->createQaTeam();
        $destination = $this->createQaTeam();
        $owner = $this->createQaUser(3, [$team]);
        $receiver = $this->createQaUser(3, [$destination]);
        $id = $this->createQaProject($owner, $team);
        $this->actingAs($admin);

        $this->get(route('admin.sales.edit', $id))->assertOk();
        $this->put(route('admin.sales.update', $id), $this->salesUpdatePayload($owner, $team))
            ->assertRedirect(route('admin.dashboard.table'))->assertSessionHas('success');
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'Product_detail' => 'QA Updated Project']);

        $this->post(route('admin.sales.transfer.process', $id), [
            'to_user_id' => $receiver->user_id,
            'to_team_id' => $destination,
            'transfer_reason' => 'P2 fixture reassignment',
        ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'user_id' => $receiver->user_id, 'team_id' => $destination]);

        $this->delete(route('admin.sales.delete', $id))->assertRedirect()->assertSessionHas('success');
        $this->assertSoftDeleted('transactional', ['transac_id' => $id]);
    }

    public function test_team_admin_can_edit_a_project_in_a_managed_team(): void
    {
        $team = $this->createQaTeam();
        $manager = $this->createQaUser(2, [$team]);
        $owner = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($owner, $team);
        $this->actingAs($manager);

        $this->get(route('teamadmin.sales.edit', $id))->assertOk();
        $this->put(route('teamadmin.sales.update', $id), $this->salesUpdatePayload($owner, $team))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'Product_detail' => 'QA Updated Project']);
    }

    public function test_admin_can_transfer_to_another_active_sales_user_in_the_same_team(): void
    {
        $team = $this->createQaTeam();
        $owner = $this->createQaUser(3, [$team]);
        $receiver = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($owner, $team);
        $this->actingAs($this->createQaUser(1))
            ->post(route('admin.sales.transfer.process', $id), [
                'to_user_id' => $receiver->user_id, 'to_team_id' => $team,
            ])->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'user_id' => $receiver->user_id, 'team_id' => $team]);
    }

    public function test_admin_cannot_transfer_to_an_inactive_nonmember_or_current_owner(): void
    {
        $team = $this->createQaTeam();
        $owner = $this->createQaUser(3, [$team]);
        $inactive = $this->createQaUser(3, [$team], false);
        $nonmember = $this->createQaUser(3);
        $id = $this->createQaProject($owner, $team);
        $this->actingAs($this->createQaUser(1));
        foreach ([$inactive, $nonmember, $owner] as $receiver) {
            $this->postJson(route('admin.sales.transfer.process', $id), [
                'to_user_id' => $receiver->user_id, 'to_team_id' => $team,
            ])->assertUnprocessable();
            $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'user_id' => $owner->user_id, 'team_id' => $team]);
            $this->assertDatabaseMissing('transactional_transfer_history', ['transac_id' => $id]);
        }
    }

    public function test_team_admin_cannot_read_or_edit_a_project_outside_managed_teams(): void
    {
        $team = $this->createQaTeam();
        $otherTeam = $this->createQaTeam();
        $manager = $this->createQaUser(2, [$team]);
        $owner = $this->createQaUser(3, [$otherTeam]);
        $id = $this->createQaProject($owner, $otherTeam, ['Product_detail' => 'QA Outside']);
        $this->actingAs($manager);

        $this->assertDenied($this->get(route('teamadmin.sales.edit', $id)));
        $this->assertDenied($this->put(route('teamadmin.sales.update', $id), $this->salesUpdatePayload($owner, $otherTeam)));
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'Product_detail' => 'QA Outside']);
    }

    public function test_sales_can_view_and_edit_own_project_while_on_its_team(): void
    {
        $team = $this->createQaTeam();
        $sales = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($sales, $team, ['updated_at' => now()]);
        $this->actingAs($sales);

        $this->get(route('user.sales.edit', $id))->assertOk();
        $this->getJson(route('user.sales.edit.data', $id))->assertOk();
        $this->putJson(route('user.sales.update.ajax', $id), $this->salesUpdatePayload($sales, $team))
            ->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'Product_detail' => 'QA Updated Project']);

        $otherTeam = $this->createQaTeam();
        $this->assertDenied($this->putJson(route('user.sales.update.ajax', $id), $this->salesUpdatePayload($sales, $otherTeam)));
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'team_id' => $team]);
    }

    public function test_sales_can_create_projects_only_for_a_team_they_belong_to(): void
    {
        $team = $this->createQaTeam();
        $otherTeam = $this->createQaTeam();
        $sales = $this->createQaUser(3, [$team]);
        $this->actingAs($sales);

        $this->post(route('user.sales.store'), $this->salesUpdatePayload($sales, $team))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertDatabaseHas('transactional', ['user_id' => $sales->user_id, 'team_id' => $team, 'Product_detail' => 'QA Updated Project']);

        $this->assertDenied($this->post(route('user.sales.store'), $this->salesUpdatePayload($sales, $otherTeam)));
        $this->assertDatabaseMissing('transactional', ['user_id' => $sales->user_id, 'team_id' => $otherTeam]);
    }

    public function test_sales_cannot_view_or_edit_another_sales_project_even_on_the_same_team(): void
    {
        $team = $this->createQaTeam();
        $sales = $this->createQaUser(3, [$team]);
        $peer = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($peer, $team, ['Product_detail' => 'QA Same Team Peer']);
        $this->actingAs($sales);

        $this->assertDenied($this->get(route('user.sales.edit', $id)));
        $this->assertDenied($this->getJson(route('user.sales.edit.data', $id)));
        $payload = $this->salesUpdatePayload($sales, $team);
        $this->assertDenied($this->put(route('user.sales.update', $id), $payload));
        $this->assertDenied($this->putJson(route('user.sales.update.ajax', $id), $payload));
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'user_id' => $peer->user_id, 'Product_detail' => 'QA Same Team Peer']);
    }

    public function test_sales_can_read_own_project_after_leaving_its_team(): void
    {
        $team = $this->createQaTeam();
        $sales = $this->createQaUser(3, []);
        $id = $this->createQaProject($sales, $team, ['updated_at' => now()]);
        $this->actingAs($sales);

        $this->get(route('user.sales.edit', $id))->assertOk()
            ->assertViewHas('readOnly', true)
            ->assertSee('class="alert alert-warning" role="status"', false)
            ->assertSee('<fieldset disabled>', false);
        $this->getJson(route('user.sales.edit.data', $id))->assertOk()
            ->assertJsonPath('transaction.transac_id', $id);
    }

    public function test_sales_cannot_edit_own_project_after_leaving_its_team_even_with_valid_destination(): void
    {
        $formerTeam = $this->createQaTeam();
        $currentTeam = $this->createQaTeam();
        $sales = $this->createQaUser(3, [$currentTeam]);
        $id = $this->createQaProject($sales, $formerTeam, ['Product_detail' => 'QA Former Team']);
        $this->actingAs($sales);

        $payload = $this->salesUpdatePayload($sales, $currentTeam);
        $form = $this->put(route('user.sales.update', $id), $payload);
        $ajax = $this->putJson(route('user.sales.update.ajax', $id), $payload);
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'team_id' => $formerTeam, 'Product_detail' => 'QA Former Team']);
        $this->assertDenied($form);
        $this->assertDenied($ajax);
    }

    public static function nonAdminRoles(): array
    {
        return array_diff_key(self::roles(), ['Admin' => true]);
    }

    #[DataProvider('roles')]
    public function test_soft_deleted_project_cannot_be_opened_or_updated(string $prefix, int $role): void
    {
        $team = $this->createQaTeam();
        $owner = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($owner, $team, ['Product_detail' => 'QA Deleted']);
        $this->softDeleteProject($id);
        $this->actingAs($role === 3 ? $owner : $this->createQaUser($role, [$team]));

        $this->get(route($prefix.'.sales.edit', $id))->assertNotFound();
        $this->put(route($prefix.'.sales.update', $id), $this->salesUpdatePayload($owner, $team))->assertNotFound();
        $this->assertSoftDeleted('transactional', ['transac_id' => $id, 'Product_detail' => 'QA Deleted']);
    }

    #[DataProvider('nonAdminRoles')]
    public function test_only_admin_can_delete_or_transfer_projects(string $prefix, int $role): void
    {
        $team = $this->createQaTeam();
        $actor = $this->createQaUser($role, [$team]);
        $owner = $role === 3 ? $actor : $this->createQaUser(3, [$team]);
        $receiver = $this->createQaUser(3, [$team]);
        $id = $this->createQaProject($owner, $team);
        $this->actingAs($actor);

        $this->assertDeniedOrRoleRedirect($this->delete(route('admin.sales.delete', $id)), $prefix);
        $this->assertDeniedOrRoleRedirect($this->post(route('admin.sales.transfer.process', $id), [
            'to_user_id' => $receiver->user_id, 'to_team_id' => $team, 'transfer_reason' => 'P2 fixture',
        ]), $prefix);
        $this->assertDatabaseHas('transactional', ['transac_id' => $id, 'user_id' => $owner->user_id, 'team_id' => $team, 'deleted_at' => null]);
        $this->assertDatabaseMissing('transactional_transfer_history', ['transac_id' => $id]);
    }

    #[DataProvider('roles')]
    public function test_enabling_2fa_requires_the_current_password(string $prefix, int $role): void
    {
        $this->assertTwoFactorChange($prefix, $role, true);
    }

    #[DataProvider('roles')]
    public function test_disabling_2fa_requires_the_current_password(string $prefix, int $role): void
    {
        $this->assertTwoFactorChange($prefix, $role, false);
    }

    private function assertTwoFactorChange(string $prefix, int $role, bool $enabled): void
    {
        $user = $this->createQaUser($role);
        $user->forceFill(['two_factor_enabled' => !$enabled])->save();
        $this->actingAs($user);
        $url = route($prefix.'.profile.toggle-2fa');

        $missing = $this->postJson($url, ['enabled' => $enabled]);
        $afterMissing = $user->fresh()->two_factor_enabled;
        $user->refresh();
        $user->forceFill(['two_factor_enabled' => !$enabled])->save();

        $wrong = $this->postJson($url, ['enabled' => $enabled, 'current_password' => 'incorrect-fixture-password']);
        $afterWrong = $user->fresh()->two_factor_enabled;
        $user->refresh();
        $user->forceFill(['two_factor_enabled' => !$enabled])->save();

        $this->postJson($url, ['enabled' => $enabled, 'current_password' => self::FIXTURE_PASSWORD])
            ->assertOk()->assertJsonPath('enabled', $enabled);
        $this->assertSame($enabled, $user->fresh()->two_factor_enabled);
        $this->assertSame([422, !$enabled, 422, !$enabled], [$missing->status(), $afterMissing, $wrong->status(), $afterWrong],
            'A missing or incorrect password must be rejected without updating 2FA.');
    }

    public function test_get_logout_keeps_the_user_signed_in(): void
    {
        $this->actingAs($this->createQaUser(3));
        $response = $this->get(route('logout'));
        $response->assertStatus(405);
        $this->assertAuthenticated();
    }

    public function test_post_logout_requires_a_valid_csrf_token(): void
    {
        $this->actingAs($this->createQaUser(3));
        // Laravel skips CSRF solely while its application environment is testing.
        $this->app->instance('env', 'local');
        $token = 'p2-local-fixture-csrf-token';
        $this->withSession(['_token' => $token, 'p2_session_marker' => true]);

        $this->post(route('logout'))->assertStatus(419);
        $this->assertAuthenticated();
        $this->post(route('logout'), ['_token' => 'incorrect-fixture-token'])->assertStatus(419);
        $this->assertAuthenticated();
        $this->post(route('logout'), ['_token' => $token])->assertRedirect(route('login'))->assertSessionMissing('p2_session_marker');
        $this->assertGuest();
        $this->assertNotSame($token, session()->token());
    }

    public function test_migration_ui_is_inaccessible_by_default(): void
    {
        $this->assertFalse(config('security.migration_ui', false));
        // Inspect middleware on all registered routes, requesting the index only.
        $registered = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => preg_match('#^admin/migration(?:/|$)#', $route->uri()));
        foreach ($registered as $route) {
            $this->assertContains(\App\Http\Middleware\AllowMigrationUi::class, $route->gatherMiddleware());
        }
        $this->actingAs($this->createQaUser(1))->get('/admin/migration')->assertNotFound();
    }

    public function test_production_https_session_cookie_is_secure_http_only_and_same_site(): void
    {
        $originalEnv = $_ENV['APP_ENV'] ?? null;
        $originalServer = $_SERVER['APP_ENV'] ?? null;
        try {
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'production';
            config(['session' => require config_path('session.php')]);
        } finally {
            $_ENV['APP_ENV'] = $originalEnv;
            $_SERVER['APP_ENV'] = $originalServer;
        }
        $this->app->instance('env', 'production');
        $response = $this->get(secure_url('login'))->assertOk();
        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));
        $this->assertNotNull($cookie, 'Expected the session cookie on the login response.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertContains($cookie->getSameSite(), ['lax', 'strict']);
        $this->assertTrue($cookie->isSecure(), 'HTTPS must set the Secure flag on the session cookie.');
    }

    public function test_local_http_session_cookie_supports_login_and_preserves_http_only_and_same_site(): void
    {
        $this->app->instance('env', 'local');
        $response = $this->get('/login')->assertOk();
        $cookie = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));
        $this->assertNotNull($cookie, 'Expected the session cookie on the login response.');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertContains($cookie->getSameSite(), ['lax', 'strict']);
        $this->assertFalse($cookie->isSecure(), 'A Secure cookie cannot be used on the configured local HTTP origin.');
    }

    #[DataProvider('roles')]
    public function test_p1_dashboard_scope_and_quarter(string $prefix, int $role): void
    {
        $team = $this->createQaTeam();
        $otherTeam = $this->createQaTeam();
        $owner = $this->createQaUser(3, [$team]);
        $peer = $this->createQaUser(3, [$team]);
        $outside = $this->createQaUser(3, [$otherTeam]);
        $win = $this->stepLevelId(5);
        foreach ([
            [$owner, $team, 1100, '2031-01-15', false],
            [$peer, $team, 2200, '2031-02-15', false],
            [$outside, $otherTeam, 4400, '2031-03-15', false],
            [$owner, $team, 8800, '2031-01-20', true],
            [$owner, $team, 17600, '2031-04-15', false],
        ] as [$sales, $projectTeam, $amount, $date, $deleted]) {
            $id = $this->createQaProject($sales, $projectTeam, ['product_value' => $amount, 'Step_id' => $win]);
            $this->createQaStep($id, $win, $date);
            DB::transaction(fn () => \App\Services\ProjectStatusService::sync($id));
            if ($deleted) {
                $this->softDeleteProject($id);
            }
        }

        $actor = $role === 3 ? $owner : $this->createQaUser($role, [$team]);
        $response = $this->actingAs($actor)->get(route($prefix.'.dashboard', ['year' => 2031, 'quarter' => 1]))->assertOk();
        $expectedValue = [1 => 7700.0, 2 => 3300.0, 3 => 1100.0][$role];
        $winValue = $role === 3 ? $response->viewData('winForecastData')->Win : $response->viewData('winValue');
        $this->assertSame($expectedValue, (float) $winValue);
        $this->assertReportOnlyCsp($response);

        $html = new \DOMDocument();
        $html->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $xpath = new \DOMXPath($html);
        $logout = $xpath->query('//form[@id="logout-form" and @method="POST"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $logout);
        $this->assertSame(route('logout'), $logout->getAttribute('action'));
        $this->assertSame(1, $xpath->query('.//input[@name="_token" and string-length(@value)>0]', $logout)->length);
    }

    public function test_csp_is_delivered_in_report_only_mode_during_rollout(): void
    {
        $this->assertReportOnlyCsp($this->get('/login')->assertOk());
    }

    private function assertReportOnlyCsp($response): void
    {
        $response->assertHeader('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Content-Security-Policy');
        $policy = $response->headers->get('Content-Security-Policy-Report-Only');
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
    }

    private function assertDenied($response): void
    {
        $this->assertContains($response->status(), [403, 404], 'Expected an authorization denial.');
    }

    private function assertDeniedOrRoleRedirect($response, string $prefix): void
    {
        if ($response->status() === 302) {
            $response->assertRedirect(route($prefix.'.dashboard'));
            return;
        }

        $this->assertDenied($response);
    }
}
