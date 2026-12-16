<?php

namespace Tests\Feature;

use App\Domain\Membership\MemberService;
use App\Domain\Savings\ContributionService;
use App\Enums\CooperativeMode;
use App\Enums\ContributionBucket;
use App\Enums\FinanceMode;
use App\Models\Contribution;
use App\Models\ContributionProduct;
use App\Models\FinancingImportBatch;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpeningBalancesFiscalYearScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_opening_balances_pages_use_each_tenants_own_fiscal_year_start(): void
    {
        [$januaryTenant, $januaryAdmin] = $this->makeCooperative([
            'name' => 'January Coop',
            'mode' => CooperativeMode::Hybrid->value,
        ]);
        $januaryTenant->settings->update([
            'fiscal_year_start_month' => 1,
            'fiscal_year_one_start_year' => 2020,
        ]);

        [$julyTenant, $julyAdmin] = $this->makeCooperative([
            'name' => 'Al Amanah Coop',
            'mode' => CooperativeMode::Hybrid->value,
        ]);
        $julyTenant->settings->update([
            'fiscal_year_start_month' => 7,
            'fiscal_year_one_start_year' => 2020,
        ]);

        $this->assertNotSame($januaryTenant->id, $julyTenant->id);
        $this->assertLessThan($julyTenant->id, $januaryTenant->id);

        $januaryOfficer = $this->makeHqOfficer($januaryTenant, [
            'email' => 'jan.officer@example.com',
        ]);
        $julyOfficer = $this->makeHqOfficer($julyTenant, [
            'email' => 'july.officer@example.com',
        ]);

        TenantContext::set($januaryTenant);
        setPermissionsTeamId($januaryTenant->id);
        $januaryMember = $this->approvedMember('Jan', 'Member', 'jan.member@example.com');
        $januaryProduct = ContributionProduct::query()->create([
            'name' => 'January Savings',
            'bucket' => ContributionBucket::Savings,
            'finance_mode' => FinanceMode::Conventional,
            'frequency' => 'monthly',
            'minimum_amount_kobo' => 0,
            'is_active' => true,
        ]);
        app(ContributionService::class)->recordPayment(
            $januaryMember,
            $januaryProduct,
            2500000,
            'opening',
            paidOn: '2026-01-01',
            skipLimits: true,
        );

        TenantContext::set($julyTenant);
        setPermissionsTeamId($julyTenant->id);
        $julyMember = $this->approvedMember('July', 'Member', 'july.member@example.com');
        $julyProduct = ContributionProduct::query()->create([
            'name' => 'July Savings',
            'bucket' => ContributionBucket::Savings,
            'finance_mode' => FinanceMode::Conventional,
            'frequency' => 'monthly',
            'minimum_amount_kobo' => 0,
            'is_active' => true,
        ]);
        app(ContributionService::class)->recordPayment(
            $julyMember,
            $julyProduct,
            7500000,
            'opening',
            paidOn: '2026-07-01',
            skipLimits: true,
        );

        $julyHq = $julyTenant->branches()->where('is_headquarters', true)->firstOrFail();
        FinancingImportBatch::query()->create([
            'tenant_id' => $julyTenant->id,
            'branch_id' => $julyHq->id,
            'opening_date' => '2026-07-01',
            'filename' => 'july-opening.csv',
            'murabaha_count' => 1,
            'qard_hasan_count' => 0,
            'total_outstanding_kobo' => 1_000_000,
            'created_by' => $julyAdmin->id,
        ]);

        $this->assertSame(1, Contribution::query()->withoutGlobalScopes()->whereDate('paid_on', '2026-01-01')->count());
        $this->assertSame(1, Contribution::query()->withoutGlobalScopes()->whereDate('paid_on', '2026-07-01')->count());

        // Tenant 1 (January FY): as_of is 1 Jan, and the Jan opening row is posted.
        TenantContext::set($januaryTenant);
        setPermissionsTeamId($januaryTenant->id);
        $this->actingAs($januaryOfficer)
            ->get("/{$januaryTenant->slug}/opening-balances?year=2026")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Savings/OpeningBalances', false)
                ->where('as_of', '2026-01-01')
                ->where('year', 2026)
                ->has('rows', 1)
                ->where('rows.0.name', 'Jan Member')
                ->where('posted_count', 1)
            );

        $this->actingAs($januaryOfficer)
            ->get("/{$januaryTenant->slug}/loan/opening-balances?year=2026")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Islamic/OpeningBalances', false)
                ->where('as_of', '2026-01-01')
                ->where('year', 2026)
            );

        // Tenant 2 (July FY): must NOT inherit tenant 1's January start.
        TenantContext::set($julyTenant);
        setPermissionsTeamId($julyTenant->id);
        $this->actingAs($julyOfficer)
            ->get("/{$julyTenant->slug}/opening-balances?year=2026")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Savings/OpeningBalances', false)
                ->where('as_of', '2026-07-01')
                ->where('year', 2026)
                ->has('rows', 1)
                ->where('rows.0.name', 'July Member')
                ->where('posted_count', 1)
            );

        $this->actingAs($julyOfficer)
            ->get("/{$julyTenant->slug}/loan/opening-balances?year=2026")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Tenant/Islamic/OpeningBalances', false)
                ->where('as_of', '2026-07-01')
                ->where('year', 2026)
                ->has('batches.data', 1)
                ->where('batches.data.0.opening_date', '2026-07-01')
            );

        // Saving for the July tenant must date openings to 1 Jul, not 1 Jan.
        $extraProduct = ContributionProduct::query()->create([
            'name' => 'July Shares',
            'bucket' => ContributionBucket::Share,
            'finance_mode' => FinanceMode::Conventional,
            'frequency' => 'one_time',
            'minimum_amount_kobo' => 0,
            'is_active' => true,
        ]);

        $this->actingAs($julyOfficer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$julyTenant->slug}/opening-balances", [
                'year' => 2026,
                'entries' => [[
                    'member_uuid' => $julyMember->uuid,
                    'product_uuid' => $extraProduct->uuid,
                    'amount' => 1000,
                ]],
            ])
            ->assertRedirect();

        $this->assertTrue(
            Contribution::query()
                ->where('member_id', $julyMember->id)
                ->where('contribution_product_id', $extraProduct->id)
                ->where('channel', 'opening')
                ->whereDate('paid_on', '2026-07-01')
                ->exists()
        );
        $this->assertFalse(
            Contribution::query()
                ->where('member_id', $julyMember->id)
                ->where('channel', 'opening')
                ->whereDate('paid_on', '2026-01-01')
                ->exists()
        );
    }

    private function approvedMember(string $first, string $last, string $email)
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
