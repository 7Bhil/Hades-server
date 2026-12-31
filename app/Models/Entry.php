<?php

namespace App\Models;

use App\Enums\EntryStatus;
use App\Exceptions\Accounting\AccountingDomainException;
use Database\Factories\EntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id',
    'fiscal_year_id',
    'journal_id',
    'reference',
    'entry_date',
    'description',
    'idempotency_key',
    'reversal_of_entry_id',
    'created_by',
])]
class Entry extends Model
{
    /** @use HasFactory<EntryFactory> */
    use HasFactory;

    private static bool $allowServiceValidation = false;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entry_date' => 'date:Y-m-d',
            'status' => EntryStatus::class,
            'validated_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Entry $entry): void {
            if ($entry->status !== null && $entry->status !== EntryStatus::Draft) {
                throw new AccountingDomainException('New accounting entries must be created in draft status.');
            }

            $entry->status = EntryStatus::Draft;
        });

        static::updating(function (Entry $entry): void {
            $originalStatus = $entry->getRawOriginal('status');

            if ($originalStatus === EntryStatus::Validated->value) {
                throw new AccountingDomainException('Validated accounting entries are immutable and cannot be modified.');
            }

            if ($entry->isDirty('status') && $entry->status === EntryStatus::Validated && ! self::$allowServiceValidation) {
                throw new AccountingDomainException(
                    'Direct validation via Eloquent is forbidden. Use AccountingEntryService::validateEntry().'
                );
            }
        });

        static::deleting(function (Entry $entry): void {
            if ($entry->getRawOriginal('status') === EntryStatus::Validated->value) {
                throw new AccountingDomainException('Validated accounting entries cannot be deleted.');
            }
        });
    }

    /**
     * Execute a validation callback while temporarily enabling service-level status transitions.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withinValidationService(callable $callback): mixed
    {
        $previous = self::$allowServiceValidation;
        self::$allowServiceValidation = true;

        try {
            return $callback();
        } finally {
            self::$allowServiceValidation = $previous;
        }
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<FiscalYear, $this>
     */
    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    /**
     * @return BelongsTo<Journal, $this>
     */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(Journal::class);
    }

    /**
     * @return BelongsTo<Entry, $this>
     */
    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_entry_id');
    }

    /**
     * @return HasMany<Entry, $this>
     */
    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversal_of_entry_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function validatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<EntryLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(EntryLine::class)->orderBy('line_number');
    }

    /**
     * @return HasMany<AccountingAuditLog, $this>
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AccountingAuditLog::class);
    }

    public function isDraft(): bool
    {
        return $this->status === EntryStatus::Draft;
    }

    public function isValidated(): bool
    {
        return $this->status === EntryStatus::Validated;
    }
}
