<?php

use App\Enums\AccountType;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $this->seedOpeningBalanceEquityAccount();

        Schema::create('financing_import_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->date('opening_date');
            $table->string('filename')->nullable();
            $table->unsignedInteger('murabaha_count')->default(0);
            $table->unsignedInteger('qard_hasan_count')->default(0);
            $table->unsignedBigInteger('total_outstanding_kobo')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at']);
        });

        Schema::table('murabaha_financings', function (Blueprint $table) {
            $table->foreignId('import_batch_id')->nullable()
                ->after('financial_transaction_id')
                ->constrained('financing_import_batches')
                ->nullOnDelete();
            $table->boolean('is_opening_balance')->default(false)->after('import_batch_id');
            $table->string('external_ref')->nullable()->after('is_opening_balance');

            $table->index(['tenant_id', 'import_batch_id']);
            $table->index(['is_opening_balance', 'external_ref']);
        });

        Schema::table('qard_hasan_financings', function (Blueprint $table) {
            $table->foreignId('import_batch_id')->nullable()
                ->after('financial_transaction_id')
                ->constrained('financing_import_batches')
                ->nullOnDelete();
            $table->boolean('is_opening_balance')->default(false)->after('import_batch_id');
            $table->string('external_ref')->nullable()->after('is_opening_balance');

            $table->index(['tenant_id', 'import_batch_id']);
            $table->index(['is_opening_balance', 'external_ref']);
        });
    }

    public function down(): void
    {
        Schema::table('qard_hasan_financings', function (Blueprint $table) {
            $table->dropForeign(['import_batch_id']);
            $table->dropIndex(['tenant_id', 'import_batch_id']);
            $table->dropIndex(['is_opening_balance', 'external_ref']);
            $table->dropColumn(['import_batch_id', 'is_opening_balance', 'external_ref']);
        });

        Schema::table('murabaha_financings', function (Blueprint $table) {
            $table->dropForeign(['import_batch_id']);
            $table->dropIndex(['tenant_id', 'import_batch_id']);
            $table->dropIndex(['is_opening_balance', 'external_ref']);
            $table->dropColumn(['import_batch_id', 'is_opening_balance', 'external_ref']);
        });

        Schema::dropIfExists('financing_import_batches');
    }

    private function seedOpeningBalanceEquityAccount(): void
    {
        $tenants = DB::table('tenants')->pluck('id');

        foreach ($tenants as $tenantId) {
            $exists = DB::table('accounts')
                ->where('tenant_id', $tenantId)
                ->where('code', '3010')
                ->exists();

            if (! $exists) {
                DB::table('accounts')->insert([
                    'uuid' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'code' => '3010',
                    'name' => 'Opening Balance Equity',
                    'type' => AccountType::Equity->value,
                    'sort_order' => 15,
                    'is_system' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }
};
