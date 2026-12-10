<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Users/Index', [
            'users' => User::query()
                ->latest('id')
                ->paginate(50),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Users/Create', [
            'roleOptions' => $this->roleOptionsFor(auth()->user()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $allowedRoles = $this->assignableRoles(auth()->user());
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in($allowedRoles)],
            'is_active' => ['required', 'boolean'],
        ]);

        User::query()->create($validated);

        return to_route('users.index');
    }

    public function edit(User $user): Response
    {
        return Inertia::render('Users/Edit', [
            'user' => $user->only(['id', 'name', 'email', 'role', 'is_active']),
            'roleOptions' => $this->roleOptionsFor(auth()->user()),
            'canEditRole' => $this->canManageTarget(auth()->user(), $user),
        ]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $actor = auth()->user();
        if (! $this->canManageTarget($actor, $user)) {
            throw ValidationException::withMessages([
                'role' => '不可修改超級管理員帳號（僅超級管理員可操作）。',
            ]);
        }

        $allowedRoles = $this->assignableRoles($actor);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['required', Rule::in($allowedRoles)],
            'is_active' => ['required', 'boolean'],
        ]);

        if (($validated['password'] ?? '') === '') {
            unset($validated['password']);
        }

        // 避免把自己降權後鎖死系統：不可停用自己
        if ($actor !== null && (int) $actor->id === (int) $user->id && ! $validated['is_active']) {
            throw ValidationException::withMessages([
                'is_active' => '不可停用目前登入中的帳號。',
            ]);
        }

        $user->update($validated);

        return to_route('users.index');
    }

    public function destroy(User $user): RedirectResponse
    {
        if (auth()->id() === $user->id) {
            return back()->withErrors([
                'delete' => '不可刪除目前登入中的帳號。',
            ]);
        }

        if (! $this->canManageTarget(auth()->user(), $user)) {
            return back()->withErrors([
                'delete' => '不可刪除超級管理員帳號（僅超級管理員可操作）。',
            ]);
        }

        $user->delete();

        return to_route('users.index');
    }

    /**
     * @return list<string>
     */
    private function assignableRoles(?User $actor): array
    {
        if ($actor !== null && $actor->hasRole(User::ROLE_SUPER_ADMIN)) {
            return [User::ROLE_SUPER_ADMIN, User::ROLE_ADMIN, User::ROLE_TEACHER];
        }

        // 一般管理員不可指派／升為超級管理員
        return [User::ROLE_ADMIN, User::ROLE_TEACHER];
    }

    /**
     * @return list<array{value:string, label:string}>
     */
    private function roleOptionsFor(?User $actor): array
    {
        $labels = [
            User::ROLE_SUPER_ADMIN => '超級管理員',
            User::ROLE_ADMIN => '管理員',
            User::ROLE_TEACHER => '老師',
        ];

        $options = [];
        foreach ($this->assignableRoles($actor) as $role) {
            $options[] = [
                'value' => $role,
                'label' => $labels[$role] ?? $role,
            ];
        }

        return $options;
    }

    /** 管理員不可操作超級管理員帳號 */
    private function canManageTarget(?User $actor, User $target): bool
    {
        if ($actor === null) {
            return false;
        }

        if ($actor->hasRole(User::ROLE_SUPER_ADMIN)) {
            return true;
        }

        return ! $target->hasRole(User::ROLE_SUPER_ADMIN);
    }
}
