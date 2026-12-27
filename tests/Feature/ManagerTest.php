<?php

use App\Enums\InviteStatus;
use App\Models\ChangeLog;
use App\Models\Location;
use App\Models\User;
use App\Modules\Business\ManagerService;
use App\Notifications\ManagerInvite;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00');
    Notification::fake();
    $this->high = makeLocation();
    $this->station = makeLocation('Station Road');
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->actingAs($this->owner);
});

/** What the Managers page sends. */
function managerForm(array $changes = []): array
{
    return ['name' => 'Morgan Miles', 'email' => 'Morgan@Example.com', 'can_manage_pay' => '1', 'auto_approves_own_hours' => '0', 'staff_id' => null, 'location_ids' => [Location::query()->firstOrFail()->id], ...$changes];
}

function managerInviteCode(User $manager): string
{
    return basename(app(ManagerService::class)->invite($manager));
}

function invitedManager(string $email = 'morgan@example.com'): User
{
    return User::factory()->manager(test()->high)->create(['email' => $email, 'joined_at' => null]);
}

const NEW_PASSWORD = ['password' => 'manager-password', 'password_confirmation' => 'manager-password'];

test('the owner adds a manager, who chooses a password and logs in', function () {
    $response = $this->post(route('managers.store'), managerForm(['location_ids' => [$this->high->id, $this->station->id]]))->assertSessionHasNoErrors()->assertRedirect(route('managers.index'));

    $manager = User::query()->where('email', 'morgan@example.com')->sole();
    expect($manager->is_owner)->toBeFalse()
        ->and($manager->can_manage_pay)->toBeTrue()
        ->and($manager->locations->pluck('name')->all())->toBe(['High Street', 'Station Road'])
        ->and($manager->inviteStatus())->toBe(InviteStatus::Invited);
    $link = null;
    Notification::assertSentTo($manager, ManagerInvite::class, function (ManagerInvite $notification) use ($manager, &$link) {
        $link = $notification->toMail($manager)->actionUrl;

        return true;
    });
    $response->assertInertiaFlash('inviteLink', $link);
    $this->get(route('managers.index'))->assertInertia(fn (Assert $page) => $page
        ->component('business/managers')
        ->has('managers', 1)
        ->where('managers.0.name', 'Morgan Miles')
        ->where('managers.0.location_ids', [$this->high->id, $this->station->id])
        ->where('managers.0.invite_status', 'Invited')
        ->missing('managers.0.invite_token_hash')
        ->has('locations', 2));

    $this->post(route('logout'));
    $this->get($link)->assertInertia(fn (Assert $page) => $page->component('auth/manager-invite')->where('email', 'morgan@example.com'));
    $this->post($link, NEW_PASSWORD)->assertSessionHasNoErrors()->assertRedirect(route('login'));
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => 'Morgan@example.com', 'password' => 'manager-password'])->assertRedirect(route('home'));
    $this->assertAuthenticatedAs($manager);
    expect($manager->refresh()->inviteStatus())->toBe(InviteStatus::Joined);
});

test('an invite works once', function () {
    $manager = invitedManager();
    $code = managerInviteCode($manager);
    $this->post(route('manager-invite.accept', $code), NEW_PASSWORD)->assertSessionHasNoErrors();
    $password = $manager->refresh()->password;

    $this->get(route('manager-invite', $code))->assertInertia(fn (Assert $page) => $page->where('email', null));
    $this->post(route('manager-invite.accept', $code), ['password' => 'another-password', 'password_confirmation' => 'another-password'])->assertSessionHasErrors('password');
    expect($manager->refresh()->password)->toBe($password);

    $this->actingAs($this->owner)->post(route('managers.invite', $manager))->assertSessionHasErrors('invite');
});

