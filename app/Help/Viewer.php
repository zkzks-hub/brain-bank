<?php

namespace App\Help;

use App\Models\Tenant;
use App\Models\User;

/**
 * Who is reading Help, and so which pages they see (docs/help/README.md,
 * "Who sees what"). A page is for a viewer when its audience has "everyone"
 * or the viewer's kind; the Super Admin sees every page. Guests see only the
 * account pages they need before signing in.
 */
final class Viewer
{
    public const GUEST = 'guest';

    public const MEMBER = 'member';

    public const CEO = 'ceo';

    public const SUPER_ADMIN = 'super-admin';

    /** Pages a guest can read: what they need before they can sign in. */
    public const GUEST_PAGES = ['signing-in', 'forgotten-password', 'two-step-verification', 'joining-by-invitation', 'privacy'];

    private function __construct(public readonly string $kind) {}

    /** The viewer for an account in the company it works in now; a CEO in one company is a member in another. */
    public static function for(?User $user, ?Tenant $tenant): self
    {
        return match (true) {
            $user === null => new self(self::GUEST),
            (bool) $user->is_super_admin => new self(self::SUPER_ADMIN),
            (bool) $user->membershipIn($tenant)?->isCeo() => new self(self::CEO),
            default => new self(self::MEMBER),
        };
    }

    public static function of(string $kind): self
    {
        if (! in_array($kind, [self::GUEST, self::MEMBER, self::CEO, self::SUPER_ADMIN], true)) {
            throw new \InvalidArgumentException("Unknown help viewer {$kind}.");
        }

        return new self($kind);
    }

    public function isGuest(): bool
    {
        return $this->kind === self::GUEST;
    }

    /** @param  array{name: string, audience: list<string>}  $page */
    public function sees(array $page): bool
    {
        return $this->kind === self::GUEST
            ? in_array($page['name'], self::GUEST_PAGES, true)
            : $this->seesAudience($page['audience']);
    }

    /** True when an audience list (of a page, or of a part of a page) includes this viewer. */
    public function seesAudience(array $audience): bool
    {
        return match ($this->kind) {
            self::SUPER_ADMIN => true,
            self::CEO => (bool) array_intersect($audience, ['everyone', self::MEMBER, self::CEO]),
            self::MEMBER => (bool) array_intersect($audience, ['everyone', self::MEMBER]),
            default => in_array('everyone', $audience, true),
        };
    }

    public function isSuperAdmin(): bool
    {
        return $this->kind === self::SUPER_ADMIN;
    }

    /** How Help names the viewer: "You are reading Help as a CEO". */
    public function label(): string
    {
        return match ($this->kind) {
            self::GUEST => 'Guest',
            self::SUPER_ADMIN => 'Super Admin',
            self::CEO => 'CEO',
            default => 'Member',
        };
    }
}
