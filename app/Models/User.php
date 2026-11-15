<?php

namespace App\Models;

use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use App\Knowledge\WeeklyEmails;
use App\Mail\PasswordResetLink;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** A platform-wide account. Permissions come from memberships, per tenant. */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_last_step'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    /** Column defaults, so a new instance reads the same before and after it is saved. */
    protected $attributes = ['status' => 'active', 'is_super_admin' => false, 'weekly_email' => true, 'weekly_day' => 1, 'weekly_hour' => 8];

    private ?bool $needsTwoStep = null;

    /** @var array<int, ?Membership> active memberships already looked up, by tenant id */
    private array $activeMemberships = [];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_super_admin' => 'boolean',
            'last_sign_in_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
            'weekly_email' => 'boolean',
            'weekly_day' => 'integer',
            'weekly_hour' => 'integer',
            'notify_off' => 'array',
        ];
    }

    /**
     * Disable, never delete (system plan 5.7): a disabled account's sessions,
     * password links and weekly email sign-in links end at once. The
     * AccountGuard middleware also signs it out on its next request, whatever
     * the session store.
     *
     * Trusted browsers (App\Auth\TrustedBrowsers) are forgotten whenever the
     * password or two-step verification changes, or the account is disabled,
     * whichever screen or command made the change.
     */
    protected static function booted(): void
    {
        static::updated(function (User $user) {
            $disabled = $user->wasChanged('status') && ! $user->isActive();
            if ($disabled) {
                SignIn::endSessions($user);
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            }
            // The sign-in links of weekly emails stand for the password: a new one, or a disabled account, ends them.
            if ($disabled || $user->wasChanged('password')) {
                WeeklyEmails::endLinks($user);
            }
            if ($disabled || $user->wasChanged(['password', 'two_factor_secret', 'two_factor_confirmed_at'])) {
                TrustedBrowsers::forgetAll($user);
            }
        });
    }

    public function trustedBrowsers(): HasMany
    {
        return $this->hasMany(TrustedBrowser::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** The Super Admin, company CEOs and the platform team must use an authenticator app (system plan 5.7). */
    public function requiresTwoStep(): bool
    {
        return $this->needsTwoStep ??= $this->is_super_admin
            || $this->memberships()->where('status', 'active')
                ->where(fn ($query) => $query->where('level', 'ceo')
                    ->orWhereIn('department_id', Department::query()->where('platform_team', true)->select('id')))
                ->exists();
    }

    /** This account's active membership in $tenant, if any. Looked up once per request. */
    public function membershipIn(?Tenant $tenant): ?Membership
    {
        if (! $tenant) {
            return null;
        }
        if (! array_key_exists($tenant->id, $this->activeMemberships)) {
            $membership = $this->memberships()->where('tenant_id', $tenant->id)->where('status', 'active')->with('department')->first();
            $membership?->setRelation('tenant', $tenant);
            $this->activeMemberships[$tenant->id] = $membership;
        }

        return $this->activeMemberships[$tenant->id];
    }

    /** Sets departments and switches, disables and enables people in $tenant: the Super Admin and the company's CEOs. */
    public function managesPeopleIn(?Tenant $tenant): bool
    {
        return $tenant !== null && ($this->is_super_admin || (bool) $this->membershipIn($tenant)?->isCeo());
    }

    /** Holds a permission switch (App\Access\Permissions) in $tenant. The Super Admin holds every switch. */
    public function holds(string $switch, ?Tenant $tenant): bool
    {
        return $tenant !== null && ($this->is_super_admin || (bool) $this->membershipIn($tenant)?->allows($switch));
    }

    public function hasTwoStep(): bool
    {
        return $this->two_factor_confirmed_at !== null && $this->two_factor_secret !== null;
    }

    /** Laravel's password broker calls this with the plain token. Queued, so the reply takes the same time for any email. */
    public function sendPasswordResetNotification($token): void
    {
        Mail::to($this->email)->queue(new PasswordResetLink(
            $this->name,
            route('password.reset', ['token' => $token, 'email' => $this->email]),
        ));
    }

    /** Up to two letters for the account badge, for example "MS". */
    public function initials(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];

        return mb_strtoupper(implode('', array_map(fn ($word) => mb_substr($word, 0, 1), array_slice($words, 0, 2))));
    }
}
