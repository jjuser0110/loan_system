<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Loan extends Model
{
    use SoftDeletes;
    use HasFactory;

    protected $casts = [
        'loan_amount' => 'decimal:2',
        'interest_rate' => 'decimal:4',
        'installment' => 'decimal:2',
        'first_payment' => 'decimal:2',
        'last_payment' => 'decimal:2',
        'processing_fee' => 'decimal:2',
        'stamp_fee' => 'decimal:2',
        'capital' => 'decimal:2',
        'payment' => 'decimal:2',
        'paid' => 'decimal:2',
        'balance' => 'decimal:2',
        'interest' => 'decimal:2',
        'interest_paid' => 'decimal:2',
        'interest_balance' => 'decimal:2',
        'late' => 'decimal:2',
        'late_paid' => 'decimal:2',
        'late_balance' => 'decimal:2',
        'discount' => 'decimal:2',
        'outstanding' => 'decimal:2',
        'next_due_amount' => 'decimal:2',
        'total_discount' => 'decimal:2',
      
    ];

    protected $fillable = [
        'loan_code',
        'company_id',
        'customer_id',
        'year_month',
        'interest_group',
        'loan_amount',
        'interest_rate',
        'loan_term',
        'installment',
        'first_payment',
        'last_payment',
        'processing_fee',
        'stamp_fee',
        'capital',
        'payment',
        'paid',
        'balance',
        'interest',
        'interest_paid',
        'interest_balance',
        'late',
        'late_paid',
        'late_balance',
        'discount',
        'outstanding',
        'next_due_date',
        'next_due_amount',
        'alternate_code',
        'receipt_no',
        'updated_by',
        'created_by',
        'closed',
        'payment_method_id',
        'status'
    ];

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class,'created_by', 'id');
    }

    public function updater()
    {
        return $this->belongsTo(User::class,'updated_by', 'id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'loan_id', 'id');
    }

    public function payment_schedules(){
        return $this->hasMany(PaymentSchedule::class, 'loan_code', 'loan_code');
    }

    public function payment_method_logs()
    {
        return $this->morphMany(PaymentMethodLog::class, 'content');
    }

    public function stock_logs()
    {
        return $this->morphMany(StockLog::class, 'content');
    }

    /**
     * Outstanding (Outstd) for this loan:
     *   SKIM A = balance + unpaid late
     *            (SKIM A interest is paid monthly and shown in Int / Payment Due; it is not added here)
     *   SKIM B = balance + unpaid late + unpaid interest
     */
    public function calculateOutstanding(): float
    {
        $outstanding = (float) $this->balance + (float) $this->late_balance;

        if ($this->interest_group !== 'SKIM A') {
            $outstanding += (float) $this->interest_balance;
        }

        return round($outstanding, 2);
    }

    /**
     * Take this loan back out of the company's Stock A / B / BB.
     * Adds up every stock change made for the loan and its payments
     * (loan created, payments, payment edits/deletes) and reverses the total.
     * Runs only once per loan.
     */
    public function reverseStock(): bool
    {
        $done = StockLog::withTrashed()
            ->where('loan_id', $this->id)
            ->where('description', 'Loan Deleted')
            ->exists();
        if ($done) {
            return false;
        }

        $company = Company::lockForUpdate()->find($this->company_id);
        if (!$company) {
            return false;
        }

        $columns = ['a' => 'stocka', 'b' => 'stockb', 'bb' => 'stockbb'];
        $changed = false;

        foreach ($columns as $type => $column) {
            $net = (float) StockLog::withTrashed()
                ->where('loan_id', $this->id)
                ->where('stock_type', $type)
                ->sum('amount');
            $net = round($net, 2);
            if (abs($net) < 0.005) {
                continue;
            }

            $before = (float) $company->{$column};
            $after  = round($before - $net, 2);

            $this->stock_logs()->create([
                'company_id'  => $company->id,
                'loan_id'     => $this->id,
                'type'        => 'delete',
                'stock_type'  => $type,
                'description' => 'Loan Deleted',
                'prev_amount' => $before,
                'amount'      => -$net,
                'total'       => $after,
            ]);
            $company->{$column} = $after;
            $changed = true;
        }

        if ($changed) {
            $company->save();
        }

        return $changed;
    }
}
