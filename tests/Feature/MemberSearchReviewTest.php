<?php

namespace Tests\Feature;

use App\Domain\Membership\MemberService;
use App\Enums\UserType;
use App\Models\Member;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberSearchReviewTest extends TestCase
{
    use RefreshDatabase;

    private function member(string $first, string $last, string $email): Member
    {
        $m = app(MemberService::class)->register(['first_name' => $first, 'last_name' => $last, 'email' => $email]);
        app(MemberService::class)->approve($m);

        return $m->fresh();
    }

    public function test_search_never_returns_another_tenants_members(): void
    {
        [$tenantA, $adminA] = $this->makeCooperative();
        $this->member('Alpha', 'Own', 'alpha.own@example.com');
        [$tenantB] = $this->makeCooperative();
        $other = $this->member('Alpha', 'Foreign', 'alpha.foreign@example.com');

        TenantContext::set($tenantA);
        setPermissionsTeamId($tenantA->id);
        $res = $this->actingAs($adminA)->getJson("/{$tenantA->slug}/members/search?q=Alpha")->assertOk();
        $names = collect($res->json('members'))->pluck('name')->all();
        $this->assertSame(['Alpha Own'], $names);

        $this->actingAs($adminA)->getJson("/{$tenantA->slug}/members/search?uuid={$other->uuid}")
            ->assertOk()->assertJsonCount(0, 'members');
        $this->actingAs($adminA)->getJson("/{$tenantA->slug}/contributions/member-catalog?member={$other->uuid}")
            ->assertOk()->assertJsonPath('member_plans', []);
    }

    public function test_treasurer_without_members_view_can_still_use_pickers(): void
    {
        [$tenant] = $this->makeCooperative();
        $this->member('Tola', 'Pay', 'tola.pay@example.com');
        TenantContext::set($tenant);
        setPermissionsTeamId($tenant->id);
        $treasurer = User::factory()->create(['tenant_id' => $tenant->id, 'type' => UserType::Staff]);
        $treasurer->assignRole('Treasurer');
        $this->assertFalse($treasurer->fresh()->can('members.view'));

        $this->actingAs($treasurer->fresh())->getJson("/{$tenant->slug}/members/search?q=Tola&status=active")
            ->assertOk()->assertJsonCount(1, 'members');
    }

    public function test_user_without_any_relevant_permission_is_denied(): void
    {
        [$tenant] = $this->makeCooperative();
        TenantContext::set($tenant);
        setPermissionsTeamId($tenant->id);
        $u = User::factory()->create(['tenant_id' => $tenant->id, 'type' => UserType::Staff]);

        $this->actingAs($u->fresh())->getJson("/{$tenant->slug}/members/search?q=a")->assertForbidden();
    }

    public function test_search_matches_full_name_and_escapes_wildcards(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $this->member('Amina', 'Bello', 'amina.full@example.com');
        $this->member('Chidi', 'Okafor', 'chidi.full@example.com');

        $this->actingAs($admin)->getJson("/{$tenant->slug}/members/search?q=".urlencode('Amina Bello'))
            ->assertOk()->assertJsonCount(1, 'members');
        $this->actingAs($admin)->getJson("/{$tenant->slug}/members/search?q=".urlencode('%'))
            ->assertOk()->assertJsonCount(0, 'members');
    }

    public function test_enroll_all_requires_a_branch_for_central_admin(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $this->member('Eno', 'One', 'eno.one@example.com');
        $product = \App\Models\ContributionProduct::query()->create(['name' => 'Monthly savings', 'finance_mode' => \App\Enums\FinanceMode::Conventional, 'frequency' => 'monthly', 'minimum_amount_kobo' => 100000, 'default_amount_kobo' => 500000, 'is_active' => true]);

        $admin->givePermissionTo('contributions.manage', 'contributions.view');
        $r = $this->actingAs($admin)->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class)
            ->post("/{$tenant->slug}/contributions/enroll", [
                'enroll_all' => true,
                'products' => [['product_uuid' => $product->uuid, 'amount' => 1000]],
            ]);
        $r->assertSessionHasErrors('member_uuid');
        $this->assertSame(0, \App\Models\ContributionEnrollment::query()->count());
    }
}
