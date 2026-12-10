<?php

namespace Tests\Feature;

use App\Domain\Membership\MemberService;
use App\Models\ContributionEnrollment;
use App\Models\ContributionProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantPayloadBenchmarkTest extends TestCase
{
    use RefreshDatabase;

    public function test_main_tenant_pages_stay_light_at_large_member_scale(): void
    {
        [$tenant, $admin] = $this->makeCooperative(['mode' => \App\Enums\CooperativeMode::Hybrid->value]);
        $service = app(MemberService::class);

        $count = 300;
        $members = [];
        for ($i = 0; $i < $count; $i++) {
            $member = $service->register([
                'first_name' => 'Bench',
                'last_name' => 'User'.$i,
                'email' => "bench{$i}@example.com",
            ]);
            $service->approve($member);
            $members[] = $member;
        }

        $product = ContributionProduct::query()->where('is_active', true)->first();
        if ($product) {
            foreach (array_slice($members, 0, 150) as $member) {
                ContributionEnrollment::query()->create([
                    'member_id' => $member->id,
                    'contribution_product_id' => $product->id,
                    'amount_kobo' => 250000,
                    'status' => 'active',
                    'starts_on' => now()->toDateString(),
                ]);
            }
        }

        $pages = [
            'dashboard' => "/{$tenant->slug}/dashboard",
            'members' => "/{$tenant->slug}/members",
            'contributions' => "/{$tenant->slug}/contributions",
            'mandates' => "/{$tenant->slug}/contributions/enrollments",
            'withdrawals' => "/{$tenant->slug}/withdrawals",
            'loan' => "/{$tenant->slug}/loan",
        ];

        $report = [];

        foreach ($pages as $label => $uri) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);

            $response = $this->actingAs($admin)->get($uri);

            $ms = (hrtime(true) - $start) / 1e6;
            $queries = count(DB::getQueryLog());
            $settingsQueries = collect(DB::getQueryLog())
                ->filter(fn (array $q) => str_contains($q['query'], 'tenant_settings'))
                ->count();

            $response->assertOk();
            $page = $response->original;
            $props = method_exists($page, 'getData') ? ($page->getData()['page']['props'] ?? []) : [];
            // Approximate the Inertia XHR JSON body (component + props + url/version).
            $payload = json_encode([
                'component' => $page->getData()['page']['component'] ?? $label,
                'props' => $props,
                'url' => $uri,
                'version' => 'bench',
            ]);
            $kb = strlen((string) $payload) / 1024;

            $this->assertLessThanOrEqual(2, $settingsQueries, "{$label} re-queried tenant_settings too often");
            $this->assertLessThan(150, $kb, "{$label} JSON payload too large ({$kb} KB)");
            $this->assertArrayNotHasKey('introducers', $props);
            $this->assertArrayNotHasKey('member_options', $props);
            $this->assertArrayNotHasKey('member_paid', $props);
            $this->assertArrayNotHasKey('member_facilities', $props);

            $report[$label] = [
                'queries' => $queries,
                'settings_queries' => $settingsQueries,
                'json_kb' => round($kb, 1),
                'ms' => (int) round($ms),
            ];
        }

        fwrite(STDOUT, "\nPayload benchmark @ {$count} members:\n".json_encode($report, JSON_PRETTY_PRINT)."\n");
        $this->assertNotEmpty($report);
    }
}
