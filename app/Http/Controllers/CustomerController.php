<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\EmployerType;
use App\Models\Race;
use App\Models\MaritalStatuses;
use App\Models\State;
use App\Models\ReferenceType;
use App\Models\Reference;
use App\Models\Customer;
use App\Models\HouseOwnership;
use App\Models\Asset;
use App\Models\Loan;
use Exception;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;


class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = Company::query();

        switch (Auth::user()->role_id) {
            case 1:
                break;
            case 2:
                $query->where('branch_id', Auth::user()->branch_id);
                break;
            case 3:
            case 4:
                $query->where('id', Auth::user()->company_id);
                break;
            default:
                abort(403, 'Invalid role id.');
        }

        $companies = $query->orderBy('company_name')->get();

        return view('customer.index')->with('companies', $companies);
    }

    public function fetch(Request $request)
    {
        try {
            $draw   = $request->input('draw');
            $search = $request->input('search.value');
            $start  = $request->input('start', 0);
            $length = $request->input('length', 10);

            $orderIdx         = $request->input('order.0.column');
            $orderByColumn    = $orderIdx !== null
                ? ($request->input('columns')[$orderIdx]['data'] ?? null)
                : null;
            $orderByDirection = strtolower($request->input('order.0.dir', 'desc'));
            if (!in_array($orderByDirection, ['asc', 'desc'])) {
                $orderByDirection = 'desc';
            }

            $statsCase = "
                CASE 
                    WHEN NOT EXISTS (SELECT 1 FROM loans WHERE loans.customer_id = customers.id) 
                        THEN 'New'
                    WHEN EXISTS (SELECT 1 FROM loans WHERE loans.customer_id = customers.id AND loans.closed = 0 AND loans.next_due_date < CURDATE()) 
                        THEN 'Delay'
                    WHEN NOT EXISTS (SELECT 1 FROM loans WHERE loans.customer_id = customers.id AND loans.closed = 0) 
                        THEN 'Settled'
                    WHEN EXISTS (SELECT 1 FROM loans WHERE loans.customer_id = customers.id AND loans.closed = 0 AND loans.next_due_date >= CURDATE()) 
                        THEN 'Active'
                    ELSE 'Unknown'
                END
            ";

            $query = Customer::query()
                ->select([
                    'customers.*',
                    'customers.company_name as customer_company',
                    'companies.company_name as company_name',
                    'companies.company_code as company_code',
                    'branches.branch_name as branch_name',
                    'branches.branch_code as branch_code',
                    DB::raw("({$statsCase}) as stats"),
                ])
                ->join('companies', 'customers.company_id', '=', 'companies.id')
                ->join('branches', 'companies.branch_id', '=', 'branches.id');

            // Role-based scope
            switch (Auth::user()->role_id) {
                case 1:
                    break;
                case 2:
                    $query->where('branches.id', Auth::user()->branch_id);
                    break;
                case 3:
                case 4:
                    $query->where('companies.id', Auth::user()->company_id);
                    break;
                default:
                    throw new Exception('Invalid role id.');
            }

            // Company filter (combined with the role scope using AND)
            if ($request->filled('company_id')) {
                $query->where('customers.company_id', $request->company_id);
            }

            // Hide fully paid
            if ($request->hide_fully_paid == 1) {
                $query->where('customers.status', '!=', 'fully_paid');
            }

            // Total = scoped + filtered, before search
            $recordsTotal = (clone $query)->count();

            if (!empty($search)) {
                $query->where(function ($q) use ($search, $statsCase) {
                    $q->where('customers.customer_code', 'like', "%{$search}%")
                    ->orWhere('customers.customer_name', 'like', "%{$search}%")
                    ->orWhere('customers.nric_number', 'like', "%{$search}%")
                    ->orWhereRaw("REPLACE(REPLACE(customers.nric_number, '-', ''), ' ', '') LIKE ?", ['%' . preg_replace('/[\s-]/', '', $search) . '%'])
                    ->orWhere('customers.email', 'like', "%{$search}%")
                    ->orWhere('customers.mobile', 'like', "%{$search}%")
                    ->orWhere('customers.address1', 'like', "%{$search}%")
                    ->orWhere('customers.created_at', 'like', "%{$search}%")
                    ->orWhere('customers.company_name', 'like', "%{$search}%")
                    ->orWhere('branches.branch_name', 'like', "%{$search}%")
                    ->orWhere('companies.company_code', 'like', "%{$search}%")
                    ->orWhere('branches.branch_code', 'like', "%{$search}%")
                    ->orWhere('customers.status', 'like', "%{$search}%")
                    ->orWhereRaw("({$statsCase}) LIKE ?", ["%{$search}%"]);
                });
            }

            $recordsFiltered = $query->count();

            $columnMap = [
                'customer_code'    => 'customers.customer_code',
                'nric_number'      => 'customers.nric_number',
                'mobile'           => 'customers.mobile',
                'customer_company' => 'customers.company_name',
                'address1'         => 'customers.address1',
                'email'            => 'customers.email',
                'branch_name'      => 'branches.branch_name',
                'company_name'     => 'companies.company_name',
                'status'           => 'customers.status',
                'created_at'       => 'customers.created_at',
            ];
            $orderCol = $columnMap[$orderByColumn] ?? 'customers.created_at';

            $data = $query->orderBy($orderCol, $orderByDirection)
                ->skip($start)
                ->take($length)
                ->get();

            return response()->json([
                "draw"            => intval($draw),
                "recordsTotal"    => $recordsTotal,
                "recordsFiltered" => $recordsFiltered,
                "data"            => $data,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function create()
    {
        $company = $this->scopedCompaniesTable()->get();
        $races = Race::all();
        $marital_statuses = MaritalStatuses::all();
        $states = State::all();
        $employer_types = EmployerType::all();
        $reference_types = ReferenceType::all();
        $house_ownership = HouseOwnership::all();

        return view('customer.create')
            ->with('company', $company)
            ->with('races', $races)
            ->with('marital_statues', $marital_statuses)
            ->with('states', $states)
            ->with('employer_types', $employer_types)
            ->with('house_ownership', $house_ownership)
            ->with('reference_types', $reference_types);
    }

    public function store(Request $request) 
    { 
        try {
            // Validate only required fields
            $validator = Validator::make($request->all(), [
                'customer_name' => 'required|string|max:255',
                'nric_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
                'profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
            ]);

            if ($validator->fails()) {
                $message = $validator->errors()->first();
                throw new Exception($message);
            }

            // Get company_id and company_code if company is selected
            $company = null;
            if ($request->company_code) {
                $company = Company::where('company_code', $request->company_code)->first();
                if (!$company) {
                    throw new Exception('Selected company not found.');
                }
            }

            if ($company && $this->nricTakenInCompany($request->nric_number, $company->id)) {
                throw new Exception('This NRIC already exists in company ' . $company->company_code . '.');
            }

            // Prepare data for creation
            $customerData = $request->all();
            
            // Store both company_id and company_code if company is selected
            if ($company) {
                $customerData['company_id'] = $company->id;
                $customerData['company_code'] = $company->company_code;
            }
            
            // Convert fields to lowercase if they exist
            if ($request->city) {
                $customerData['city'] = strtolower($request->city);
            }
            if ($request->warganegara) {
                $customerData['warganegara'] = strtolower($request->warganegara);
            }
            
            $customer_code = $this->getSystemCode();
            
            $customerData = array_merge($customerData, [
                'customer_code' => $customer_code,
            ]);
            
            $customer = Customer::create($customerData);
            
            // Handle NRIC image upload (OPTIONAL)
            if ($request->hasFile('nric_image')) { 
                $nric_path = $this->storeCustomerImage($request->file('nric_image'), $customer_code);
                $customer->update(['nric_path' => $nric_path]);
            }
            
            // Handle PROFILE image upload (OPTIONAL)
            if ($request->hasFile('profile_image')) { 
                $profile_path = $this->storeCustomerImage($request->file('profile_image'), $customer_code, true);
                $customer->update(['profile_image' => $profile_path]);
            }
            
            return redirect()->route('customer.edit', $customer->id)->withSuccess('Customer personal information saved successfully. Please add work and reference information.'); 
        }
        catch(Exception $e){
            return redirect()->back()->withError($e->getMessage())->withInput();
        }
    }

    public function updateLoanRemark(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);
        abort_unless($this->accessToCustomer($customer), 403);

        $customer->update(['loan_remark' => $request->loan_remark]);

        return redirect()->to(url()->previous() . '#loan')->withSuccess('Remark saved successfully');
    }

    public function updateWork(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);
        abort_unless($this->accessToCustomer($customer), 403);
        
        $workData = $request->all();
        $workData['company_city'] = strtolower($request->company_city);
        $workData['company_state'] = strtolower($request->company_state);
        
        $customer->update($workData);
        
        return redirect()->to(url()->previous() . '#work')->withSuccess('Work information saved successfully');
    }

    public function storeReference(Request $request)
    {
        $customer = Customer::find($request->customer_id);
        abort_unless($customer && $this->accessToCustomer($customer), 403);

        Reference::create($this->referenceDataFromRequest($request));
        
        return redirect()->to(url()->previous() . '#reference')->withSuccess('Reference information saved successfully');
    }

    public function editReference($id)
    {
        $reference = Reference::findOrFail($id);
        $customer = Customer::findOrFail($reference->customer_id);
        abort_unless($this->accessToCustomer($customer), 403);
        $races = Race::all();
        $states = State::all();
        $reference_types = ReferenceType::all();
        $house_ownership = HouseOwnership::all();
        
        return response()->json([
            'reference' => $reference,
            'races' => $races,
            'states' => $states,
            'reference_types' => $reference_types,
            'house_ownership' => $house_ownership
        ]);
    }

    public function updateReference(Request $request, $id)
    {
        $reference = Reference::findOrFail($id);
        $this->authorizeCustomerRecord($reference->customer_id);
        
        $reference->update($this->referenceDataFromRequest($request));

        return redirect()->to(url()->previous() . '#reference')->withSuccess('Reference information updated successfully');
    }

    public function edit($customer)
    {
        $company = $this->scopedCompaniesTable()->get();
        $customer = Customer::findOrFail($customer);
        abort_unless($this->accessToCustomer($customer), 403);

        // Put back a company code that was lost on an earlier save
        if (!$customer->company_code && $customer->company_id) {
            $code = Company::where('id', $customer->company_id)->value('company_code');
            if ($code) {
                $customer->update(['company_code' => $code]);
            }
        }

        $races = Race::all();
        $states = State::all();
        $employer_types = EmployerType::all();
        $marital_statues = MaritalStatuses::all();
        $reference_types = ReferenceType::all();
        $house_ownership = HouseOwnership::all();

        $references = Reference::where('customer_id', $customer->id)->get();
        $assets = Asset::where('customer_id', $customer->id)->get();
        $loans = Loan::where('customer_id', $customer->id)->get();
        
        // Calculate loan statistics
        $total_loan_count = $loans->count();
        $total_loan_amount = $loans->sum('loan_amount');
        $total_outstanding = $loans->sum('outstanding');
        
        return view('customer.edit', compact(
            'customer', 
            'company', 
            'races', 
            'employer_types',
            'states', 
            'marital_statues', 
            'reference_types', 
            'references', 
            'house_ownership', 
            'assets', 
            'loans',
            'total_loan_count',
            'total_loan_amount',
            'total_outstanding'
        ));
    }

    public function update(Request $request, $id)
    {
        try{
            DB::beginTransaction();
            $rules = [
                'customer_name' => auth()->user()->role_id == 4 ? 'nullable' : 'required|string|max:255',
                'nric_number' => auth()->user()->role_id == 4 ? 'nullable' : 'required|string|min:10',
                'gender' => auth()->user()->role_id == 4 ? 'nullable' : 'required|string',
                'race' => auth()->user()->role_id == 4 ? 'nullable' : 'required|string',

                'address1' => 'required|string',
                'address2' => 'nullable|string',
                'postcode' => 'required|string',
                'city' => 'required|string',
                'mobile' => 'required|string',
                'status' => 'required|string',

                'marital_status' => 'required',
                'house_ownership' => 'required',
                'warganegara' => 'required',
                'state' => 'required',

                'new_nric_image' => 'nullable|mimes:jpg,jpeg,png,webp,pdf|max:2048',
                'new_profile_image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048'
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($request->remove_existing_image == '1' && !$request->hasFile('new_nric_image')) {
                $validator->errors()->add('new_nric_image', 'NRIC image is required');
            }
            if ($validator->fails()) {
                $message = $validator->errors()->first();
                throw new Exception($message);
            }

            $customer = Customer::findOrFail($id);
            abort_unless($this->accessToCustomer($customer), 403);

            if (auth()->user()->role_id == 4) {
                $request->merge([
                    'customer_name' => $customer->customer_name,
                    'nric_number' => $customer->nric_number,
                    'gender' => $customer->gender,
                    'race' => $customer->race,
                    'company_code' => $customer->company_code,
                ]);
            }

            $company = null;
            if ($request->company_code) {
                $company = Company::where('company_code', $request->company_code)->first();
                if (!$company) {
                    return redirect()->back()->withErrors(['company_code' => 'Selected company not found.']);
                }
                switch(Auth::user()->role_id){
                    case 1:
                        break;

                    case 2:
                        if($company->branch_id != Auth::user()->branch_id){
                            throw new Exception('Company code does not found.');
                        }
                        break;

                    default:
                        if(Auth::user()->company_id != $company->id){
                            throw new Exception('Company code does not found.');
                        }
                        break;
                }
            }

            $old_nric_path = $customer->nric_path;
            $old_profile_path = $customer->profile_image;
            
            if ($request->remove_existing_image == '1' && !$request->hasFile('new_nric_image')) {
                throw new Exception('NRIC image is required.');
            }

            if ($this->nricTakenInCompany($request->nric_number, $customer->company_id, $customer->id)) {
                throw new Exception('This NRIC already exists in company ' . $customer->company_code . '.');
            }
            
            $customer->update([
                'company_code' => $request->company_code ?: $customer->company_code,
                'customer_name' => $request->customer_name,
                'nric_number' => $request->nric_number,
                'gender' => $request->gender,
                'race' => $request->race,
                'address1' => $request->address1,
                'address2' => $request->address2,
                'postcode' => $request->postcode,
                'city' => $request->city,
                'mobile' => $request->mobile,
                'email' => $request->email,
                'marital_status' => $request->marital_status,
                'warganegara' => $request->warganegara,
                'house_ownership' => $request->house_ownership,
                'state' => $request->state,
                'status' => $request->status,
                'remark' => $request->remark
            ]);

            // Handle NRIC image update
            if ($request->hasFile('new_nric_image')) { 
                $path = $this->storeCustomerImage($request->file('new_nric_image'), $customer->customer_code);
                $customer->update(['nric_path'=>$path]);
                
                // Only delete if old path exists and is not null
                if ($old_nric_path) {
                    Storage::disk('public')->delete($old_nric_path);
                }
            }
            
            // Handle PROFILE image update
            if ($request->hasFile('new_profile_image')) { 
                $profile_path = $this->storeCustomerImage($request->file('new_profile_image'), $customer->customer_code, true);
                $customer->update(['profile_image' => $profile_path]);
                
                // Only delete if old profile path exists and is not null
                if ($old_profile_path) {
                    Storage::disk('public')->delete($old_profile_path);
                }
            }
            
            // Handle remove profile image
            if ($request->remove_profile_image == '1') {
                if ($old_profile_path) {
                    Storage::disk('public')->delete($old_profile_path);
                }
                $customer->update(['profile_image' => null]);
            }
            
            DB::commit();
            return redirect()->back()->withSuccess('Personal information saved successfully');
        }
        catch(Exception $e){
            DB::rollBack();
            return redirect()->back()->withError($e->getMessage());
        }
    }

    public function delete(Request $request)
    {
        try {
            DB::beginTransaction();

            if(Auth::user()->role_id != 1){
                throw new Exception('Access denied.');
            }
            
            $customer = Customer::join('companies', 'customers.company_id', '=', 'companies.id')
                ->join('branches', 'companies.branch_id', '=', 'branches.id')
                ->where('customers.id', $request->customer_id)->first();

            if(!$customer){
                throw new Exception('Unable to find selected customers.');
            }
            
            $loan = Loan::where('customer_id',$customer->id)->where('closed',0)->first();
            if($loan){
                throw new Exception('The customer still have unresolved loan.');
            }
            $customer->delete();
            DB::commit();
            return response()->json(['success' => true, 'message' => 'Customer deleted successfully.']);

        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    public function destroyReference($id)
    {
        try {
            $reference = Reference::findOrFail($id);
            $this->authorizeCustomerRecord($reference->customer_id);
            $reference->delete();
            
            return redirect()->to(url()->previous() . '#reference')->withSuccess('Reference deleted successfully');
        } catch (\Exception $e) {
            return redirect()->back()->withError('Failed to delete reference');
        }
    }

    public function storeAsset(Request $request)
    {
        $this->authorizeCustomerRecord($request->customer_id);

        $assetData = $request->all();
        
        Asset::create($assetData);
        
        return redirect()->to(url()->previous() . '#asset')->withSuccess('Asset added successfully');
    }

    public function editAsset($id)
    {
        $asset = Asset::findOrFail($id);
        $this->authorizeCustomerRecord($asset->customer_id);
        
        return response()->json([
            'asset' => $asset
        ]);
    }

    public function updateAsset(Request $request, $id)
    {
        $asset = Asset::findOrFail($id);
        $this->authorizeCustomerRecord($asset->customer_id);
        
        $asset->update($request->all());
        
        return redirect()->to(url()->previous() . '#asset')->withSuccess('Asset updated successfully');
    }

    public function destroyAsset($id)
    {
        try {
            $asset = Asset::findOrFail($id);
            $this->authorizeCustomerRecord($asset->customer_id);
            $asset->delete();
            
            return redirect()->to(url()->previous() . '#asset')->withSuccess('Asset deleted successfully');
        } catch (\Exception $e) {
            return redirect()->back()->withError('Failed to delete asset');
        }
    }

    /**
     * Stop users opening or changing a reference / asset that belongs to a
     * customer outside their branch or company.
     */
    private function authorizeCustomerRecord($customerId)
    {
        $customer = Customer::find($customerId);
        abort_unless($customer && $this->accessToCustomer($customer), 403);
    }

    /**
     * Store an uploaded NRIC / profile image under customers/{code}[/profile]
     * with a random file name. Returns the stored path on the public disk.
     */
    private function storeCustomerImage($file, $customerCode, bool $isProfile = false)
    {
        $folder     = 'customers/'.$customerCode.($isProfile ? '/profile' : '');
        $randomCode = ($isProfile ? 'profile_' : '').$customerCode.Str::upper(Str::random(12));
        $filename   = $randomCode . '.' . $file->extension();
        return $file->storeAs($folder, $filename, 'public');
    }

    /**
     * Reference form data: lower-case cities and put the phone number
     * into mobile or telephone depending on phone_type.
     */
    private function referenceDataFromRequest(Request $request)
    {
        $referenceData = $request->all();
        $referenceData['city'] = strtolower($request->city);
        $referenceData['company_city'] = strtolower($request->company_city);

        if ($request->phone_type == 'mobile') {
            $referenceData['mobile'] = $request->phone_number;
            $referenceData['telephone'] = null;
        } else {
            $referenceData['telephone'] = $request->phone_number;
            $referenceData['mobile'] = null;
        }

        return $referenceData;
    }

    public function single_customer(Request $request)
    {
        $keyword = trim((string) $request->nric_number);

        if ($keyword === '') {
            return back()->with('error', 'Please enter a NRIC number.');
        }

        // Partial match on NRIC (with or without dashes) or name
        $digits = '%' . preg_replace('/[\s-]/', '', $keyword) . '%';
        $like   = '%' . $keyword . '%';

        // 1. Customers the user is allowed to see
        $customers = Customer::where(function ($q) use ($like, $digits) {
                $q->where('nric_number', 'like', $like)
                  ->orWhereRaw("REPLACE(REPLACE(nric_number, '-', ''), ' ', '') LIKE ?", [$digits])
                  ->orWhere('customer_name', 'like', $like);
            })
            ->limit(200)->get()
            ->filter(fn ($c) => $this->accessToCustomer($c));

        if ($customers->count() == 1) {
            return redirect()->route('customer.edit', $customers->first()->id);
        }
        if ($customers->count() > 1) {
            return redirect()->route('customer.index', ['search' => $keyword]);
        }

        // 2. References the user is allowed to see
        $references = \App\Models\Reference::where(function ($q) use ($like, $digits) {
                $q->where('new_ic', 'like', $like)
                  ->orWhereRaw("REPLACE(REPLACE(new_ic, '-', ''), ' ', '') LIKE ?", [$digits])
                  ->orWhere('name', 'like', $like);
            })
            ->limit(200)->get()
            ->filter(function ($r) {
                $customer = Customer::find($r->customer_id);
                return $customer && $this->accessToCustomer($customer);
            });

        if ($references->count() == 1) {
            return redirect()->to(route('customer.edit', $references->first()->customer_id) . '#reference');
        }
        if ($references->count() > 1) {
            return redirect()->route('reference.index', ['search' => $keyword]);
        }

        // 3. Not found
        return back()->with('error', 'No record found with this NRIC.');
    }

    /**
     * True when another customer in the same company already has this NRIC
     * (dashes and spaces ignored).
     */
    private function nricTakenInCompany($nric, $companyId, $exceptId = null)
    {
        $clean = preg_replace('/[\s-]/', '', (string) $nric);
        if ($clean === '' || !$companyId) {
            return false;
        }

        return Customer::where('company_id', $companyId)
            ->whereRaw("REPLACE(REPLACE(nric_number, '-', ''), ' ', '') = ?", [$clean])
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }
}