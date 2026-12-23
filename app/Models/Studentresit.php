<?php

namespace App\Models;

use App\Models\Exam\Exam;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;

class Studentresit extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'school_branch_id',
        'student_id',
        'course_id',
        'exam_id',
        'payment_status',
        'fee',
        'attempts',
        'iscarry_over'
    ];

    protected $casts = [
        'fee' => "float",
        'deleted_at' => 'datetime',
    ];
    public $keyType = 'string';
    public $table = 'student_resits';
    public $incrementing = false;

    public function resitMark(): HasMany
    {
        return $this->hasMany(ResitMarks::class, "resit_id");
    }
    public function studentResitTransactions(): HasMany
    {
        return $this->hasMany(ResitFeeTransactions::class, 'resitfee_id');
    }
    public function courses(): BelongsTo
    {
        return $this->belongsTo(Courses::class, 'course_id');
    }
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class, 'exam_id');
    }

    public const STATUS_UNPAID = 'unpaid';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_PAID = 'paid';

    /**
     * How many times the student has sat this resit: the number of resit
     * scores recorded for it, never a stored counter. Loaded in lists with
     * withCount('resitMark').
     */
    protected function attempts(): Attribute
    {
        return Attribute::get(function () {
            if (array_key_exists('resit_mark_count', $this->attributes)) {
                return (int) $this->attributes['resit_mark_count'];
            }
            if ($this->relationLoaded('resitMark')) {
                return $this->resitMark->count();
            }
            return $this->exists ? $this->resitMark()->count() : 0;
        });
    }

    /**
     * Attempts already over and paid for in the past: every attempt that was
     * failed. A passed resit (soft deleted) ended on its last attempt, which
     * is the one its payments cover.
     */
    public function closedAttempts(): int
    {
        return max(0, $this->attempts - ($this->trashed() ? 1 : 0));
    }

    /**
     * What has been paid towards the attempt the student is on now. Each
     * attempt costs the fee, so the fee of every closed attempt is set
     * against the payments first.
     */
    public function paidForCurrentAttempt(): float
    {
        $paid = $this->paidAmount() - ((float) $this->fee * $this->closedAttempts());

        return max(0.0, round($paid, 2));
    }

    /** True when the attempt the student is on now is fully paid (a free resit always is). */
    public function isPaidForCurrentAttempt(): bool
    {
        return self::cents($this->paidForCurrentAttempt()) >= self::cents($this->fee);
    }

    /**
     * What has been paid towards the resit fee: the sum of its transactions
     * (from a withSum when the query loaded one).
     */
    public function paidAmount(): float
    {
        if (array_key_exists('amount_paid_sum', $this->attributes)) {
            return round((float) $this->attributes['amount_paid_sum'], 2);
        }
        if ($this->relationLoaded('studentResitTransactions')) {
            return round((float) $this->studentResitTransactions->sum('amount'), 2);
        }
        return round((float) $this->studentResitTransactions()->sum('amount'), 2);
    }

    /** A money amount in whole cents, so amounts compare exactly. */
    public static function cents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /** What is still owed for the current attempt, never below zero. */
    public function balance(): float
    {
        return max(0.0, round((float) $this->fee - $this->paidForCurrentAttempt(), 2));
    }

    /** The status a fee of $fee with $paid paid so far should have. */
    public static function statusFor(float $fee, float $paid): string
    {
        if ($paid > 0 && self::cents($paid) >= self::cents($fee)) {
            return self::STATUS_PAID;
        }
        return $paid > 0 ? self::STATUS_PARTIALLY_PAID : self::STATUS_UNPAID;
    }

    /**
     * Recompute the payment status of the current attempt from the
     * transactions and the scores recorded, and save it.
     */
    public function syncPaymentStatus(): void
    {
        $this->unsetRelation('studentResitTransactions');
        $this->unsetRelation('resitMark');
        unset($this->attributes['amount_paid_sum'], $this->attributes['resit_mark_count']);
        $this->payment_status = self::statusFor((float) $this->fee, $this->paidForCurrentAttempt());
        if ($this->isDirty('payment_status')) {
            $this->save();
        }
    }
}
