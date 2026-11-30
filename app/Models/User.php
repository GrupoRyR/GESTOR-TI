<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }

    /**
     * The role is read from the database only, never from request input
     * or identity claims; a user without a role has no permissions.
     */
    public function hasRole(UserRole ...$roles): bool
    {
        return ($current = $this->currentRole()) !== null && in_array($current, $roles, true);
    }

    /**
     * Reads the raw column instead of the enum cast: a stored value that is
     * not a UserRole must mean "no role", not a ValueError on every check.
     */
    private function currentRole(): ?UserRole
    {
        $raw = $this->attributes['role'] ?? null;

        return $raw instanceof UserRole ? $raw : (is_string($raw) ? UserRole::tryFrom($raw) : null);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin);
    }

    public function isGerencia(): bool
    {
        return $this->hasRole(UserRole::Gerencia);
    }

    /**
     * The company/brand of the identity last used to sign in.
     *
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * One identity per Entra tenant; never merged by email.
     *
     * @return HasMany<Identity, $this>
     */
    public function identities(): HasMany
    {
        return $this->hasMany(Identity::class);
    }
}
