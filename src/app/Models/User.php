<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    public const PRIVACY_CONSENT_VERSION = 1;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'language',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'email_verification_token',
        'password_reset_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'privacy_consent_at' => 'datetime',
            'password_reset_expires_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'is_content_manager' => 'boolean',
            'is_community_manager' => 'boolean',
            'is_pricing_manager' => 'boolean',
            'is_deactivated' => 'boolean',
        ];
    }

    public function member(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Member::class, 'id');
    }

    public function isAdmin(): bool
    {
        return $this->is_admin === true;
    }

    public function isContentManager(): bool
    {
        return $this->is_content_manager === true;
    }

    public function isCommunityManager(): bool
    {
        return $this->is_community_manager === true;
    }

    public function isPricingManager(): bool
    {
        return $this->is_pricing_manager === true;
    }

    public function ownedLocations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class);
    }

    public function ownedSeasons(): BelongsToMany
    {
        return $this->belongsToMany(Season::class);
    }

    public function getIsLocationOwnerAttribute(): bool
    {
        return $this->ownedLocations()->exists();
    }

    public function getIsSeasonOwnerAttribute(): bool
    {
        return $this->ownedSeasons()->exists();
    }

    /**
     * Generate email verification token
     */
    public function generateEmailVerificationToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->email_verification_token = $token;
        $this->save();
        return $token;
    }

    /**
     * Mark email as verified
     */
    public function markEmailAsVerified(): bool
    {
        return $this->forceFill([
            'email_verified_at' => $this->freshTimestamp(),
            'email_verification_token' => null,
        ])->save();
    }

    /**
     * Check if email is verified
     */
    public function isEmailVerified(): bool
    {
        return !is_null($this->email_verified_at);
    }

    /**
     * Generate password reset token
     */
    public function generatePasswordResetToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->forceFill([
            'password_reset_token' => $token,
            'password_reset_expires_at' => now()->addHours(24),
        ])->save();
        return $token;
    }

    /**
     * Verify password reset token is valid
     */
    public function verifyPasswordResetToken(string $token): bool
    {
        $expiresAt = $this->password_reset_expires_at;

        if (is_string($expiresAt)) {
            try {
                $expiresAt = Carbon::parse($expiresAt);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return $this->password_reset_token === $token 
            && $expiresAt
            && $expiresAt->isFuture();
    }

    /**
     * Clear password reset token
     */
    public function clearPasswordResetToken(): bool
    {
        return $this->forceFill([
            'password_reset_token' => null,
            'password_reset_expires_at' => null,
        ])->save();
    }
}