test('replaced, expired and made-up invites are refused', function () {
    $manager = invitedManager();
    $replaced = managerInviteCode($manager);
    $this->post(route('managers.invite', $manager))->assertSessionHasNoErrors()->assertRedirect(route('managers.index'));
    $code = managerInviteCode($manager);

    foreach ([$replaced, 'made-up'] as $wrong) {
        $this->get(route('manager-invite', $wrong))->assertInertia(fn (Assert $page) => $page->where('email', null));
        $this->post(route('manager-invite.accept', $wrong), NEW_PASSWORD)->assertSessionHasErrors('password');
    }

    $this->travelTo(now()->addDays(ManagerService::INVITE_DAYS)->addMinute());
    $this->post(route('manager-invite.accept', $code), NEW_PASSWORD)->assertSessionHasErrors('password');
    expect($manager->refresh()->inviteStatus())->toBe(InviteStatus::Expired);
    $this->travel(-2)->minutes();
    $this->post(route('manager-invite.accept', $code), NEW_PASSWORD)->assertSessionHasNoErrors();
});

test('a manager’s password follows the password rules', function () {
    Password::defaults(fn () => Password::min(12)->numbers());
    $code = managerInviteCode($manager = invitedManager());
    $accept = fn (string $password, ?string $again = null) => $this->post(route('manager-invite.accept', $code), ['password' => $password, 'password_confirmation' => $again ?? $password]);

    $accept('short1')->assertSessionHasErrors('password');
    $accept('long-enough-but-no-number')->assertSessionHasErrors('password');
    $accept('long-enough-1', 'something-else')->assertSessionHasErrors(['password' => 'The passwords don’t match.']);
    expect($manager->refresh()->joined_at)->toBeNull();
    $accept('long-enough-1')->assertSessionHasNoErrors();
});

test('an invited manager who uses forgot password has joined too', function () {
    $manager = invitedManager();
    $code = managerInviteCode($manager);
    $this->post(route('logout'));
    $this->post(route('password.email'), ['email' => 'morgan@example.com'])->assertSessionHasNoErrors();
    $token = Notification::sent($manager, ResetPassword::class)->sole()->token;

    $this->post(route('password.update'), ['token' => $token, 'email' => 'morgan@example.com', ...NEW_PASSWORD])->assertSessionHasNoErrors();

    expect($manager->refresh()->inviteStatus())->toBe(InviteStatus::Joined);
    $this->post(route('manager-invite.accept', $code), NEW_PASSWORD)->assertSessionHasErrors('password');
});

test('the owner changes a manager, and every change is logged', function () {
    $sam = makeStaff();
    $this->post(route('managers.store'), managerForm());
    $manager = User::query()->where('is_owner', false)->sole();

    $this->put(route('managers.update', $manager), managerForm(['can_manage_pay' => '0', 'staff_id' => $sam->id, 'location_ids' => [$this->station->id]]))->assertSessionHasNoErrors();
    $manager->refresh();
    expect($manager->can_manage_pay)->toBeFalse()->and($manager->staff_id)->toBe($sam->id)->and($manager->locations->modelKeys())->toBe([$this->station->id]);

    // Saving without a change adds nothing.
    $this->put(route('managers.update', $manager), managerForm(['can_manage_pay' => '0', 'staff_id' => $sam->id, 'location_ids' => [$this->station->id]]));
    $logs = ChangeLog::query()->whereMorphedTo('subject', $manager)->oldest('id')->get();
    expect($logs->pluck('action')->all())->toBe(['manager added', 'manager changed'])
        ->and($logs[1]->user->name)->toBe('Olive Owner')
        ->and($logs[1]->old_values['locations'])->toBe(['High Street'])
        ->and($logs[1]->new_values['locations'])->toBe(['Station Road']);
});

test('a manager with the email of a staff member is linked to that staff record', function () {
    $sam = makeStaff();

    $this->post(route('managers.store'), managerForm(['email' => 'Sam.Shaw@example.com']))->assertSessionHasNoErrors();

    expect(User::query()->where('is_owner', false)->sole()->staff_id)->toBe($sam->id);
});

