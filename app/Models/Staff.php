<?php

namespace App\Models;

use App\Enums\InviteStatus;
use App\Notifications\StaffPasswordReset;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string|null $job_role
 * @property CarbonImmutable $start_date
 * @property CarbonImmutable|null $left_on
 * @property bool $is_active
 * @property string|null $password
 * @property CarbonImmutable|null $invite_expires_at
 * @property CarbonImmutable|null $joined_at
 * @property string|null $kiosk_pin_hash null if they can't clock in on a kiosk
 * @property bool $can_use_kiosk_mode whether they can turn a tablet into a kiosk
 * @property-read Collection<int, Location> $locations
 * @property-read Collection<int, StaffPayType> $payHistory
 *
 * @method static Builder<self> knownAt(Location $location)
 */
#[Fillable(['name', 'email', 'phone', 'job_role', 'start_date', 'left_on', 'is_active'])]
#[Hidden(['password', 'invite_token_hash', 'kiosk_pin_hash'])]
class Staff extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'staff';

    /** @var array<string, mixed> */
    protected $attributes = ['is_active' => true, 'can_use_kiosk_mode' => false];

    /**
     * @return BelongsToMany<Location, $this>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class)->orderBy('name');
    }

    /**
     * Everyone who works at a location, and anyone who used to and still has shifts, records or pay there.
     *
     * @param  Builder<self>  $query
     */
    public function scopeKnownAt(Builder $query, Location $location): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereRelation('locations', 'locations.id', $location->id)
            ->orWhereRelation('payHistory', 'location_id', $location->id)
            ->orWhereIn('id', $location->shifts()->select('staff_id'))
            ->orWhereIn('id', $location->records()->select('staff_id')));
    }

    /**
     * @return HasMany<StaffPayType, $this>
     */
    public function payHistory(): HasMany
    {
        return $this->hasMany(StaffPayType::class)->orderBy('starts_on');
    }

    /**
     * The pay type they are on at a location that day. The first line there also covers any day before it started.
     */
    public function payTypeOn(CarbonInterface $day, int $locationId): ?PayType
    {
        $lines = $this->payHistory->where('location_id', $locationId);
        $line = $lines->last(fn (StaffPayType $line) => $line->starts_on->toDateString() <= $day->toDateString()) ?? $lines->first();

        return $line?->payType;
    }

    /**
     * The amounts of the pay type they are on at a location that day.
     */
    public function payRateOn(CarbonInterface $day, int $locationId): ?PayRate
    {
        return $this->payTypeOn($day, $locationId)?->rateOn($day);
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

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new StaffPasswordReset($token));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'immutable_date:Y-m-d',
            'left_on' => 'immutable_date:Y-m-d',
            'is_active' => 'boolean',
            'can_use_kiosk_mode' => 'boolean',
            'invite_expires_at' => 'immutable_datetime',
            'joined_at' => 'immutable_datetime',
        ];
    }
}
