<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/customers: find or create a customer by email, so a request can be filed for them.
 * Queries: new customer 3 (auth, insert, log). Existing 3 (auth, failed insert, select). No check before the
 * insert: the unique email index decides (docs/optimization.md).
 * A customer made here has no Shopify ID yet; the Shopify customer sync matches it by email later (slice 11).
 */
class CustomerController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|max:190',
        ], ['name.required' => "Enter the customer's name.", 'email.required' => "Enter the customer's email.", 'email.email' => 'Enter a valid email.']);

        $email = mb_strtolower(trim($data['email']));

        try {
            $customer = Customer::create(['email' => $email, 'name' => trim($data['name'])]);
        } catch (UniqueConstraintViolationException) {
            // already on the list: keep their name as it is
            return response()->json(['customer' => Customer::where('email', $email)->first(['id', 'name', 'email'])]);
        }

        ActivityLog::record('customer.created', 'user', $request->user()->id, $customer, ['after' => ['name' => $customer->name, 'email' => $email]], $request->ip());

        return response()->json(['customer' => $customer->only(['id', 'name', 'email'])], 201);
    }
}
