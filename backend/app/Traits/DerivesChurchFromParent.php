<?php

namespace App\Traits;

use App\Models\Scopes\ChurchScope;
use Illuminate\Database\Eloquent\Model;

/**
 * Fill a child row's `church_id` from its parent row.
 *
 * `BelongsToChurch` already derives `church_id` from the authenticated user,
 * which covers every admin/service path. It does not cover contexts without an
 * actor — factories, seeders, queue workers, console commands — and those rows
 * would otherwise violate the NOT NULL constraint on the tenant column.
 *
 * Deriving from the parent is the correct fallback rather than leaving the
 * column nullable: a row whose tenant is unknown must fail loudly at write time
 * instead of becoming an invisible, permanently unscoped record.
 *
 * The parent lookup deliberately drops `ChurchScope`. It is a key lookup of an
 * explicitly referenced parent id, not a tenant query, and it must work in the
 * actor-less contexts above.
 */
trait DerivesChurchFromParent
{
    /**
     * Parent model class and the local column holding its key, for example
     * `[Event::class, 'event_id']`.
     *
     * @return array{0: class-string<Model>, 1: string}|null
     */
    abstract protected static function churchParentSource(): ?array;

    protected static function bootDerivesChurchFromParent(): void
    {
        static::creating(function (Model $model): void {
            if ($model->getAttribute('church_id') !== null) {
                return;
            }

            $source = static::churchParentSource();

            if ($source === null) {
                return;
            }

            [$parentClass, $localKey] = $source;
            $parentId = $model->getAttribute($localKey);

            if ($parentId === null) {
                return;
            }

            $churchId = $parentClass::query()
                ->withoutGlobalScope(ChurchScope::class)
                ->whereKey($parentId)
                ->value('church_id');

            if ($churchId !== null) {
                $model->setAttribute('church_id', $churchId);
            }
        });
    }
}
