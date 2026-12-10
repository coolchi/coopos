<?php

namespace Tests\Feature;

use App\Domain\Membership\MemberService;
use App\Models\Member;
use App\Models\TenantSetting;
use App\Support\FiscalPeriod;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MemberSearchAndPayloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_search_returns_limited_matches(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $this->approvedMember('Amina', 'Bello', 'amina.search@example.com');
        $this->approvedMember('Chidi', 'Okafor', 'chidi.search@example.com');

        $this->actingAs($admin)
            ->getJson("/{$tenant->slug}/members/search?q=Ami&status=active")
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.name', 'Amina Bello');
    }

    public function test_member_search_can_resolve_by_uuid(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $member = $this->approvedMember('Zainab', 'Sani', 'zainab.search@example.com');

        $this->actingAs($admin)
            ->getJson("/{$tenant->slug}/members/search?uuid={$member->uuid}")
            ->assertOk()
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.uuid', $member->uuid);
    }

    public function test_members_index_omits_full_member_catalog_props(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $this->approvedMember();

        $this->actingAs($admin)
            ->get("/{$tenant->slug}/members")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Members/Index', false)
                ->missing('introducers')
                ->missing('member_options')
                ->missing('member_paid')
                ->missing('member_facilities')
                ->missing('member_plans')
                ->has('members.data')
            );
    }

    public function test_enrollments_page_omits_full_member_lists_and_catalog(): void
    {
        [$tenant, $admin] = $this->makeCooperative();
        $this->approvedMember();

        $this->actingAs($admin)
            ->get("/{$tenant->slug}/contributions/enrollments")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Savings/Enrollments', false)
                ->missing('members')
                ->missing('member_plans')
                ->has('active_member_count')
                ->has('products')
            );
    }

    public function test_fiscal_period_reuses_eager_loaded_tenant_settings(): void
    {
        [$tenant] = $this->makeCooperative();
        $tenant->load('settings');
        TenantContext::set($tenant);
        FiscalPeriod::forgetMemo();

        DB::flushQueryLog();
        DB::enableQueryLog();

        FiscalPeriod::startMonth();
        FiscalPeriod::yearOneStartYear();
        FiscalPeriod::forYear();
        FiscalPeriod::shared();

        $settingsQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_contains($query['query'], 'tenant_settings'))
            ->count();

        $this->assertSame(0, $settingsQueries);
        $this->assertInstanceOf(TenantSetting::class, $tenant->settings);
    }

    private function approvedMember(string $first = 'Ada', string $last = 'Okeke', string $email = 'ada.payload@example.com'): Member
    {
        $member = app(MemberService::class)->register([
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
        ]);
        app(MemberService::class)->approve($member);

        return $member->fresh();
    }
}
