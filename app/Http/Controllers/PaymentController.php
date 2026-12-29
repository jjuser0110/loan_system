<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\Loan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\StockLog;
use App\Models\PaymentSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\LoanController;
use Exception;
use Carbon\Carbon;

class PaymentController extends Controller
{
    protected $loanController;
    
    public function __construct(LoanController $loanController)
    {
        $this->loanController = $loanController;
    }

    public function index(Request $request)
    {
        // Only the companies this user may see
        $companies = Company::orderBy('company_name');
        switch (Auth::user()->role_id) {
            case 1: break;
            case 2: $companies->where('branch_id', Auth::user()->branch_id); break;
            default: $companies->where('id', Auth::user()->company_id); break;
        }
        $companies = $companies->get();

        return view('payment.index')->with('companies', $companies);
    }

    public function load_payment(Request $request){
        try{
            $draw             = $request->input('draw');
            $search           = $request->input('search.value');
            $start            = $request->input('start', 0);
            $length           = $request->input('length', 10);

            // Safe column map — never pass raw user input to orderBy
            $columnMap = [
                'payment_code'         => 'payments.payment_code',
                'created_at'           => 'payments.created_at',
                'installment_calc'     => 'payments.payment_amount',
                'payment_amount'       => 'payments.payment_amount',
                'discount_amount'      => 'payments.discount_amount',
                'interest_paid_amount' => 'payments.interest_paid_amount',
                'late_paid_amount'     => 'payments.late_paid_amount',
                'top_up_capital'       => 'payments.top_up_capital',
                'top_up'               => 'payments.top_up',
                'deducted_balance'     => 'payments.payment_amount',
                'remark'               => 'payments.remark',
                'collection_type'      => 'payments.collection_type',
                'loan_code'            => 'loans.loan_code',
            ];

            $orderColumnIndex = $request->input('order.0.column', 0);
            $orderColumnData  = $request->input("columns.{$orderColumnIndex}.data", 'payment_code');
            $orderByColumn    = $columnMap[$orderColumnData] ?? 'payments.payment_code';
            $orderByDirection = in_array($request->input('order.0.dir'), ['asc', 'desc'])
                                ? $request->input('order.0.dir')
                                : 'desc';

            $query = Payment::query()
                ->select([
                    'payments.*',
                    'customers.customer_name as customer_name',
                    'customers.nric_number as nric_number',
                    'customers.customer_code as customer_code',
                    'companies.company_name as company_name',
                    'companies.company_code as company_code',
                    'branches.branch_name as branch_name',
                    'branches.branch_code as branch_code',
                    'users.username as created_by_name',
                    'loans.loan_code as loan_code',
                    'payment_methods.account_no as bank_account_no',
                    'payment_methods.owner_name as bank_owner_name',
                    'banks.bank_name as bank_name',
                    'loans.balance as balance',
                    'loans.loan_amount as loan_amount',
                    'loans.payment as payment',
                    'loans.capital as capital',
                    'loans.first_payment as first_payment',
                ])
                ->join('customers',       'customers.id',               '=', 'payments.customer_id')
                ->join('users',           'users.id',                   '=', 'payments.created_by')
                ->join('loans',           'loans.id',                   '=', 'payments.loan_id')
                ->join('companies',       'companies.id',               '=', 'loans.company_id')
                ->join('payment_methods', 'payments.payment_method_id', '=', 'payment_methods.id')
                ->join('banks',           'banks.id',                   '=', 'payment_methods.bank_id')
                ->join('branches',        'branches.id',                '=', 'companies.branch_id');

            switch (Auth::user()->role_id) {
                case 1: break;
                case 2: $query->where('companies.branch_id', Auth::user()->branch_id); break;
                case 3:
                case 4: $query->where('loans.company_id', Auth::user()->company_id); break;
                default: throw new Exception('Invalid role id.');
            }

            // Company filter (combined with the role scope using AND)
            if ($request->filled('company_id')) {
                $query->where('loans.company_id', $request->company_id);
            }

            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('payments.payment_code',    'like', "%{$search}%")
                    ->orWhere('customers.customer_name', 'like', "%{$search}%")
                    ->orWhere('customers.nric_number',   'like', "%{$search}%")
                    ->orWhere('customers.customer_code', 'like', "%{$search}%")
                    ->orWhere('companies.company_name',  'like', "%{$search}%")
                    ->orWhere('companies.company_code',  'like', "%{$search}%")
                    ->orWhere('branches.branch_code',    'like', "%{$search}%")
                    ->orWhere('branches.branch_name',    'like', "%{$search}%");
                });
            }

            if (isset($request->loan_code)) {
                $query->where('loans.loan_code', $request->loan_code);
            }

            // Date filter (All Payment page): payment date = payments.created_at
            if ($request->filled('from_date')) {
                $query->whereDate('payments.created_at', '>=', $request->from_date);
            }
            if ($request->filled('to_date')) {
                $query->whereDate('payments.created_at', '<=', $request->to_date);
            }

            $recordsTotal    = (clone $query)->count();

            // Totals of every filtered row (not only the visible page)
            $sums = (clone $query)->select([
                    DB::raw('COALESCE(SUM(payments.payment_amount),0) as paid'),
                    DB::raw('COALESCE(SUM(payments.discount_amount),0) as discount'),
                    DB::raw('COALESCE(SUM(payments.interest_paid_amount),0) as interest_paid'),
                    DB::raw('COALESCE(SUM(payments.late_paid_amount),0) as late_paid'),
                    DB::raw('COALESCE(SUM(payments.top_up_capital),0) as top_up_capital'),
                    DB::raw('COALESCE(SUM(payments.top_up),0) as top_up'),
                ])->toBase()->first();
            $recordsFiltered = $recordsTotal;

            $data = $query
                ->orderBy($orderByColumn, $orderByDirection) // ← NOW ACTUALLY USED
                ->skip($start)
                ->take($length)
                ->get();

            $running = [];
            foreach ($data as $row) {
                $loanId = $row->loan_id;

                if (!isset($running[$loanId])) {
                    $running[$loanId] = 0;
                }

                $running[$loanId] += $row->payment_amount;
                $running[$loanId] -= ($row->top_up ?? 0);
                $running[$loanId] += ($row->discount_amount ?? 0);

                $row->running_payment   = $running[$loanId];
                $row->installment_calc  = ($row->first_payment && $row->first_payment > 0)
                                        ? floor($row->running_payment / $row->first_payment)
                                        : null;
                $row->deducted_balance  = ($row->payment ?? 0) - $running[$loanId];
            }

            return response()->json([
                "draw"            => intval($draw),
                "recordsTotal"    => $recordsTotal,
                "recordsFiltered" => $recordsFiltered,
                "data"            => $data,
                "totals"          => $sums,
            ]);

        } catch(Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function load_payment_schedule(Request $request){
        try{
            $draw = $request->input('draw');
            $search = $request->input('search.value');
            $start = $request->input('start', 0);
            $length = $request->input('length', 10);
            $orderByColumn = $request->input('columns')[$request->input('order.0.column')]['data'];
            $orderByDirection = $request->input('order.0.dir');
            $query = PaymentSchedule::query()
                ->select([
                    'payment_schedules.*',
                    'customers.customer_name as customer_name',
                    'customers.nric_number as nric_number',
                    'customers.customer_code as customer_code',
                    'companies.company_name as company_name',
                    'companies.company_code as company_code',
                    'branches.branch_name as branch_name',
                    'branches.branch_code as branch_code',
                    'loans.next_due_date',
                    'loans.next_due_amount'
                ])
                ->join('customers', 'customers.id', '=', 'payment_schedules.customer_id')
                ->join('companies', 'companies.id', '=', 'payment_schedules.company_id')
                ->join('branches', 'branches.id', '=', 'companies.branch_id')
                ->join('loans', 'loans.loan_code', '=', 'payment_schedules.loan_code')
                ->whereNull('loans.deleted_at');

            switch (Auth::user()->role_id) {
                case 1:
                    break;

                case 2:
                    $query->where('companies.branch_id', Auth::user()->branch_id);
                    break;

                case 3:
                case 4:
                    $query->where('payment_schedules.company_id', Auth::user()->company_id);
                    break;

                default:
                    throw new Exception('Invalid role id.');
            }
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('payment_schedules.loan_code', 'like', "%{$search}%")
                    ->orWhere('customers.customer_name', 'like', "%{$search}%")
                    ->orWhere('customers.nric_number', 'like', "%{$search}%")
                    ->orWhere('customers.customer_code', 'like', "%{$search}%")
                    ->orWhere('companies.company_name', 'like', "%{$search}%")
                    ->orWhere('companies.company_code', 'like', "%{$search}%")
                    ->orWhere('branches.branch_code', 'like', "%{$search}%")
                    ->orWhere('branches.branch_name', 'like', "%{$search}%")
                    ->orWhere('payment_schedules.schedule_code', 'like', "%{$search}%");
                });
            }
            if(isset($request->loan_code)){
                $query->where('payment_schedules.loan_code', $request->loan_code);
            }

            if(isset($request->start_date) && $request->end_date){
                $query->whereBetween('loans.next_due_date', [
                    $request->start_date,
                    $request->end_date
                ]);
            }

            $totalsQuery = clone $query;
            $allData = $totalsQuery->get();
            $uniqueLoans = $allData->unique('loan_code');
            $total_due_amount = $uniqueLoans->sum('next_due_amount');
            $recordsTotal = $query->count();
            $data = $query->orderBy($orderByColumn, $orderByDirection)->skip($start)->take($length)->get();
            return response()->json([
                "draw" => intval($draw),
                "recordsTotal" => $recordsTotal,
                "recordsFiltered" => $recordsTotal,
                "data" => $data,
                'total_due_amount' => $total_due_amount
            ]);
        }
        catch(Exception $e){
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function create(Request $request)
    {
        $loan = Loan::where('loan_code',$request->loan_code)->first();
        if(!isset($loan) || $this->accessToLoan($loan) == false){
            $loan = null;
        }
        return view('payment.create')->with('loan', $loan);
    }

    public function search_customer(Request $request)
    {
        return response()->json($this->searchCustomersForUser($request->get('search')));
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();
            $v = $request->validate([
                'loan_code' => 'required|string',
                'payment_amount' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
                'late_paid_amount' => 'nullable|numeric',
                'interest_paid_amount' => 'nullable|numeric',
                'top_up' => 'nullable|numeric|min:0',
                'top_up_capital' => 'nullable|numeric|min:0',
                'collection_type' => 'nullable|string',
                'cheque' => 'nullable|string',
                'bank'=> 'nullable|string',
                'created_at' => 'nullable|date',
                'remark' => 'nullable|string',
            ]);
            bcscale(10);
            $loan = Loan::lockForUpdate()->where('loan_code',$v['loan_code'])->first();
            if(!$loan){
                throw new Exception('Loan not found.');
            }
            $prefix = $loan->loan_code.'-P';
            $payment_code = $this->getSequenceNumber($prefix,'payment_code');
            $payment_amount = $v['payment_amount'] ?? 0;
            $discount_amount = $v['discount_amount'] ?? 0;
            $total_payment = $payment_amount + $discount_amount;
            $late_paid_amount = $v['late_paid_amount'] ?? 0;
            $interest_paid_amount = $v['interest_paid_amount'] ?? 0;
            $top_up = $v['top_up'] ?? 0;
            $top_up_capital = $v['top_up_capital'] ?? 0;

            if ($late_paid_amount > $loan->late_balance) {
                throw new Exception('Late payment exceeds remaining late balance.');
            }

            if ($total_payment > $loan->balance) {
                throw new Exception('Payment exceeds remaining loan balance.');
            }

            $payment_method_query = PaymentMethod::where('id',$request->payment_method_id);
            switch (Auth::user()->role_id) {
                case 1:
                    break;
                case 2:
                    $payment_method_query->where('branch_id', Auth::user()->branch_id);
                    break;
                case 3:
                case 4:
                    $payment_method_query->where('company_id', Auth::user()->company_id);
                    break;
                default:
                    throw new Exception('Invalid role id.');
            }

            $pymt = $payment_method_query->lockForUpdate()->first();
            if(!$pymt){
                throw new Exception('Invalid payment method.');
            }
            if($pymt->is_active == 0){
                throw new Exception('Payment method is inactive.');
            }

            $p = Payment::create([
                'payment_code'     => $payment_code,
                'customer_id'      => $loan->customer_id,
                'loan_id'          => $loan->id,
                'late_paid_amount' => $late_paid_amount,
                'interest_paid_amount' => $interest_paid_amount,
                'top_up'           => $top_up,
                'top_up_capital'   => $top_up_capital,
                'payment_amount'   => $payment_amount,
                'discount_amount'  => $discount_amount,
                'collection_type'  => $v['collection_type'],
                'payment_method_id'=> $pymt->id,
                'created_by'       => Auth::user()->id,
                'remark'           => $v['remark'] ?? null,
            ]);

            if (!empty($v['created_at'])) {
                $newCreatedAt = Carbon::now()->setDateFrom(Carbon::parse($v['created_at']));
                DB::table('payments')
                    ->where('id', $p->id)
                    ->update(['created_at' => $newCreatedAt->toDateTimeString()]);
            }

            $pymt_before = $pymt->amount;
            $pymt_after  = $pymt->amount + ($late_paid_amount + $interest_paid_amount + $payment_amount - $top_up_capital);
            $pymt->update(['amount' => $pymt_after]);
            $p->payment_method_logs()->create([
                'type'              => 'payment',
                'description'       => 'Payment Created',
                'prev_amount'       => $pymt_before,
                'amount'            => ($late_paid_amount + $interest_paid_amount + $payment_amount - $top_up_capital),
                'payment_method_id' => $pymt->id,
                'total'             => $pymt_after,
            ]);

            $company = Company::where('id', $loan->company_id)->first();
            if(!$company){
                throw new Exception('Failed to get company details.');
            }

            // ── SKIM A ────────────────────────────────────────────────────────────
            if($loan->interest_group == "SKIM A"){
                $newBalance = $loan->balance - $total_payment;

                $this->allocateSkimAInterest($loan, $interest_paid_amount);

                $this->applyToOldestSchedules($loan, 'late_amount', 'late_paid_amount', $late_paid_amount);

                $interest_balance_change = 0;
                $aamount = ($p->payment_amount + $p->discount_amount) * -1;
                $new_stocka = $company->stocka + $aamount;
                $loan->stock_logs()->create([
                    'company_id'   => $company->id,
                    'loan_id'      => $loan->id,
                    'type'         => 'deduct',
                    'description'  => 'Payment Created',
                    'stock_type'   => 'a',
                    'prev_amount'  => $company->stocka,
                    'amount'       => $aamount,
                    'total'        => $new_stocka,
                ]);
                $company->update(['stocka' => $new_stocka]);

                if($total_payment >= $loan->payment){
                    $removeTarget = PaymentSchedule::lockForUpdate()
                        ->where('loan_code', $loan->loan_code)
                        ->orderBy('due_date', 'desc')
                        ->first();
                    if($removeTarget){
                        $removeTarget->delete();
                    }
                }
                // interest_balance_change stays 0: new schedules are generated by the cron job

                $finalBalanceA = $newBalance + $top_up;

                $loan->update([
                    'paid'             => $loan->paid + $payment_amount,
                    'balance'          => $finalBalanceA,
                    // 'interest'         => $loan->interest + $interest_balance_change,
                    'interest_paid'    => $loan->interest_paid + $interest_paid_amount,
                    'interest_balance' => ($loan->interest + $interest_balance_change) - ($loan->interest_paid + $interest_paid_amount),
                    'late_paid'        => $loan->late_paid + $late_paid_amount,
                    'late_balance'     => $loan->late_balance - $late_paid_amount,
                    'discount'         => $loan->discount + $discount_amount,
                    'loan_amount'      => $loan->loan_amount + $top_up,
                    'capital'          => $loan->capital + $top_up_capital,
                ]);

                $this->loanController->update_loan_misc($loan);

                if ($finalBalanceA <= 0) {
                    $loan->update(['next_due_amount' => 0]);
                } else {
                    $newNextDueAmount = bcmul((string)$finalBalanceA, bcdiv((string)$loan->interest_rate, '100'));
                    $loan->update(['next_due_amount' => $newNextDueAmount]);
                }
            }

            // ── SKIM B ────────────────────────────────────────────────────────────
            else if($loan->interest_group == "SKIM B"){
                $schedules = PaymentSchedule::lockForUpdate()
                    ->where('loan_code', $loan->loan_code)
                    ->whereRaw('payment_amount - (paid_amount + discount_amount) > 0')
                    ->orderBy('due_date', 'asc')
                    ->get();

                $remainingPayment  = $payment_amount;
                $remainingDiscount = $discount_amount;
                foreach($schedules as $s){
                    $owed = $s->payment_amount - ($s->paid_amount + $s->discount_amount);
                    if($remainingPayment <= 0 && $remainingDiscount <= 0) break;

                    if($remainingPayment > 0){
                        $paymentToApply  = min($remainingPayment, $owed);
                        $s->paid_amount += $paymentToApply;
                        $remainingPayment -= $paymentToApply;
                        $owed -= $paymentToApply;
                    }

                    if($remainingDiscount > 0 && $owed > 0){
                        $discountToApply    = min($remainingDiscount, $owed);
                        $s->discount_amount += $discountToApply;
                        $remainingDiscount  -= $discountToApply;
                        $owed -= $discountToApply;
                    }
                    $s->save();
                }

                if($late_paid_amount > 0){
                    $this->applyToOldestSchedules($loan, 'late_amount', 'late_paid_amount', $late_paid_amount);
                }

                if($interest_paid_amount > 0){
                    $this->applyToOldestSchedules($loan, 'interest_amount', 'interest_paid_amount', $interest_paid_amount);
                }

                $newBalanceAfterTopUp = $loan->balance - $total_payment + $top_up;
                $savedNextDueAmount   = $loan->next_due_amount; // ← save BEFORE loan update

                $loan->update([
                    'paid'             => $loan->paid + $payment_amount,
                    'balance'          => $newBalanceAfterTopUp,
                    'outstanding'      => $loan->outstanding - ($payment_amount + $late_paid_amount + $interest_paid_amount + $discount_amount) + $top_up,
                    'loan_amount'      => $loan->loan_amount + $top_up,
                    'interest_paid'    => $loan->interest_paid + $interest_paid_amount,
                    'interest_balance' => $loan->interest - ($loan->interest_paid + $interest_paid_amount),
                    'late_paid'        => $loan->late_paid + $late_paid_amount,
                    'late_balance'     => $loan->late_balance - $late_paid_amount,
                    'discount'         => $loan->discount + $discount_amount,
                    'capital'          => $loan->capital + $top_up_capital,
                ]);

                $this->loanController->update_loan_misc($loan);

                $this->syncLoanOutstandingAndStatus($loan);

                if ($newBalanceAfterTopUp <= 0) {
                    $loan->update(['next_due_amount' => 0]);
                } else {
                    $remainingDue = $savedNextDueAmount - $payment_amount - $discount_amount;
                    if ($remainingDue <= 0) {
                        $loan->update(['next_due_amount' => $loan->installment]);
                    } else {
                        $loan->update(['next_due_amount' => $remainingDue]);
                    }
                }

                $bbamount    = ($p->payment_amount + $p->discount_amount) * -1;
                $new_stockbb = $company->stockbb + $bbamount;
                $loan->stock_logs()->create([
                    'company_id'  => $company->id,
                    'loan_id'     => $loan->id,
                    'type'        => 'deduct',
                    'description' => 'Payment Created',
                    'stock_type'  => 'bb',
                    'prev_amount' => $company->stockbb,
                    'amount'      => $bbamount,
                    'total'       => $new_stockbb,
                ]);
                $company->update(['stockbb' => $new_stockbb]);

                if($loan->balance <= 0){
                    $bamount     = ($loan->loan_amount) * -1;
                    $new_stockb  = $company->stockb + $bamount;
                    $loan->stock_logs()->create([
                        'company_id'  => $company->id,
                        'loan_id'     => $loan->id,
                        'type'        => 'deduct',
                        'description' => 'Payment Created',
                        'stock_type'  => 'b',
                        'prev_amount' => $company->stockb,
                        'amount'      => $bamount,
                        'total'       => $new_stockb,
                    ]);
                    $company->update(['stockb' => $new_stockb]);
                }
            }

            else{
                throw new Exception('Invalid interest group.');
            }

            DB::commit();
            return response()->json(['success' => true, 'message' => "Payment created."]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first(),
            ]);
        } catch(Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function update(Request $request)
    {
        try {
            DB::beginTransaction();
            $v = $request->validate([
                'payment_id' => 'required|numeric',
                'payment_amount' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
                'late_paid_amount' => 'nullable|numeric',
                'interest_paid_amount' => 'nullable|numeric',
                'collection_type' => 'nullable|string',
                'cheque' => 'nullable|string',
                'top_up' => 'nullable|numeric|min:0',
                'top_up_capital' => 'nullable|numeric|min:0',
                'bank'=> 'nullable|string',
                'created_at' => 'nullable|date',
                'remark'=> 'nullable|string',
            ]);

            bcscale(10);
            $payment = Payment::lockForUpdate()->where('id',$request->payment_id)->first();
            if(!$payment || $this->accesstoPayment($payment) == false){
                throw new Exception('Failed to get selected payment.');
            }

            $loan = Loan::lockForUpdate()->where('id', $payment->loan_id)->first();
            if(!$loan){
                throw new Exception('Loan not found.');
            }

            $old_payment_amount = $payment->payment_amount ?? 0;
            $old_interest_paid = $payment->interest_paid_amount ?? 0;
            $old_late_paid = $payment->late_paid_amount ?? 0;
            $old_discount = $payment->discount_amount ?? 0;
            $old_top_up_capital    = $payment->top_up_capital    ?? 0;
            $old_total = $old_payment_amount + $old_discount;
            $prev_total_nett = $old_payment_amount + $old_interest_paid + $old_late_paid - $old_top_up_capital;
            $prev_payment_method_id = $payment->payment_method_id;

            $new_top_up_capital    = $v['top_up_capital']    ?? 0;
            $new_payment_amount = $v['payment_amount'] ?? 0;
            $new_interest_paid = $v['interest_paid_amount'] ?? 0;
            $new_late_paid = $v['late_paid_amount'] ?? 0;
            $new_discount = $v['discount_amount'] ?? 0;
            $new_total_nett = $new_payment_amount + $new_interest_paid + $new_late_paid - $new_top_up_capital;
            $new_total = $new_payment_amount + $new_discount;

            
            $diff_top_up_capital   = $new_top_up_capital - $old_top_up_capital;
            $diff_payment = $new_payment_amount - $old_payment_amount;
            $diff_interest_paid = $new_interest_paid - $old_interest_paid;
            $diff_late_paid = $new_late_paid - $old_late_paid;
            $diff_discount = $new_discount - $old_discount;
            $diff_total = $new_total - $old_total;

            $old_top_up   = $payment->top_up ?? 0;
            $new_top_up   = $v['top_up'] ?? 0;
            $diff_top_up  = $new_top_up - $old_top_up;

            $company = Company::where('id',$loan->company_id)->first();
            if(!$company){
                throw new Exception('Failed to get company details.');
            }
            $payment_method_query = PaymentMethod::where('id',$request->payment_method_id);
            switch (Auth::user()->role_id) {
                case 1:
                    break;

                case 2:
                    // same rule as store(): payment method must belong to the user's branch
                    $payment_method_query->where('branch_id', Auth::user()->branch_id);
                    break;

                case 3:
                case 4:
                    $payment_method_query->where('company_id', Auth::user()->company_id);
                    break;

                default:
                    throw new Exception('Invalid role id.');
            }

            $pymt = $payment_method_query->lockForUpdate()->first();
            if(!$pymt){
                throw new Exception('Invalid payment method.');
            }
            if($pymt->is_active == 0){
                throw new Exception('Payment method is inactive.');
            }

            $prev_pymt = PaymentMethod::where('id',$prev_payment_method_id)->lockForUpdate()->first();
            if(!$prev_pymt){
                throw new Exception('Unable to find previous payment method.');
            }
            // Same account: use ONE object. With two copies, the second save could be skipped
            // (when the amount looked unchanged) and the reversed amount was lost from the balance.
            if ($pymt->id == $prev_pymt->id) {
                $pymt = $prev_pymt;
            }

            $prev_final_amount = $prev_pymt->amount + ($prev_total_nett * -1);
            $payment->payment_method_logs()->create([
                'type'=> 'payment',
                'description'=>'Payment Updated',
                'prev_amount'=> $prev_pymt->amount,
                'payment_method_id'=>$prev_pymt->id,
                'amount' => $prev_total_nett * -1,
                'total' => $prev_final_amount
            ]);

            $prev_pymt->update(['amount'=>$prev_final_amount]);
            
            if($pymt){
                if($pymt->id == $prev_pymt->id){
                    $pamount = $prev_final_amount;
                }
                else{
                    $pamount = $pymt->amount;
                }
                $payment->payment_method_logs()->create([
                    'type'=> 'payment',
                    'description'=>'Payment Updated',
                    'prev_amount'=> $pamount,
                    'payment_method_id'=>$pymt->id,
                    'amount' => $new_total_nett,
                    'total' => $pamount + $new_total_nett
                ]);

                $pymt->update(['amount'=>$pamount + $new_total_nett]);
            }

            if ($diff_late_paid > $loan->late_balance) {
                throw new Exception('Late payment exceeds remaining late balance.');
            }

            if ($diff_total > $loan->balance) {
                throw new Exception('Payment exceeds remaining loan balance.');
            }

            if ($loan->interest_group == "SKIM A") {
                if ($diff_interest_paid > 0) {
                    $this->allocateSkimAInterest($loan, $diff_interest_paid);
                } elseif ($diff_interest_paid < 0) {
                    // deduct from latest schedules first
                    $this->deductFromLatestSchedules($loan, 'interest_paid_amount', abs($diff_interest_paid));
                }

                if ($diff_late_paid > 0) {
                    $this->applyToOldestSchedules($loan, 'late_amount', 'late_paid_amount', $diff_late_paid);
                } elseif ($diff_late_paid < 0) {
                    // deduct from latest schedules first
                    $this->deductFromLatestSchedules($loan, 'late_paid_amount', abs($diff_late_paid));
                }

                $newBalance = $loan->balance - $diff_total;
                $interest_balance_change = 0; // SET TO 0 DUE TO USE CRONJOB GENERATE NEW SCHEDULE
                $finalBalanceA = $newBalance + $diff_top_up; // ← correct, calculated before update

                if ($new_total >= $loan->payment) {
                    $removeTarget = PaymentSchedule::lockForUpdate()
                        ->where('loan_code', $loan->loan_code)
                        ->orderBy('due_date', 'desc')
                        ->first();

                    if ($removeTarget) {
                        $removeTarget->delete();
                    }
                }

                $loan->update([
                    'paid'             => $loan->paid + $diff_payment,
                    'balance'          => $finalBalanceA,
                    'loan_amount'      => $loan->loan_amount + $diff_top_up,
                    // 'interest'         => $loan->interest + $interest_balance_change,
                    'interest_paid'    => $loan->interest_paid + $diff_interest_paid,
                    'interest_balance' => ($loan->interest + $interest_balance_change) - ($loan->interest_paid + $diff_interest_paid),
                    'late_paid'        => $loan->late_paid + $diff_late_paid,
                    'late_balance'     => $loan->late_balance - $diff_late_paid,
                    'discount'         => $loan->discount + $diff_discount,
                    'capital'          => $loan->capital + $diff_top_up_capital,
                ]);

                $cbefore = $company->stocka;
                $camount  = ($diff_discount + $diff_payment) * -1;
                $cafter   = $company->stocka + $camount;
                if (($diff_discount + $diff_payment) != 0) {
                    $payment->stock_logs()->create([
                        'company_id'  => $company->id,
                        'loan_id'     => $loan->id,
                        'type'        => 'update',
                        'stock_type'  => 'a',
                        'description' => 'Payment Updated',
                        'prev_amount' => $cbefore,
                        'amount'      => $camount,
                        'total'       => $cafter,
                    ]);
                    $company->update(['stocka' => $cafter]);
                }

                $this->loanController->update_loan_misc($loan);

                if ($finalBalanceA <= 0) {
                    $loan->update(['next_due_amount' => 0]);
                } else {
                    // always recalculate for SKIM A based on new balance
                    $newNextDueAmountA = bcmul((string)$finalBalanceA, bcdiv((string)$loan->interest_rate, '100'));
                    $loan->update(['next_due_amount' => $newNextDueAmountA]);
                }

                } else if ($loan->interest_group == "SKIM B") {

                    $finalBalanceB = $loan->balance - $diff_total + $diff_top_up;
                    $savedNextDueAmount = $loan->next_due_amount; // save before misc overwrites it

                    $loan->update([
                        'paid'             => $loan->paid + $diff_payment,
                        'balance'          => $finalBalanceB,
                        'loan_amount'      => $loan->loan_amount + $diff_top_up,
                        'interest_paid'    => $loan->interest_paid + $diff_interest_paid,
                        'interest_balance' => $loan->interest - ($loan->interest_paid + $diff_interest_paid),
                        'late_paid'        => $loan->late_paid + $diff_late_paid,
                        'late_balance'     => $loan->late_balance - $diff_late_paid,
                        'discount'         => $loan->discount + $diff_discount,
                        'capital'          => $loan->capital + $diff_top_up_capital,
                    ]);

                    $this->loanController->update_loan_misc($loan);

                    $this->syncLoanOutstandingAndStatus($loan);

                    if ($finalBalanceB <= 0) {
                        $loan->update(['next_due_amount' => 0]);
                    } else {
                        // restore old payment first, then minus new payment
                        $restoredDue  = $savedNextDueAmount + $old_payment_amount + $old_discount;
                        $remainingDue = $restoredDue - $new_payment_amount - $new_discount;
                        if ($remainingDue <= 0) {
                            $loan->update(['next_due_amount' => $loan->installment]);
                        } else {
                            $loan->update(['next_due_amount' => $remainingDue]);
                        }
                    }

                    // STOCK
                    $bbbefore = $company->stockbb;
                    $bbamount = ($diff_discount + $diff_payment) * -1;
                    $bbafter  = $company->stockbb + $bbamount;
                    if (($diff_discount + $diff_payment) != 0) {
                        $payment->stock_logs()->create([
                            'company_id'  => $company->id,
                            'loan_id'     => $loan->id,
                            'type'        => 'update',
                            'stock_type'  => 'bb',
                            'description' => 'Payment Updated',
                            'prev_amount' => $bbbefore,
                            'amount'      => $bbamount,
                            'total'       => $bbafter,
                        ]);
                        $company->update(['stockbb' => $bbafter]);
                    }
                
                $last_stockb = StockLog::where('loan_id',$loan->id)->where('type','deduct')->where('stock_type','b')->first();
                if($last_stockb){
                    $bbefore = $company->stockb;
                    $bamount = ($last_stockb->amount) * -1;
                    $bafter = $company->stockb + $bamount;
            
                    $payment->stock_logs()->create([
                        'company_id'=>$company->id,
                        'loan_id'=>$loan->id,
                        'type'=>'update',
                        'stock_type'=>'b',
                        'description'=>'Payment Updated',
                        'prev_amount'=>$bbefore,
                        'amount'=>($bamount),
                        'total'=>$bafter
                    ]);
                    $company->update(['stockb' => $bafter]);
                    $last_stockb->delete();
                }
                if($loan->balance <= 0 && !$last_stockb){
                    $bbefore = $company->stockb;
                    $bamount = ($loan->loan_amount) * -1;
                    $bafter = $company->stockb + $bamount;
            
                    $payment->stock_logs()->create([
                        'company_id'=>$company->id,
                        'loan_id'=>$loan->id,
                        'type'=>'deduct',
                        'stock_type'=>'b',
                        'description'=>'Payment Updated',
                        'prev_amount'=>$bbefore,
                        'amount'=>($bamount),
                        'total'=>$bafter
                    ]);
                    $company->update(['stockb' => $bafter]);
                }

            } else {
                throw new Exception('Invalid interest group.');
            }
            $payment->timestamps = false;
            $payment->update([
                'payment_amount'        => $new_payment_amount,
                'interest_paid_amount'  => $new_interest_paid,
                'late_paid_amount'      => $new_late_paid,
                'discount_amount'       => $new_discount,
                'top_up'                => $new_top_up,
                'top_up_capital'        => $new_top_up_capital,
                'collection_type'       => $v['collection_type'] ?? $payment->collection_type,
                'payment_method_id'     => $pymt->id,
                'updated_by'            => Auth::user()->id,
                'remark'                => $v['remark'] ?? $payment->remark,
            ]);
            $payment->timestamps = true;

            $newCreatedAt = Carbon::parse($payment->created_at)
                ->setDateFrom(Carbon::parse($v['created_at']));

            DB::table('payments')
                ->where('id', $payment->id)
                ->update(['created_at' => $newCreatedAt->toDateTimeString()]);

            DB::commit();
            return response()->json(['success' => true, 'message' => 'Payment updated successfully.']);

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first()
            ]);
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function getByLoan(Request $request)
    {
        $loan_code = $request->loan_code;
        
        $loan = \App\Models\Loan::where('loan_code', $loan_code)->first();
        if (!$loan) return response()->json([]);

        $payments = Payment::where('loan_id', $loan->id)
            ->get(['id','payment_code','payment_amount','discount_amount',
                'late_paid_amount','interest_paid_amount','top_up',
                'top_up_capital','collection_type','remark','payment_method_id','created_at']);

        return response()->json($payments);
    }

    public function delete(Request $request)
    {
        try {
            DB::beginTransaction();
            bcscale(10);
            $payment = Payment::lockForUpdate()->where('id',$request->payment_id)->first();
            if(!$payment || $this->accesstoPayment($payment) == false){
                throw new Exception('Failed to get selected payment.');
            }

            $loan = Loan::lockForUpdate()->where('id', $payment->loan_id)->first();
            if(!$loan){
                throw new Exception('Loan not found.');
            }
            
            $payment_amount = $payment->payment_amount ?? 0;
            $interest_paid_amount = $payment->interest_paid_amount ?? 0;
            $late_paid_amount = $payment->late_paid_amount ?? 0;
            $discount_amount = $payment->discount_amount ?? 0;
            $total_payment = $payment_amount + $discount_amount;

            $pymt = PaymentMethod::where('id',$payment->payment_method_id)->lockForUpdate()->first();
            if($pymt){
                $pymt_before = $pymt->amount;
                $pymt_total = ($payment_amount + $interest_paid_amount + $late_paid_amount) * -1;
                $pymt_after = $pymt->amount + $pymt_total;

                $payment->payment_method_logs()->create([
                    'type'=> 'payment',
                    'description'=>'Payment Deleted',
                    'prev_amount'=> $pymt_before,
                    'payment_method_id'=>$pymt->id,
                    'amount' => $pymt_total,
                    'total' => $pymt_after
                ]);

                $pymt->update(['amount'=>$pymt_after]);
            }

            $company = Company::where('id', $loan->company_id)->first();
            if(!$company){
                throw new Exception('Failed to get company details.');
            }

            if ($loan->interest_group == "SKIM A") {
                if ($interest_paid_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'interest_paid_amount', $interest_paid_amount);
                }

                // Give back stock A (payment + discount). store() always deducts it, so it must
                // always be restored here. It used to be restored only when the payment had interest.
                $abefore = $company->stocka;
                $aafter = $company->stocka + $total_payment;

                $payment->stock_logs()->create([
                    'company_id'=>$company->id,
                    'loan_id'=>$loan->id,
                    'type'=>'delete',
                    'stock_type'=>'a',
                    'description'=>'Payment Deleted',
                    'prev_amount'=>$abefore,
                    'amount'=>$total_payment,
                    'total'=>$aafter
                ]);
                $company->update(['stocka' => $aafter ]);

                if ($late_paid_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'late_paid_amount', $late_paid_amount);
                }

                $newBalance = $loan->balance + $total_payment;
                $interest_balance_change = 0; // SET TO 0 DUE TO USE CRONJOB GENERATE NEW SCHEDULE

                $loan->update([
                    'paid' => $loan->paid - $payment_amount,
                    'balance' => $newBalance,
                    'interest' => $loan->interest + $interest_balance_change,
                    'interest_paid' => $loan->interest_paid - $interest_paid_amount,
                    'interest_balance' => ($loan->interest + $interest_balance_change) - ($loan->interest_paid - $interest_paid_amount),
                    'late_paid' => $loan->late_paid - $late_paid_amount,
                    'late_balance' => $loan->late_balance + $late_paid_amount,
                    'discount' => $loan->discount - $discount_amount,
                ]);

                $this->loanController->update_loan_misc($loan);

                // Set AFTER update_loan_misc so it doesn't get overwritten
                $loan->refresh();

                $nextDueAmount = bcmul(
                    bcdiv($loan->balance, '100', 10),
                    (string) $loan->interest_rate,
                    10
                );

                $loan->update([
                    'next_due_amount' => $nextDueAmount,
                ]);

            } 
            else if ($loan->interest_group == "SKIM B") {
                if ($payment_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'paid_amount', $payment_amount);
                }

                if ($discount_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'discount_amount', $discount_amount);
                }

                if ($late_paid_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'late_paid_amount', $late_paid_amount);
                }

                if ($interest_paid_amount > 0) {
                    $this->deductFromLatestSchedules($loan, 'interest_paid_amount', $interest_paid_amount);
                }

                $loan->update([
                    'paid' => $loan->paid - $payment_amount,
                    'balance' => $loan->balance + $total_payment,
                    'interest_paid' => $loan->interest_paid - $interest_paid_amount,
                    'interest_balance' => $loan->interest - ($loan->interest_paid - $interest_paid_amount),
                    'late_paid' => $loan->late_paid - $late_paid_amount,
                    'late_balance' => $loan->late_balance + $late_paid_amount,
                    'discount' => $loan->discount - $discount_amount,
                ]);

                // STOCK
                $bbbefore = $company->stockbb;
                $bbafter = $company->stockbb + $total_payment;
                $payment->stock_logs()->create([
                    'company_id'=>$company->id,
                    'loan_id'=>$loan->id,
                    'type'=>'delete',
                    'stock_type'=>'bb',
                    'description'=>'Payment Deleted',
                    'prev_amount'=>$bbbefore,
                    'amount'=>$total_payment,
                    'total'=>$bbafter
                ]);
                $company->update(['stockbb' => $bbafter]);
                
                $last_stockb = StockLog::where('loan_id',$loan->id)->where('type','deduct')->where('stock_type','b')->first();
                if($last_stockb){
                    $bbefore = $company->stockb;
                    $bamount = ($last_stockb->amount) * -1;
                    $bafter = $company->stockb + $bamount;
                    $payment->stock_logs()->create([
                        'company_id'=>$company->id,
                        'loan_id'=>$loan->id,
                        'type'=>'update',
                        'stock_type'=>'b',
                        'description'=>'Payment Deleted',
                        'prev_amount'=>$bbefore,
                        'amount'=>$bamount,
                        'total'=>$bafter
                    ]);
                    $company->update(['stockb' => $bafter]);
                    $last_stockb->delete();
                }

                $this->loanController->update_loan_misc($loan);

                $this->syncLoanOutstandingAndStatus($loan);

            }
            else {
                throw new Exception('Invalid interest group.');
            }

            $payment->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Payment deleted successfully.']);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    /* =========================================================
       SCHEDULE ALLOCATION HELPERS
       (previously the same loops were copied ~12 times in
        store / update / delete)
       ========================================================= */

    /**
     * Apply $amount to the oldest schedules that still owe $amountCol,
     * filling $paidCol. Returns whatever could not be applied.
     */
    private function applyToOldestSchedules(Loan $loan, string $amountCol, string $paidCol, $amount)
    {
        $schedules = PaymentSchedule::lockForUpdate()
            ->where('loan_code', $loan->loan_code)
            ->whereRaw("{$amountCol} - {$paidCol} > 0")
            ->orderBy('due_date', 'asc')
            ->get();

        $remain = $amount;
        foreach ($schedules as $s) {
            if ($remain <= 0) break;
            $unpaid = $s->{$amountCol} - $s->{$paidCol};
            if ($remain >= $unpaid) {
                $s->update([$paidCol => $s->{$paidCol} + $unpaid]);
                $remain -= $unpaid;
            } else {
                $s->update([$paidCol => $s->{$paidCol} + $remain]);
                $remain = 0;
                break;
            }
        }

        return $remain;
    }

    /**
     * Take $amount back out of $paidCol, starting from the latest schedule.
     */
    private function deductFromLatestSchedules(Loan $loan, string $paidCol, $amount)
    {
        $schedules = PaymentSchedule::lockForUpdate()
            ->where('loan_code', $loan->loan_code)
            ->where($paidCol, '>', 0)
            ->orderBy('due_date', 'desc')
            ->get();

        $remain = $amount;
        foreach ($schedules as $s) {
            if ($remain <= 0) break;
            $paid = $s->{$paidCol};

            if ($paid >= $remain) {
                $s->update([$paidCol => $s->{$paidCol} - $remain]);
                $remain = 0;
                break;
            } else {
                $s->update([$paidCol => 0]);
                $remain -= $paid;
            }
        }
    }

    /**
     * SKIM A interest: fill open schedules first, roll any extra into new
     * monthly schedules, then always leave one empty schedule at the end.
     */
    private function allocateSkimAInterest(Loan $loan, $amount)
    {
        $remainPayment = $this->applyToOldestSchedules($loan, 'interest_amount', 'interest_paid_amount', $amount);

        // fill remainder into new schedules
        while ($remainPayment > 0) {
            $lastSchedule = PaymentSchedule::where('loan_code', $loan->loan_code)
                ->orderByDesc('due_date')
                ->first();
            $absorb = min($remainPayment, $this->skimAInterestAmount($loan));

            $this->createNextSkimASchedule($loan, $lastSchedule, $absorb);

            $remainPayment -= $absorb;
        }

        // always create one final empty schedule after everything is filled
        $veryLastSchedule = PaymentSchedule::where('loan_code', $loan->loan_code)
            ->orderByDesc('due_date')
            ->first();

        if ($veryLastSchedule && $veryLastSchedule->interest_paid_amount >= $veryLastSchedule->interest_amount) {
            $this->createNextSkimASchedule($loan, $veryLastSchedule, 0);
        }
    }

    /** Monthly SKIM A interest on the current balance. */
    private function skimAInterestAmount(Loan $loan)
    {
        return ($loan->balance / 100) * $loan->interest_rate;
    }

    /** Create the SKIM A schedule for the month after $previous. */
    private function createNextSkimASchedule(Loan $loan, $previous, $interestPaid)
    {
        return PaymentSchedule::create([
            'schedule_code'        => $this->incrementScheduleCode($previous->schedule_code, $loan->loan_code),
            'loan_code'            => $loan->loan_code,
            'company_id'           => $loan->company_id,
            'customer_id'          => $loan->customer_id,
            'due_date'             => Carbon::parse($previous->due_date)->addMonth()->toDateString(),
            'payment_amount'       => 0,
            'paid_amount'          => 0,
            'discount_amount'      => 0,
            'interest_amount'      => $this->skimAInterestAmount($loan),
            'interest_paid_amount' => $interestPaid,
            'late_amount'          => 0,
            'late_paid_amount'     => 0,
            'closed'               => 0,
        ]);
    }

    private function syncLoanOutstandingAndStatus(Loan $loan): void
    {
        $loan->refresh();

        $outstanding = round(max(0, $loan->calculateOutstanding()), 2);
        $data = ['outstanding' => $outstanding];

        if ($outstanding <= 0) {
            $data['status'] = 'Fully Paid';
        } elseif ($loan->status === 'Fully Paid') {
            // 删除或编辑付款后又有欠款，要变回来
            $data['status'] = 'Active';
        }

        $loan->update($data);
    }

    public function loan_info(Request $request)
    {
        $loan = Loan::with('company')->where('loan_code', $request->loan_code)->first();

        if (!$loan || $this->accessToLoan($loan) == false) {
            return response()->json(['success' => false, 'message' => 'Loan not found.']);
        }

        // SKIM B: only schedules that still owe something
        $remainingSchedules = PaymentSchedule::where('loan_code', $loan->loan_code)
            ->whereRaw('payment_amount - (paid_amount + discount_amount) > 0')
            ->count();

        // What each unpaid schedule still owes, oldest first (so "pay N months" adds up the real amounts)
        $scheduleOwed = PaymentSchedule::where('loan_code', $loan->loan_code)
            ->whereRaw('payment_amount - (paid_amount + discount_amount) > 0')
            ->orderBy('due_date', 'asc')
            ->get()
            ->map(fn ($s) => round($s->payment_amount - ($s->paid_amount + $s->discount_amount), 2))
            ->values();

        return response()->json([
            'success'          => true,
            'loan_code'        => $loan->loan_code,
            'interest_group'   => $loan->interest_group,
            'company_code'     => $loan->company->company_code ?? null,
            'balance'          => $loan->balance,
            'late_balance'     => $loan->late_balance,
            'next_due_amount'  => $loan->next_due_amount,
            'next_due_date'    => $loan->next_due_date,
            'first_payment'    => $loan->first_payment ?? 0,
            'interest_rate'    => $loan->interest_rate ?? 0,
            'interest_amount'  => ($loan->balance / 100) * $loan->interest_rate,
            'schedule_count'   => $remainingSchedules,
            'schedule_owed'    => $scheduleOwed,
        ]);
    }
}