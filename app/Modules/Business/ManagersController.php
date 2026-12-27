<?php

namespace App\Modules\Business;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The owner's Managers page, and the page a manager's invite opens.
 */
class ManagersController extends Controller
{
    public function __construct(private ManagerService $managerService) {}

    public function index(): Response
    {
        return Inertia::render('business/managers', [
            'managers' => User::query()->where('is_owner', false)->with('locations')->orderBy('name')->get()->toBase()->map(fn (User $manager) => [
                ...$manager->only(['id', 'name', 'email', 'can_manage_pay', 'auto_approves_own_hours']),
                // Also when only the email links them, so the form keeps the link if the email changes.
                'staff_id' => $manager->ownStaffId(),
                'location_ids' => $manager->locations->pluck('id'),
                'invite_status' => $manager->inviteStatus()->value,
            ]),
            'locations' => Location::query()->orderByDesc('is_active')->orderBy('name')->get(['id', 'name', 'is_active']),
            'staff' => Staff::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $manager = new User;
        $this->save($request, $manager);
        Inertia::flash('inviteLink', $this->managerService->invite($manager));

        return $this->backToList('Manager added and invited.');
    }

    public function update(Request $request, User $manager): RedirectResponse
    {
        abort_if($manager->is_owner, 404);
        $this->save($request, $manager);

        return $this->backToList($manager->wasChanged('invite_token_hash') ? 'Manager saved. The old invite no longer works, so send a new one.' : 'Manager saved.');
    }

    public function invite(User $manager): RedirectResponse
    {
        abort_if($manager->is_owner, 404);
        Inertia::flash('inviteLink', $this->managerService->invite($manager));

        return $this->backToList('Invite sent.');
    }

    public function showInvite(string $code): Response
    {
        return Inertia::render('auth/manager-invite', [
            'code' => $code,
            // Empty when the invite has expired or was already used.
            'email' => $this->managerService->findInvited($code)?->email,
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function acceptInvite(Request $request, string $code): RedirectResponse
    {
        $password = $request->validate(['password' => ['required', 'string', Password::default(), 'confirmed']], ['password.confirmed' => 'The passwords don’t match.'])['password'];

        if (! $this->managerService->acceptInvite($code, $password)) {
            throw ValidationException::withMessages(['password' => 'This invite has expired or was already used. Ask the owner for a new one.']);
        }

        return to_route('login')->with('status', 'Your password is saved. Log in to start.');
    }

    private function save(Request $request, User $manager): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower($request->input('email'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique(User::class)->ignore($manager)],
            'can_manage_pay' => ['required', 'boolean'],
            'auto_approves_own_hours' => ['required', 'boolean'],
            'staff_id' => ['nullable', 'integer', Rule::exists(Staff::class, 'id')],
            // Nobody can be added without one, but taking the last one away ends their access.
            'location_ids' => [$manager->exists ? 'nullable' : 'required', 'array'],
            'location_ids.*' => ['integer', 'distinct', Rule::exists(Location::class, 'id')],
        ], [
            'email.unique' => 'This email already has an admin login.',
            'location_ids.required' => 'Choose at least one location.',
        ]);

        $this->managerService->save($manager, [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'can_manage_pay' => (bool) $validated['can_manage_pay'],
            'auto_approves_own_hours' => (bool) $validated['auto_approves_own_hours'],
            'staff_id' => isset($validated['staff_id']) ? (int) $validated['staff_id'] : null,
        ], array_map(intval(...), array_values($validated['location_ids'] ?? [])));
    }

    private function backToList(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('managers.index');
    }
}
