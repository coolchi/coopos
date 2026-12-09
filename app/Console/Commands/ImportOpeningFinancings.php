<?php

namespace App\Console\Commands;

use App\Domain\IslamicFinance\OpeningFinancingService;
use App\Enums\IslamicStructure;
use App\Enums\MemberStatus;
use App\Models\IslamicFinancingProduct;
use App\Models\Member;
use App\Models\MurabahaFinancing;
use App\Models\QardHasanFinancing;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ImportOpeningFinancings extends Command
{
    protected $signature = 'financing:import-opening-balances
                            {file : Path to the CSV file}
                            {tenant : Tenant slug or ID}
                            {--opening-date= : Opening date in YYYY-MM-DD format (defaults to fiscal year start)}
                            {--dry-run : Validate without actually importing}';

    protected $description = 'Import outstanding financing balances from a CSV file for a tenant';

    public function handle(OpeningFinancingService $service): int
    {
        $filePath = $this->argument('file');
        $tenantIdentifier = $this->argument('tenant');
        $openingDateInput = $this->option('opening-date');
        $dryRun = $this->option('dry-run');

        if (! file_exists($filePath)) {
            $this->error("File not found: {$filePath}");

            return Command::FAILURE;
        }

        $tenant = Tenant::query()
            ->where('slug', $tenantIdentifier)
            ->orWhere('id', $tenantIdentifier)
            ->first();

        if (! $tenant) {
            $this->error("Tenant not found: {$tenantIdentifier}");

            return Command::FAILURE;
        }

        TenantContext::set($tenant);

        $openingDate = $openingDateInput
            ? CarbonImmutable::parse($openingDateInput)->startOfDay()
            : $this->defaultOpeningDate($tenant);

        $this->info("Tenant: {$tenant->name}");
        $this->info("Opening date: {$openingDate->toDateString()}");
        $this->info("File: {$filePath}");

        $handle = fopen($filePath, 'r');
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), fgetcsv($handle) ?: []);

        if ($header === [] || $header === [null] || $header === ['']) {
            fclose($handle);
            $this->error('The CSV file is missing a header row.');

            return Command::FAILURE;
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
                $this->error("CSV must include a {$col} column.");

                return Command::FAILURE;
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
            $this->error('No financing rows found in the CSV.');

            return Command::FAILURE;
        }

        $this->info("Found ".count($rows)." rows to import.");

        if ($dryRun) {
            $this->warn('Dry run mode - no data will be imported.');
            $valid = $this->validateRowsFully($rows, $header);

            return $valid ? Command::SUCCESS : Command::FAILURE;
        }

        if (! $this->confirm('Proceed with import?', true)) {
            $this->info('Import cancelled.');

            return Command::SUCCESS;
        }

        $result = $service->import($rows, $openingDate, basename($filePath));

        $this->newLine();
        $this->info("Imported: {$result['imported']}");
        $this->info("Failed: {$result['failed']}");
        $this->info("Batch UUID: {$result['batch']->uuid}");

        if ($result['errors']) {
            $this->newLine();
            $this->warn('Errors:');
            foreach (array_slice($result['errors'], 0, 20) as $error) {
                $this->line("  - {$error}");
            }
            if (count($result['errors']) > 20) {
                $this->line('  ... and '.(count($result['errors']) - 20).' more errors');
            }
        }

        return $result['failed'] > 0 && $result['imported'] === 0
            ? Command::FAILURE
            : Command::SUCCESS;
    }

    private function defaultOpeningDate(Tenant $tenant): CarbonImmutable
    {
        $settings = $tenant->settings;
        $startMonth = (int) ($settings?->fiscal_year_start_month ?: 1);
        $year = now()->year;

        return CarbonImmutable::create($year, $startMonth, 1)->startOfDay();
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
     * Full validation for dry-run: looks up members, products, checks duplicates.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  array<int, string>  $header
     */
    private function validateRowsFully(array $rows, array $header): bool
    {
        $errors = [];
        $line = 1;
        $seenInBatch = [];

        foreach ($rows as $row) {
            $line++;
            $memberNumber = trim((string) ($row['membership_number'] ?? $row['member'] ?? ''));
            $productIdentifier = trim((string) ($row['product'] ?? $row['product_name'] ?? $row['product_uuid'] ?? $row['product_id'] ?? ''));
            $outstandingRaw = $row['outstanding_amount_kobo'] ?? $row['outstanding_kobo'] ?? null;
            $externalRef = trim((string) ($row['external_ref'] ?? $row['external_reference'] ?? $row['ref'] ?? ''));

            if ($memberNumber === '') {
                continue;
            }

            $issues = [];

            $member = Member::query()->where('membership_number', $memberNumber)->first();
            if (! $member) {
                $issues[] = "unknown member: {$memberNumber}";
            } elseif ($member->status !== MemberStatus::Active) {
                $issues[] = "member {$memberNumber} is not active";
            }

            if ($productIdentifier === '') {
                $issues[] = 'missing product';
            } else {
                $product = $this->resolveProduct($productIdentifier);
                if ($product === null) {
                    $issues[] = "unknown product: {$productIdentifier}";
                } elseif (is_string($product)) {
                    $issues[] = $product;
                }
            }

            if ($outstandingRaw === null || $outstandingRaw === '') {
                $issues[] = 'missing outstanding_amount_kobo';
            } elseif (! is_numeric(str_replace([',', ' '], '', (string) $outstandingRaw))) {
                $issues[] = 'invalid outstanding amount';
            } elseif ((int) str_replace([',', ' '], '', (string) $outstandingRaw) <= 0) {
                $issues[] = 'outstanding amount must be greater than zero';
            }

            if ($externalRef !== '') {
                if ($this->externalRefExists($externalRef)) {
                    $issues[] = "external_ref '{$externalRef}' already exists";
                }
            }

            $batchKey = $memberNumber.':'.$productIdentifier.':'.$externalRef;
            if (isset($seenInBatch[$batchKey])) {
                $issues[] = 'duplicate row in this file';
            }
            $seenInBatch[$batchKey] = true;

            if ($issues) {
                $errors[] = "Row {$line} ({$memberNumber}): ".implode(', ', $issues);
            }
        }

        if ($errors) {
            $this->newLine();
            $this->error('Validation errors found:');
            foreach (array_slice($errors, 0, 30) as $error) {
                $this->line("  - {$error}");
            }
            if (count($errors) > 30) {
                $this->line('  ... and '.(count($errors) - 30).' more errors');
            }

            return false;
        }

        $this->info('All rows passed validation.');

        return true;
    }

    /**
     * @return IslamicFinancingProduct|string|null Product on success, error string if ambiguous, null if not found
     */
    private function resolveProduct(string $identifier): IslamicFinancingProduct|string|null
    {
        if (Str::isUuid($identifier)) {
            return IslamicFinancingProduct::query()->where('uuid', $identifier)->first();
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
            return null;
        }

        if ($products->count() > 1) {
            return "ambiguous product name '{$identifier}' matches {$products->count()} products";
        }

        return $products->first();
    }

    private function externalRefExists(string $externalRef): bool
    {
        return MurabahaFinancing::query()
            ->where('is_opening_balance', true)
            ->where('external_ref', $externalRef)
            ->exists()
            || QardHasanFinancing::query()
                ->where('is_opening_balance', true)
                ->where('external_ref', $externalRef)
                ->exists();
    }
}
