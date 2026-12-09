<?php

namespace App\Models;

use App\Support\BelongsToBranch;
use App\Support\BelongsToTenant;
use App\Support\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinancingImportBatch extends Model
{
    use BelongsToBranch, BelongsToTenant, HasPublicUuid;

    protected $fillable = [
        'tenant_id', 'branch_id', 'opening_date', 'filename',
        'murabaha_count', 'qard_hasan_count', 'total_outstanding_kobo',
        'created_by', 'reversed_at', 'reversed_by',
    ];

    protected function casts(): array
    {
        return [
            'opening_date' => 'date',
            'reversed_at' => 'datetime',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    public function murabahaFinancings(): HasMany
    {
        return $this->hasMany(MurabahaFinancing::class, 'import_batch_id');
    }

    public function qardHasanFinancings(): HasMany
    {
        return $this->hasMany(QardHasanFinancing::class, 'import_batch_id');
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    public function totalCount(): int
    {
        return (int) $this->murabaha_count + (int) $this->qard_hasan_count;
    }
}
