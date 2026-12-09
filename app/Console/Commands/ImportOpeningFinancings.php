<?php

namespace App\Console\Commands;

use App\Domain\IslamicFinance\OpeningFinancingService;
use App\Models\Tenant;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Console\Command;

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
            ? Carbon::parse($openingDateInput)->startOfDay()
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

        $requiredColumns = ['membership_number', 'product', 'outstanding_amount'];
        $alternates = [
            'membership_number' => ['member'],
            'product' => ['product_name'],
            'outstanding_amount' => ['outstanding'],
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
            $this->validateRows($rows);

            return Command::SUCCESS;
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

    private function defaultOpeningDate(Tenant $tenant): Carbon
    {
        $settings = $tenant->settings;
        $startMonth = (int) ($settings?->fiscal_year_start_month ?: 1);
        $year = now()->year;

        return Carbon::create($year, $startMonth, 1)->startOfDay();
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
     * @param  array<int, array<string, string>>  $rows
     */
    private function validateRows(array $rows): void
    {
        $errors = [];
        $line = 1;

        foreach ($rows as $row) {
            $line++;
            $memberNumber = trim((string) ($row['membership_number'] ?? $row['member'] ?? ''));
            $product = trim((string) ($row['product'] ?? $row['product_name'] ?? ''));
            $outstanding = $row['outstanding_amount'] ?? $row['outstanding'] ?? 0;

            if ($memberNumber === '') {
                continue;
            }

            $issues = [];
            if ($product === '') {
                $issues[] = 'missing product';
            }
            if (! is_numeric(str_replace([',', ' ', '-'], '', (string) $outstanding))) {
                $issues[] = 'invalid outstanding amount';
            }

            if ($issues) {
                $errors[] = "Row {$line} ({$memberNumber}): ".implode(', ', $issues);
            }
        }

        if ($errors) {
            $this->newLine();
            $this->warn('Validation issues found:');
            foreach (array_slice($errors, 0, 20) as $error) {
                $this->line("  - {$error}");
            }
            if (count($errors) > 20) {
                $this->line('  ... and '.(count($errors) - 20).' more issues');
            }
        } else {
            $this->info('All rows passed basic validation.');
        }
    }
}
