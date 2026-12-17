<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class AdditionalFees extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'id',
       'reason',
       'amount',
       'status',
       'school_branch_id',
       'specialty_id',
       'student_id',
       'due_date',
       'additionalfee_category_id'
    ];

    protected $cast = [
         'amount' => 'float'
    ];
    public $incrementint = 'false';
    public $keyType = 'string';

    public $table = 'additional_fees';

    public function additionalFeeTranctions() : HasMany {
         return $this->hasMany(AdditionalFeeTransactions::class, 'fee_id');
    }
    public function feeCategory() : BelongsTo {
        return $this->belongsTo(AdditionalFeesCategory::class, 'additionalfee_category_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function specialty()
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    /**
     * What the student has paid towards this fee. Transactions are the
     * source of truth: a withSum('additionalFeeTranctions as amount_paid_sum')
     * or loaded transactions are used when present, otherwise they are summed.
     */
    public function paidAmount(): float
    {
        if (array_key_exists('amount_paid_sum', $this->attributes)) {
            return round((float) $this->attributes['amount_paid_sum'], 2);
        }
        if ($this->relationLoaded('additionalFeeTranctions')) {
            return round((float) $this->additionalFeeTranctions->sum('amount'), 2);
        }
        return round((float) $this->additionalFeeTranctions()->sum('amount'), 2);
    }

    /** A money amount in whole cents, so amounts compare exactly. */
    public static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /** What is still owed, never below zero. */
    public function balance(): float
    {
        return max(0.0, round((float) $this->amount - $this->paidAmount(), 2));
    }

    /**
     * Fields that can no longer change, given the payments already made.
     *
     * - No payment yet: everything can change.
     * - Partly paid: the category is fixed (receipts were issued for it) and
     *   the amount cannot go below what was paid.
     * - Fully paid: the fee is settled, so only the reason can change.
     *
     * @return array<string, string> field => why it is locked
     */
    public function lockedFields(): array
    {
        $paid = $this->paidAmount();
        if ($paid <= 0) {
            return [];
        }
        $locked = [
            'additionalfee_category_id' => 'Payments were recorded against this category.',
        ];
        if (self::cents($paid) >= self::cents($this->amount)) {
            $locked['amount'] = 'The fee is fully paid.';
            $locked['due_date'] = 'The fee is fully paid.';
        }
        return $locked;
    }

    /**
     * The changes in $changes that a locked field would refuse, as messages.
     * A value equal to the current one is not a change.
     *
     * @param array<string, mixed> $changes
     * @return array<int, string>
     */
    public function lockedChanges(array $changes): array
    {
        $labels = [
            'additionalfee_category_id' => 'category',
            'amount' => 'amount',
            'due_date' => 'due date',
        ];
        $problems = [];
        foreach ($this->lockedFields() as $field => $why) {
            if (!array_key_exists($field, $changes) || $changes[$field] === null) {
                continue;
            }
            $current = $this->getRawOriginal($field);
            $same = match ($field) {
                'amount' => self::cents($changes[$field]) === self::cents($current),
                'due_date' => $current !== null
                    && \Illuminate\Support\Carbon::parse($changes[$field])->toDateString()
                        === \Illuminate\Support\Carbon::parse($current)->toDateString(),
                default => (string) $changes[$field] === (string) $current,
            };
            if (!$same) {
                $problems[] = "The {$labels[$field]} can't change: {$why}";
            }
        }
        $paid = $this->paidAmount();
        if (
            array_key_exists('amount', $changes) && $changes['amount'] !== null
            && !array_key_exists('amount', $this->lockedFields())
            && self::cents($changes['amount']) < self::cents($paid)
        ) {
            $problems[] = "The amount can't be below the {$paid} already paid.";
        }
        return $problems;
    }

    /** The status a fee of $amount with $paid paid so far should have. */
    public static function statusFor(float $amount, float $paid): string
    {
        if ($paid > 0 && round($paid, 2) >= round($amount, 2)) {
            return 'paid';
        }
        return $paid > 0 ? 'partially_paid' : 'unpaid';
    }

    /** Recompute the status from the transactions and save it. */
    public function syncPaymentStatus(): void
    {
        $this->unsetRelation('additionalFeeTranctions');
        unset($this->attributes['amount_paid_sum']);
        $status = self::statusFor((float) $this->amount, $this->paidAmount());
        // 'due' marks an unpaid fee past its due date; keep it while nothing is paid.
        if (!($status === 'unpaid' && $this->status === 'due')) {
            $this->status = $status;
        }
        if ($this->isDirty('status')) {
            $this->save();
        }
    }

}
