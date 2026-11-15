<?php

namespace App\Http\Controllers;

use App\Support\Theme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The theme switch (App\Support\Theme): from the account menu, My profile, and
 * the signed-out screens. Goes back to the page it was pressed on.
 */
class ThemeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $theme = $request->validate(['theme' => ['required', 'string', Rule::in(array_keys(Theme::CHOICES))]])['theme'];

        if ($user = $request->user()) {
            $user->theme = $theme;
            $user->save();
        }
        Theme::remember($theme);

        return redirect()->to($this->back($request))
            ->with('status', 'Theme: '.Theme::CHOICES[$theme].'.');
    }

    /** The page the switch was on; only an address of this site. */
    private function back(Request $request): string
    {
        $previous = url()->previous('/');
        $root = rtrim(url('/'), '/');

        return $previous === $root || str_starts_with($previous, $root.'/') ? $previous : url('/');
    }
}
