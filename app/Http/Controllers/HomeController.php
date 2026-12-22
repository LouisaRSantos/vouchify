<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** GET /home: the staff Home, or the customer Home (slice 30a). A shell either way: 1 query (auth), no data in the page. */
class HomeController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view($request->user() instanceof Customer ? 'customer-home' : 'home');
    }
}
