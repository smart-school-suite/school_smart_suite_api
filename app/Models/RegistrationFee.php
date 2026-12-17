<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\AcademicYear\SchoolAcademicYear;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RegistrationFee extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'title',
        'amount',
        'status',
        'student_id',
        'school_branch_id',
        'specialty_id',
        'school_academic_year_id',
    ];

    public const STATUS_UNPAID = 'not paid';
    public const STATUS_PARTIALLY_PAID = 'partially_paid';
    public const STATUS_PAID = 'paid';
    public const STATUS_BAD_DEBT = 'bad debt';

    protected $casts = [
        'amount' => 'float'
    ];

    public $incrementing = false;
    public $table = 'registration_fees';
    public $keyType = 'string';

    public function registrationFeeTransactions(): HasMany
    {
        return $this->hasMany(RegistrationFeeTransactions::class, 'registrationfee_id');
    }
    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function specialty()
    {
        return $this->belongsTo(Specialty::class, 'specialty_id');
    }

    public function schoolAcademicYear(): BelongsTo
    {
        return $this->belongsTo(SchoolAcademicYear::class, 'school_academic_year_id');
    }

    /**
     * What has been paid: the sum of the fee's transactions (from a withSum
     * when the query loaded one).
     */
    public function paidAmount(): float
    {
        if (array_key_exists('amount_paid_sum', $this->attributes)) {
            return round((float) $this->attributes['amount_paid_sum'], 2);
        }
        if ($this->relationLoaded('registrationFeeTransactions')) {
            return round((float) $this->registrationFeeTransactions->sum('amount'), 2);
        }
        return round((float) $this->registrationFeeTransactions()->sum('amount'), 2);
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
     * Recompute the status from the transactions and save it. A fee written
     * off as bad debt keeps that status while nothing is paid.
     */
    public function syncPaymentStatus(): void
    {
        $this->unsetRelation('registrationFeeTransactions');
        unset($this->attributes['amount_paid_sum']);
        $paid = $this->paidAmount();

        if ($paid > 0 && self::cents($paid) >= self::cents($this->amount)) {
            $status = self::STATUS_PAID;
        } elseif ($paid > 0) {
            $status = self::STATUS_PARTIALLY_PAID;
        } else {
            $status = $this->status === self::STATUS_BAD_DEBT ? self::STATUS_BAD_DEBT : self::STATUS_UNPAID;
        }

        $this->status = $status;
        if ($this->isDirty('status')) {
            $this->save();
        }
    }
}
