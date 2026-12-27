<?php

namespace App\Providers;

use App\Models\BusinessSetting;
use App\Models\Location;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(BusinessSetting::class, fn () => BusinessSetting::query()->first() ?? new BusinessSetting(['brand_name' => config('app.name')]));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAccess();
    }

    /**
     * What each admin login can do. The owner can do everything.
     */
    private function configureAccess(): void
    {
        Gate::before(fn (Authenticatable $user) => $user instanceof User && $user->is_owner ? true : null);
        Gate::define('owner', fn (User $user) => false);

        // Another location is "not found", so nobody learns what exists.
        Gate::define('open-location', fn (User $user, Location $location) => $user->canOpen($location) ? Response::allow() : Response::denyAsNotFound());

        Gate::define('manage-pay', fn (User $user) => $user->can_manage_pay);

        // Nobody can change their own hours or pay.
        Gate::define('manage-work-of', fn (User $user, Staff $staff) => $user->ownStaffId() === $staff->id
            ? Response::deny('You can’t change your own hours or pay. Ask the owner.')
            : Response::allow());

        Gate::define('view-staff', fn (User $user, Staff $staff) => $staff->locations->contains($user->canOpen(...)) ? Response::allow() : Response::denyAsNotFound());

        // Details, invites and PINs are the same everywhere, so someone shared with another manager is the owner's to change.
        Gate::define('edit-staff', fn (User $user, Staff $staff) => $staff->locations->isNotEmpty()
            && $staff->locations->every($user->canOpen(...))
            && $user->ownStaffId() !== $staff->id);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
