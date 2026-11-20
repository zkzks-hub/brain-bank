<?php

/*
| A small company for the browser check of Messages (tests/browser/messages.js,
| docs/MESSAGES.md "Browser check"). Local databases only: it writes accounts
| with a known password, so it refuses to run anywhere but APP_ENV=local,
| and in databases that already hold a company or an account.
|
|   BRAIN_BANK_PRIVATE=/path/to/private php artisan migrate:fresh --force
|   BRAIN_BANK_PRIVATE=/path/to/private php tests/browser/seed.php
*/

use App\Chat\Messages;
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
    fwrite(STDERR, "Refused: these databases already hold companies or accounts. Run migrate:fresh on the local databases first.\n");
    exit(1);
}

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

Messages::switch($ceo, $company, true);
$room = Messages::room($company);
Messages::send($company, $ena, $room, 'Morning all. Does anyone have the read range of the MT-100 on steel?');
Messages::send($company, $tess, $room, '8 m in the datasheet, 6 m on the product page. The fact is here: '.rtrim(config('app.url'), '/').'/knowledge/facts/12');
Messages::send($company, $ceo, $room, '@Sam Lee can you check with the customer in Sudbury?');
Messages::send($company, $ena, Messages::direct($company, $ena, $sam->id), 'Are you at the Sudbury site on Thursday?');

echo "Seeded Acme Sensors: sam@, ena@, tess@ and cleo@example.test.\n";
