<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Spatie\Browsershot\Browsershot;
use Illuminate\Http\Request;
use App\Models\HouseOwnership;
use Bouncer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Auth;

class HouseOwnerShipController extends Controller
{

    /**
     * Setup pages are only for Super Admin (1) and Branch Admin (2),
     * the same roles the sidebar shows them to.
     */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless(in_array(Auth::user()->role_id, [1, 2]), 403);
            return $next($request);
        });
    }
    public function index()
    {
        $house_ownership = HouseOwnership::all();
        return view('house_ownership.index')->with('house_ownership', $house_ownership);
    }

    public function create()
    {
        return view('house_ownership.create');
    }

    public function store(Request $request)
    {
        HouseOwnership::create($request->all());
        return redirect()->route('house_ownership.index')->withSuccess('House Ownership saved');
    }

    public function edit(HouseOwnership $house_ownership)
    {
        return view('house_ownership.create')->with('house_ownership', $house_ownership);
    }

    public function update(Request $request, HouseOwnership $house_ownership)
    {
        $house_ownership->update($request->all());
        return redirect()->route('house_ownership.index')->withSuccess('HouseOwnership updated');
    }

    public function destroy(HouseOwnership $house_ownership)
    {
        $house_ownership->delete();
        return redirect()->route('house_ownership.index')->withSuccess('HouseOwnership deleted');
    }
}
