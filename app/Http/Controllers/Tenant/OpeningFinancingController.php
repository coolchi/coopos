<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\IslamicFinance\OpeningFinancingService;
use App\Http\Controllers\Controller;
use App\Models\FinancingImportBatch;
use App\Models\IslamicFinancingProduct;
use App\Models\TenantSetting;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;

class OpeningFinancingController extends Controller
{
    public function index(Request $request)
    {
        $locked = $this->isLocked();
        $user = $request->user();

        if ($locked && ! $user?->can('settings.manage')) {
            return redirect()
                ->route('tenant.islamic.index', ['tenant' => tenant()?->slug])
                ->with('error', 'Financing opening balances are locked.');
        }

        [$start] = $this->fiscalYear($request->query('year'));

        $batches = FinancingImportBatch::query()
            ->with('createdBy')
            ->latest()
            ->paginate(10)
            ->withQueryString()
            ->through(fn (FinancingImportBatch $b) => [
                'uuid' => $b->uuid,
                'opening_date' => $b->opening_date->toDateString(),
                'filename' => $b->filename,
                'murabaha_count' => $b->murabaha_count,
                'qard_hasan_count' => $b->qard_hasan_count,
                'total_count' => $b->totalCount(),
                'total_outstanding' => money((int) $b->total_outstanding_kobo),
                'created_by' => $b->createdBy?->name,
                'created_at' => $b->created_at?->toDayDateTimeString(),
                'is_reversed' => $b->isReversed(),
                'reversed_at' => $b->reversed_at?->toDayDateTimeString(),
            ]);

        $products = IslamicFinancingProduct::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['uuid', 'name', 'structure']);

        $lockMeta = $this->lockMeta();

