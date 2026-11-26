<?php

namespace App\Models;

use App\Traits\BelongsToChurch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $church_id
 * @property int $event_id
 * @property int $user_id
 * @property string $reaction_type
 * @property Carbon|null $reacted_at
 * @property-read Event|null $event
 * @property-read User|null $user
 */
class EventReaction extends Model
{
    use BelongsToChurch;

    public $timestamps = false;

    protected $fillable = [
        'church_id',
        'event_id',
        'user_id',
        'reaction_type',
        'reacted_at',
    ];

    protected function casts(): array
    {
        return [
            'reacted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
