<?php

namespace App\Models;

use App\Models\Exam\Exam;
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

    /** What is still owed, never below zero. */
    public function balance(): float
    {
        return max(0.0, round((float) $this->fee - $this->paidAmount(), 2));
    }

    /** The status a fee of $fee with $paid paid so far should have. */
    public static function statusFor(float $fee, float $paid): string
    {
        if ($paid > 0 && self::cents($paid) >= self::cents($fee)) {
            return self::STATUS_PAID;
        }
        return $paid > 0 ? self::STATUS_PARTIALLY_PAID : self::STATUS_UNPAID;
    }

    /** Recompute the payment status from the transactions and save it. */
    public function syncPaymentStatus(): void
    {
        $this->unsetRelation('studentResitTransactions');
        unset($this->attributes['amount_paid_sum']);
        $this->payment_status = self::statusFor((float) $this->fee, $this->paidAmount());
        if ($this->isDirty('payment_status')) {
            $this->save();
        }
    }
}
