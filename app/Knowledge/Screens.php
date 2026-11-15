<?php

namespace App\Knowledge;

use App\Models\Tenant;
use App\Tenancy\Workspace;

/**
 * The family and source screens (system plan A5, A6, A9) have two addresses:
 *
 * - on the knowledge desk, inside the current company (/knowledge/families,
 *   /knowledge/sources): the Super Admin with the company open, the CEOs and
 *   anyone with a knowledge switch (S6 part 2, docs/KNOWLEDGE.md);
 * - on the platform (/platform/companies/{id}/families ...): the Super Admin,
 *   for any company, without opening it.
 *
 * One controller and one set of views serve both. Each link and redirect goes
 * through route() here, so a page opened on the desk keeps the person on the
 * desk, and a platform page keeps the Super Admin on the platform.
 */
final class Screens
{
    /** Is this request on the knowledge desk (rather than on the platform)? */
    public static function onDesk(): bool
    {
        return str_starts_with((string) request()->route()?->getName(), 'knowledge.');
    }

    /**
     * The address of a family or source screen where this request is.
     * $name is the part after "knowledge." and "platform.companies.", such as
     * "families.show"; $params are the route's parameters after the company,
     * then the query.
     */
    public static function route(string $name, Tenant $company, mixed $params = []): string
    {
        $params = is_array($params) ? $params : [$params];

        return self::onDesk()
            ? route('knowledge.'.$name, $params)
            : route('platform.companies.'.$name, [$company, ...$params]);
    }

    /** The side rail item lit: Families inside the company, Companies from the platform. */
    public static function nav(Tenant $company): string
    {
        return self::onDesk() || Workspace::current()?->tenant?->id === $company->id ? 'families' : 'companies';
    }
}