        return Inertia::render('Tenant/Islamic/OpeningBalances', [
            'year' => (int) $start->year,
            'as_of' => $start->toDateString(),
            'locked' => $locked,
            'locked_at' => $lockMeta['locked_at'],
            'locked_by' => $lockMeta['locked_by'],
            'can_lock' => ! $locked && (bool) $user?->can('islamic.manage'),
            'can_unlock' => $locked && (bool) $user?->can('settings.manage'),
            'batches' => $batches,
            'products' => $products->map(fn ($p) => [
                'uuid' => $p->uuid,
                'name' => $p->name,
                'structure' => $p->structure->value,
            ]),
        ]);
    }

    public function store(Request $request, OpeningFinancingService $service)
    {
        $this->abortIfLocked();

        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'opening_date' => ['required', 'date'],
        ]);

        $openingDate = CarbonImmutable::parse($request->opening_date)->startOfDay();
        $file = $request->file('file');
        $path = $file->getRealPath();
        $filename = $file->getClientOriginalName();
        $handle = fopen($path, 'r');
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($handle) ?: []);

        if ($header === [] || $header === [null] || $header === ['']) {
            fclose($handle);

            return back()->with('error', 'The CSV file is missing a header row.');
        }

        $requiredColumns = ['membership_number', 'product', 'outstanding_amount_kobo'];
        $alternates = [
            'membership_number' => ['member'],
            'product' => ['product_name', 'product_uuid', 'product_id'],
            'outstanding_amount_kobo' => ['outstanding_kobo'],
        ];

        foreach ($requiredColumns as $col) {
            $found = in_array($col, $header, true);
            if (! $found && isset($alternates[$col])) {
                foreach ($alternates[$col] as $alt) {
                    if (in_array($alt, $header, true)) {
                        $found = true;
                        break;
                    }
                }
            }
            if (! $found) {
                fclose($handle);

                return back()->with('error', "CSV must include a {$col} column (amounts in kobo).");
            }
        }

        $rows = [];
        while (($data = fgetcsv($handle)) !== false) {
            if ($this->csvRowIsEmpty($data)) {
                continue;
            }
            $padded = array_pad($data, count($header), '');
            $rows[] = array_combine($header, array_slice($padded, 0, count($header)));
        }
        fclose($handle);

        if ($rows === []) {
            return back()->with('error', 'No financing rows found in the CSV.');
        }

        $result = $service->import($rows, $openingDate, $filename);
        $errors = array_slice($result['errors'], 0, 50);

        $message = $result['failed'] === 0
            ? "Imported {$result['imported']} financing facilities."
            : "Imported {$result['imported']} facilities. Failed {$result['failed']}.";

        return back()
            ->with($result['failed'] > 0 && $result['imported'] === 0 ? 'error' : 'success', $message)
            ->with('import_errors', $errors);
    }

    public function template()
    {
        $csv = implode("\n", [
            'membership_number,product,outstanding_amount_kobo,original_principal_kobo,tenure_months,remaining_months,start_date,external_ref,guarantor_1,guarantor_2,guarantor_3,guarantor_4',
            '# Amounts are in kobo (₦1 = 100 kobo). Example: 50000000 kobo = ₦500,000',
            '# external_ref is optional but recommended to prevent duplicates if re-importing',
            '# product can be the exact product name, UUID, or ID',
            'M00123,Murabaha Loan,50000000,100000000,12,6,2026-01-01,OLD-MR-001,M00456,M00789,,',
            'M00234,Qard Hasan,25000000,30000000,12,8,2026-02-01,OLD-QH-001,,,,',
        ])."\n";

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="financing-opening-balance-template.csv"',
        ]);
    }

    public function reverse(string $tenant, FinancingImportBatch $batch, OpeningFinancingService $service)
    {
        $this->abortIfLocked();

        try {
            $service->reverseBatch($batch);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Import batch reversed successfully.');
    }

    public function lock(Request $request)
    {
        $this->abortIfLocked();

        $extras = tenant()->settings->extras ?? [];
        $extras['financing_opening_locked_at'] = now()->toIso8601String();
        $extras['financing_opening_locked_by'] = $request->user()?->id;
        tenant()->settings->update(['extras' => $extras]);

        return back()->with('success', 'Financing opening balances locked.');
    }

    public function unlock(Request $request)
    {
        abort_unless($request->user()?->can('settings.manage'), 403);

        if (! $this->isLocked()) {
            return back()->with('error', 'Financing opening balances are already unlocked.');
        }

        $data = $request->validate([
            'access_code' => ['required', 'string'],
        ], [
            'access_code.required' => 'Enter the access code.',
        ]);

        $this->assertAccessCode($data['access_code']);

        $extras = tenant()->settings->extras ?? [];
        unset($extras['financing_opening_locked_at'], $extras['financing_opening_locked_by']);
        tenant()->settings->update(['extras' => $extras]);

        return back()->with('success', 'Financing opening balances unlocked.');
    }

    private function abortIfLocked(): void
    {
        if ($this->isLocked()) {
            abort(403, 'Financing opening balances are locked.');
        }
    }

    private function isLocked(): bool
    {
        return filled(tenant()?->settings?->extras['financing_opening_locked_at'] ?? null);
    }

    /**
     * @return array{locked_at: string|null, locked_by: string|null}
     */
    private function lockMeta(): array
    {
        $extras = tenant()?->settings?->extras ?? [];
        $lockedAt = $extras['financing_opening_locked_at'] ?? null;
        $lockedById = $extras['financing_opening_locked_by'] ?? null;
        $lockedBy = null;
        if ($lockedById) {
            $lockedBy = \App\Models\User::query()->find($lockedById)?->name;
        }

        return [
            'locked_at' => $lockedAt ? Carbon::parse($lockedAt)->toDayDateTimeString() : null,
            'locked_by' => $lockedBy,
        ];
    }

    private function assertAccessCode(string $code): void
    {
        $hash = tenant()?->settings?->extras['transaction_access_code_hash'] ?? null;
        $valid = $hash
            ? \Illuminate\Support\Facades\Hash::check($code, $hash)
            : hash_equals((string) config('coopos.default_transaction_access_code', '1234'), $code);

        if (! $valid) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'access_code' => 'Invalid access code.',
            ]);
        }
    }

    /**
     * @param  array<int, string|null>|false  $data
     */
    private function csvRowIsEmpty(array|false $data): bool
    {
        if ($data === false) {
            return true;
        }

        foreach ($data as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function fiscalYear(?string $year): array
    {
        $settings = tenant()?->settings
            ?? TenantSetting::query()->where('tenant_id', TenantContext::id())->first();
        $startMonth = (int) ($settings?->fiscal_year_start_month ?: 1);
        $year = (int) ($year ?: now()->year);
        $start = Carbon::create($year, $startMonth, 1)->startOfDay();
        $end = $start->copy()->addYear()->subDay()->endOfDay();

        return [$start, $end];
    }
}