test('wrong manager details are refused', function (array $changes, string $field) {
    $this->post(route('managers.store'), managerForm($changes))->assertSessionHasErrors($field);
    expect(User::query()->count())->toBe(1);
    Notification::assertNothingSent();
})->with([
    'no name' => [['name' => ''], 'name'],
    'wrong email' => [['email' => 'nope'], 'email'],
    'email of another login' => [['email' => 'Olive@Example.com'], 'email'],
    'no location' => [['location_ids' => []], 'location_ids'],
    'unknown location' => [['location_ids' => [999]], 'location_ids.0'],
    'unknown staff' => [['staff_id' => 999], 'staff_id'],
]);

test('the owner’s own login can’t be changed on the Managers page', function () {
    $this->put(route('managers.update', $this->owner), managerForm())->assertNotFound();
    $this->post(route('managers.invite', $this->owner))->assertNotFound();
    $this->get(route('managers.index'))->assertInertia(fn (Assert $page) => $page->has('managers', 0));

    expect($this->owner->fresh()->only(['email', 'is_owner']))->toBe(['email' => 'olive@example.com', 'is_owner' => true]);
});

test('no form can make someone an owner or give them more', function () {
    $extra = ['is_owner' => '1', 'can_manage_pay' => '1', 'auto_approves_own_hours' => '1', 'staff_id' => makeStaff()->id, 'joined_at' => '2026-01-01', 'location_ids' => [$this->station->id], 'locations' => [$this->station->id]];
    $this->post(route('managers.store'), managerForm(['is_owner' => '1', 'joined_at' => '2026-01-01']))->assertSessionHasNoErrors();
    $added = User::query()->where('email', 'morgan@example.com')->sole();
    $this->put(route('managers.update', $added), managerForm(['is_owner' => '1']))->assertSessionHasNoErrors();
    expect($added->refresh()->is_owner)->toBeFalse()->and($added->joined_at)->toBeNull();

    $manager = User::factory()->manager($this->high)->create();
    $this->actingAs($manager);
    $this->patch(route('profile.update'), ['name' => 'Morgan', 'email' => 'me@example.com', ...$extra])->assertSessionHasNoErrors();
    $this->put(route('user-password.update'), ['current_password' => 'password', ...NEW_PASSWORD, ...$extra])->assertSessionHasNoErrors();
    $this->post(route('manager-invite.accept', managerInviteCode(invitedManager('other@example.com'))), [...NEW_PASSWORD, ...$extra])->assertSessionHasNoErrors();

    expect($manager->refresh()->only(['name', 'is_owner', 'can_manage_pay', 'auto_approves_own_hours', 'staff_id']))->toBe(['name' => 'Morgan', 'is_owner' => false, 'can_manage_pay' => false, 'auto_approves_own_hours' => false, 'staff_id' => null])
        ->and($manager->locations()->pluck('locations.id')->all())->toBe([$this->high->id])
        ->and(User::query()->where('is_owner', true)->sole()->is($this->owner))->toBeTrue();
});

test('the owner login can be created even if there are managers, but only once', function () {
    $this->owner->delete();
    User::factory()->manager($this->high)->create(['email' => 'morgan@example.com']);
    $create = fn (string $email) => $this->artisan('owner:create')
        ->expectsQuestion('Your name', 'Olive Owner')
        ->expectsQuestion('Email address', $email)
        ->expectsQuestion('Password', 'a-long-password');

    $create('morgan@example.com')->assertFailed();
    $create('olive@example.com')->assertSuccessful();
    expect(User::query()->where('is_owner', true)->sole()->email)->toBe('olive@example.com');
    $this->artisan('owner:create')->expectsOutputToContain('already exists')->assertFailed();
});

