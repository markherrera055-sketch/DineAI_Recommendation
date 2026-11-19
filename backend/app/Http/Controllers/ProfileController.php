<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use App\Models\ActivityLog;
use App\Rules\ContactNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The signed-in customer's or restaurant owner's own account details.
 * Administrators use Admin\AccountController instead.
 */
class ProfileController extends Controller
{
    public function update(Request $request): UserResource
    {
        $user = $request->user();
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'contact_number' => ['nullable', 'string', new ContactNumber],
        ], [
            'email.unique' => 'An account with this email address already exists.',
        ]);

        $user->fill($validated);
        $changed = array_keys($user->getDirty());
        $user->save();

        if ($changed !== []) {
            // Field names only, never the new values.
            ActivityLog::record($user, 'account.profile_updated', "{$user->name} updated their account details.", $user, ['changed' => $changed]);
        }

        return (new UserResource($user))->additional(['message' => 'Your account details have been saved.']);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::defaults(), 'different:current_password'],
        ], [
            'current_password.current_password' => 'Your current password is incorrect.',
            'password.different' => 'Please choose a password different from your current one.',
        ]);

        $user = $request->user();
        $user->forceFill(['password' => $request->input('password')])->save();

        // A token issued with the old password must not outlive it. The token making this
        // request (if any) is kept, so the client that changed the password stays signed in.
        $currentToken = $user->currentAccessToken();
        $user->tokens()
            ->when($currentToken instanceof PersonalAccessToken, fn ($tokens) => $tokens->whereKeyNot($currentToken->getKey()))
            ->delete();

        ActivityLog::record($user, 'account.password_changed', "{$user->name} changed their password.", $user);

        return response()->json(['message' => 'Your password has been changed.']);
    }
}
