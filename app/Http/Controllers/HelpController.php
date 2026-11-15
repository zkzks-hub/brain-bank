<?php

namespace App\Http\Controllers;

use App\Help\Manual;
use App\Help\Viewer;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Help: the user manual in docs/help/, for the pages the reader may see
 * (App\Help\Viewer). Signed in: every page for their role, in the app shell.
 * Guests: only the account pages they need before signing in; any other help
 * address sends them to sign in, as the rest of the app does.
 */
class HelpController extends Controller
{
    public function __construct(private readonly Manual $manual) {}

    public function index(Request $request): View
    {
        $viewer = $this->viewer($request);
        $query = $request->query('q');
        $query = is_string($query) ? mb_substr(trim($query), 0, Manual::MAX_QUERY) : '';

        return view('help.index', [
            'active' => 'help',
            'viewer' => $viewer,
            'guides' => $this->manual->guidesFor($viewer),
            'intro' => $this->manual->intro(Manual::HOME),
            'query' => $query,
            'results' => $query === '' ? null : $this->manual->search($query, $viewer),
        ]);
    }

    public function show(Request $request, string $page): View|RedirectResponse
    {
        $viewer = $this->viewer($request);

        if ($page === Manual::HOME) {
            return redirect()->route('help', status: 301);
        }

        $found = $this->manual->page($page);
        if ($found === null || ! $viewer->sees($found)) {
            return $viewer->isGuest() ? redirect()->guest(route('login')) : abort(404);
        }

        $rendered = $this->manual->render($page, $viewer);
        [$previous, $next] = $this->manual->neighbours($page, $viewer);

        return view('help.show', [
            'active' => 'help',
            'viewer' => $viewer,
            'page' => $found,
            'section' => Manual::SECTIONS[$found['section']],
            'guide' => $viewer->isSuperAdmin() ? Manual::GUIDES[Manual::guideOf($found)]['label'] : null,
            'html' => $rendered['html'],
            'contents' => array_values(array_filter($rendered['headings'], fn (array $heading) => $heading['level'] === 2)),
            'guides' => $this->manual->guidesFor($viewer),
            'previous' => $previous,
            'next' => $next,
        ]);
    }

    private function viewer(Request $request): Viewer
    {
        return Viewer::for($request->user(), Workspace::current()?->tenant);
    }
}
