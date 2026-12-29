<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\DailyReport;
use App\Models\Company;
use App\Models\Loan;
use App\Models\Expense;
use App\Models\PaymentMethod;
use Carbon\Carbon;
use DB;

class DailyReportAutoSave extends Command
{
    protected $signature = 'dailyreport:autosave';
    protected $description = 'Auto create daily report for all companies';

    public function handle()
    {
        $today = Carbon::now();
        $yesterday = Carbon::yesterday();

        Company::syncStockFromLoans();
        $companies = Company::all();

        foreach ($companies as $company) {

            // Calculate loan_topup (sum of all loan_amount for this company created yesterday)
            $loan_topup = Loan::where('company_id', $company->id)
                ->whereDate('created_at', '<=', $yesterday)
                ->sum('loan_amount');

            // Payment = Total Paid on the Dashboard (paid + interest paid + late paid)
            $payment = Loan::where('company_id', $company->id)
                ->sum(DB::raw('COALESCE(paid,0) + COALESCE(interest_paid,0) + COALESCE(late_paid,0)'));

            // Expenses = Total Expenses B on the Dashboard (Total Expenses A + Total Capital, both money out)
            $expensesA = Expense::where('company_id', $company->id)
                ->where('expense_type', 'expense')
                ->sum('amount');
            $capital = Loan::where('company_id', $company->id)->sum('capital');
            $expenses = $expensesA - abs($capital);

            // Account Total = Total Cash & Bank on the Dashboard (all account balances)
            $account_total_amount = PaymentMethod::where('company_id', $company->id)
                ->sum('amount');

            DailyReport::firstOrCreate(
                [
                    'company_id' => $company->id,
                    'closing_date' => $yesterday->format('Y-m-d'),
                ],
                [
                    'stock_a' => $company->stocka ?? 0,
                    'stock_b' => $company->stockb ?? 0,
                    'stock_bb' => $company->stockbb ?? 0,
                    'company_amount' => $company->amount ?? 0,
                    'loan_topup' => $loan_topup ?? 0,
                    'payment' => $payment ?? 0,
                    'expenses_a' => $expensesA ?? 0,
                    'expenses' => $expenses ?? 0,
                    'account_total_amount' => $account_total_amount ?? 0,
                    'created_date' => $today,
                ]
            );
        }

        $this->info('Daily Reports Auto Created');
        return 0;
    }
}