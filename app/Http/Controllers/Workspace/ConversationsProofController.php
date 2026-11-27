<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * Internal AI Sales Proof chat surface (staff session).
 * Operational inbox lives at /conversations.
 */
class ConversationsProofController extends Controller
{
    public function __invoke(): View
    {
        return view('conversations.proof');
    }
}