test('logins from before managers become the owner’s, and it can be undone only while there are none', function () {
    config(['database.connections.before' => [...config('database.connections.sqlite'), 'database' => ':memory:']]);
    $usual = DB::getDefaultConnection();
    DB::setDefaultConnection('before');

    try {
        $files = array_filter(glob(database_path('migrations/*.php')), fn (string $file) => basename($file) < '2026_12_27_000022');
        $this->artisan('migrate', ['--path' => array_values($files), '--realpath' => true])->assertSuccessful();
        DB::table('users')->insert(['name' => 'Olive', 'email' => 'olive@example.com', 'password' => 'secret']);
        $migration = require database_path('migrations/2026_12_27_000022_add_managers.php');

        $migration->up();
        $owner = DB::table('users')->sole();
        expect((bool) $owner->is_owner)->toBeTrue()->and($owner->joined_at)->not->toBeNull();

        DB::table('users')->insert(['name' => 'Morgan', 'email' => 'morgan@example.com', 'password' => 'secret']);
        expect((bool) DB::table('users')->where('name', 'Morgan')->value('is_owner'))->toBeFalse()
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class)
            ->and(DB::table('users')->where('is_owner', true)->count())->toBe(1);

        DB::table('users')->where('name', 'Morgan')->delete();
        $migration->down();
        expect(DB::getSchemaBuilder()->hasColumn('users', 'is_owner'))->toBeFalse()->and(DB::table('users')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($usual);
    }
});

test('the owner decides whether a manager’s own hours are approved automatically', function () {
    $this->post(route('managers.store'), managerForm())->assertSessionHasNoErrors();
    $manager = User::query()->where('is_owner', false)->sole();
    expect($manager->auto_approves_own_hours)->toBeFalse();

    $this->put(route('managers.update', $manager), managerForm(['auto_approves_own_hours' => '1']))->assertSessionHasNoErrors();

    expect($manager->refresh()->auto_approves_own_hours)->toBeTrue()
        ->and(ChangeLog::query()->where('action', 'manager changed')->sole()->new_values['auto_approves_own_hours'])->toBeTrue();
    $this->get(route('managers.index'))->assertInertia(fn (Assert $page) => $page->where('managers.0.auto_approves_own_hours', true));
});

test('correcting the email of an invited manager stops the invite sent to the old one', function () {
    $manager = invitedManager('morgna@example.com');
    $code = managerInviteCode($manager);

    // Anything else can change without a new invite.
    $this->put(route('managers.update', $manager), managerForm(['name' => 'Morgan M', 'email' => 'morgna@example.com']))->assertSessionHasNoErrors();
    expect($manager->refresh()->inviteStatus())->toBe(InviteStatus::Invited);

    $this->put(route('managers.update', $manager), managerForm())->assertSessionHasNoErrors()
        ->assertInertiaFlash('toast.message', 'Manager saved. The old invite no longer works, so send a new one.');
    expect($manager->refresh()->inviteStatus())->toBe(InviteStatus::NotInvited);
    $this->post(route('logout'));
    $this->post(route('manager-invite', $code), NEW_PASSWORD)->assertSessionHasErrors('password');
    expect($manager->refresh()->joined_at)->toBeNull();
});

test('a manager linked to a staff record only by their email stays linked when it changes', function () {
    $manager = User::factory()->manager($this->high)->create(['email' => 'sam.shaw@example.com']);
    // Added later, so the link was never saved.
    $sam = makeStaff();
    $shown = null;
    $this->get(route('managers.index'))->assertInertia(function (Assert $page) use (&$shown) {
        $shown = $page->toArray()['props']['managers'][0]['staff_id'];
    });
    expect($shown)->toBe($sam->id);

    $this->put(route('managers.update', $manager), managerForm(['staff_id' => $shown]))->assertSessionHasNoErrors();
    expect($manager->refresh()->email)->toBe('morgan@example.com')->and($manager->ownStaffId())->toBe($sam->id);

    // The owner can still say it is someone else.
    $this->put(route('managers.update', $manager), managerForm(['staff_id' => null]))->assertSessionHasNoErrors();
    expect($manager->refresh()->ownStaffId())->toBeNull();
});
