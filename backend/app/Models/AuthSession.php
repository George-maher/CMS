<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $family_id
 * @property string|null $device_name
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property Carbon|null $last_used_at
 * @property Carbon $idle_expires_at
 * @property Carbon $absolute_expires_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class AuthSession extends Model
{
    protected $fillable = [
        'user_id',
        'family_id',
        'device_name',
        'ip_address',
        'user_agent',
        'last_used_at',
        'idle_expires_at',
        'absolute_expires_at',
        'revoked_at',
        'revoked_reason',
    ];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'idle_expires_at' => 'datetime',
            'absolute_expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AuthRefreshToken, $this> */
    public function refreshTokens(): HasMany
    {
        return $this->hasMany(AuthRefreshToken::class, 'auth_session_id');
    }

    public function isActive(?Carbon $now = null): bool
    {
        $now ??= now();

        return $this->revoked_at === null
            && $this->absolute_expires_at->greaterThan($now)
            && $this->idle_expires_at->greaterThan($now);
    }
}
