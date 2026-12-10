<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('admin cannot create super admin user', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
    ]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => '非法超管',
            'email' => 'evil-super-'.uniqid('', true).'@example.test',
            'password' => 'password123',
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ])
        ->assertSessionHasErrors('role');

    expect(User::query()->where('role', User::ROLE_SUPER_ADMIN)->count())->toBe(0);
});

test('admin cannot promote self to super admin', function () {
    $admin = User::factory()->create([
        'role' => User::ROLE_ADMIN,
        'email' => 'admin-self-'.uniqid('', true).'@example.test',
    ]);

    $this->actingAs($admin)
        ->put(route('users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'password' => '',
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ])
        ->assertSessionHasErrors('role');

    expect($admin->fresh()->role)->toBe(User::ROLE_ADMIN);
});

test('admin cannot update super admin account', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    $super = User::factory()->create([
        'role' => User::ROLE_SUPER_ADMIN,
        'name' => '真正超管',
    ]);

    $this->actingAs($admin)
        ->put(route('users.update', $super), [
            'name' => '被竄改',
            'email' => $super->email,
            'password' => '',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ])
        ->assertSessionHasErrors('role');

    expect($super->fresh()->name)->toBe('真正超管')
        ->and($super->fresh()->role)->toBe(User::ROLE_SUPER_ADMIN);
});

test('super admin can create another super admin', function () {
    $super = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

    $this->actingAs($super)
        ->post(route('users.store'), [
            'name' => '第二超管',
            'email' => 'second-super-'.uniqid('', true).'@example.test',
            'password' => 'password123',
            'role' => User::ROLE_SUPER_ADMIN,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'));

    expect(User::query()->where('role', User::ROLE_SUPER_ADMIN)->count())->toBe(2);
});

test('admin can create teacher', function () {
    $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

    $this->actingAs($admin)
        ->post(route('users.store'), [
            'name' => '新老師',
            'email' => 'teacher-'.uniqid('', true).'@example.test',
            'password' => 'password123',
            'role' => User::ROLE_TEACHER,
            'is_active' => true,
        ])
        ->assertRedirect(route('users.index'));

    expect(User::query()->where('role', User::ROLE_TEACHER)->exists())->toBeTrue();
});
