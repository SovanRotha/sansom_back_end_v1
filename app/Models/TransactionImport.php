<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'account_id',
    'file_name',
    'file_type',
    'file_path',
    'status',
    'imported_count',
    'error_count',
    'error_log',
    'started_at',
    'completed_at',
])]
class TransactionImport extends Model
{
    use BelongsToOwner;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function importedTransactions(): HasMany
    {
        return $this->hasMany(ImportedTransaction::class, 'import_id');
    }
}
