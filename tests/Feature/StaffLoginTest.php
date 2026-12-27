<?php

use App\Enums\InviteStatus;
use App\Models\BusinessSetting;
use App\Models\Staff;
use App\Models\User;
use App\Modules\Staff\StaffLoginService;
use App\Notifications\StaffInvite;
use App\Notifications\StaffPasswordReset;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00');
    Notification::fake();
});

function inviteCode(Staff $staff): string
{
    return basename(app(StaffLoginService::class)->invite($staff));
}

function joinedStaff(string $name = 'Sam Shaw'): Staff
{
    $staff = makeStaff($name);
    app(StaffLoginService::class)->acceptInvite(inviteCode($staff), 'staff-password');

    return $staff->refresh();
}

function staffToken($test, string $email = 'sam.shaw@example.com'): string
{
    return $test->postJson('/api/login', ['email' => $email, 'password' => 'staff-password', 'device_name' => 'iPhone'])->json('token');
}

$accept = ['password' => 'staff-password', 'password_confirmation' => 'staff-password', 'device_name' => 'iPhone'];

test('the owner invites someone, who joins and gets access', function () use ($accept) {
    $staff = makeStaff();
    expect($staff->inviteStatus())->toBe(InviteStatus::NotInvited);

    $this->actingAs(User::factory()->create())->post(route('staff.invite', $staff))->assertSessionHasNoErrors();
    Notification::assertSentTo($staff, StaffInvite::class);
    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::Invited);
    auth()->logout();

    $code = inviteCode($staff);
    $this->getJson("/api/invites/{$code}")->assertOk()->assertExactJson(['name' => 'Sam Shaw', 'email' => 'sam.shaw@example.com']);
    $token = $this->postJson("/api/invites/{$code}/accept", $accept)->assertOk()->json('token');

    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::Joined);
    $this->withToken($token)->getJson('/api/me')->assertOk()->assertJson(['name' => 'Sam Shaw']);
});

test('passwords that do not match are explained when joining and resetting', function () use ($accept) {
    $wrong = [...$accept, 'password_confirmation' => 'something-else'];

    $this->postJson('/api/invites/'.inviteCode($staff = makeStaff()).'/accept', $wrong)->assertJsonValidationErrors(['password' => 'The passwords don’t match.']);
    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::Invited);
    $this->post(route('staff-password.update'), [...$wrong, 'token' => 'any', 'email' => $staff->email])->assertSessionHasErrors(['password' => 'The passwords don’t match.']);
});

test('used, expired and replaced invites are refused', function () use ($accept) {
    $staff = makeStaff();
    $replaced = inviteCode($staff);
    $code = inviteCode($staff);
    $this->postJson("/api/invites/{$replaced}/accept", $accept)->assertUnprocessable();

    $this->travel(7)->days();
    $this->travel(1)->minutes();
    $this->postJson("/api/invites/{$code}/accept", $accept)->assertUnprocessable();
    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::Expired);

    $code = inviteCode($staff);
    $this->postJson("/api/invites/{$code}/accept", $accept)->assertOk();
    $this->postJson("/api/invites/{$code}/accept", $accept)->assertUnprocessable();
    $this->getJson("/api/invites/{$code}")->assertUnprocessable();
});

test('the invite page says whether the invite still works', function () {
    $code = inviteCode(makeStaff());

    $this->get(route('staff-invite', $code))->assertInertia(fn (Assert $page) => $page->component('auth/staff-invite')->where('isValid', true));
    $this->get(route('staff-invite', 'wrong'))->assertInertia(fn (Assert $page) => $page->where('isValid', false));
});

test('someone who joined or is inactive cannot be invited', function () {
    $this->actingAs(User::factory()->create());
    $inactive = makeStaff('Old Colleague');
    $inactive->update(['is_active' => false]);

    $this->post(route('staff.invite', joinedStaff()))->assertSessionHasErrors('invite');
    $this->post(route('staff.invite', $inactive))->assertSessionHasErrors('invite');
});

test('staff sign in and out with their email', function () {
    joinedStaff();
    $login = ['email' => 'Sam.Shaw@example.com', 'password' => 'staff-password', 'device_name' => 'iPhone'];

    $this->postJson('/api/login', [...$login, 'password' => 'wrong'])->assertUnprocessable();
    $token = $this->postJson('/api/login', $login)->assertOk()->json('token');

    $this->withToken($token)->postJson('/api/logout')->assertNoContent();
    auth()->forgetGuards();
    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
});

