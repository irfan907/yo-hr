<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * The one shared record of who changed what: pay changes, corrections and approvals.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $location_id the location whose History page shows it
 * @property string $action
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property string|null $reason
 * @property Carbon $created_at
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'location_id', 'action', 'old_values', 'new_values', 'reason'])]
class ChangeLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    public static function record(Model $subject, string $action, ?array $old, ?array $new, ?string $reason = null, ?int $locationId = null): self
    {
        $log = new self([
            'user_id' => auth('web')->id(),
            'location_id' => $locationId,
            'action' => $action,
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
        ]);
        $log->subject()->associate($subject);
        $log->save();

        return $log;
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['old_values' => 'array', 'new_values' => 'array'];
    }
}
