<?php

namespace App\Domain\IslamicFinance;

use App\Domain\Ledger\LedgerService;
use App\Enums\AccountType;
use App\Enums\IslamicStructure;
use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Models\Account;
use App\Models\FinancingImportBatch;
use App\Models\IslamicFinancingProduct;
use App\Models\Member;
use App\Models\MurabahaFinancing;
use App\Models\QardHasanFinancing;
use App\Support\BranchContext;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class OpeningFinancingService
{
    public const OPENING_BALANCE_EQUITY = '3010';

    public function __construct(
        private readonly LedgerService $ledger,
    ) {}

    /**
     * Import a batch of opening balance financings from parsed CSV rows.
     *
     * @param  iterable<array<string, string>>  $rows
     * @param  CarbonImmutable|\Carbon\Carbon  $openingDate
     * @param  string|null  $filename
     * @return array{batch: FinancingImportBatch, imported: int, failed: int, errors: list<string>}
     */
    public function import(iterable $rows, CarbonImmutable|\Carbon\Carbon $openingDate, ?string $filename = null): array
    {
        $openingDate = $openingDate instanceof CarbonImmutable
            ? $openingDate
            : CarbonImmutable::parse($openingDate);

        $this->ensureOpeningBalanceEquityAccount();

        $imported = 0;
        $failed = 0;
        $errors = [];
        $line = 1;

        $batch = DB::transaction(function () use ($rows, $openingDate, $filename, &$imported, &$failed, &$errors, &$line) {
            $batch = FinancingImportBatch::query()->create([
                'opening_date' => $openingDate->toDateString(),
                'filename' => $filename,
                'branch_id' => BranchContext::id(),
                'created_by' => auth()->id(),
            ]);

            $totalOutstanding = 0;
            $murabahaCount = 0;
            $qardCount = 0;

            foreach ($rows as $row) {
                $line++;
                $memberNumber = trim((string) ($row['membership_number'] ?? $row['member'] ?? ''));
                if ($memberNumber === '') {
                    continue;
                }

                $savepoint = 'row_'.$line;
                DB::statement("SAVEPOINT {$savepoint}");

                try {
                    $result = $this->importRow($row, $openingDate, $batch);
                    DB::statement("RELEASE SAVEPOINT {$savepoint}");
                    $totalOutstanding += $result['outstanding_kobo'];
                    if ($result['type'] === 'murabaha') {
                        $murabahaCount++;
                    } else {
                        $qardCount++;
                    }
                    $imported++;
                } catch (\Throwable $e) {
                    DB::statement("ROLLBACK TO SAVEPOINT {$savepoint}");
                    $failed++;
                    $errors[] = "Row {$line}: ".$e->getMessage();
                }
            }

            $batch->update([
                'murabaha_count' => $murabahaCount,
                'qard_hasan_count' => $qardCount,
                'total_outstanding_kobo' => $totalOutstanding,
            ]);

            return $batch->fresh();
        });

        return compact('batch', 'imported', 'failed', 'errors');
    }

    private function ensureOpeningBalanceEquityAccount(): void
    {
        $tenant = TenantContext::require();
        $exists = Account::query()
            ->where('tenant_id', $tenant->id)
            ->where('code', self::OPENING_BALANCE_EQUITY)
            ->exists();

        if (! $exists) {
            Account::query()->create([
                'tenant_id' => $tenant->id,
                'code' => self::OPENING_BALANCE_EQUITY,
                'name' => 'Opening Balance Equity',
                'type' => AccountType::Equity,
                'sort_order' => 15,
                'is_system' => true,
                'is_active' => true,
            ]);
        }
    }

    /**
     * @return array{type: string, financing: MurabahaFinancing|QardHasanFinancing, outstanding_kobo: int}
     */
    private function importRow(array $row, CarbonImmutable $openingDate, FinancingImportBatch $batch): array
    {
        $memberNumber = trim((string) ($row['membership_number'] ?? $row['member'] ?? ''));
        $productIdentifier = trim((string) ($row['product'] ?? $row['product_name'] ?? $row['product_uuid'] ?? $row['product_id'] ?? ''));
        $outstandingRaw = $row['outstanding_amount_kobo'] ?? $row['outstanding_kobo'] ?? null;
        $outstanding = $this->parseAmountKobo($outstandingRaw);

        if ($outstanding <= 0) {
            throw new InvalidArgumentException('Outstanding amount must be greater than zero.');
        }

        $member = Member::query()->where('membership_number', $memberNumber)->first();
        if (! $member) {
            throw new InvalidArgumentException("Unknown member: {$memberNumber}");
        }

        if ($member->status !== MemberStatus::Active) {
            throw new InvalidArgumentException("Member {$memberNumber} is not active.");
        }

        $product = $this->resolveProduct($productIdentifier);

        $externalRef = trim((string) ($row['external_ref'] ?? $row['external_reference'] ?? $row['ref'] ?? ''));
        if ($this->alreadyImported($batch, $member, $product, $externalRef)) {
            throw new InvalidArgumentException("Duplicate: financing for member {$memberNumber} with this reference already exists in this batch.");
        }

        $originalPrincipal = $this->parseAmountKobo($row['original_principal_kobo'] ?? $row['principal_kobo'] ?? null);
        $tenureMonths = (int) ($row['tenure_months'] ?? $row['tenure'] ?? 12);
        $remainingMonths = (int) ($row['remaining_months'] ?? $tenureMonths);
        $startDate = ! empty($row['start_date']) ? CarbonImmutable::parse($row['start_date']) : null;

        $guarantorNumbers = $this->parseGuarantors($row);

        if ($product->structure === IslamicStructure::Murabaha) {
            $financing = $this->createMurabahaOpening(
                $member,
                $product,
                $outstanding,
                $originalPrincipal,
                $tenureMonths,
                $remainingMonths,
                $openingDate,
                $startDate,
                $batch,
                $externalRef,
            );
            $type = 'murabaha';
            $receivableAccount = '1120';
        } else {
            $financing = $this->createQardHasanOpening(
                $member,
                $product,
                $outstanding,
                $originalPrincipal,
                $tenureMonths,
                $remainingMonths,
                $openingDate,
                $startDate,
                $batch,
                $externalRef,
            );
            $type = 'qard_hasan';
            $receivableAccount = '1110';
        }

        $this->postOpeningBalanceEntry($financing, $receivableAccount, $outstanding, $openingDate);

        return [
            'type' => $type,
            'financing' => $financing,
            'outstanding_kobo' => $outstanding,
        ];
    }

    private function resolveProduct(string $identifier): IslamicFinancingProduct
    {
        if ($identifier === '') {
            throw new InvalidArgumentException('Product name or ID is required.');
        }

        if (Str::isUuid($identifier)) {
            $product = IslamicFinancingProduct::query()->where('uuid', $identifier)->first();
            if (! $product) {
                throw new InvalidArgumentException("Unknown product UUID: {$identifier}");
            }

            return $product;
        }

        if (is_numeric($identifier)) {
            $product = IslamicFinancingProduct::query()->where('id', (int) $identifier)->first();
            if ($product) {
                return $product;
            }
        }

        $products = IslamicFinancingProduct::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($identifier)])
            ->get();

        if ($products->isEmpty()) {
            throw new InvalidArgumentException("Unknown product: {$identifier}");
        }

        if ($products->count() > 1) {
            throw new InvalidArgumentException("Ambiguous product name '{$identifier}' matches {$products->count()} products. Use product UUID instead.");
        }

        return $products->first();
    }

    private function createMurabahaOpening(
        Member $member,
        IslamicFinancingProduct $product,
        int $outstandingKobo,
        int $originalPrincipalKobo,
        int $tenureMonths,
        int $remainingMonths,
        CarbonImmutable $openingDate,
        ?CarbonImmutable $startDate,
        FinancingImportBatch $batch,
        string $externalRef = '',
    ): MurabahaFinancing {
        $salePriceKobo = $originalPrincipalKobo > 0 ? $originalPrincipalKobo : $outstandingKobo;
        $disbursedOn = $startDate ?? $openingDate->subMonths($tenureMonths - $remainingMonths);

        $financing = MurabahaFinancing::query()->create([
            'member_id' => $member->id,
            'branch_id' => $member->branch_id ?? BranchContext::id(),
            'islamic_financing_product_id' => $product->id,
            'account_number' => 'MR-OB-'.strtoupper(Str::ulid()),
            'asset_description' => 'Opening balance import',
            'supplier' => null,
            'purchase_cost_kobo' => $salePriceKobo,
            'profit_kobo' => 0,
            'sale_price_kobo' => $salePriceKobo,
            'down_payment_kobo' => 0,
            'outstanding_kobo' => $outstandingKobo,
            'tenure_months' => $tenureMonths,
            'status' => LoanStatus::Active,
            'agreement_on' => $disbursedOn->toDateString(),
            'disbursed_on' => $disbursedOn->toDateString(),
            'sale_frozen' => true,
            'import_batch_id' => $batch->id,
            'is_opening_balance' => true,
            'external_ref' => $externalRef !== '' ? $externalRef : null,
        ]);

        $this->generateInstallmentSchedule(
            $financing,
            $outstandingKobo,
            $remainingMonths,
            $openingDate,
            'murabaha',
        );

        return $financing->load('installments');
    }

    private function createQardHasanOpening(
        Member $member,
        IslamicFinancingProduct $product,
        int $outstandingKobo,
        int $originalPrincipalKobo,
        int $tenureMonths,
        int $remainingMonths,
        CarbonImmutable $openingDate,
        ?CarbonImmutable $startDate,
        FinancingImportBatch $batch,
        string $externalRef = '',
    ): QardHasanFinancing {
        $principalKobo = $originalPrincipalKobo > 0 ? $originalPrincipalKobo : $outstandingKobo;
        $disbursedOn = $startDate ?? $openingDate->subMonths($tenureMonths - $remainingMonths);

        $financing = QardHasanFinancing::query()->create([
            'member_id' => $member->id,
            'branch_id' => $member->branch_id ?? BranchContext::id(),
            'islamic_financing_product_id' => $product->id,
            'account_number' => 'QH-OB-'.strtoupper(Str::ulid()),
            'principal_kobo' => $principalKobo,
            'admin_fee_kobo' => 0,
            'total_repayable_kobo' => $principalKobo,
            'outstanding_kobo' => $outstandingKobo,
            'tenure_months' => $tenureMonths,
            'status' => LoanStatus::Active,
            'purpose' => 'Opening balance import',
            'disbursed_on' => $disbursedOn->toDateString(),
            'maturity_on' => $openingDate->addMonths($remainingMonths)->toDateString(),
            'import_batch_id' => $batch->id,
            'is_opening_balance' => true,
            'external_ref' => $externalRef !== '' ? $externalRef : null,
        ]);

        $this->generateInstallmentSchedule(
            $financing,
            $outstandingKobo,
            $remainingMonths,
            $openingDate,
            'qard_hasan',
        );

        return $financing->load('installments');
    }

    private function generateInstallmentSchedule(
        MurabahaFinancing|QardHasanFinancing $financing,
        int $outstandingKobo,
        int $remainingMonths,
        CarbonImmutable $openingDate,
        string $type,
    ): void {
        if ($remainingMonths <= 0) {
            $remainingMonths = 1;
        }

        $monthlyAmount = (int) floor($outstandingKobo / $remainingMonths);
        $lastAmount = $outstandingKobo - ($monthlyAmount * ($remainingMonths - 1));

        for ($i = 1; $i <= $remainingMonths; $i++) {
            $dueDate = $openingDate->addMonths($i);
            $amount = $i === $remainingMonths ? $lastAmount : $monthlyAmount;

            $financing->installments()->create([
                'tenant_id' => $financing->tenant_id,
                'installment_number' => $i,
                'due_on' => $dueDate->toDateString(),
                'amount_due_kobo' => $amount,
                'amount_paid_kobo' => 0,
                'status' => 'pending',
            ]);
        }
    }

    private function postOpeningBalanceEntry(
        MurabahaFinancing|QardHasanFinancing $financing,
        string $receivableAccount,
        int $outstandingKobo,
        CarbonImmutable $openingDate,
    ): void {
        $this->ledger->recordTransaction(
            type: 'financing_opening_balance',
            amountKobo: $outstandingKobo,
            journalLines: [
                ['account' => $receivableAccount, 'debit' => $outstandingKobo, 'member' => $financing->member, 'memo' => 'Opening balance receivable'],
                ['account' => self::OPENING_BALANCE_EQUITY, 'credit' => $outstandingKobo, 'memo' => 'Opening balance offset'],
            ],
            member: $financing->member,
            related: $financing,
            channel: 'opening',
            idempotencyKey: 'financing-ob:'.$financing->uuid,
            postedAt: $openingDate->endOfDay()->toMutable(),
        );
    }

    /**
     * Reverse an entire import batch.
     */
    public function reverseBatch(FinancingImportBatch $batch): FinancingImportBatch
    {
        if ($batch->isReversed()) {
            throw new InvalidArgumentException('This batch has already been reversed.');
        }

        return DB::transaction(function () use ($batch) {
            foreach ($batch->murabahaFinancings as $financing) {
                $this->reverseFinancing($financing, '1120');
            }

            foreach ($batch->qardHasanFinancings as $financing) {
                $this->reverseFinancing($financing, '1110');
            }

            $batch->update([
                'reversed_at' => now(),
                'reversed_by' => auth()->id(),
            ]);

            return $batch->fresh();
        });
    }

    private function reverseFinancing(MurabahaFinancing|QardHasanFinancing $financing, string $receivableAccount): void
    {
        if ((int) $financing->installments->sum('amount_paid_kobo') > 0) {
            throw new InvalidArgumentException(
                "Cannot reverse financing {$financing->account_number}: repayments have been made."
            );
        }

        $this->ledger->recordTransaction(
            type: 'financing_opening_balance_reversal',
            amountKobo: $financing->outstanding_kobo,
            journalLines: [
                ['account' => self::OPENING_BALANCE_EQUITY, 'debit' => $financing->outstanding_kobo, 'memo' => 'Reverse opening balance offset'],
                ['account' => $receivableAccount, 'credit' => $financing->outstanding_kobo, 'member' => $financing->member, 'memo' => 'Reverse opening balance receivable'],
            ],
            member: $financing->member,
            related: $financing,
            channel: 'opening',
            idempotencyKey: 'financing-ob-reverse:'.$financing->uuid,
        );

        $financing->installments()->delete();
        $financing->update(['status' => LoanStatus::Rejected]);
    }

    /**
     * Check if a financing has already been imported.
     * Uses external_ref for identity if provided, otherwise checks within the same batch by member+product.
     */
    private function alreadyImported(FinancingImportBatch $batch, Member $member, IslamicFinancingProduct $product, string $externalRef): bool
    {
        if ($externalRef !== '') {
            if ($product->structure === IslamicStructure::Murabaha) {
                return MurabahaFinancing::query()
                    ->where('is_opening_balance', true)
                    ->where('external_ref', $externalRef)
                    ->exists();
            }

            return QardHasanFinancing::query()
                ->where('is_opening_balance', true)
                ->where('external_ref', $externalRef)
                ->exists();
        }

        if ($product->structure === IslamicStructure::Murabaha) {
            return MurabahaFinancing::query()
                ->where('import_batch_id', $batch->id)
                ->where('member_id', $member->id)
                ->where('islamic_financing_product_id', $product->id)
                ->exists();
        }

        return QardHasanFinancing::query()
            ->where('import_batch_id', $batch->id)
            ->where('member_id', $member->id)
            ->where('islamic_financing_product_id', $product->id)
            ->exists();
    }

    /**
     * Parse amount in kobo (integer). Expects explicit kobo values.
     * Strips commas and whitespace, rejects invalid input.
     */
    private function parseAmountKobo(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value;
        }

        $value = (string) $value;
        $value = str_replace([',', ' '], '', $value);
        $value = ltrim($value, '-');

        if (! is_numeric($value)) {
            throw new InvalidArgumentException('Invalid amount: must be a numeric value in kobo.');
        }

        return (int) round((float) $value);
    }

    /**
     * @return list<string>
     */
    private function parseGuarantors(array $row): array
    {
        $guarantors = [];
        for ($i = 1; $i <= 4; $i++) {
            $key = "guarantor_{$i}";
            $value = trim((string) ($row[$key] ?? $row["guarantor{$i}"] ?? ''));
            if ($value !== '') {
                $guarantors[] = $value;
            }
        }

        return $guarantors;
    }
}
