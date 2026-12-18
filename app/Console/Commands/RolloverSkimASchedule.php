<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Traits\IncrementsScheduleCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\PaymentSchedule;
use App\Models\Loan;
use App\Models\Payment;
use Carbon\Carbon;

class RolloverSkimASchedule extends Command
{
    use IncrementsScheduleCode;

    protected $signature   = 'schedule:rollover-skim-a';
    protected $description = 'Auto-create next month payment schedule for SKIM A loans whose latest due_date is today';

    public function handle(): void
    {
        $today = Carbon::today();

        $this->info("Running SKIM A rollover for due_date: {$today->toDateString()}");

        $loans = DB::table('loans')
            ->whereNull('deleted_at')
            ->where('interest_group', 'SKIM A')
            ->where('closed', 0)
            ->whereColumn('paid', '<', 'payment')
            ->select('loan_code', 'company_id', 'customer_id')
            ->get();

        if ($loans->isEmpty()) {
            $this->info('No SKIM A loans found.');
            $this->syncLoanTotals();
            return;
        }

        $created = 0;
        $skipped = 0;

        foreach ($loans as $loan) {
            $latestSchedule = PaymentSchedule::where('loan_code', $loan->loan_code)
                ->orderByDesc('due_date')
                ->first();

            if (! $latestSchedule) {
                $this->warn("No schedule found for loan_code: {$loan->loan_code}");
                continue;
            }

            $latestDueDate = Carbon::parse($latestSchedule->due_date);

            // Only rollover if latest due_date is today or in the past
            if ($latestDueDate->greaterThan($today)) {
                $this->info("Loan {$loan->loan_code} already up to date (latest: {$latestDueDate->toDateString()}), skipping.");
                $skipped++;
                continue;
            }

            $currentSchedule    = $latestSchedule;
            $totalInterestAdded = 0;

            while (true) {
                $nextDueDate = Carbon::parse($currentSchedule->due_date)->addMonth();

                $alreadyExists = PaymentSchedule::where('loan_code', $loan->loan_code)
                    ->whereDate('due_date', $nextDueDate->toDateString())
                    ->first();

                if ($alreadyExists) {
                    // Move pointer forward, don't double-count interest
                    $currentSchedule = $alreadyExists;
                } else {
                    $newScheduleCode = $this->incrementScheduleCode($currentSchedule->schedule_code, $loan->loan_code);

                    $currentSchedule = PaymentSchedule::create([
                        'schedule_code'        => $newScheduleCode,
                        'loan_code'            => $currentSchedule->loan_code,
                        'company_id'           => $currentSchedule->company_id,
                        'customer_id'          => $currentSchedule->customer_id,
                        'due_date'             => $nextDueDate->toDateString(),
                        'payment_amount'       => 0,
                        'paid_amount'          => 0,
                        'discount_amount'      => 0,
                        'interest_amount'      => $currentSchedule->interest_amount,
                        'interest_paid_amount' => 0,
                        'late_amount'          => 0,
                        'late_paid_amount'     => 0,
                        'closed'               => 0,
                    ]);

                    $totalInterestAdded += (float) $currentSchedule->interest_amount;

                    $this->info("Created {$currentSchedule->schedule_code} for {$loan->loan_code} due {$nextDueDate->toDateString()}");
                    $created++;
                }

                // Stop once we have a schedule beyond today
                if ($nextDueDate->greaterThan($today)) {
                    break;
                }
            }

            // Update interest in loans for all newly created schedules
            // if ($totalInterestAdded > 0) {
            //     DB::table('loans')
            //         ->where('loan_code', $loan->loan_code)
            //         ->increment('interest', $totalInterestAdded);

            //     $this->info("Updated interest +{$totalInterestAdded} for {$loan->loan_code}");
            // }
        }

        $this->info("Done. Created: {$created}, Skipped: {$skipped}");
        Log::info("SKIM A Rollover — Created: {$created}, Skipped: {$skipped}, Date: {$today->toDateString()}");

        $this->syncLoanTotals();
    }

    /**
     * Keep each loan's saved Outstd and Payment Due correct (safe to run every night):
     *  - SKIM A Outstd = balance + unpaid late (Loan::calculateOutstanding)
     *  - loans with no payment yet: Payment Due = first schedule still owing
     *    (loans that were created with "today + 1 month" instead of "Year/Month + 1 month")
     * Only outstanding / next_due_date / next_due_amount are touched.
     */
    private function syncLoanTotals(): void
    {
        $outstdFixed = 0;
        $dueFixed    = 0;

        foreach (Loan::where('interest_group', 'SKIM A')->get() as $loan) {
            $new = round(max(0, $loan->calculateOutstanding()), 2);
            if (abs((float) $loan->outstanding - $new) >= 0.005) {
                DB::table('loans')->where('id', $loan->id)->update(['outstanding' => $new]);
                $outstdFixed++;
            }
        }

        $paidLoanIds = Payment::query()->distinct()->pluck('loan_id')->flip();

        foreach (Loan::all() as $loan) {
            if (isset($paidLoanIds[$loan->id])) continue;

            $owing = '(payment_amount - (paid_amount + discount_amount)) + (interest_amount - interest_paid_amount) + (late_amount - late_paid_amount)';
            $first = PaymentSchedule::where('loan_code', $loan->loan_code)
                ->whereRaw("{$owing} > 0")
                ->orderBy('due_date', 'asc')
                ->first();
            if (!$first) continue;

            $dueDate = substr((string) $first->due_date, 0, 10);
            if (substr((string) $loan->next_due_date, 0, 10) === $dueDate) continue;

            $amount = PaymentSchedule::where('loan_code', $loan->loan_code)
                ->whereDate('due_date', $dueDate)
                ->selectRaw("SUM({$owing}) as owing")
                ->value('owing');

            DB::table('loans')->where('id', $loan->id)->update([
                'next_due_date'   => $dueDate,
                'next_due_amount' => round((float) $amount, 2),
            ]);
            $dueFixed++;
        }

        // Deleted loans are closed, so no job touches them again
        DB::table('loans')->whereNotNull('deleted_at')->where('closed', 0)->update(['closed' => 1]);

        // Deleted loans whose Stock A / B / BB was never given back
        $stockFixed = 0;
        foreach (Loan::onlyTrashed()->get() as $loan) {
            DB::transaction(function () use ($loan, &$stockFixed) {
                if ($loan->reverseStock()) {
                    $stockFixed++;
                }
            });
        }

        $this->info("Loan totals synced. Outstd fixed: {$outstdFixed}, Payment Due fixed: {$dueFixed}, Deleted loan stock fixed: {$stockFixed}");
        Log::info("Loan totals sync — Outstd fixed: {$outstdFixed}, Payment Due fixed: {$dueFixed}, Deleted loan stock fixed: {$stockFixed}");
    }
}
