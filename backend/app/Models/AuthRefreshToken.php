<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A single refresh-token value belonging to an AuthSession.
 *
 * The raw refresh token is only ever returned to the client; this row stores
 * its SHA-256 hash. Rows are kept after rotation so a later presentation of
 * an old token can be recognised as reuse and trigger family revocation.
 *
 * @property int $id
 * @property int $auth_session_id
 * @property string $token_hash
 * @property Carbon $issued_at
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_reason
 * @property int|null $replaced_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AuthRefreshToken extends Model
{
    protected $fillable = [
        'auth_session_id',
        'token_hash',
        'issued_at',
        'expires_at',
        'used_at',
        'revoked_at',
        'revoked_reason',
        'replaced_by_id',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AuthSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(AuthSession::class, 'auth_session_id');
    }
}
