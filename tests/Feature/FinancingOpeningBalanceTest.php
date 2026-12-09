<?php

namespace Tests\Feature;

use App\Domain\IslamicFinance\OpeningFinancingService;
use App\Domain\Ledger\LedgerService;
use App\Domain\Lending\LoanEligibilityService;
use App\Domain\Membership\MemberService;
use App\Enums\IslamicStructure;
use App\Enums\LoanStatus;
use App\Models\Account;
use App\Models\FinancingImportBatch;
use App\Models\IslamicFinancingProduct;
use App\Models\JournalEntryLine;
use App\Models\MurabahaFinancing;
use App\Models\QardHasanFinancing;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FinancingOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private function createMurabahaProduct(): IslamicFinancingProduct
    {
        return IslamicFinancingProduct::query()->create([
            'name' => 'Murabaha Loan',
            'structure' => IslamicStructure::Murabaha,
            'minimum_amount_kobo' => 1000000,
            'maximum_amount_kobo' => 100000000000,
            'minimum_tenure_months' => 1,
            'maximum_tenure_months' => 36,
            'admin_fee_kobo' => 0,
            'default_profit_bps' => 0,
            'is_active' => true,
        ]);
    }

    private function createQardProduct(): IslamicFinancingProduct
    {
        return IslamicFinancingProduct::query()->create([
            'name' => 'Qard Hasan',
            'structure' => IslamicStructure::QardHasan,
            'minimum_amount_kobo' => 1000000,
            'maximum_amount_kobo' => 100000000000,
            'minimum_tenure_months' => 1,
            'maximum_tenure_months' => 36,
            'admin_fee_kobo' => 0,
            'is_active' => true,
        ]);
    }

    public function test_staff_can_import_financing_opening_balances_via_csv(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Ada',
            'last_name' => 'Okeke',
            'email' => 'ada.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo,original_principal_kobo,tenure_months,remaining_months,external_ref\n";
        $csv .= "{$member->membership_number},Murabaha Loan,50000000,100000000,12,6,OLD-MR-001\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('murabaha_financings', [
            'member_id' => $member->id,
            'islamic_financing_product_id' => $product->id,
            'is_opening_balance' => true,
            'outstanding_kobo' => 50000000,
            'external_ref' => 'OLD-MR-001',
        ]);

        $batch = FinancingImportBatch::query()->first();
        $this->assertNotNull($batch);
        $this->assertEquals(1, $batch->murabaha_count);
        $this->assertEquals(0, $batch->qard_hasan_count);
        $this->assertEquals(50000000, $batch->total_outstanding_kobo);
    }

    public function test_import_creates_installment_schedule(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        $product = $this->createQardProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Bola',
            'last_name' => 'Ahmed',
            'email' => 'bola.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo,remaining_months\n";
        $csv .= "{$member->membership_number},Qard Hasan,30000000,6\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $financing = QardHasanFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);
        $this->assertCount(6, $financing->installments);
        $this->assertEquals(30000000, $financing->installments->sum('amount_due_kobo'));
    }

    public function test_idempotent_import_does_not_duplicate_by_external_ref(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Chi',
            'last_name' => 'Nweke',
            'email' => 'chi.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo,external_ref\n";
        $csv .= "{$member->membership_number},Murabaha Loan,50000000,UNIQUE-REF-001\n";

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => UploadedFile::fake()->createWithContent('test.csv', $csv),
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $this->assertEquals(1, MurabahaFinancing::query()->where('member_id', $member->id)->count());

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => UploadedFile::fake()->createWithContent('test2.csv', $csv),
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect()
            ->assertSessionHas('import_errors');

        $this->assertEquals(1, MurabahaFinancing::query()->where('member_id', $member->id)->count());
    }

    public function test_member_can_have_two_equal_loans_with_different_external_refs(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Chi',
            'last_name' => 'Two',
            'email' => 'chi.two@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [
            [
                'membership_number' => $member->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '50000000',
                'external_ref' => 'LOAN-A',
            ],
            [
                'membership_number' => $member->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '50000000',
                'external_ref' => 'LOAN-B',
            ],
        ];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(2, $result['imported']);
        $this->assertEquals(0, $result['failed']);
        $this->assertEquals(2, MurabahaFinancing::query()->where('member_id', $member->id)->count());
    }

    public function test_import_validation_errors_reported(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        $product = $this->createMurabahaProduct();

        $csv = "membership_number,product,outstanding_amount_kobo\n";
        $csv .= "NONEXISTENT,Murabaha Loan,50000000\n";
        $csv .= "M99999,Unknown Product,50000000\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect()
            ->assertSessionHas('import_errors');
    }

    public function test_imported_financing_accepts_repayments(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import', 'islamic.manage');

        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createQardProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'David',
            'last_name' => 'Obi',
            'email' => 'david.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo,remaining_months\n";
        $csv .= "{$member->membership_number},Qard Hasan,30000000,6\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $financing = QardHasanFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);
        $this->assertEquals(30000000, $financing->outstanding_kobo);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/qard/{$financing->uuid}/repay", [
                'amount' => 50000,
                'channel' => 'cash',
            ])
            ->assertRedirect();

        $financing->refresh();
        $this->assertEquals(25000000, $financing->outstanding_kobo);
    }

    public function test_accounting_entries_are_balanced(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Emeka',
            'last_name' => 'Eze',
            'email' => 'emeka.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(1, $result['imported']);

        $financing = MurabahaFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);

        $debitTotal = JournalEntryLine::query()
            ->whereHas('entry', fn ($q) => $q->where('description', 'Financing Opening Balance'))
            ->sum('debit_kobo');

        $creditTotal = JournalEntryLine::query()
            ->whereHas('entry', fn ($q) => $q->where('description', 'Financing Opening Balance'))
            ->sum('credit_kobo');

        $this->assertEquals($debitTotal, $creditTotal);
        $this->assertEquals(50000000, $debitTotal);
    }

    public function test_undo_reverses_batch(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Funke',
            'last_name' => 'Adeyemi',
            'email' => 'funke.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo\n";
        $csv .= "{$member->membership_number},Murabaha Loan,50000000\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $batch = FinancingImportBatch::query()->first();
        $this->assertNotNull($batch);
        $this->assertNull($batch->reversed_at);

        $financing = MurabahaFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);
        $this->assertEquals(LoanStatus::Active, $financing->status);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances/{$batch->uuid}/reverse")
            ->assertRedirect()
            ->assertSessionHas('success');

        $batch->refresh();
        $this->assertNotNull($batch->reversed_at);

        $financing->refresh();
        $this->assertEquals(LoanStatus::Rejected, $financing->status);
    }

    public function test_cannot_undo_batch_with_repayments(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import', 'islamic.manage');

        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createQardProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Grace',
            'last_name' => 'Okonkwo',
            'email' => 'grace.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $csv = "membership_number,product,outstanding_amount_kobo,remaining_months\n";
        $csv .= "{$member->membership_number},Qard Hasan,30000000,6\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertRedirect();

        $financing = QardHasanFinancing::query()->where('member_id', $member->id)->first();

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/qard/{$financing->uuid}/repay", [
                'amount' => 50000,
                'channel' => 'cash',
            ])
            ->assertRedirect();

        $batch = FinancingImportBatch::query()->first();

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances/{$batch->uuid}/reverse")
            ->assertRedirect()
            ->assertSessionHas('error');

        $batch->refresh();
        $this->assertNull($batch->reversed_at);
    }

    public function test_lock_prevents_further_imports(): void
    {
        [$tenant] = $this->makeCooperative();
        $officer = $this->makeHqOfficer($tenant);
        setPermissionsTeamId($tenant->id);
        $officer->givePermissionTo('islamic.view', 'islamic.import');

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Henry',
            'last_name' => 'Nnamdi',
            'email' => 'henry.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances/lock")
            ->assertRedirect();

        $csv = "membership_number,product,outstanding_amount_kobo\n";
        $csv .= "{$member->membership_number},Murabaha Loan,50000000\n";
        $file = UploadedFile::fake()->createWithContent('test.csv', $csv);

        $this->actingAs($officer)
            ->withoutMiddleware(PreventRequestForgery::class)
            ->post("/{$tenant->slug}/loan/opening-balances", [
                'file' => $file,
                'opening_date' => '2026-07-01',
            ])
            ->assertForbidden();
    }

    public function test_imported_financing_has_active_status_and_shows_on_member_profile(): void
    {
        [$tenant] = $this->makeCooperative();

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Ikenna',
            'last_name' => 'Okafor',
            'email' => 'ikenna.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(1, $result['imported']);

        $financing = MurabahaFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);
        $this->assertEquals(LoanStatus::Active, $financing->status);
        $this->assertTrue($financing->is_opening_balance);

        $member->load('murabaha');
        $this->assertEquals(1, $member->murabaha->count());
        $this->assertEquals(50000000, $member->murabaha->sum('outstanding_kobo'));
    }

    public function test_opening_balance_does_not_post_bank_disbursement(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.ob@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $bankBefore = app(LedgerService::class)->accountBalance('1010');

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $bankAfter = app(LedgerService::class)->accountBalance('1010');

        $this->assertEquals($bankBefore, $bankAfter);
    }

    public function test_failed_posting_does_not_leave_orphan_financing(): void
    {
        [$tenant] = $this->makeCooperative();

        Account::query()->where('code', '3010')->delete();
        $this->assertNull(Account::query()->where('code', '3010')->first());

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Orphan',
            'last_name' => 'Test',
            'email' => 'orphan.test@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(1, $result['imported']);
        $financing = MurabahaFinancing::query()->where('member_id', $member->id)->first();
        $this->assertNotNull($financing);

        $this->assertNotNull(Account::query()->where('code', '3010')->first());
    }

    public function test_murabaha_counts_separately_from_conventional_loans(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Eligibility',
            'last_name' => 'Check',
            'email' => 'eligibility.check@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $eligibility = app(LoanEligibilityService::class);

        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));
        $this->assertEquals(0, $eligibility->countActiveMurabaha($member));

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));
        $this->assertEquals(1, $eligibility->countActiveMurabaha($member));
    }

    public function test_islamic_financings_count_in_total_outstanding_debt(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Debt',
            'last_name' => 'Tester',
            'email' => 'debt.tester@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $eligibility = app(LoanEligibilityService::class);

        $this->assertEquals(0, $eligibility->totalOutstandingDebt($member));

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '75000000',
        ]];

        $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(75000000, $eligibility->totalOutstandingDebt($member));
    }

    public function test_per_row_savepoint_isolates_failures(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member1 = app(MemberService::class)->register([
            'first_name' => 'Good',
            'last_name' => 'Row',
            'email' => 'good.row@example.com',
        ]);
        app(MemberService::class)->approve($member1);

        $service = app(OpeningFinancingService::class);
        $rows = [
            [
                'membership_number' => $member1->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '30000000',
                'external_ref' => 'GOOD-001',
            ],
            [
                'membership_number' => 'NONEXISTENT',
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '50000000',
                'external_ref' => 'BAD-001',
            ],
            [
                'membership_number' => $member1->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '20000000',
                'external_ref' => 'GOOD-002',
            ],
        ];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(2, $result['imported']);
        $this->assertEquals(1, $result['failed']);
        $this->assertCount(1, $result['errors']);

        $this->assertEquals(2, MurabahaFinancing::query()->where('member_id', $member1->id)->count());
    }

    public function test_product_matching_is_exact_case_insensitive(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Case',
            'last_name' => 'Test',
            'email' => 'case.test@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'murabaha loan',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(1, $result['imported']);
    }

    public function test_ambiguous_product_name_errors(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product1 = IslamicFinancingProduct::query()->create([
            'name' => 'Test Product',
            'structure' => IslamicStructure::Murabaha,
            'minimum_amount_kobo' => 1000000,
            'maximum_amount_kobo' => 100000000000,
            'minimum_tenure_months' => 1,
            'maximum_tenure_months' => 36,
            'admin_fee_kobo' => 0,
            'default_profit_bps' => 0,
            'is_active' => true,
        ]);
        $product2 = IslamicFinancingProduct::query()->create([
            'name' => 'Test Product',
            'structure' => IslamicStructure::QardHasan,
            'minimum_amount_kobo' => 1000000,
            'maximum_amount_kobo' => 100000000000,
            'minimum_tenure_months' => 1,
            'maximum_tenure_months' => 36,
            'admin_fee_kobo' => 0,
            'is_active' => true,
        ]);

        $member = app(MemberService::class)->register([
            'first_name' => 'Ambiguous',
            'last_name' => 'Test',
            'email' => 'ambiguous.test@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Test Product',
            'outstanding_amount_kobo' => '50000000',
        ]];

        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(0, $result['imported']);
        $this->assertEquals(1, $result['failed']);
        $this->assertStringContainsString('Ambiguous', $result['errors'][0]);
    }

    public function test_member_with_murabaha_can_still_get_qard_hasan(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $murabahaProduct = $this->createMurabahaProduct();
        $qardProduct = $this->createQardProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Al',
            'last_name' => 'Amanah',
            'email' => 'al.amanah@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
            'external_ref' => 'MR-001',
        ]];
        $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $eligibility = app(LoanEligibilityService::class);
        $this->assertEquals(1, $eligibility->countActiveMurabaha($member));
        $this->assertEquals(0, $eligibility->countActiveQardHasan($member));

        $rows2 = [[
            'membership_number' => $member->membership_number,
            'product' => 'Qard Hasan',
            'outstanding_amount_kobo' => '30000000',
            'external_ref' => 'QH-001',
        ]];
        $result = $service->import($rows2, CarbonImmutable::parse('2026-07-01'));
        $this->assertEquals(1, $result['imported']);

        $this->assertEquals(1, $eligibility->countActiveMurabaha($member));
        $this->assertEquals(1, $eligibility->countActiveQardHasan($member));
    }

    public function test_tenant_with_max_active_loans_2_allows_second_loan(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $tenant->settings->update(['max_active_loans' => 2]);

        $product = $this->createMurabahaProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Two',
            'last_name' => 'Loans',
            'email' => 'two.loans@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $service = app(OpeningFinancingService::class);
        $rows = [
            [
                'membership_number' => $member->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '50000000',
                'external_ref' => 'MR-FIRST',
            ],
            [
                'membership_number' => $member->membership_number,
                'product' => 'Murabaha Loan',
                'outstanding_amount_kobo' => '30000000',
                'external_ref' => 'MR-SECOND',
            ],
        ];
        $result = $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(2, $result['imported']);
        $this->assertEquals(0, $result['failed']);
        $this->assertEquals(2, MurabahaFinancing::query()->where('member_id', $member->id)->count());

        $this->assertEquals(2, (int) $tenant->settings->fresh()->max_active_loans);
    }

    public function test_conventional_loan_eligibility_unchanged(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $member = app(MemberService::class)->register([
            'first_name' => 'Conventional',
            'last_name' => 'Only',
            'email' => 'conventional.only@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $eligibility = app(LoanEligibilityService::class);

        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));

        $product = $this->createMurabahaProduct();
        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Murabaha Loan',
            'outstanding_amount_kobo' => '50000000',
        ]];
        $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));
        $this->assertEquals(1, $eligibility->countActiveMurabaha($member));
    }

    public function test_qard_hasan_counts_separately(): void
    {
        [$tenant] = $this->makeCooperative();
        app(LedgerService::class)->provisionChart($tenant);

        $product = $this->createQardProduct();

        $member = app(MemberService::class)->register([
            'first_name' => 'Qard',
            'last_name' => 'Separate',
            'email' => 'qard.separate@example.com',
        ]);
        app(MemberService::class)->approve($member);

        $eligibility = app(LoanEligibilityService::class);

        $this->assertEquals(0, $eligibility->countActiveQardHasan($member));
        $this->assertEquals(0, $eligibility->countActiveMurabaha($member));
        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));

        $service = app(OpeningFinancingService::class);
        $rows = [[
            'membership_number' => $member->membership_number,
            'product' => 'Qard Hasan',
            'outstanding_amount_kobo' => '25000000',
        ]];
        $service->import($rows, CarbonImmutable::parse('2026-07-01'));

        $this->assertEquals(1, $eligibility->countActiveQardHasan($member));
        $this->assertEquals(0, $eligibility->countActiveMurabaha($member));
        $this->assertEquals(0, $eligibility->countActiveConventionalLoans($member));
    }
}
