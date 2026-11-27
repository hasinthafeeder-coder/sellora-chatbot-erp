<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * Empty System Admin Portal landing page.
 *
 * Intentionally loads no business, catalog, inventory, or billing records.
 */
class AdminLandingController extends Controller
{
    public function __invoke(): View
    {
        return view('admin.landing');
    }
}