test('a staff login is refused by the admin panel', function () {
    joinedStaff();

    $this->post(route('login.store'), ['email' => 'sam.shaw@example.com', 'password' => 'staff-password'])->assertSessionHasErrors('email');
    $this->assertGuest('web');

    $this->withToken(staffToken($this))->get(route('staff.index'))->assertRedirect(route('login'));
});

test('an admin login is refused by the staff app', function () {
    $owner = User::factory()->create(['email' => 'owner@example.com']);

    $this->postJson('/api/login', ['email' => 'owner@example.com', 'password' => 'password', 'device_name' => 'iPhone'])->assertUnprocessable();
    $this->actingAs($owner, 'web')->getJson('/api/me')->assertUnauthorized();
});

test('someone not yet joined has no login', function () {
    makeStaff();

    $this->postJson('/api/login', ['email' => 'sam.shaw@example.com', 'password' => '', 'device_name' => 'iPhone'])->assertUnprocessable();
    $this->postJson('/api/login', ['email' => 'sam.shaw@example.com', 'password' => 'anything', 'device_name' => 'iPhone'])->assertUnprocessable();
});

test('deactivating someone ends their access straight away', function () {
    $staff = joinedStaff();
    $token = staffToken($this);

    $this->actingAs(User::factory()->create())->patch(route('staff.status', $staff), ['is_active' => '0']);
    auth()->forgetGuards();

    $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'staff-password', 'device_name' => 'iPhone'])->assertUnprocessable();
});

test('staff can reset their password, which signs them out everywhere', function () {
    $staff = joinedStaff();
    $oldToken = staffToken($this);
    $this->postJson('/api/forgot-password', ['email' => 'sam.shaw@example.com'])->assertOk();

    Notification::assertSentTo($staff, StaffPasswordReset::class, function (StaffPasswordReset $notification) use ($staff) {
        expect($notification->toMail($staff)->actionUrl)->toBe(route('staff-password.edit', ['token' => $notification->token, 'email' => $staff->email]));
        $reset = ['token' => $notification->token, 'email' => $staff->email, 'password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->post(route('staff-password.update'), $reset)->assertRedirect(route('staff-password.done'));
        $this->post(route('staff-password.update'), $reset)->assertSessionHasErrors('email');

        return true;
    });

    $this->withToken($oldToken)->getJson('/api/me')->assertUnauthorized();
    $this->postJson('/api/login', ['email' => $staff->email, 'password' => 'new-password', 'device_name' => 'iPhone'])->assertOk();
});

test('forgot password gives the same answer for unknown, inactive and not yet joined people', function () {
    User::factory()->create(['email' => 'owner@example.com']);
    makeStaff('Not Joined');
    joinedStaff()->update(['is_active' => false]);

    foreach (['nobody@example.com', 'owner@example.com', 'not.joined@example.com', 'sam.shaw@example.com'] as $email) {
        $this->postJson('/api/forgot-password', ['email' => $email])
            ->assertOk()
            ->assertJson(['message' => 'If that email belongs to a staff login, a reset link is on its way.']);
    }

    Notification::assertSentTimes(StaffPasswordReset::class, 0);
});

test('the app gets the brand with readable text on the colour', function (string $colour, string $textColour) {
    BusinessSetting::create([...BusinessSetting::current()->getAttributes(), 'brand_name' => 'Corner Cafe', 'brand_colour' => $colour]);

    $this->getJson('/api/brand')->assertExactJson([
        'name' => 'Corner Cafe', 'logo_url' => null, 'colour' => $colour, 'text_colour' => $textColour,
    ]);
})->with([['#fde047', '#000000'], ['#14213d', '#ffffff'], ['#ffffff', '#000000'], ['#000000', '#ffffff']]);

test('correcting the email of someone invited stops the invite sent to the old one', function () use ($accept) {
    $this->actingAs(User::factory()->create());
    $staff = makeStaff();
    $code = inviteCode($staff);
    $save = fn (string $email) => $this->put(route('staff.update', $staff), [
        'name' => 'Sam Shaw', 'email' => $email, 'start_date' => '2026-01-01', 'location_ids' => $staff->locations->modelKeys(),
    ])->assertSessionHasNoErrors();

    $save('sam.shaw@example.com')->assertInertiaFlash('toast.message', 'Details saved.');
    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::Invited);

    $save('sam.shore@example.com')->assertInertiaFlash('toast.message', 'Details saved. The old invite no longer works, so send a new one.');
    expect($staff->refresh()->inviteStatus())->toBe(InviteStatus::NotInvited);
    $this->postJson("/api/invites/{$code}/accept", $accept)->assertUnprocessable();
    expect($staff->refresh()->joined_at)->toBeNull();
});
