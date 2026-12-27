<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'is_owner' => true,
            'joined_at' => now(),
        ];
    }

    /**
     * A manager of these locations, instead of the owner.
     */
    public function manager(Location ...$locations): static
    {
        return $this
            ->state(['is_owner' => false])
            ->afterCreating(fn (User $user) => $user->locations()->attach(array_column($locations, 'id')));
    }

    public function managesPay(): static
    {
        return $this->state(['can_manage_pay' => true]);
    }
}
