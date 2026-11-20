<?php

/*
| A small company for the browser check of Messages (tests/browser/messages.js,
| docs/MESSAGES.md "Browser check"). Local databases only: it writes accounts
| with a known password (and, for the CEO, a known two-step key), so it
| refuses to run anywhere but APP_ENV=local, and in databases that already
| hold a company or an account.
|
|   BRAIN_BANK_PRIVATE=/path/to/private php artisan db:wipe --database=public --force
|   BRAIN_BANK_PRIVATE=/path/to/private php artisan migrate:fresh --force
|   BRAIN_BANK_PRIVATE=/path/to/private php tests/browser/seed.php
|
| (migrate:fresh empties the core database only, so the public one is emptied
| first.)
*/

use App\Chat\Messages;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Department;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment('local')) {
    fwrite(STDERR, "Refused: this writes test accounts and only runs with APP_ENV=local.\n");
    exit(1);
}
if (Tenant::query()->exists() || User::query()->exists()) {
    fwrite(STDERR, "Refused: these databases already hold companies or accounts. Empty the local databases first (the two commands above).\n");
    exit(1);
}
// A failure on the way (a database that was not emptied, a missing table) ends as an error, never as "seeded".
set_exception_handler(function (Throwable $e) {
    fwrite(STDERR, "The seed failed and may have written a part of it. Empty the local databases and run it again.\n".$e->getMessage()."\n");
    exit(1);
});

$company = Tenant::create(['name' => 'Acme Sensors', 'slug' => 'acme-sensors']);
Department::createDefaults($company);
$company->subscriptions()->create(['plan' => 'Standard', 'starts_on' => today()->subMonth(), 'ends_on' => today()->addYear()]);

$person = function (string $name, string $email, string $level, ?string $department, array $switches) use ($company): User {
    $user = User::forceCreate(['name' => $name, 'email' => $email, 'password' => bcrypt('correct horse battery 1'), 'status' => 'active']);
    $department = $department ? $company->departments()->where('name', $department)->firstOrFail() : null;
    Membership::create(['tenant_id' => $company->id, 'user_id' => $user->id, 'level' => $level, 'department_id' => $department?->id,
        'permissions' => array_merge(Membership::startingPermissions($level, $department), $switches)]);

    return $user;
};
$sam = $person('Sam Lee', 'sam@example.test', 'member', 'Sales', ['C2', 'C3']);
$ena = $person('Ena Engineer', 'ena@example.test', 'member', 'Site Engineer', ['C2', 'C3']);
$tess = $person('Tess Support', 'tess@example.test', 'member', 'Tech Support', ['C2', 'C3']);
$ceo = $person('Cleo Ceo', 'cleo@example.test', 'ceo', null, []);
// CEOs sign in with two-step verification: the check computes the code from this key.
$ceo->forceFill(['two_factor_secret' => 'BRAINBANKBROWSERCHECKSECRETAAAAA', 'two_factor_confirmed_at' => now()])->save();

// Two families with a product each: a message is added to the knowledge of one of them.
foreach (['uhf-tags' => ['UHF tags', 10, 'MT-100 tag', 'MT-100'], 'fixed-readers' => ['Fixed readers', 20, 'R-420 reader', 'R-420']] as $slug => [$name, $siteId, $title, $sku]) {
    $export = CatalogExport::query()->create(['tenant_id' => $company->id, 'export_key' => 'key-'.$slug, 'family_slug' => $slug, 'family_name' => $name,
        'status' => 'complete', 'chunks_expected' => 1, 'chunks_received' => 1, 'items_expected' => 1, 'items_received' => 1, 'completed_at' => now()]);
    CatalogItem::query()->create(['tenant_id' => $company->id, 'catalog_export_id' => $export->id, 'chunk' => 1, 'site_id' => $siteId, 'kind' => 'product',
        'sku' => $sku, 'title' => $title, 'status' => 'publish', 'url' => 'https://shop.example.test/p/'.$siteId.'/', 'fields_sha256' => str_repeat('a', 64)]);
    CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => $slug, 'name' => $name, 'current_export_id' => $export->id, 'latest_export_id' => $export->id]);
}

Messages::switch($ceo, $company, true);
$room = Messages::room($company);
// One line from 40 days ago: a period of 30 days would delete it, so the settings ask first.
Illuminate\Support\Carbon::setTestNow(now()->subDays(40));
Messages::send($company, $tess, $room, 'The demo kit went back to the supplier last week.');
Illuminate\Support\Carbon::setTestNow();
Messages::send($company, $ena, $room, 'Morning all. Does anyone have the read range of the MT-100 on steel?');
Messages::send($company, $tess, $room, '8 m in the datasheet, 6 m on the product page. The fact is here: '.rtrim(config('app.url'), '/').'/knowledge/facts/12');
Messages::send($company, $ceo, $room, '@Sam Lee can you check with the customer in Sudbury?');
Messages::send($company, $ena, Messages::direct($company, $ena, $sam->id), 'Are you at the Sudbury site on Thursday?');

echo "Seeded Acme Sensors: sam@, ena@, tess@ and cleo@example.test.\n";
