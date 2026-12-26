<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\DailyReport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Exception;

class ReportController extends Controller
{
    /** DataTables response shown before any filter is chosen. */
    private function emptyTableResponse($draw)
    {
        return response()->json([
            "draw"            => intval($draw),
            "recordsTotal"    => 0,
            "recordsFiltered" => 0,
            "data"            => [],
        ]);
    }

    /**
     * Updated/Deleted expense logs are saved against the PaymentMethod (not the Expense),
     * so find the expense by payment method + timestamp (within 2 seconds).
     * Used by both cash book reports.
     */
    private function expenseLookupSql(string $col)
    {
        return "(
                    SELECT e2.{$col}
                    FROM expenses e2
                    WHERE e2.payment_method_id = payment_method_logs.payment_method_id
                      AND payment_method_logs.type = 'expense'
                      AND payment_method_logs.content_type NOT LIKE '%Expense'
                      AND (
                            ABS(TIMESTAMPDIFF(SECOND, e2.updated_at, payment_method_logs.created_at)) <= 2
                         OR ABS(TIMESTAMPDIFF(SECOND, e2.deleted_at, payment_method_logs.created_at)) <= 2
                      )
                    ORDER BY e2.id DESC
                    LIMIT 1
                )";
    }

    public function daily_report(Request $request)
    {
        $companies = $this->scopedCompaniesTable()->get();
        return view('report.dailyreport')->with('companies', $companies);
    }

    public function load_daily_reports(Request $request)
    {
        try {
            $draw = $request->input('draw');
            $search = $request->input('search.value');
            $start = $request->input('start', 0);
            $length = $request->input('length', 10);

            $fromDate = $request->input('from_date');
            $toDate = $request->input('to_date');
            $companyId = $request->input('company_id');

            if (!$fromDate && !$toDate && !$companyId) {
                return $this->emptyTableResponse($draw);
            }

            $orderColumnIndex = $request->input('order.0.column', 10);
            $columns = $request->input('columns', []);
            $orderByColumn = isset($columns[$orderColumnIndex]['data'])
                ? $columns[$orderColumnIndex]['data']
                : 'created_date';

            $orderByDirection = $request->input('order.0.dir', 'desc');

            $query = DailyReport::query()
                ->select([
                    'daily_reports.*',
                    'companies.company_name',
                    'companies.company_code',
                    'branches.branch_name',
                    'branches.branch_code',
                ])
                ->join('companies', 'daily_reports.company_id', '=', 'companies.id')
                ->join('branches', 'companies.branch_id', '=', 'branches.id');

            switch (Auth::user()->role_id) {
                case 1:
                    break;

                case 2:
                    $query->where('branches.id', Auth::user()->branch_id);
                    break;

                case 3:
                case 4:
                    $query->where('daily_reports.company_id', Auth::user()->company_id);
                    break;

                default:
                    throw new Exception('Invalid role id.');
            }

            if ($fromDate && $toDate) {
                $query->whereBetween('daily_reports.created_date', [
                    $fromDate . ' 00:00:00',
                    $toDate . ' 23:59:59'
                ]);
            } elseif ($fromDate) {
                $query->whereDate('daily_reports.created_date', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('daily_reports.created_date', '<=', $toDate);
            }

            if ($companyId) {
                $query->where('daily_reports.company_id', $companyId);
            }

            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('companies.company_name', 'like', "%{$search}%")
                        ->orWhere('companies.company_code', 'like', "%{$search}%")
                        ->orWhere('branches.branch_name', 'like', "%{$search}%")
                        ->orWhere('branches.branch_code', 'like', "%{$search}%");
                });
            }

            $recordsTotal = $query->count();
            $recordsFiltered = $recordsTotal;

            $columnMap = [
                'company_name' => 'companies.company_name',
                'company_code' => 'companies.company_code',
                'branch_name' => 'branches.branch_name',
                'branch_code' => 'branches.branch_code',
            ];

            $orderColumn = $columnMap[$orderByColumn] ?? 'daily_reports.' . $orderByColumn;

            $data = $query->orderBy($orderColumn, $orderByDirection)
                ->skip($start)
                ->take($length)
                ->get();

            return response()->json([
                "draw" => intval($draw),
                "recordsTotal" => $recordsTotal,
                "recordsFiltered" => $recordsFiltered,
                "data" => $data,
            ]);
        } catch (Exception $e) {

            \Log::error('Daily Reports Load Error: ' . $e->getMessage());

            return response()->json([
                'error' => 'Server error occurred',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function cash_book_report(Request $request)
    {
        $companies = $this->scopedCompaniesTable()->get();
        return view('report.cashbookreport')->with('companies', $companies);
    }

    public function load_cash_book_reports(Request $request)
    {
        try {
            $draw      = $request->input('draw');
            $start     = $request->input('start', 0);
            $length    = $request->input('length', 10);
            $fromDate  = $request->input('from_date');
            $toDate    = $request->input('to_date');
            $companyId = $request->input('company_id');

            if (!$fromDate && !$toDate && !$companyId) {
                return $this->emptyTableResponse($draw);
            }

            $collapsedSubquery = "
                SELECT * FROM (
                    SELECT
                        pml.*,
                        CASE
                            WHEN pml.description LIKE 'Loan Deleted%'
                                THEN SUM(pml.amount) OVER (PARTITION BY pml.description)
                            ELSE pml.amount
                        END as grouped_amount,
                        ROW_NUMBER() OVER (
                            PARTITION BY CASE
                                WHEN pml.description LIKE 'Loan Deleted%' THEN pml.description
                                ELSE CONCAT('__row_', pml.id)
                            END
                            ORDER BY pml.id DESC
                        ) as rn
                    FROM payment_method_logs pml
                ) as pml_grouped
                WHERE pml_grouped.rn = 1
            ";

            // Expense rows use the expense's own date (expenses.date). For Updated/Deleted logs
            // that are not linked to the expense directly, the expense is found by the lookup.
            $dateExpr = "
                CASE
                    WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN DATE(payment_method_logs.created_at)
                    WHEN payment_method_logs.type = 'payment' THEN DATE(COALESCE(payments.created_at, payment_method_logs.created_at))
                    WHEN payment_method_logs.type = 'loan' THEN DATE(loans.year_month)
                    WHEN payment_method_logs.type = 'expense' THEN DATE(COALESCE(expenses.date, {$this->expenseLookupSql('date')}, payment_method_logs.created_at))
                    ELSE DATE(payment_method_logs.created_at)
                END
            ";

            $lookupCode  = $this->expenseLookupSql('expense_code');
            $lookupType  = $this->expenseLookupSql('expense_type');
            $lookupTitle = $this->expenseLookupSql('expense_title');
            $lookupDesc  = $this->expenseLookupSql('expense_description');

            $expenseCodeExpr = "COALESCE(expenses.expense_code, {$lookupCode}, '-')";
            $expenseTypeExpr = "COALESCE(expenses.expense_type, {$lookupType})";

            // Latest loan amount: the amount first saved plus every later "Loan Updated" change of the
            // same loan (the edit logs themselves are hidden in this report)
            $loanLatestAmount = "(payment_method_logs.amount + COALESCE((
                SELECT SUM(lu.amount)
                FROM payment_method_logs lu
                WHERE lu.type = 'loan'
                  AND lu.description = 'Loan Updated'
                  AND lu.content_type = payment_method_logs.content_type
                  AND lu.content_id = payment_method_logs.content_id
            ), 0))";

            $query = \DB::table(\DB::raw("({$collapsedSubquery}) as payment_method_logs"))
                ->select([
                    'payment_method_logs.*',
                    'customers.id as customer_id',
                    'customers.customer_name',
                    'payments.remark as remark',
                    \DB::raw("COALESCE(expenses.expense_title, {$lookupTitle}) as expenses_name"),
                    \DB::raw("COALESCE(expenses.expense_description, {$lookupDesc}) as expenses_description"),
                    'payments.top_up as top_up',

                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' THEN payments.payment_amount
                            ELSE NULL
                        END as customer_payment
                    "),
                    \DB::raw("
                        COALESCE(
                            CASE WHEN payment_method_logs.type = 'payment' THEN payments.collection_type END,
                            CASE WHEN payment_method_logs.type = 'loan'    THEN loans.interest_group END,
                            CASE WHEN payment_method_logs.type = 'payment' THEN payment_loans.interest_group END
                        ) as collection_type
                    "),
                    \DB::raw("CASE
                        WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN payment_method_logs.amount
                        WHEN payment_method_logs.type = 'loan' THEN {$loanLatestAmount}
                        ELSE 0 END as loan_top_up"),
                    // Cash book report shows the expense's CURRENT amount (after any edits), not the amount first keyed in
                    \DB::raw("CASE WHEN payment_method_logs.type = 'expense' AND COALESCE({$expenseTypeExpr}, 'expense') <> 'non-expense' THEN COALESCE(expenses.amount, payment_method_logs.amount) ELSE 0 END as expenses"),
                    \DB::raw("CASE WHEN payment_method_logs.type = 'expense' AND COALESCE({$expenseTypeExpr}, 'expense') = 'non-expense' THEN COALESCE(expenses.amount, payment_method_logs.amount) ELSE 0 END as non_expenses"),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' AND payments.top_up IS NOT NULL AND payments.top_up > 0
                                THEN CONCAT('Loan TopUp - Payment #', COALESCE(payments.payment_code, payment_method_logs.description), IF(COALESCE(payments.discount_amount, 0) > 0, ' Discount', ''), IF(COALESCE(payments.late_paid_amount, 0) > 0, ' Late', ''))

                            WHEN payment_method_logs.type = 'payment'
                                THEN CONCAT('Payment #', COALESCE(payments.payment_code, payment_method_logs.description), IF(COALESCE(payments.discount_amount, 0) > 0, ' Discount', ''), IF(COALESCE(payments.late_paid_amount, 0) > 0, ' Late', ''))

                            WHEN payment_method_logs.description LIKE 'Loan Deleted%'
                                THEN payment_method_logs.description

                            WHEN payment_method_logs.type = 'loan'
                                THEN CONCAT('Loan #', COALESCE(loans.loan_code, payment_method_logs.description))

                            WHEN payment_method_logs.type = 'expense'
                                AND payment_method_logs.description LIKE 'Expense %'
                                AND payment_method_logs.description != 'Expense Created'
                                THEN CONCAT(
                                    IF({$expenseTypeExpr} = 'non-expense', 'Non-Expense #', 'Expense #'),
                                    {$expenseCodeExpr},
                                    ' ',
                                    TRIM(SUBSTRING(payment_method_logs.description, 9))
                                )

                            WHEN payment_method_logs.type = 'expense'
                                THEN CONCAT(
                                    IF({$expenseTypeExpr} = 'non-expense', 'Non-Expense #', 'Expense #'),
                                    {$expenseCodeExpr}
                                )

                            ELSE CONCAT('Manual # ', COALESCE(payment_method_logs.description, '-'))
                        END as description
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'expense' AND payment_method_logs.description = 'Expense Created' THEN
                                COALESCE(
                                    (
                                        SELECT ly.total
                                        FROM payment_method_logs ly
                                        WHERE ly.type = 'expense'
                                        AND ly.description = 'Expense Updated'
                                        AND ly.payment_method_id = payment_method_logs.payment_method_id
                                        AND ly.id > (
                                                SELECT MIN(lx.id)
                                                FROM payment_method_logs lx
                                                WHERE lx.type = 'expense'
                                                AND lx.description = 'Expense Updated'
                                                AND lx.payment_method_id = payment_method_logs.payment_method_id
                                                AND lx.amount = -payment_method_logs.amount
                                                AND lx.id > payment_method_logs.id
                                        )
                                        ORDER BY ly.id ASC
                                        LIMIT 1
                                    ),
                                    payment_method_logs.total
                                )
                            ELSE payment_method_logs.total
                        END as account_total_amount
                    "),
                    \DB::raw("({$dateExpr}) as date"),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN 1
                            WHEN payment_method_logs.description LIKE 'Expense Deleted%' THEN 1
                            ELSE 0
                        END as is_deleted_row
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' THEN (SELECT p.late_paid_amount FROM payments p WHERE p.id = payment_method_logs.content_id LIMIT 1)
                            ELSE NULL
                        END as late_paid
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' THEN (SELECT p.discount_amount FROM payments p WHERE p.id = payment_method_logs.content_id LIMIT 1)
                            ELSE NULL
                        END as discount
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' THEN (SELECT p.interest_paid_amount FROM payments p WHERE p.id = payment_method_logs.content_id LIMIT 1)
                            ELSE NULL
                        END as interest_paid
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' THEN (
                                SELECT p.top_up_capital FROM payments p WHERE p.id = payment_method_logs.content_id LIMIT 1
                            )
                            ELSE NULL
                        END as top_up_capital
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN
                                payment_method_logs.grouped_amount

                            WHEN payment_method_logs.type = 'loan' THEN
                                {$loanLatestAmount}

                            ELSE NULL
                        END as new_capital_loan
                    "),
                ])
                ->join('payment_methods', 'payment_method_logs.payment_method_id', '=', 'payment_methods.id')
                ->join('companies',       'payment_methods.company_id',            '=', 'companies.id')
                ->join('branches',        'companies.branch_id',                   '=', 'branches.id')
                ->leftJoin('payments', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'payments.id')
                        ->where('payment_method_logs.type', '=', 'payment');
                })
                ->leftJoin('loans', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'loans.id')
                        ->where('payment_method_logs.type', '=', 'loan')
                        ->where('payment_method_logs.description', 'not like', 'Loan Deleted%');
                })
                ->leftJoin('loans as payment_loans', function ($join) {
                    $join->on('payments.loan_id', '=', 'payment_loans.id')
                        ->where('payment_method_logs.type', '=', 'payment');
                })
                // Only join expenses when the log is really saved against an Expense
                // (Updated/Deleted logs use PaymentMethod as content_type, so content_id is NOT an expense id)
                ->leftJoin('expenses', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'expenses.id')
                        ->where('payment_method_logs.type', '=', 'expense')
                        ->where('payment_method_logs.content_type', 'like', '%Expense');
                })
                ->leftJoin('customers', function ($join) {
                    $join->on(function ($q) {
                        $q->on('payments.customer_id', '=', 'customers.id')
                        ->orOn('loans.customer_id',  '=', 'customers.id');
                    });
                })
                ->where(function ($q) {
                    $q->where('payment_method_logs.type', '!=', 'payment')
                    ->orWhereNotNull('payments.payment_code');
                })
                // Deleted payments are not shown in the cash book report (only in the history).
                // Payments of a deleted loan stay, because the "Loan Deleted" row reverses them.
                ->where(function ($q) {
                    $q->where('payment_method_logs.type', '!=', 'payment')
                    ->orWhereNull('payments.deleted_at')
                    ->orWhereNotNull('payment_loans.deleted_at');
                });

            switch (Auth::user()->role_id) {
                case 1: break;
                case 2: $query->where('branches.id', Auth::user()->branch_id); break;
                case 3:
                case 4: $query->where('payment_methods.company_id', Auth::user()->company_id); break;
                default: throw new \Exception('Invalid role id.');
            }

            $query->where(function ($q) {
                $q->where('payment_method_logs.description', '!=', 'Expense Updated')
                ->where('payment_method_logs.description', '!=', 'Payment Updated')
                ->where('payment_method_logs.description', '!=', 'Loan Updated')
                ->where(function ($q3) {
                    // Hide Loan Created rows where loan no longer exists (hard deleted)
                    $q3->where('payment_method_logs.description', '!=', 'Loan Created')
                    ->orWhereExists(function ($sub) {
                        $sub->select(\DB::raw(1))
                            ->from('loans')
                            ->whereColumn('loans.id', 'payment_method_logs.content_id');
                    });
                })
                ->orWhereNull('payment_method_logs.description');
            });

            // Hide deleted expenses (Deleted rows, and Created rows of expenses that no longer exist)
            $query->where(function ($q) {
                $q->where('payment_method_logs.type', '!=', 'expense')
                ->orWhere(function ($q2) {
                    $q2->where('payment_method_logs.description', 'not like', 'Expense Deleted%')
                        ->whereNotNull('expenses.id')
                        ->whereNull('expenses.deleted_at');
                });
            });

            if ($companyId) {
                $query->where('payment_methods.company_id', $companyId);
            }

            // All visible rows of these accounts (every date) -> used for the running Account Total
            $allDatesQuery = clone $query;

            if ($fromDate) {
                $query->whereRaw("({$dateExpr}) >= ?", [$fromDate]);
            }
            if ($toDate) {
                $query->whereRaw("({$dateExpr}) <= ?", [$toDate]);
            }

            // Search box (customer, codes, titles, remarks, collection type)
            $searchText = trim((string) $request->input('search.value'));
            if ($searchText !== '') {
                $like = '%' . $searchText . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('customers.customer_name', 'like', $like)
                      ->orWhere('customers.customer_code', 'like', $like)
                      ->orWhere('customers.nric_number', 'like', $like)
                      ->orWhere('payment_method_logs.description', 'like', $like)
                      ->orWhere('payments.payment_code', 'like', $like)
                      ->orWhere('payments.remark', 'like', $like)
                      ->orWhere('payments.collection_type', 'like', $like)
                      ->orWhere('loans.loan_code', 'like', $like)
                      ->orWhere('loans.interest_group', 'like', $like)
                      ->orWhere('expenses.expense_code', 'like', $like)
                      ->orWhere('expenses.expense_title', 'like', $like)
                      ->orWhere('expenses.expense_description', 'like', $like)
                      ->orWhere('payment_loans.loan_code', 'like', $like)
                      ->orWhere('payment_loans.interest_group', 'like', $like);
                });
            }

            $total = $query->count();

            $columnMap = [
                0  => 'payment_method_logs.id',
                1  => 'customers.customer_name',
                2  => 'payment_method_logs.created_at',
                3  => 'customers.customer_name',
                4  => 'payments.collection_type',
                5  => 'expenses.expense_title',
                6  => 'expenses.expense_description',
                7  => 'payments.remark',
                8  => 'payments.late_paid_amount',
                9  => 'payments.discount_amount',
                10 => 'payments.interest_paid_amount',
                11 => 'payments.payment_amount',
                12 => 'payments.top_up_capital',
                13 => 'payment_method_logs.amount',
                14 => 'expenses.amount',
                15 => 'expenses.amount',
                16 => 'payment_method_logs.total',
            ];

            $orderColIdx = (int) $request->input('order.0.column', 2);
            $orderDir    = $request->input('order.0.dir', 'asc') === 'desc' ? 'desc' : 'asc';
            $orderCol    = $columnMap[$orderColIdx] ?? 'payment_method_logs.created_at';

            if ($orderColIdx === 2) {
                $query->orderBy(\DB::raw("({$dateExpr})"), $orderDir)
                    ->orderBy('payment_method_logs.id', $orderDir);
            } elseif ($orderColIdx === 4) {
                // Collection Type: all SKIM A together, all SKIM B together (loans and payments), then by date
                $query->orderByRaw("COALESCE(
                        CASE WHEN payment_method_logs.type = 'payment' THEN payments.collection_type END,
                        CASE WHEN payment_method_logs.type = 'loan'    THEN loans.interest_group END,
                        CASE WHEN payment_method_logs.type = 'payment' THEN payment_loans.interest_group END
                    ) {$orderDir}")
                    ->orderBy(\DB::raw("({$dateExpr})"), 'asc')
                    ->orderBy('payment_method_logs.id', 'asc');
            } else {
                $query->orderBy($orderCol, $orderDir);
            }

            $data = $query
                ->skip($start)
                ->take($length)
                ->get();

            // Money effect of each row, using the same LATEST amounts the report shows
            $netExpr = "CASE
                WHEN payment_method_logs.type = 'payment' THEN
                    COALESCE(payments.payment_amount, 0) + COALESCE(payments.interest_paid_amount, 0)
                    + COALESCE(payments.late_paid_amount, 0) - COALESCE(payments.top_up_capital, 0)
                WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN payment_method_logs.grouped_amount
                WHEN payment_method_logs.type = 'loan' THEN {$loanLatestAmount}
                WHEN payment_method_logs.type = 'expense' THEN COALESCE(expenses.amount, payment_method_logs.amount)
                ELSE payment_method_logs.amount
            END";

            [$balances, $openingBalance] = $this->runningAccountTotals($allDatesQuery, $dateExpr, $netExpr, $fromDate, $toDate);

            foreach ($data as $row) {
                if (isset($balances[$row->id])) {
                    $row->account_total_amount = $balances[$row->id];
                }
            }

            return response()->json([
                'draw'            => intval($draw),
                'recordsTotal'    => $total,
                'recordsFiltered' => $total,
                'data'            => $data,
                'opening_balance' => $openingBalance,
            ]);

        } catch (\Exception $e) {
            \Log::error('Cash Book Reports Load Error: ' . $e->getMessage());
            return response()->json(['error' => 'Server error occurred', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Running Account Total for the cash book report.
     *
     * Rows are taken in date order per bank account. The balance after the LAST row equals the
     * account's real current balance, and each earlier row is worked back from it using the
     * latest (edited) amounts, so every row = previous row + this row's amount.
     *
     * Returns [ [log id => balance after that row], opening balance before the date range ].
     */
    private function runningAccountTotals($allDatesQuery, string $dateExpr, string $netExpr, $fromDate, $toDate): array
    {
        $rows = (clone $allDatesQuery)
            ->select([
                'payment_method_logs.id',
                'payment_method_logs.payment_method_id',
                DB::raw("({$dateExpr}) as row_date"),
                DB::raw("({$netExpr}) as net_amount"),
            ])
            ->get()
            ->sortBy(fn ($r) => [$r->row_date, $r->id])
            ->values();

        $current = DB::table('payment_methods')
            ->whereIn('id', $rows->pluck('payment_method_id')->unique())
            ->pluck('amount', 'id');

        // work backwards from today's real balance of each account
        $balances = [];
        $running  = [];
        foreach ($rows->reverse() as $r) {
            $pm = $r->payment_method_id;
            if (!array_key_exists($pm, $running)) {
                $running[$pm] = (float) ($current[$pm] ?? 0);
            }
            $balances[$r->id] = round($running[$pm], 2);
            $running[$pm] -= (float) $r->net_amount;
        }

        // opening balance = balance of each account just before its first row inside the range
        $opening = 0;
        $seen    = [];
        foreach ($rows as $r) {
            if ($fromDate && $r->row_date < $fromDate) continue;
            if ($toDate && $r->row_date > $toDate) continue;
            if (isset($seen[$r->payment_method_id])) continue;
            $seen[$r->payment_method_id] = true;
            $opening += $balances[$r->id] - (float) $r->net_amount;
        }

        return [$balances, round($opening, 2)];
    }

    public function cash_book_report_history(Request $request)
    {
        $companies = $this->scopedCompaniesTable()->get();
        return view('report.cashbookreporthistory')->with('companies', $companies);
    }

    public function load_cash_book_report_history(Request $request)
    {
        try {
            $draw      = $request->input('draw');
            $start     = $request->input('start', 0);
            $length    = $request->input('length', 10);
            $fromDate  = $request->input('from_date');
            $toDate    = $request->input('to_date');
            $companyId = $request->input('company_id');

            if (!$fromDate && !$toDate && !$companyId) {
                return $this->emptyTableResponse($draw);
            }

            // Single source of truth for the Date column (used in select + filter)
            // Expense rows use the expense's own date (expenses.date). For Updated/Deleted logs
            // that are not linked to the expense directly, the expense is found by the lookup.
            $dateExpr = "
                CASE
                    WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN DATE(payment_method_logs.created_at)
                    WHEN payment_method_logs.type = 'payment' THEN DATE(COALESCE(payments.created_at, payment_method_logs.created_at))
                    WHEN payment_method_logs.type = 'loan' THEN DATE(COALESCE(loans.year_month, loans.created_at, payment_method_logs.created_at))
                    WHEN payment_method_logs.type = 'expense' THEN DATE(COALESCE(expenses.date, {$this->expenseLookupSql('date')}, payment_method_logs.created_at))
                    ELSE DATE(payment_method_logs.created_at)
                END
            ";

            $lookupCode  = $this->expenseLookupSql('expense_code');
            $lookupType  = $this->expenseLookupSql('expense_type');
            $lookupTitle = $this->expenseLookupSql('expense_title');
            $lookupDesc  = $this->expenseLookupSql('expense_description');
            $lookupId    = $this->expenseLookupSql('id');

            $deletedCodeLookup = "(
                SELECT NULLIF(TRIM(SUBSTRING(ld.description, CHAR_LENGTH('Expense Deleted') + 1)), '')
                FROM payment_method_logs ld
                WHERE ld.type = 'expense'
                AND ld.content_type LIKE '%Expense'
                AND ld.content_id = payment_method_logs.content_id
                AND ld.description LIKE 'Expense Deleted %'
                ORDER BY ld.id DESC
                LIMIT 1
            )";

            $expenseCodeExpr = "COALESCE(expenses.expense_code, {$deletedCodeLookup}, {$lookupCode}, '-')";
            $expenseTypeExpr = "COALESCE(expenses.expense_type, {$lookupType})";

            // The final "Expense Updated" log of ONE expense
            // (last Updated log within 2s of that expense's updated_at, on the same payment method)
            $latestUpdatedId = "(
                SELECT MAX(l2.id)
                FROM payment_method_logs l2
                JOIN expenses e3 ON e3.payment_method_id = l2.payment_method_id
                WHERE l2.type = 'expense'
                  AND l2.description = 'Expense Updated'
                  AND l2.content_type NOT LIKE '%Expense'
                  AND ABS(TIMESTAMPDIFF(SECOND, e3.updated_at, l2.created_at)) <= 2
                  AND e3.id = {$lookupId}
            )";

            // TRUE when this Updated row is the final one of its expense.
            // If logs are saved against the Expense itself (content_type = Expense), use content_id instead.
            $isLatestUpdated = "(CASE
                WHEN payment_method_logs.content_type LIKE '%Expense'
                    THEN payment_method_logs.id = (
                        SELECT MAX(l4.id)
                        FROM payment_method_logs l4
                        WHERE l4.type = 'expense'
                          AND l4.description = 'Expense Updated'
                          AND l4.content_type = payment_method_logs.content_type
                          AND l4.content_id = payment_method_logs.content_id
                    )
                ELSE payment_method_logs.id = {$latestUpdatedId}
            END)";

            $query = \DB::table('payment_method_logs')
                ->select([
                    'payment_method_logs.*',
                    'customers.id as customer_id',
                    'customers.customer_name',
                    'payments.remark as remark',
                    \DB::raw("COALESCE(payments.collection_type, loans.interest_group) as collection_type"),
                    \DB::raw("COALESCE(expenses.expense_title, {$lookupTitle}) as expenses_name"),
                    \DB::raw("COALESCE(expenses.expense_description, {$lookupDesc}) as expenses_description"),
                    'payments.top_up as top_up',
                    \DB::raw("CASE WHEN payment_method_logs.type = 'loan'    THEN payment_method_logs.amount ELSE 0 END as loan_top_up"),
                    \DB::raw("CASE WHEN payment_method_logs.type = 'expense' AND COALESCE({$expenseTypeExpr}, 'expense') <> 'non-expense' THEN payment_method_logs.amount ELSE 0 END as expenses"),
                    \DB::raw("CASE WHEN payment_method_logs.type = 'expense' AND COALESCE({$expenseTypeExpr}, 'expense') = 'non-expense' THEN payment_method_logs.amount ELSE 0 END as non_expenses"),

                    \DB::raw("({$dateExpr}) as date"),

                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' AND payments.top_up IS NOT NULL AND payments.top_up > 0
                                THEN CONCAT('Loan TopUp - Payment #', COALESCE(payments.payment_code, payment_method_logs.description),
                                    IF(COALESCE(payments.discount_amount, 0) > 0, ' Discount', ''), IF(COALESCE(payments.late_paid_amount, 0) > 0, ' Late', ''), CASE payment_method_logs.description WHEN 'Payment Updated' THEN ' Edit' WHEN 'Payment Deleted' THEN ' Deleted' ELSE '' END)

                            WHEN payment_method_logs.type = 'payment'
                                THEN CONCAT('Payment #', COALESCE(payments.payment_code, payment_method_logs.description),
                                    IF(COALESCE(payments.discount_amount, 0) > 0, ' Discount', ''), IF(COALESCE(payments.late_paid_amount, 0) > 0, ' Late', ''), CASE payment_method_logs.description WHEN 'Payment Updated' THEN ' Edit' WHEN 'Payment Deleted' THEN ' Deleted' ELSE '' END)

                            WHEN payment_method_logs.description LIKE 'Loan Deleted%'
                                THEN payment_method_logs.description

                            WHEN payment_method_logs.type = 'loan'
                                THEN CONCAT('Loan #', COALESCE(loans.loan_code, payment_method_logs.description),
                                    IF(payment_method_logs.description = 'Loan Updated', ' Edit', ''))

                            WHEN payment_method_logs.type = 'expense'
                                THEN CONCAT(
                                    IF({$expenseTypeExpr} = 'non-expense', 'Non-Expense #', 'Expense #'),
                                    {$expenseCodeExpr},
                                    CASE
                                        WHEN payment_method_logs.description LIKE 'Expense Deleted%'
                                            THEN ' Deleted'

                                        WHEN payment_method_logs.description = 'Expense Updated'
                                            THEN IF({$isLatestUpdated}, ' Updated', ' Updated Edit')

                                        WHEN COALESCE(payment_method_logs.description, '') = 'Expense Created'
                                            AND EXISTS (
                                                SELECT 1
                                                FROM payment_method_logs l3
                                                WHERE l3.type = 'expense'
                                                AND l3.description = 'Expense Updated'
                                                AND l3.payment_method_id = payment_method_logs.payment_method_id
                                                AND l3.amount = -payment_method_logs.amount
                                                AND l3.id > payment_method_logs.id
                                            )
                                            THEN ' Edit'

                                        ELSE ''
                                    END
                                )

                            ELSE CONCAT('Manual # ', COALESCE(payment_method_logs.description, '-'))
                        END as description
                    "),

                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN 1
                            WHEN payment_method_logs.description LIKE 'Expense Deleted%' THEN 1
                            WHEN payment_method_logs.description = 'Payment Deleted' THEN 1
                            ELSE 0
                        END as is_deleted_row
                    "),

                    // Late paid / discount of the payment. Reversal rows (Edit / Deleted, negative amount)
                    // show them as negative so the column totals stay correct.
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' AND COALESCE(payments.late_paid_amount, 0) > 0
                                THEN IF(payment_method_logs.amount < 0, -1, 1) * payments.late_paid_amount
                            ELSE NULL
                        END as late_paid
                    "),
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'payment' AND COALESCE(payments.discount_amount, 0) > 0
                                THEN IF(payment_method_logs.amount < 0, -1, 1) * payments.discount_amount
                            ELSE NULL
                        END as discount
                    "),

                    // Red row flag: expense rows follow the same rule as the description
                    // ("Edit" / "Updated Edit" = red, final "Updated" = white)
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.type = 'expense' AND payment_method_logs.description = 'Expense Updated'
                                THEN IF({$isLatestUpdated}, 0, 1)

                            WHEN payment_method_logs.type = 'expense' AND payment_method_logs.description = 'Expense Created'
                                AND EXISTS (
                                    SELECT 1
                                    FROM payment_method_logs l3
                                    WHERE l3.type = 'expense'
                                    AND l3.description = 'Expense Updated'
                                    AND l3.payment_method_id = payment_method_logs.payment_method_id
                                    AND l3.amount = -payment_method_logs.amount
                                    AND l3.id > payment_method_logs.id
                                )
                                THEN 1

                            WHEN payment_method_logs.type IN ('payment','loan')
                                AND payment_method_logs.id < (
                                    SELECT MAX(l2.id)
                                    FROM payment_method_logs l2
                                    WHERE l2.content_id = payment_method_logs.content_id
                                    AND l2.type = payment_method_logs.type
                                    AND l2.description = CONCAT(UPPER(LEFT(payment_method_logs.type, 1)), SUBSTRING(payment_method_logs.type, 2), ' Updated')
                                )
                                THEN 1

                            ELSE 0
                        END as is_edited_row
                    "),

                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN NULL
                            WHEN payment_method_logs.type = 'payment' AND (
                                SELECT p.interest_paid_amount FROM payments p
                                WHERE p.id = payment_method_logs.content_id LIMIT 1
                            ) > 0 THEN payment_method_logs.amount
                            ELSE NULL
                        END as interest_paid
                    "),

                    \DB::raw("payment_method_logs.total as account_total_amount"),

                    // new_capital_loan
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' AND payment_method_logs.amount > 0
                                THEN payment_method_logs.amount
                            WHEN payment_method_logs.description = 'Loan Updated' AND payment_method_logs.amount != 0
                                THEN payment_method_logs.amount
                            WHEN payment_method_logs.description = 'Loan Created' AND payment_method_logs.amount != 0
                                THEN payment_method_logs.amount
                            WHEN payment_method_logs.type = 'loan' THEN (
                                SELECT
                                    l.capital
                                    - COALESCE((
                                        SELECT SUM(p_all.top_up_capital)
                                        FROM payments p_all
                                        WHERE p_all.loan_id = l.id
                                        AND p_all.top_up_capital IS NOT NULL
                                        AND p_all.top_up_capital > 0
                                    ), 0)
                                FROM loans l
                                WHERE l.id = payment_method_logs.content_id
                                LIMIT 1
                            )
                            ELSE NULL
                        END as new_capital_loan
                    "),

                    // customer_payment
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' AND payment_method_logs.amount < 0
                                THEN payment_method_logs.amount
                            WHEN payment_method_logs.type = 'payment' AND (
                                SELECT p.payment_amount FROM payments p
                                WHERE p.id = payment_method_logs.content_id LIMIT 1
                            ) > 0 THEN payment_method_logs.amount
                            ELSE NULL
                        END as customer_payment
                    "),

                    // top_up_capital (exclude Loan Deleted rows)
                    \DB::raw("
                        CASE
                            WHEN payment_method_logs.description LIKE 'Loan Deleted%' THEN NULL
                            WHEN payment_method_logs.type = 'payment' AND (
                                SELECT p.top_up_capital FROM payments p
                                WHERE p.id = payment_method_logs.content_id LIMIT 1
                            ) > 0 THEN payment_method_logs.amount
                            ELSE NULL
                        END as top_up_capital
                    "),
                ])
                ->join('payment_methods', 'payment_method_logs.payment_method_id', '=', 'payment_methods.id')
                ->join('companies',       'payment_methods.company_id',            '=', 'companies.id')
                ->join('branches',        'companies.branch_id',                   '=', 'branches.id')
                ->leftJoin('payments', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'payments.id')
                        ->where('payment_method_logs.type', '=', 'payment');
                })
                ->leftJoin('loans', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'loans.id')
                        ->where('payment_method_logs.type', '=', 'loan')
                        ->where('payment_method_logs.description', 'not like', 'Loan Deleted%');
                })
                // Only join expenses when the log is really saved against an Expense
                // (Updated/Deleted logs use PaymentMethod as content_type, so content_id is NOT an expense id)
                ->leftJoin('expenses', function ($join) {
                    $join->on('payment_method_logs.content_id', '=', 'expenses.id')
                        ->where('payment_method_logs.type', '=', 'expense')
                        ->where('payment_method_logs.content_type', 'like', '%Expense');
                })
                ->leftJoin('customers', function ($join) {
                    $join->on(function ($q) {
                        $q->on('payments.customer_id', '=', 'customers.id')
                        ->orOn('loans.customer_id',  '=', 'customers.id');
                    });
                });

            switch (Auth::user()->role_id) {
                case 1: break;
                case 2: $query->where('branches.id', Auth::user()->branch_id); break;
                case 3:
                case 4: $query->where('payment_methods.company_id', Auth::user()->company_id); break;
                default: throw new \Exception('Invalid role id.');
            }

            // NO description filter here — history shows all records including updated ones

            if ($companyId) {
                $query->where('payment_methods.company_id', $companyId);
            }

            // All rows of these accounts (every date) -> used for the running Account Total
            $allDatesQuery = clone $query;

            // Date filter follows the Date column shown in the table
            if ($fromDate) {
                $query->whereRaw("({$dateExpr}) >= ?", [$fromDate]);
            }
            if ($toDate) {
                $query->whereRaw("({$dateExpr}) <= ?", [$toDate]);
            }

            // Search box (customer, codes, titles, remarks, collection type)
            $searchText = trim((string) $request->input('search.value'));
            if ($searchText !== '') {
                $like = '%' . $searchText . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('customers.customer_name', 'like', $like)
                      ->orWhere('customers.customer_code', 'like', $like)
                      ->orWhere('customers.nric_number', 'like', $like)
                      ->orWhere('payment_method_logs.description', 'like', $like)
                      ->orWhere('payments.payment_code', 'like', $like)
                      ->orWhere('payments.remark', 'like', $like)
                      ->orWhere('payments.collection_type', 'like', $like)
                      ->orWhere('loans.loan_code', 'like', $like)
                      ->orWhere('loans.interest_group', 'like', $like)
                      ->orWhere('expenses.expense_code', 'like', $like)
                      ->orWhere('expenses.expense_title', 'like', $like)
                      ->orWhere('expenses.expense_description', 'like', $like);
                });
            }

            $total = $query->count();

            $columnMap = [
                0  => 'payment_method_logs.id',
                1  => 'customers.customer_name',
                2  => 'payment_method_logs.id',
                3  => 'customers.customer_name',
                4  => 'payments.collection_type',
                5  => 'expenses.expense_title',
                6  => 'expenses.expense_description',
                7  => 'payments.remark',
                8  => 'payments.late_paid_amount',
                9  => 'payments.discount_amount',
                10 => 'payments.interest_paid_amount',
                11 => 'payments.payment_amount',
                12 => 'payments.top_up_capital',
                13 => 'payment_method_logs.amount',
                14 => 'expenses.amount',
                15 => 'expenses.amount',
                16 => 'payment_method_logs.total',
            ];

            $orderColIdx = (int) $request->input('order.0.column', 2);
            $orderDir    = $request->input('order.0.dir', 'asc') === 'desc' ? 'desc' : 'asc';
            $orderCol    = $columnMap[$orderColIdx] ?? 'payment_method_logs.id';

            // Date column sorts by the date shown (e.g. a back-dated loan goes to its own date)
            if ($orderColIdx === 2) {
                $query->orderBy(\DB::raw("({$dateExpr})"), $orderDir)
                      ->orderBy('payment_method_logs.id', $orderDir);
            } elseif ($orderColIdx === 4) {
                // Collection Type: all SKIM A together, all SKIM B together, then by date
                $query->orderByRaw("COALESCE(payments.collection_type, loans.interest_group) {$orderDir}")
                      ->orderBy(\DB::raw("({$dateExpr})"), 'asc')
                      ->orderBy('payment_method_logs.id', 'asc');
            } else {
                $query->orderBy($orderCol, $orderDir);
            }

            $data = $query->skip($start)
                        ->take($length)
                        ->get();

            // Running Account Total in date order. Every history row is a real money movement,
            // so each row's own amount is used.
            [$balances, $openingBalance] = $this->runningAccountTotals(
                $allDatesQuery, $dateExpr, 'payment_method_logs.amount', $fromDate, $toDate
            );

            foreach ($data as $row) {
                if (isset($balances[$row->id])) {
                    $row->account_total_amount = $balances[$row->id];
                }
            }

            return response()->json([
                "draw"            => intval($draw),
                "recordsTotal"    => $total,
                "recordsFiltered" => $total,
                "data"            => $data,
                "opening_balance" => $openingBalance,
            ]);

        } catch (\Exception $e) {
            \Log::error('Cash Book Report History Load Error: ' . $e->getMessage());
            return response()->json(['error' => 'Server error occurred', 'message' => $e->getMessage()], 500);
        }
    }

    public function customer_payment_report(Request $request)
    {
        $companies = $this->scopedCompaniesTable()->get();
        return view('report.customerpaymentreport')->with('companies', $companies);
    }

    public function load_customer_payment_report(Request $request)
    {
        try {
            $draw      = $request->input('draw');
            $search    = $request->input('search.value');
            $start     = $request->input('start', 0);
            $length    = $request->input('length', 10);
            $fromDate  = $request->input('from_date');
            $toDate    = $request->input('to_date');
            $companyId = $request->input('company_id');

            if (!$fromDate && !$toDate && !$companyId) {
                return $this->emptyTableResponse($draw);
            }

            $query = DB::table('payments')
                ->select([
                    'payments.id',
                    'payments.payment_code',
                    'payments.loan_id',
                    'payments.collection_type',
                    'payments.created_at as pay_date',
                    'payments.payment_amount',
                    'payments.late_paid_amount',
                    'payments.interest_paid_amount',
                    'payments.discount_amount',
                    'payments.top_up',
                    'payments.top_up_capital',
                    'loans.payment as payment',
                    'loans.interest as interest',
                    'loans.installment as installment',
                    'loans.first_payment as first_payment',
                    'customers.customer_name as customer_name',
                    'customers.id as customer_id',
                    'companies.id as company_id',
                    // Balance right after this payment = the loan's balance today + everything later
                    // payments took off it (payment + discount - top up). Deleted payments don't count.
                    \DB::raw("
                        loans.balance + COALESCE((
                            SELECT SUM(p2.payment_amount + COALESCE(p2.discount_amount, 0) - COALESCE(p2.top_up, 0))
                            FROM payments p2
                            WHERE p2.loan_id = payments.loan_id
                              AND p2.deleted_at IS NULL
                              AND (p2.created_at > payments.created_at
                                   OR (p2.created_at = payments.created_at AND p2.id > payments.id))
                        ), 0) as balance
                    "),
                    // Outstd right after this payment, same rule as All Loans:
                    //   SKIM A = balance + unpaid late, SKIM B = balance + unpaid late + unpaid interest.
                    // = today's Outstd + what later payments took off it.
                    \DB::raw("
                        (CASE WHEN loans.interest_group = 'SKIM A'
                              THEN GREATEST(0, loans.balance + COALESCE(loans.late_balance, 0))
                              ELSE loans.outstanding END)
                        + COALESCE((
                            SELECT SUM(
                                p2.payment_amount
                                + COALESCE(p2.discount_amount, 0)
                                + COALESCE(p2.late_paid_amount, 0)
                                + IF(loans.interest_group = 'SKIM A', 0, COALESCE(p2.interest_paid_amount, 0))
                                - COALESCE(p2.top_up, 0)
                            )
                            FROM payments p2
                            WHERE p2.loan_id = payments.loan_id
                              AND p2.deleted_at IS NULL
                              AND (p2.created_at > payments.created_at
                                   OR (p2.created_at = payments.created_at AND p2.id > payments.id))
                        ), 0) as outstanding_balance
                    "),
                ])
                ->join('customers', 'customers.id', '=', 'payments.customer_id')
                ->join('loans',     'loans.id',     '=', 'payments.loan_id')
                ->join('companies', 'companies.id', '=', 'loans.company_id')
                ->join('branches',  'branches.id',  '=', 'companies.branch_id')
                ->whereNull('payments.deleted_at');   // deleted payments are not shown

            // ── Role filter ──────────────────────────────────────────────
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
                    throw new \Exception('Invalid role id.');
            }

            // ── Date filter (using created_at) ───────────────────────────
            if ($fromDate && $toDate) {
                $query->whereBetween('payments.created_at', [
                    $fromDate . ' 00:00:00',
                    $toDate   . ' 23:59:59',
                ]);
            } elseif ($fromDate) {
                $query->whereDate('payments.created_at', '>=', $fromDate);
            } elseif ($toDate) {
                $query->whereDate('payments.created_at', '<=', $toDate);
            }

            // ── Company filter ───────────────────────────────────────────
            if ($companyId) {
                $query->where('companies.id', $companyId);
            }

            // ── Collection type filter ───────────────────────────────────────────
            $collectionType = $request->input('collection_type');
            if (!empty($collectionType)) {
                $query->where('payments.collection_type', $collectionType);
            }

            // ── Search ───────────────────────────────────────────────────
            if (!empty($search)) {
                $query->where(function ($q) use ($search) {
                    $q->where('payments.payment_code',    'like', "%{$search}%")
                    ->orWhere('customers.customer_name','like', "%{$search}%")
                    ->orWhere('companies.company_name', 'like', "%{$search}%")
                    ->orWhere('companies.company_code', 'like', "%{$search}%");
                });
            }

            $recordsTotal    = $query->count();
            $recordsFiltered = $recordsTotal;

            $columnMap = [
                0  => 'payments.id',
                1  => 'payments.customer_id',
                2  => 'payments.customer_id',
                3  => 'payments.collection_type',
                4  => 'payments.created_at',
                5  => 'payments.payment_amount',
                6  => 'payments.late_paid_amount',
                7  => 'payments.interest_paid_amount',
                8  => 'payments.discount_amount',
                9  => 'payments.top_up_capital',
                10  => 'payments.top_up',
                11  => 'payments.top_up',
                12  => 'loans.balance',
            ];

            $orderColIdx = $request->input('order.0.column');
            $orderDir    = $request->input('order.0.dir', 'desc') === 'asc' ? 'asc' : 'desc';

            if ($orderColIdx !== null && isset($columnMap[$orderColIdx])) {
                $orderCol = $columnMap[$orderColIdx];
            } else {
                $orderCol = 'payments.created_at';
                $orderDir = 'desc';
            }

            $data = $query->orderBy($orderCol, $orderDir)
                        ->skip($start)
                        ->take($length)
                        ->get();

            $totalPayment = [];

            foreach ($data as $row) {
                $loanId = $row->loan_id;

                if (!isset($running[$loanId])) {
                    $running[$loanId] = 0;
                }

                if (!isset($totalPayment[$loanId])) {
                    $totalPayment[$loanId] = 0;
                }

                $row->running_payment = (float) $row->payment_amount
                    + (float) $row->late_paid_amount
                    + (float) $row->interest_paid_amount
                    + (float) $row->discount_amount
                    - (float) ($row->top_up_capital ?? 0);

                // accumulate paid amount
                $totalPayment[$loanId] += $row->running_payment;

                // used by the PDF "Balance" column: same as the Balance column on screen
                $row->deducted_balance = (float) $row->balance;

                // this is what you want
                $row->total_paid_amount = $totalPayment[$loanId];

                $row->installment_calc = ($row->first_payment && $row->first_payment > 0)
                    ? floor($totalPayment[$loanId] / $row->first_payment)
                    : null;
            }

            return response()->json([
                "draw"            => intval($draw),
                "recordsTotal"    => $recordsTotal,
                "recordsFiltered" => $recordsFiltered,
                "data"            => $data,
            ]);

        } catch (\Exception $e) {
            \Log::error('Customer Payment Report Load Error: ' . $e->getMessage());

            return response()->json([
                'error'   => 'Server error occurred',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function loan_list(Request $request)
    {
        $companies = $this->scopedCompaniesTable()->get();

        $interestGroupQuery = DB::table('loans')
            ->join('companies', 'loans.company_id', '=', 'companies.id');

        switch (Auth::user()->role_id) {
            case 1:
                break;
            case 2:
                $interestGroupQuery->where('companies.branch_id', Auth::user()->branch_id);
                break;
            default:
                $interestGroupQuery->where('loans.company_id', Auth::user()->company_id);
                break;
        }

        $interestGroups = $interestGroupQuery
            ->whereNotNull('loans.interest_group')
            ->where('loans.interest_group', '!=', '')
            ->distinct()
            ->orderBy('loans.interest_group')
            ->pluck('loans.interest_group');

        return view('report.loanlist')
            ->with('companies', $companies)
            ->with('interestGroups', $interestGroups);
    }

    public function load_loan_list(Request $request)
    {
        try {
            $data = $this->getLoanListData($request);

            return response()->json([
                'data' => $data,
            ]);
        } catch (Exception $e) {
            \Log::error('Loan List Load Error: ' . $e->getMessage());

            return response()->json([
                'error'   => 'Server error occurred',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    public function loan_list_pdf(Request $request)
    {
        $data = $this->getLoanListData($request);

        $company = null;
        if ($request->input('company_id')) {
            $company = DB::table('companies')->where('id', $request->input('company_id'))->first();
        }

        $grouped = $data->groupBy('interest_group');

        $grandTotals = $this->calculateTotals($data);

        // Chinese font for the PDF: needs a writable font folder, and only the letters used are embedded
        $fontDir = storage_path('fonts');
        if (!is_dir($fontDir)) {
            @mkdir($fontDir, 0775, true);
        }

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::setOption([
            'isFontSubsettingEnabled' => true,
            'fontDir'   => $fontDir,
            'fontCache' => $fontDir,
            'chroot'    => [base_path()],
        ])->loadView('report.loanlist_pdf', [
            'grouped'      => $grouped,
            'grandTotals'  => $grandTotals,
            'company'      => $company,
            'fromDate'     => $request->input('from_date'),
            'toDate'       => $request->input('to_date'),
            'generatedAt'  => now(),
            'calculateTotals' => [$this, 'calculateTotals'],
        ])->setPaper('a4', 'landscape');

        return $pdf->stream('loan-listing-report.pdf');
    }

    /**
     * Shared filter + data-shaping logic used by both the on-screen
     * DataTable (JSON) and the PDF export, so filters always match.
     */
    private function getLoanListData(Request $request)
    {
        $fromDate      = $request->input('from_date');
        $toDate        = $request->input('to_date');
        $dateField     = $request->input('date_field', 'loan_date'); // loan_date | next_due_date
        $companyId     = $request->input('company_id');
        $interestGroup = $request->input('interest_group');
        $search        = $request->input('search');
        $status        = $request->input('status');

        $query = \App\Models\Loan::query()
            ->select([
                'loans.*',
                'companies.company_code',
                'companies.company_name',
                'customers.customer_name',
                'creator.name as created_by_name',
                'loans.loan_term',
                'loans.installment  as monthly_inst',
            ])
            ->join('companies', 'loans.company_id', '=', 'companies.id')
            ->join('customers', 'loans.customer_id', '=', 'customers.id')
            ->leftJoin('users as creator', 'loans.created_by', '=', 'creator.id');

        switch (Auth::user()->role_id) {
            case 1:
                break;
            case 2:
                $query->where('companies.branch_id', Auth::user()->branch_id);
                break;
            default:
                $query->where('loans.company_id', Auth::user()->company_id);
                break;
        }

        // "Loan date" is the Year/Month date picked in the loan form
        $dateColumn = $dateField === 'next_due_date' ? 'loans.next_due_date' : 'loans.year_month';

        if ($fromDate && $toDate) {
            $query->whereBetween($dateColumn, [$fromDate . ' 00:00:00', $toDate . ' 23:59:59']);
        } elseif ($fromDate) {
            $query->whereDate($dateColumn, '>=', $fromDate);
        } elseif ($toDate) {
            $query->whereDate($dateColumn, '<=', $toDate);
        }

        if ($companyId) {
            $query->where('loans.company_id', $companyId);
        }

        if ($interestGroup) {
            $query->where('loans.interest_group', $interestGroup);
        }

        if ($status) {
            $statuses = array_filter(array_map('trim', explode(',', $status)));
            if (!empty($statuses)) {
                $query->whereIn('loans.status', $statuses);
            }
        }

        // SKIM A / SKIM B tick boxes (PDF)
        if ($request->has('groups')) {
            $groups = array_filter(array_map('trim', explode(',', (string) $request->input('groups'))));
            $hidden = array_diff(['SKIM A', 'SKIM B'], $groups);
            if (!empty($hidden)) {
                $query->where(function ($q) use ($hidden) {
                    $q->whereNull('loans.interest_group')->orWhereNotIn('loans.interest_group', $hidden);
                });
            }
        }

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('customers.customer_name', 'like', "%{$search}%")
                ->orWhere('loans.loan_code', 'like', "%{$search}%")
                ->orWhere('loans.status', 'like', "%{$search}%");
            });
        }

        $loans = $query->orderBy('loans.interest_group')
            ->orderBy('loans.loan_code')
            ->get();

        $loanIds = $loans->pluck('id');

        $lastPayments = DB::table('payments')
            ->select(
                'loan_id',
                DB::raw('MAX(created_at) as last_pay_date'),
                DB::raw('SUM(COALESCE(top_up,0)) as total_top_up')
            )
            ->whereIn('loan_id', $loanIds)
            ->groupBy('loan_id')
            ->get()
            ->keyBy('loan_id');

        return $loans->map(function ($loan) use ($lastPayments) {
            $extra = $lastPayments->get($loan->id);

            return [
                'system_code'      => $loan->loan_code,
                'customer_name'    => $loan->customer_name,
                'loan_code'        => $loan->loan_code,
                'user'             => $loan->created_by_name,
                'loan_date'        => $loan->year_month ? \Carbon\Carbon::parse($loan->year_month)->format('Y-m-d') : null,
                'next_due_date'    => $loan->next_due_date,
                'last_pay_date'    => $loan->updated_at,
                'total_to_collect' => (float) $loan->payment,
                'late_paid'        => (float) $loan->late_paid,
                'loan_amount'      => (float) $loan->loan_amount,
                'loan_term'        => (int) $loan->loan_term,          // NEW
                'monthly_inst'     => (float) $loan->installment, 
                'interest_collect' => (float) $loan->interest_paid,
                'top_up'           => (float) ($extra->total_top_up ?? 0),
                'processing_fee'   => (float) $loan->processing_fee,
                'capital'          => (float) $loan->capital,
                'discount'         => (float) $loan->discount,
                'loan_balance'     => (float) $loan->balance,
                'status'           => $loan->status,
                'interest_group'   => $loan->interest_group ?: 'Ungrouped',
            ];
        });
    }

    public function calculateTotals($rows)
    {
        return [
            'total_to_collect' => $rows->sum('total_to_collect'),
            'late_paid'        => $rows->sum('late_paid'),
            'loan_amount'      => $rows->sum('loan_amount'),
            'monthly_inst'     => $rows->sum('monthly_inst'),
            'interest_collect' => $rows->sum('interest_collect'),
            'top_up'           => $rows->sum('top_up'),
            'processing_fee'   => $rows->sum('processing_fee'),
            'capital'          => $rows->sum('capital'),
            'discount'         => $rows->sum('discount'),
            'loan_balance'     => $rows->sum('loan_balance'),
        ];
    }
}