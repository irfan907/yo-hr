<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Enums\InviteStatus;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * An admin login: the owner's, or a manager's.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string|null $remember_token
 * @property bool $is_owner
 * @property bool $can_manage_pay whether a manager can see and change pay
 * @property bool $auto_approves_own_hours whether a location's automatic approval includes a manager's own hours
 * @property int|null $staff_id their own staff record, if they also work shifts
 * @property CarbonImmutable|null $invite_expires_at
 * @property CarbonImmutable|null $joined_at when they first chose a password
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Location> $locations
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'invite_token_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** @var array<string, mixed> */
    protected $attributes = ['is_owner' => false, 'can_manage_pay' => false, 'auto_approves_own_hours' => false];

    /**
     * Whoever is signed in to the admin panel. Never someone signed in to the staff app.
     */
    public static function current(): self
    {
        return auth('web')->user() ?? abort(401);
    }

    /**
     * The ones the owner gave a manager. Use openLocations() for what someone can open.
     *
     * @return BelongsToMany<Location, $this>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class)->orderBy('name');
    }

    /**
     * Every location for the owner, and a manager's own active ones.
     *
     * @return Builder<Location>
     */
    public function openLocations(): Builder
    {
        return Location::query()->when(! $this->is_owner, fn (Builder $query) => $query
            ->where('is_active', true)
            ->whereIn('id', $this->locations()->reorder()->select('locations.id')));
    }

    public function canOpen(Location $location): bool
    {
        return $this->is_owner || ($location->is_active && $this->locations->contains($location));
    }

    /**
     * The staff record a manager can't change the hours or pay of, because it is their own.
     */
    public function ownStaffId(): ?int
    {
        if ($this->is_owner) {
            return null;
        }

        return $this->staff_id ?? Staff::query()->where('email', $this->email)->value('id');
    }

    public function inviteStatus(): InviteStatus
    {
        return match (true) {
            $this->joined_at !== null => InviteStatus::Joined,
            $this->invite_expires_at === null => InviteStatus::NotInvited,
            $this->invite_expires_at->isPast() => InviteStatus::Expired,
            default => InviteStatus::Invited,
        };
    }

    /**
     * From an invite or a reset email. Any invite stops working.
     */
    public function setPassword(string $password): void
    {
        $this->forceFill([
            'password' => $password,
            'joined_at' => $this->joined_at ?? now(),
            'invite_token_hash' => null,
            'invite_expires_at' => null,
        ])->save();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_owner' => 'boolean',
            'can_manage_pay' => 'boolean',
            'auto_approves_own_hours' => 'boolean',
            'staff_id' => 'integer',
            'invite_expires_at' => UtcDateTime::class,
            'joined_at' => UtcDateTime::class,
        ];
    }
}
