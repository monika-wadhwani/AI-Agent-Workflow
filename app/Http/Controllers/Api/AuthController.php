<?php

namespace App\Http\Controllers\Api;

use App\Actions\CreateWorkspaceWithOwner;
use App\Http\Controllers\Controller;
use App\Models\User;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const TOKEN_DAYS = 30;

    public function register(Request $request, CreateWorkspaceWithOwner $createWorkspace): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'workspace_name' => ['required', 'string', 'max:255'],
        ]);

        [$user, $workspace] = DB::transaction(function () use ($data, $createWorkspace) {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'], // hashed by the model's "hashed" cast
            ]);

            return [$user, $createWorkspace($user, $data['workspace_name'])];
        });

        return response()->json([
            'token' => $this->issueToken($user, 'api'),
            'data' => [
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
                'workspace' => ['id' => $workspace->id, 'name' => $workspace->name, 'role' => 'owner', 'slug' => $workspace->slug],
            ],
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::where('email', $data['email'])->first();

        // Always do one password check, even for an unknown email, so both cases take about the same time.
        $hash = $user?->password ?? Hash::make('not-a-real-password');
        $passwordOk = Hash::check($data['password'], $hash);

        if ($user === null || ! $passwordOk) {
            // Same message either way: never reveal whether the email exists.
            throw ValidationException::withMessages(['email' => ['These credentials do not match our records.']]);
        }

        return response()->json(['token' => $this->issueToken($user, $data['device_name'] ?? 'api')]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'workspaces' => $user->workspaces->map(function ($workspace) use ($user) {
                $role = $user->roleIn($workspace);

                return [
                    'id' => $workspace->id,
                    'name' => $workspace->name,
                    'slug' => $workspace->slug,
                    'role' => $role instanceof BackedEnum ? $role->value : $role,
                ];
            })->values(),
        ]]);
    }

    public function logout(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete(); // only this device's token; other devices stay signed in
        }

        return response()->noContent();
    }

    private function issueToken(User $user, string $name): string
    {
        return $user->createToken($name, ['*'], now()->addDays(self::TOKEN_DAYS))->plainTextToken;
    }
}