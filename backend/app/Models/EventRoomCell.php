<?php

namespace App\Models;

use App\Traits\BelongsToChurch;
use App\Traits\DerivesChurchFromParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $church_id
 * @property int $room_id
 * @property int $cell_number
 * @property string $type
 * @property bool $is_available
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EventRoom $room
 * @property-read EventAccommodation|null $accommodation
 */
class EventRoomCell extends Model
{
    use BelongsToChurch;
    use DerivesChurchFromParent;

    /** @return array{0: class-string<Model>, 1: string}|null */
    protected static function churchParentSource(): ?array
    {
        return [EventRoom::class, 'room_id'];
    }

    protected $fillable = [
        'room_id',
        'cell_number',
        'type',
        'is_available',
    ];

    protected function casts(): array
    {
        return [
            'cell_number' => 'integer',
            'is_available' => 'boolean',
        ];
    }

    /** @return BelongsTo<EventRoom, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(EventRoom::class, 'room_id');
    }

    /**
     * The accommodation assignment occupying this cell. The FK (cell_id) lives
     * on event_accommodations, so this is a HasOne — a previous belongsTo()
     * declaration referenced the wrong side and always resolved to null.
     */
    /** @return HasOne<EventAccommodation, $this> */
    public function accommodation(): HasOne
    {
        return $this->hasOne(EventAccommodation::class, 'cell_id');
    }

    public function isServantReserved(): bool
    {
        return $this->type === 'servant_reserved';
    }

    public function isMemberCell(): bool
    {
        return $this->type === 'member';
    }
}
