<?php

namespace App\Models;

use App\Traits\BelongsToChurch;
use Database\Factories\StageFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $church_id
 * @property string $name
 * @property int|null $display_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Classe> $classes
 * @property-read Collection<int, Event> $events
 * @property-read int|null $classes_count
 */
class Stage extends Model
{
    /** @use HasFactory<StageFactory> */
    use BelongsToChurch, HasFactory;

    protected $fillable = [
        'church_id',
        'name',
        'display_order',
        'stage_secretary_id',
    ];

    /**
     * @return HasMany<Classe, $this>
     */
    public function classes(): HasMany
    {
        return $this->hasMany(Classe::class, 'stage_id')->orderBy('display_order');
    }

    /**
     * Events owned by this stage.
     *
     * @return HasMany<Event, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'stage_id');
    }

    /**
     * The single stage secretary.
     *
     * A stage may have at most one secretary assigned. The assignment is
     * stored on the stages table as a foreign key to users.id.
     *
     * @return BelongsTo<User, $this>
     */
    public function stageSecretary(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stage_secretary_id');
    }
}
