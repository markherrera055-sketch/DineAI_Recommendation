<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAdminAccountRequest;
use App\Http\Resources\UserResource;
use App\Models\ActivityLog;

/**
 * The system administrator's own account. This is the only place it can be edited:
 * admin accounts are excluded from every other account endpoint.
 */
class AccountController extends Controller
{
    public function update(UpdateAdminAccountRequest $request): UserResource
    {
        $admin = $request->user();
        $validated = $request->validated();

        $admin->fill(['name' => $validated['name'], 'email' => $validated['email']]);
        if (filled($validated['password'] ?? null)) {
            $admin->password = $validated['password'];
        }

        $changed = array_keys($admin->getDirty());
        $admin->save();

        if ($changed !== []) {
            // Field names only: the log never stores the new email or password.
            ActivityLog::record($admin, 'admin.account_updated', "{$admin->name} updated the administrator account.", $admin, ['changed' => $changed]);
        }

        return (new UserResource($admin))->additional(['message' => 'Your administrator account has been updated.']);
    }
}
