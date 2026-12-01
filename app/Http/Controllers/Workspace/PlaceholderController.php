<?php

namespace App\Http\Controllers\Workspace;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlaceholderController extends Controller
{
    public function __invoke(Request $request): View
    {
        /** @var list<array{label: string, href?: string}> $breadcrumbs */
        $breadcrumbs = $request->route('breadcrumbs') ?? [];

        return view('pages.placeholder', [
            'title' => (string) ($request->route('title') ?? 'Coming soon'),
            'description' => (string) ($request->route('description') ?? 'This workspace page is not available yet.'),
            'phaseNote' => $request->route('phaseNote'),
            'breadcrumbs' => $breadcrumbs,
            'actionLabel' => $request->route('actionLabel'),
            'actionHref' => $request->route('actionHref'),
        ]);
    }
}
