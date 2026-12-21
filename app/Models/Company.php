<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Company extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'branch_id',
        'company_name',
        'company_code',
        'amount',
        'stocka',
        'stockb',
        'stockbb',
    ];

    public function branch()
    {
        return $this->belongsTo('App\Models\Branch');
    }

    public function payment_methods()
    {
        return $this->hasMany('App\Models\PaymentMethod');
    }

    /**
     * Set Stock A / B / BB from the loans, so they always equal the
     * Loan Listing by Interest Total report:
     *   Stock A  = Loan Balance of SKIM A loans
     *   Stock B  = Loan Amount of SKIM B loans
     *   Stock BB = Loan Balance of SKIM B loans
     * (deleted and Fully Paid loans not counted).
     * Any difference is written to the stock log as "Stock Recalculated".
     */
    public static function syncStockFromLoans(): void
    {
        $totals = \Illuminate\Support\Facades\DB::table('loans')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'Fully Paid');
            })
            ->groupBy('company_id')
            ->selectRaw("company_id,
                SUM(CASE WHEN interest_group = 'SKIM A' THEN balance ELSE 0 END)     AS stocka,
                SUM(CASE WHEN interest_group = 'SKIM B' THEN loan_amount ELSE 0 END) AS stockb,
                SUM(CASE WHEN interest_group = 'SKIM B' THEN balance ELSE 0 END)     AS stockbb")
            ->get()
            ->keyBy('company_id');

        $types = ['stocka' => 'a', 'stockb' => 'b', 'stockbb' => 'bb'];

        foreach (self::all() as $company) {
            $row = $totals->get($company->id);
            $changed = false;

            foreach ($types as $column => $type) {
                $correct = round((float) ($row->{$column} ?? 0), 2);
                $current = round((float) $company->{$column}, 2);
                if (abs($correct - $current) < 0.005) {
                    continue;
                }

                StockLog::create([
                    'company_id'  => $company->id,
                    'loan_id'     => 0,
                    'type'        => 'adjust',
                    'stock_type'  => $type,
                    'description' => 'Stock Recalculated',
                    'prev_amount' => $current,
                    'amount'      => round($correct - $current, 2),
                    'total'       => $correct,
                ]);
                $company->{$column} = $correct;
                $changed = true;
            }

            if ($changed) {
                $company->save();
            }
        }
    }
}
