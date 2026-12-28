<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Exception;
use Carbon\Carbon;

class LoanController extends Controller
{
    public function index(Request $request)
    {
        Company::syncStockFromLoans();

        $companyQuery = Company::query();

        switch (Auth::user()->role_id) {
            case 1:
                break;

            case 2:
                $companyQuery->where('branch_id', Auth::user()->branch_id);
                break;

            default:
                $companyQuery->where('id', Auth::user()->company_id);
                break;
        }

        $companies = $companyQuery->selectRaw('
            SUM(stocka) as total_stocka,
            SUM(stockb) as total_stockb,
            SUM(stockbb) as total_stockbb
        ')->first();

        $loanQuery = DB::table('loans')->whereNull('loans.deleted_at');

        $companyList = Company::orderBy('company_name')->get();

        switch (Auth::user()->role_id) {
            case 1:
                break;

            case 2:
                $loanQuery->join('companies', 'companies.id', '=', 'loans.company_id')
                        ->where('companies.branch_id', Auth::user()->branch_id);
                break;

            default:
                $loanQuery->where('company_id', Auth::user()->company_id);
                break;
        }

        $loans = $loanQuery->selectRaw('
            SUM(capital) as total_capital,
            SUM(interest_paid) as total_interest_paid,
            SUM(late_paid) as total_late_paid,
            SUM(outstanding) as outstanding,
            SUM(loan_amount) as total_loan_amount,
            SUM(balance) as total_balance,
            SUM(interest) as total_interest
        ')->first();


        /* =========================
        RETURN VIEW
        ========================= */
        $pageRemark = \Illuminate\Support\Facades\Schema::hasTable('page_remarks')
            ? DB::table('page_remarks')->where('scope', $this->allLoansRemarkScope())->value('remark')
            : null;

        return view('loan.index')
            ->with('pageRemark', $pageRemark)
            ->with('companies', $companies)
            ->with('companyList', $companyList)
            ->with('total_capital', $loans->total_capital ?? 0)
            ->with('outstanding', $loans->outstanding ?? 0)
            ->with('total_interest_paid', $loans->total_interest_paid ?? 0)
            ->with('total_late_paid', $loans->total_late_paid ?? 0)
            ->with('total_loan_amount', $loans->total_loan_amount ?? 0)
            ->with('total_balance', $loans->total_balance ?? 0)
            ->with('total_interest', $loans->total_interest ?? 0);
    }

    /**
     * The All Loans remark is shared by users who see the same loans:
     * one for Super Admin, one per company, one per branch.
     */
    private function allLoansRemarkScope()
    {
        $user = Auth::user();
        if ($user->role_id == 1) return 'all_loans:all';
        if ($user->company_id)   return 'all_loans:company:' . $user->company_id;
        if ($user->branch_id)    return 'all_loans:branch:' . $user->branch_id;
        return 'all_loans:user:' . $user->id;
    }

    public function updatePageRemark(Request $request)
    {
        DB::table('page_remarks')->updateOrInsert(
            ['scope' => $this->allLoansRemarkScope()],
            ['remark' => $request->remark, 'updated_by' => Auth::id(), 'updated_at' => now(), 'created_at' => now()]
        );

        return redirect()->route('loan.index')->withSuccess('Remark saved successfully');
    }

    /** Remark pages under All Loans: 7 full-page remarks, shared like the All Loans remark. */
    const REMARK_PAGES = 7;

    public function remarkPages($page = 1)
    {
        $page = max(1, min(self::REMARK_PAGES, (int) $page));
        $remark = DB::table('page_remarks')
            ->where('scope', $this->allLoansRemarkScope() . ':page:' . $page)
            ->value('remark');

        return view('loan.remarks')
            ->with('page', $page)
            ->with('totalPages', self::REMARK_PAGES)
            ->with('remark', $remark);
    }

    public function saveRemarkPage(Request $request, $page)
    {
        $page = max(1, min(self::REMARK_PAGES, (int) $page));
        DB::table('page_remarks')->updateOrInsert(
            ['scope' => $this->allLoansRemarkScope() . ':page:' . $page],
            ['remark' => $request->remark, 'updated_by' => Auth::id(), 'updated_at' => now(), 'created_at' => now()]
        );

        return redirect()->route('loan.remarks', $page)->withSuccess('Remark saved successfully');
    }

    /**
     * Loans table scoped to the logged-in user, optionally filtered by loan_code.
     * Shared by the fetch_* totals and the overdue / incoming lists.
     */
    private function scopedLoansTable(Request $request)
    {
        switch(Auth::user()->role_id){
            case 1:
                $query = DB::table('loans');
                break;

            case 2:
                $query = DB::table('loans')
                    ->join('companies', 'companies.id', '=', 'loans.company_id')
                    ->where('companies.branch_id', Auth::user()->branch_id)
                    ->select('loans.*');
                break;

            default:
                $companyId = Auth::user()->company_id;
                $query = DB::table('loans')->where('company_id',$companyId);
                break;
        }
        // deleted loans are not counted
        $query->whereNull('loans.deleted_at');

        if(isset($request->loan_code)){
            $query->where('loans.loan_code', $request->loan_code);
        }
        return $query;
    }

    /** JSON response with the formatted SUM of one loans column. */
    private function loanColumnTotal(Request $request, string $column, string $key)
    {
        $total = $this->scopedLoansTable($request)->sum('loans.'.$column);
        return response()->json(['success'=>true, $key=>number_format($total,2,'.',',')]);
    }

    /** DataTables response for the overdue / incoming lists. */
    private function loanListResponse(Request $request, callable $filter)
    {
        $query = $this->scopedLoansTable($request);
        $recordsTotal = $query->count();
        $loans = $filter($query)->get();
        return response()->json([
            "success" => true,
            "draw" => intval($request->input('draw')),
            "recordsTotal" => $recordsTotal,
            "recordsFiltered" => $recordsTotal,
            "data" => $loans,
        ]);
    }

    public function fetch_profit(Request $request)
    {
        $loans = $this->scopedLoansTable($request)->get();
        $total_profit = 0;
        foreach($loans as $l){
            // DONT DELETE THIS CALCUALTION
            // if($l->interest_group == "SKIM A"){
            //     $total_profit += max(0,(($l->interest_paid + $l->late_paid) - ($l->capital - $l->paid)) - $l->discount);
            // }
            // if($l->interest_group == "SKIM B"){

            //     $total_loan = $l->first_payment + $l->last_payment + ($l->installment * ($l->loan_term - 2));
            //     $profit_ratio = ($total_loan - $l->capital) / $total_loan;
            //     $total_profit += ((($l->paid + $l->discount) * $profit_ratio) + $l->late_paid + $l->interest_paid) - $l->discount;
            // }
            if($l->interest_group == "SKIM A"){
                $total_profit += (($l->interest_paid + $l->late_paid + $l->paid) - ($l->capital));
            }
            if($l->interest_group == "SKIM B"){
                $total_profit += ($l->paid + $l->late_paid + $l->interest_paid) - $l->capital;
            }
        }
        return response()->json(['success'=>true,'total_profit'=>number_format($total_profit,2,'.',',')]);
    }

    public function fetch_outstanding(Request $request)
    {
        return $this->loanColumnTotal($request, 'outstanding', 'total_outstanding');
    }

    public function fetch_loan_amount(Request $request)
    {
        return $this->loanColumnTotal($request, 'loan_amount', 'total_loan_amount');
    }

    public function fetch_balance(Request $request)
    {
        return $this->loanColumnTotal($request, 'balance', 'total_balance');
    }

    public function fetch_capital(Request $request)
    {
        return $this->loanColumnTotal($request, 'capital', 'total_capital');
    }

    public function fetch_paid(Request $request)
    {
        // Total Paid = paid + interest paid + late paid
        $total = $this->scopedLoansTable($request)
            ->sum(\DB::raw('COALESCE(loans.paid,0) + COALESCE(loans.interest_paid,0) + COALESCE(loans.late_paid,0)'));
        return response()->json(['success'=>true, 'total_paid'=>number_format($total,2,'.',',')]);
    }

    public function load_overdue_loan(Request $request)
    {
        return $this->loanListResponse($request, function ($query) {
            return $query->whereDate('loans.next_due_date', '<', now());
        });
    }

    public function load_incoming_loan(Request $request)
    {
        return $this->loanListResponse($request, function ($query) {
            return $query->whereBetween('loans.next_due_date', [Carbon::today()->startOfDay(),Carbon::today()->addDays(7)->endOfDay()]);
        });
    }

    public function load_loan(Request $request){
        try{
            $draw = $request->input('draw');
            $search = $request->input('search.value');
            $start = $request->input('start', 0);
            $length = $request->input('length', 10);
            $orderByColumn = $request->input('columns')[$request->input('order.0.column')]['data'];
            $orderByDirection = $request->input('order.0.dir');

            $query = Loan::query();

            if ($request->filled('statuses')) {
                // All Loans: Active / Overdue / Bad Debt / Fully Paid tick boxes
                $statuses = array_filter(array_map('trim', explode(',', $request->statuses)));
                if (in_array('Fully Paid', $statuses)) {
                    $query->withTrashed(); // deleted loans show with Fully Paid, as before
                }
                $query->where(function ($q) use ($statuses) {
                    $q->whereIn('loans.status', $statuses ?: ['__none__'])
                      ->orWhereNotNull('loans.deleted_at');
                    if (in_array('Active', $statuses)) {
                        $q->orWhereNull('loans.status');
                    }
                });
            } elseif ($request->hide_fully_paid == 1) {
                $query->where('loans.status', '!=', 'Fully Paid');
            } else {
                $query->withTrashed();
            }

            $query->select([
                    'loans.*',
                    'customers.customer_name as customer_name',
                    'customers.nric_number as nric_number',
                    'customers.customer_code as customer_code',
                    'companies.company_name as company_name',
                    'companies.company_code as company_code',
                    'branches.branch_name as branch_name',
                    'branches.branch_code as branch_code',
                    DB::raw('(SELECT MAX(payments.created_at) 
                        FROM payments 
                        WHERE payments.loan_id = loans.id
                        AND payments.deleted_at IS NULL) as latest_payment_date'),
                ])
                ->join('customers', 'customers.id', '=', 'loans.customer_id')
                ->join('companies', 'companies.id', '=', 'loans.company_id')
                ->join('branches', 'branches.id', '=', 'companies.branch_id');

            switch (Auth::user()->role_id) {
                case 1:
                    break;
                case 2:
                    $query->where('companies.branch_id', Auth::user()->branch_id);
                    break;
                case 3:
                case 4:
                    $query->where('loans.company_id', Auth::user()->company_id);
                    break;
                default:
                    throw new Exception('Invalid role id.');
            }

            if($request->customer_code){
                $query->where('customers.customer_code', $request->customer_code);
            }

            if ($request->filled('company_id')) {
                $query->where('loans.company_id', $request->company_id);
            }

            // clone query for totals BEFORE search/filter applied
            $totalQuery = clone $query;
            $recordsTotal = $totalQuery->count();

            // ---- TOTALS: separate query, deleted loans are never counted ----
            // Loan::query() excludes soft-deleted rows by default
            $totalsBase = Loan::query()
                ->join('customers', 'customers.id', '=', 'loans.customer_id')
                ->join('companies', 'companies.id', '=', 'loans.company_id')
                ->join('branches', 'branches.id', '=', 'companies.branch_id');

            switch (Auth::user()->role_id) {
                case 1:
                    break;
                case 2:
                    $totalsBase->where('companies.branch_id', Auth::user()->branch_id);
                    break;
                case 3:
                case 4:
                    $totalsBase->where('loans.company_id', Auth::user()->company_id);
                    break;
            }

            if ($request->customer_code) {
                $totalsBase->where('customers.customer_code', $request->customer_code);
            }

            // Loan amount / balance / outstanding: still follow the "hide fully paid" checkbox
            $totalsFiltered = clone $totalsBase;
            if ($request->hide_fully_paid == 1) {
                $totalsFiltered->where('loans.status', '!=', 'Fully Paid');
            }
            $total_loan_amount = (clone $totalsFiltered)->sum('loans.loan_amount');
            $total_balance     = (clone $totalsFiltered)->sum('loans.balance');
            $total_outstanding = (clone $totalsFiltered)->sum('loans.outstanding');

            // Profit: all loans (Fully Paid included, checkbox ignored) + Int + Late
            $total_profit = (clone $totalsBase)
                ->selectRaw('COALESCE(SUM(loans.paid + loans.interest_paid + loans.late_paid - loans.capital), 0) as profit')
                ->value('profit');

            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('loans.loan_code', 'like', "%{$search}%")
                    ->orWhere('customers.customer_name', 'like', "%{$search}%")
                    ->orWhere('customers.nric_number', 'like', "%{$search}%")
                    ->orWhere('customers.customer_code', 'like', "%{$search}%")
                    ->orWhere('companies.company_name', 'like', "%{$search}%")
                    ->orWhere('companies.company_code', 'like', "%{$search}%")
                    ->orWhere('branches.branch_code', 'like', "%{$search}%")
                    ->orWhere('branches.branch_name', 'like', "%{$search}%")
                    ->orWhere('loans.status', 'like', "%{$search}%")          
                    ->orWhere('loans.interest_group', 'like', "%{$search}%");
                });
            }

            if ($request->hide_fully_paid == 1) {
                $query->where('loans.status', '!=', 'Fully Paid');
            }

            $recordsFiltered = $query->count();

            $loans = $query->orderBy($orderByColumn, $orderByDirection)
                        ->skip($start)
                        ->take($length)
                        ->get();

            return response()->json([
                "draw" => intval($draw),
                "recordsTotal" => $recordsTotal,
                "recordsFiltered" => $recordsFiltered,
                "data" => $loans,
                "total_profit" => $total_profit,
                "total_loan_amount" => $total_loan_amount,
                "total_balance" => $total_balance,
                "total_outstanding" => $total_outstanding
            ]);
        }
        catch(Exception $e){
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->getMessage()
            ]);
        }
    }

    public function create(Request $request)
    {
        $customer = Customer::where('customer_code', $request->customer_code)->first();

        if(isset($customer) && $this->accessToCustomer($customer)){
            $company = $customer->company;
        }
        else{
            $company = false;
            $customer = false;
        }
        
        return view('loan.create')->with('company', $company)->with('customer', $customer);
    }

    public function calculate_loan(Request $request)
    {
        try {
            $v = $request->validate([
                'loan_amount' => 'required|numeric|min:1',
                'interest_rate' => 'required|numeric|min:0.0001|max:100',
                'loan_term' => 'nullable|integer|min:1|required_if:interest_group,SKIM B',
                'interest_group' => 'required|string|in:SKIM A,SKIM B',
            ]);
            
            bcscale(10);
            $amount = $v['loan_amount'];
            $rate = $v['interest_rate'];
            $term = $v['loan_term'];
            $type = $v['interest_group'];

            if($type == 'SKIM B'){
                $step1 = bcmul($amount, $rate, 10); 
                $step2 = bcdiv($step1, '100', 10);
                $step3 = bcmul($step2, $term, 10);
                $step4 = bcadd($step3, $amount, 10);
                $i = bcdiv($step4, $term, 2);
                $i =  ceil($i);  
                return response()->json([
                    'success' => true,
                    'data' => [
                        'amount' => (float) $i
                    ]
                ]);
            }
            else if($type == 'SKIM A'){
                $step1 = bcmul($amount,$rate, 10);
                $step2 = bcdiv($step1, '100', 10);
                $i = ceil($step2);
                return response()->json([
                    'success'=>true,
                    'data' => [
                        'amount' => (float) $i
                    ]
                    
                ]);
            }
        } 
        catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        }
    }

    public function calculate_interest(Request $request)
    {
        try {
            $v = $request->validate([
                'loan_amount' => 'required|numeric|min:1',
                'interest_group' => 'required|string|in:SKIM A,SKIM B',
                'loan_term' => 'nullable|integer|min:1|required_if:interest_group,SKIM B',
                'first_payment' => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'last_payment' => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'installment' => 'required|numeric|min:0.01'
            ]);
            bcscale(10);
            $amount = $v['loan_amount'];
            $total_term = $v['loan_term'];
            $type = $v['interest_group'];
            $first = $v['first_payment'];
            $last = $v['last_payment'];
            $installment = $v['installment'];
            $term = bcsub($total_term, '2', 2);
            $total = bcadd($first, $last, 2);
            if($type == 'SKIM B'){
                $step1 = bcmul($installment, $term, 2);
                $step2 = bcadd($step1, $total, 2);
                $step3 = bcsub($step2, $amount, 2);
                $step4 = bcdiv($step3, $total_term, 4);
                $step5 = bcdiv($amount, '100', 10);
                $i = round(bcdiv($step4, $step5, 5), 4);
                return response()->json([
                    'success' => true,
                    'data' => [
                        'amount' => (float) $i
                    ]
                ]);
            }
            else if($type == 'SKIM A'){
                $step1 = bcmul($installment, '100', 10);
                $i = round(bcdiv($step1, $amount, 10),4);
                return response()->json([
                    'success'=>true,
                    'data' => [
                        'amount' => (float) $i
                    ]
                    
                ]);
            }
        }
        catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        }
    }

    public function search_customer(Request $request)
    {
        return response()->json($this->searchCustomersForUser($request->get('search')));
    }

    public function search_loan(Request $request)
    {
        $search = $request->get('search');
        switch(Auth::user()->role_id){
            case 1:
                $loans = Loan::join('customers', 'loans.customer_id', '=', 'customers.id')
                    ->join('companies', 'loans.company_id', '=', 'companies.id')
                    ->where(function($query) use ($search) {
                        $query->where('loans.loan_code', 'LIKE', "%{$search}%");
                    });
                break;

            case 2:
                $userBranchId = Auth::user()->branch_id;
                $loans = Loan::join('companies', 'loans.company_id', '=', 'companies.id')
                    ->join('customers', 'loans.customer_id', '=', 'customers.id')
                    ->where('companies.branch_id', $userBranchId)
                    ->where(function($query) use ($search) {
                        $query->where('loans.loan_code', 'LIKE', "%{$search}%");
                    });
                break;

            default:
                $companyId = Auth::user()->company_id;
                $loans = Loan::join('customers', 'loans.customer_id', '=', 'customers.id')
                    ->join('companies', 'loans.company_id', '=', 'companies.id')
                    ->where('loans.company_id', $companyId)
                    ->where(function($query) use ($search) {
                        $query->where('loans.loan_code', 'LIKE', "%{$search}%");
                    });
        }
        $data = $loans->select(
            'loans.loan_code',
            'loans.next_due_amount',
            'loans.next_due_date',
            'loans.outstanding',
            'loans.interest_group',
            'customers.customer_name',
            'customers.customer_code',
            'companies.company_code',
            DB::raw('loans.payment - (loans.paid + loans.discount) as total_payment_balance'),
            DB::raw('loans.late - loans.late_paid as total_late_balance'),
            DB::raw('loans.interest - loans.interest_paid as total_interest_balance')
        )->limit(10)->get();
        return response()->json($data);
    }

    public function store(Request $request)
    {
        try {
            DB::beginTransaction();
            $v = $request->validate([
                'loan_amount' => 'required|numeric|min:1',
                'interest_group' => 'required|string|in:SKIM A,SKIM B',
                'loan_term' => 'nullable|integer|min:1|required_if:interest_group,SKIM B',
                'first_payment' => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'last_payment' => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'installment' => 'required|numeric|min:0.01',
                'customer_code' => 'required|string',
                'year_month' => 'required|string',
                'interest_rate' => 'required|numeric',
                'processing_fee' => 'nullable|numeric',
                'stamp_fee' => 'nullable|numeric',
                'alternate_code' => 'nullable|string',
                'receipt_no' => 'nullable|string'
            ]);
            bcscale(10);
            $customer = Customer::where('customer_code',$v['customer_code'])->first();
            if(!$customer || $this->accessToCustomer($customer) == false){
                throw new Exception('Invalid customer code.');
            }

            $pym = PaymentMethod::where('id',$request->payment_method_id)->lockForUpdate()->first();
            if(!isset($pym)){
                throw new Exception('Invalid payment method.');
            }
            if(Auth::user()->role_id > 1){
                if($pym->branch_id != Auth::user()->branch_id && $pym->company_id != Auth::user()->company_id){
                    throw new Exception('Invalid payment method #2. ');
                }
            }

            $prefix = $customer->customer_code.'-';
            $loan_code = $this->getSequenceNumber($prefix,'loan_code');
            
            $processing_fee = $v['processing_fee'] ?? 0;
            $loan_amount = $v['loan_amount'] ?? 0;
            $first_payment = $v['first_payment'] ?? 0;
            $last_payment = $v['last_payment'] ?? 0;
            $installment = $v['installment'];
            $stamp_fee = $v['stamp_fee'] ?? 0;
            $alternate_code = $v['alternate_code'] ?? null;
            $receipt_no = $v['receipt_no'] ?? null;
            $loan_term = $v['loan_term'] ?? null;

            $c = bcadd($processing_fee, $stamp_fee, 2);
            $capital = bcsub($loan_amount, $c, 2);
            $company = $customer->company;
            if($v['interest_group'] == 'SKIM A'){
                $l = Loan::create([
                    'loan_code' => $loan_code,
                    'company_id' => $company->id,
                    'customer_id' => $customer->id,
                    'year_month' => Carbon::parse($v['year_month'])->format('Y-m-d'),
                    'interest_group' => $v['interest_group'],
                    'loan_term' => $v['loan_term'],
                    'loan_amount' => $loan_amount,
                    'interest_rate' => $v['interest_rate'],
                    'installment' => $v['installment'],
                    'processing_fee' => $processing_fee,
                    'stamp_fee' => $stamp_fee,
                    'capital' => $capital,
                    'payment' => $loan_amount,
                    'balance' => $loan_amount,
                    'interest' => 0,
                    'interest_balance' => 0,
                    'outstanding' => $loan_amount,
                    // first payment is due one month after the Year/Month date picked (same as the schedule)
                    'next_due_date' => Carbon::parse($v['year_month'])->addMonths(1)->format('Y-m-d'),
                    'next_due_amount' => ($loan_amount/100) * $v['interest_rate'],
                    'alternate_code' => $alternate_code,
                    'receipt_no' => $receipt_no,
                    'payment_method_id'=>$pym->id,
                    'created_by' => Auth::user()->id
                ]);

                $abefore = $company->stocka;
                $aamount = $l->loan_amount;
                $aafter = $company->stocka + $l->loan_amount;
                $l->stock_logs()->create([
                    'company_id'=>$company->id,
                    'loan_id'=>$l->id,
                    'type'=>'add',
                    'description'=>'Payment Created',
                    'stock_type'=>'a',
                    'prev_amount'=>$abefore,
                    'amount'=>$aamount,
                    'total'=>$aafter
                ]);
                $company->update(['stocka'=>$aafter]);
            }

            else if($v['interest_group'] == 'SKIM B'){
                $total_loan = $first_payment + $last_payment + ($installment * ($loan_term - 2));
                $l = Loan::create([
                    'loan_code' => $loan_code,
                    'company_id' => $company->id,
                    'customer_id' => $customer->id,
                    'year_month' => Carbon::parse($v['year_month'])->format('Y-m-d'),
                    'interest_group' => $v['interest_group'],
                    'loan_term' => $loan_term,
                    'first_payment' => $first_payment,
                    'last_payment' => $last_payment,
                    'installment' => $installment,
                    'loan_amount' => $loan_amount,
                    'interest_rate' => $v['interest_rate'],
                    'processing_fee' => $processing_fee,
                    'stamp_fee' => $stamp_fee,
                    'capital' => $capital,
                    'payment' => $total_loan,
                    'balance' => $total_loan,
                    'outstanding' => $total_loan,
                    // first payment is due one month after the Year/Month date picked (same as the schedule)
                    'next_due_date' => Carbon::parse($v['year_month'])->addMonths(1)->format('Y-m-d'),
                    'next_due_amount' => $first_payment,
                    'alternate_code' => $alternate_code,
                    'receipt_no' => $receipt_no,
                    'payment_method_id'=>$pym->id,
                    'created_by' => Auth::user()->id
                ]);

                $bbefore = $company->stockb;
                $bamount = $l->loan_amount;
                $bafter = $company->stockb + $l->loan_amount;
                $l->stock_logs()->create([
                    'company_id'=>$company->id,
                    'loan_id'=>$l->id,
                    'type'=>'add',
                    'stock_type'=>'b',
                    'description'=>'Payment Created',
                    'prev_amount'=>$bbefore,
                    'amount'=>$bamount,
                    'total'=>$bafter
                ]);

                $bbbefore = $company->stockbb;
                $bbamount = $l->payment;
                $bbafter = $company->stockbb + $l->payment;
                $l->stock_logs()->create([
                    'company_id'=>$company->id,
                    'loan_id'=>$l->id,
                    'type'=>'add',
                    'stock_type'=>'bb',
                    'description'=>'Payment Created',
                    'prev_amount'=>$bbbefore,
                    'amount'=>$bbamount,
                    'total'=>$bbafter
                ]);

                $company->update(['stockb'=>$bafter, 'stockbb'=>$bbafter]);
            }
            
            $pym_amount = ($l->capital) * -1;
            $pym_before = $pym->amount;
            $pym_after = $pym->amount + $pym_amount;
            $pym->update(['amount'=>$pym_after]);
            $l->payment_method_logs()->create([
                'payment_method_id' => $pym->id,
                'type' => 'loan',
                'description' => 'Loan Created',
                'prev_amount' => $pym_before,
                'amount' => $pym_amount,
                'total' => $pym_after
            ]);
            
            if(!$this->createPaymentSchedule($l)){
                throw new Exception('Failed to create payment schedule.');
            }
            DB::commit();
            return response()->json([
                'success' => true,
                'message' => "Loan created successfully!",
                'redirect' => route('customer.edit', $customer->id) . '#loan'
            ]);
        }
        catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $e->validator->errors()->first()
            ]);
         
        }
        catch(Exception $e){
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function createPaymentSchedule(Loan $loan)
    {
        try{
            switch($loan->interest_group){
                case 'SKIM A':
                    $prefix = $loan->loan_code.'-S';
                    $schedule_code = $this->getSequenceNumber($prefix,'schedule_code');
                    $start_date = Carbon::parse($loan->year_month);
                    PaymentSchedule::create([
                        'schedule_code'=>$schedule_code,
                        'loan_code'=>$loan->loan_code,
                        'company_id'=>$loan->company_id,
                        'customer_id'=>$loan->customer_id,
                        'due_date'=>$start_date->copy()->addMonths(1),
                        'interest_amount' => ($loan->balance / 100) * $loan->interest_rate,
                    ]);
                    return true;
                break;

                case 'SKIM B':
                    $start_date = Carbon::parse($loan->year_month);
                    for ($i = 1; $i <= $loan->loan_term; $i++) {
                        $amount = $loan->installment;
                        if($i == 1){
                            $amount = $loan->first_payment;
                        }
                        else if($i == $loan->loan_term){
                            $amount = $loan->last_payment;
                        }
                        $prefix = $loan->loan_code.'-S';
                        $schedule_code = $this->getSequenceNumber($prefix,'schedule_code');
                        PaymentSchedule::create([
                            'schedule_code' => $schedule_code,
                            'loan_code'=>$loan->loan_code,
                            'company_id'=>$loan->company_id,
                            'customer_id'=>$loan->customer_id,
                            'due_date'=>$start_date->copy()->addMonths($i),
                            'payment_amount'=>$amount
                        ]);
                    }
                    return true;
                break;

                default:
                    throw new Exception('Invalid interest group.');
            }
        }
        catch(Exception $e){
            return false;
        }
    }

    public function single_loan(Request $request){
        try{
            $loan = Loan::where('loan_code',$request->loan_code)->first();
            if($loan){
                if($this->AccessToLoan($loan) == false){
                    throw new Exception('No loan found.');
                }
            }

            $scheduleCount = \App\Models\PaymentSchedule::where('loan_code', $loan->loan_code)
                ->where(function($q) {
                    $q->whereNull('paid_amount')
                    ->orWhere('paid_amount', 0);
                })
                ->count();

            $paidScheduleCount = \App\Models\PaymentSchedule::where('loan_code', $loan->loan_code)
                ->where('paid_amount', '>', 0)
                ->count();

            return view('loan.single')
                ->with('success', true)
                ->with('loan', $loan)
                ->with('scheduleCount', $scheduleCount)
                ->with('paidScheduleCount', $paidScheduleCount);
        }
        catch(Exception $e){
            return view('loan.single')
                ->with('success', false)
                ->with('error', $e->getMessage());
        }
    }

    public function update_due_date(Loan $loan){
        $schedule = PaymentSchedule::where('loan_code', $loan->loan_code)
            ->whereRaw('(payment_amount - (paid_amount + discount_amount)) + (interest_amount - interest_paid_amount) + (late_amount - late_paid_amount) > 0')
            ->orderBy('due_date', 'asc')
            ->first();

        if ($schedule) {
            $dueDate = $schedule->due_date;
            $schedules = PaymentSchedule::where('loan_code', $loan->loan_code)
                ->whereDate('due_date', $dueDate)
                ->get();

            $totalDue = $schedules->sum(function ($s) {
                return
                    ($s->payment_amount - ($s->paid_amount + $s->discount_amount)) +
                    ($s->interest_amount - $s->interest_paid_amount) +
                    ($s->late_amount - $s->late_paid_amount);
            });

            $loan->update([
                'next_due_date' => $dueDate,
                'next_due_amount' => $totalDue,
            ]);
        } else {
            $loan->update([
                'next_due_date' => null,
                'next_due_amount' => 0,
            ]);
        }
    }

    public function update_outstanding(Loan $loan){
        $outstanding = $loan->calculateOutstanding();

        $isFullyPaid = $outstanding <= 0 && $loan->balance <= 0;
        $loan->update([
            'outstanding' => $outstanding,
            'status' => $isFullyPaid ? 'Fully Paid' : ($loan->status === 'Bad Debt' ? 'Bad Debt' : 'Active')
        ]);
    }

    public function update_loan_misc(Loan $loan){
        $this->update_due_date($loan);
        $this->update_outstanding($loan);
    }

    public function delete(Request $request){
        try{
            DB::beginTransaction();
            if(Auth::user()->role_id != 1){
                throw new Exception('Access denined.');
            }

            $loan = Loan::where('id',$request->id)->first();
            if(!$loan){
                throw new Exception('Unable to fetch selected loan.');
            }

            $pms = [];

            $payments = Payment::where('loan_id',$loan->id)->get();
            foreach($payments as $payment){
                $id = $payment->payment_method_id;

                if (!isset($pms[$id])) {
                    $pms[$id] = PaymentMethod::lockForUpdate()->find($id);
                }
                $pm = $pms[$id];
                $total_amount = $payment->payment_amount + $payment->late_paid_amount + $payment->interest_paid_amount;
                $pm_before = $pm->amount;
                $pm_after = $pm->amount + ($total_amount * -1);
                $pm->update(['amount'=>$pm_after]);
                $pm->payment_method_logs()->create([
                    'type'=> 'loan',
                    'content_id'=> $loan->id, 
                    'content_type'=> \App\Models\Loan::class,
                    'description'=>'Loan Deleted - ' . $loan->loan_code,
                    'prev_amount'=> $pm_before,
                    'amount' => ($total_amount * -1),
                    'payment_method_id'=>$pm->id,
                    'total' => $pm_after
                ]);
                $payment->delete();
            }

            $id = $loan->payment_method_id;
            if (!isset($pms[$id])) {
                $pms[$id] = PaymentMethod::lockForUpdate()->find($id);
            }
            $pm = $pms[$id];
            $pm_before = $pm->amount;
            $pm_after = $pm->amount + $loan->capital;
            $pm->update(['amount'=>$pm_after]);
            $pm->save();
            $pm->payment_method_logs()->create([
                'type'=> 'loan',
                'content_id'=> $loan->id, 
                'content_type'=> \App\Models\Loan::class,  
                'description'=>'Loan Deleted - ' . $loan->loan_code,
                'prev_amount'=> $pm_before,
                'amount' => $loan->capital,
                'payment_method_id'=>$pm->id,
                'total' => $pm_after
            ]);

            // Take the loan back out of Stock A / B / BB
            $loan->reverseStock();

            $loan->update(['closed' => 1]);
            $loan->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Payment deleted successfully.']);
        }
        catch(Exception $e){
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function updateStatus(Request $request, $loan_code)
    {
        $loan = Loan::where('loan_code', $loan_code)->firstOrFail();
        abort_unless($this->accessToLoan($loan), 403);
        Loan::where('loan_code', $loan_code)->update(['status' => $request->status]);
        return redirect()->back()->withSuccess('Status updated successfully');
    }

    public function update(Request $request, $loan_code)
    {
        try {
            DB::beginTransaction();

            $loan = Loan::where('loan_code', $loan_code)->firstOrFail();
            abort_unless($this->accessToLoan($loan), 403);

            $v = $request->validate([
                'loan_amount'    => 'required|numeric|min:1',
                'interest_rate'  => 'required|numeric|min:0',
                'installment'    => 'required|numeric|min:0',
                'capital'        => 'required|numeric|min:0',
                'first_payment'  => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'last_payment'   => 'nullable|numeric|min:0|required_if:interest_group,SKIM B',
                'loan_term'      => 'nullable|integer|min:1|required_if:interest_group,SKIM B',
                'processing_fee' => 'nullable|numeric|min:0',
                'start_date'     => 'nullable|date',
            ]);

            bcscale(10);
            $loan_amount    = $v['loan_amount'];
            $interest_rate  = $v['interest_rate'];
            $installment    = $v['installment'];
            $capital        = $v['capital'];
            $processing_fee = $v['processing_fee'] ?? 0;

            // Store old values before update to calculate diff
            $old_capital     = $loan->capital;
            $old_loan_amount = (float) $loan->loan_amount;
            $old_payment     = (float) $loan->payment;
            $old_balance     = (float) $loan->balance;

            $pym = PaymentMethod::where('id', $loan->payment_method_id)->lockForUpdate()->first();
            if (!$pym) {
                throw new Exception('Payment method not found.');
            }

            if ($loan->interest_group == 'SKIM A') {

                $newInterestAmt = bcmul($loan_amount, bcdiv($interest_rate, '100', 10), 10);

                // Start date can only change before the first payment (same as SKIM B)
                $hasPayment   = Payment::where('loan_id', $loan->id)->exists();
                $newStartDate = (!$hasPayment && !empty($v['start_date'])) ? $v['start_date'] : $loan->year_month;

                $loan->update([
                    'loan_amount'    => $loan_amount,
                    'interest_rate'  => $interest_rate,
                    'installment'    => $installment,
                    'capital'        => $capital,
                    // keep what was already paid: only the change in loan amount moves Balance
                    'balance'        => $old_balance + ($loan_amount - $old_loan_amount),
                    'payment'        => $old_payment + ($loan_amount - $old_loan_amount),
                    'processing_fee' => $processing_fee,
                    'year_month'     => $newStartDate,
                ]);

                PaymentSchedule::where('loan_code', $loan_code)
                    ->whereRaw('interest_amount - interest_paid_amount > 0')
                    ->delete();

                $lastPaidSchedule = PaymentSchedule::where('loan_code', $loan_code)
                    ->whereRaw('interest_amount - interest_paid_amount <= 0')
                    ->orderByDesc('due_date')
                    ->first();

                // nothing paid yet: first schedule is one month after the start date
                $nextDueDate = $lastPaidSchedule
                    ? Carbon::parse($lastPaidSchedule->due_date)->addMonth()
                    : Carbon::parse($newStartDate)->addMonth();

                $newScheduleCode = $lastPaidSchedule
                    ? $this->incrementScheduleCode($lastPaidSchedule->schedule_code, $loan_code)
                    : $loan_code . '-S001';

                PaymentSchedule::create([
                    'schedule_code'        => $newScheduleCode,
                    'loan_code'            => $loan_code,
                    'company_id'           => $loan->company_id,
                    'customer_id'          => $loan->customer_id,
                    'due_date'             => $nextDueDate->toDateString(),
                    'payment_amount'       => 0,
                    'paid_amount'          => 0,
                    'discount_amount'      => 0,
                    'interest_amount'      => $newInterestAmt,
                    'interest_paid_amount' => 0,
                    'late_amount'          => 0,
                    'late_paid_amount'     => 0,
                    'closed'               => 0,
                ]);

                // keep Payment Due and Outstd in line with the new schedule / balance
                $loan->refresh();
                $this->update_due_date($loan);
                $this->update_outstanding($loan);

            } else if ($loan->interest_group == 'SKIM B') {

                // Safety: never rebuild if payments already exist (the view locks this too)
                if (Payment::where('loan_id', $loan->id)->exists()) {
                    throw new Exception('This loan has payments and cannot be edited.');
                }

                $loan_term      = $v['loan_term'];
                $first_payment  = $v['first_payment'];
                $last_payment   = $v['last_payment'];
                $processing_fee = $v['processing_fee'] ?? 0;   // avoids null error

                $total_loan = $first_payment + $last_payment + ($installment * ($loan_term - 2));

                $loan->update([
                    'loan_amount'     => $loan_amount,
                    'interest_rate'   => $interest_rate,
                    'loan_term'       => $loan_term,
                    'first_payment'   => $first_payment,
                    'last_payment'    => $last_payment,
                    'installment'     => $installment,
                    'capital'         => $capital,
                    'payment'         => $total_loan,
                    'balance'         => $total_loan,
                    'outstanding'     => $total_loan,
                    'processing_fee'  => $processing_fee,
                    'next_due_amount' => $first_payment,
                    'year_month'      => $v['start_date'] ?? $loan->year_month,
                ]);

                // Rebuild schedules to match the new term
                PaymentSchedule::where('loan_code', $loan_code)->forceDelete(); // use delete() if no SoftDeletes
                $loan->refresh();

                if (!$this->createPaymentSchedule($loan)) {
                    throw new Exception('Failed to rebuild payment schedule.');
                }

                // Keep next due date in sync with the new first schedule
                $firstSchedule = PaymentSchedule::where('loan_code', $loan_code)
                    ->orderBy('due_date')->first();
                $loan->update(['next_due_date' => $firstSchedule?->due_date]);
            }

            // Move Stock A / B / BB by the change in loan amount (same as when the loan was created)
            $loan->refresh();
            $stockCompany = Company::lockForUpdate()->find($loan->company_id);
            if ($stockCompany) {
                $stockChanges = $loan->interest_group == 'SKIM A'
                    ? ['a' => (float) $loan->loan_amount - $old_loan_amount]
                    : ['b' => (float) $loan->loan_amount - $old_loan_amount,
                       'bb' => (float) $loan->payment - $old_payment];
                $stockColumns = ['a' => 'stocka', 'b' => 'stockb', 'bb' => 'stockbb'];

                foreach ($stockChanges as $type => $change) {
                    $change = round($change, 2);
                    if (abs($change) < 0.005) continue;

                    $col    = $stockColumns[$type];
                    $before = (float) $stockCompany->{$col};
                    $after  = round($before + $change, 2);
                    $loan->stock_logs()->create([
                        'company_id'  => $stockCompany->id,
                        'loan_id'     => $loan->id,
                        'type'        => 'update',
                        'stock_type'  => $type,
                        'description' => 'Loan Updated',
                        'prev_amount' => $before,
                        'amount'      => $change,
                        'total'       => $after,
                    ]);
                    $stockCompany->{$col} = $after;
                }
                $stockCompany->save();
            }

            // Save payment_method_logs entries to reflect the capital change
            // Same logic as store: pym_amount = capital * -1
            // We reverse the old capital (+old_capital) then apply new capital (-new_capital)
            $new_capital = $loan->capital;

            if (bccomp((string)$old_capital, (string)$new_capital, 2) !== 0) {

                // Step 1: reverse old capital entry
                $reverse_amount = $old_capital; // positive = adding back
                $pym_before     = $pym->amount;
                $pym_after      = bcadd((string)$pym->amount, (string)$reverse_amount, 2);
                $pym->update(['amount' => $pym_after]);

                $loan->payment_method_logs()->create([
                    'payment_method_id' => $pym->id,
                    'type'              => 'loan',
                    'description'       => 'Loan Updated',
                    'prev_amount'       => $pym_before,
                    'amount'            => $reverse_amount,
                    'total'             => $pym_after,
                ]);

                // Step 2: apply new capital entry
                $new_pym_amount = $new_capital * -1;
                $pym_before2    = $pym->amount;
                $pym_after2     = bcadd((string)$pym->amount, (string)$new_pym_amount, 2);
                $pym->update(['amount' => $pym_after2]);

                $loan->payment_method_logs()->create([
                    'payment_method_id' => $pym->id,
                    'type'              => 'loan',
                    'description'       => 'Loan Updated',
                    'prev_amount'       => $pym_before2,
                    'amount'            => $new_pym_amount,
                    'total'             => $pym_after2,
                ]);
            }

            DB::commit();
            return redirect()->back()->with('success', 'Updated successfully');

        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollback();
            return redirect()->back()->with('error', $e->validator->errors()->first());
        } catch (Exception $e) {
            DB::rollback();
            return redirect()->back()->with('error', $e->getMessage());
        }
    }
}