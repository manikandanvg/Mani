<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** User 2026-12-24: the "expo_user" role — staff who work the Expo desks only (passes, attendance, checkout). */
return new class extends Migration
{
    public function up(): void
    {
        Role::firstOrCreate(['name' => 'expo_user', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Role::where('name', 'expo_user')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
