<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Customer;
use App\Models\VisitationSchedule;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
     public function index(Request $request)
    {

         $customers = Customer::query()
        ->withCount([
            'visitationSchedules',
            'visitationSchedules as published_visitation_schedules_count' => function ($query) {
                $query->published();
            },
        ])
        ->selectSub(
            VisitationSchedule::query()
                ->selectRaw('COUNT(DISTINCT visitDate)')
                ->whereColumn('customer_id', 'customers.id')
                ,
            'active_days_count'
        )
        ->when($request->filled('zalo_id'), function ($query) use ($request) {
            $zaloId = trim($request->zalo_id);
            $query->where('customers.zalo_id', 'like', "%{$zaloId}%");
        })
        ->when($request->filled('search'), function ($query) use ($request) {
            $search = $request->search;

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%")
                  ->orWhere('id', $search);
            });
        })
        ->latest()
        ->paginate(20)
        ->withQueryString();

    return view(
        'admin.customers.index',
        compact('customers')
    );
    }

    public function show(Customer $customer)
    {
        return view(
            'admin.customers.show',
            compact('customer')
        );
    }

    public function toggle(Customer $customer)
    {
        $customer->update([
            'is_active' => !$customer->is_active
        ]);

        return back();
    }

    public function changeRole(Request $request, Customer $customer)
    {
        $request->validate([
            'role' => ['required', Rule::in(array_keys(Customer::ROLES))],
        ]);

        $customer->update([
            'role' => $request->role
        ]);

        return back();
    }

    public function updatePhone(Request $request, Customer $customer)
    {
        $request->validate([
            'phone' => [
                'required',
                'regex:/^(0|\+84)[0-9]{9}$/',
                'unique:customers,phone,' . $customer->id,
            ],
        ]);

        $customer->update([
            'phone' => $request->phone,
        ]);

        return back()->with('success', 'Cập nhật số điện thoại thành công.');
    }
}
