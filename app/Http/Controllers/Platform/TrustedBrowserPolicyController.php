<?php

namespace App\Http\Controllers\Platform;

use App\Auth\TrustedBrowsers;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Setting;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who may trust a browser (App\Auth\TrustedBrowsers): the platform's number of
 * days (0 = nobody), and each company's own switch, recorded by the Super
 * Admin for the company. Tightening either applies at once to browsers
 * already trusted. Super Admin only (route).
 */
class TrustedBrowserPolicyController extends Controller
{
    public function forPlatform(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('trust', ['days' => ['required', 'integer', 'min:0', 'max:'.TrustedBrowsers::MAX_DAYS]],
            ['days.*' => 'Enter a number of days from 0 to '.TrustedBrowsers::MAX_DAYS.'.']);
        $days = (int) $data['days'];
        $before = TrustedBrowsers::platformDays();
        if ($days === $before) {
            return redirect()->route('platform.accounts')->with('status', 'Nothing changed.');
        }

        Setting::put(TrustedBrowsers::SETTING, $days);
        $changed = $days < $before ? TrustedBrowsers::applyPlatformDays($days) : 0;
        ActivityEntry::record('access.trusted_days_updated', before: ['days' => $before], after: ['days' => $days] + array_filter(['browsers' => $changed]));

        $browsers = $changed.' trusted '.Str::plural('browser', $changed);

        return redirect()->route('platform.accounts')->with('status', match (true) {
            $days === 0 => 'Nobody can trust a browser now.'.($changed ? " {$browsers} forgotten." : ''),
            default => 'Browsers can be trusted for '.$days.' '.Str::plural('day', $days).'.'.($changed ? " {$browsers} changed to the new limit." : ''),
        });
    }

    public function forCompany(Request $request, Tenant $company): RedirectResponse
    {
        $allowed = $request->boolean('allowed');
        if ($allowed === $company->trusted_browsers) {
            return redirect()->route('platform.companies.show', $company)->with('status', 'Nothing changed.');
        }

        $company->forceFill(['trusted_browsers' => $allowed])->save();
        $forgotten = $allowed ? 0 : TrustedBrowsers::forgetForCompany($company->id);
        ActivityEntry::record('company.trusted_browsers_updated', $company, $company,
            before: ['trusted_browsers' => ! $allowed], after: ['trusted_browsers' => $allowed] + array_filter(['browsers' => $forgotten]));

        return redirect()->route('platform.companies.show', $company)->with('status', $allowed
            ? 'People in this company can trust their browsers.'
            : 'People in this company cannot trust browsers now.'.($forgotten ? " {$forgotten} trusted ".Str::plural('browser', $forgotten).' forgotten.' : ''));
    }
}
