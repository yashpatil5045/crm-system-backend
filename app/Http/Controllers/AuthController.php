<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'company' => ['required_without:company_name', 'nullable', 'string', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', 'required_without:mobile'],
            'mobile' => ['nullable', 'string', 'max:32', 'required_without:email'],
            'password' => ['required', 'string', 'min:6'],
        ]);

        $companyName = trim((string) ($validated['company'] ?? $validated['company_name'] ?? ''));
        if ($companyName === '') {
            throw ValidationException::withMessages(['company' => ['Company name is required.']]);
        }

        $email = isset($validated['email']) && trim((string) $validated['email']) !== ''
            ? strtolower(trim((string) $validated['email']))
            : null;

        $mobile = isset($validated['mobile']) && trim((string) $validated['mobile']) !== ''
            ? Lead::phone((string) $validated['mobile'])
            : null;

        if ($email === null && $mobile === null) {
            throw ValidationException::withMessages([
                'email' => ['At least one of email or mobile is required.'],
            ]);
        }

        if ($email !== null && User::where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => ['This email is already registered.']]);
        }

        if ($mobile !== null && User::where('mobile', $mobile)->exists()) {
            throw ValidationException::withMessages(['mobile' => ['This mobile number is already registered.']]);
        }

        $user = DB::transaction(function () use ($companyName, $validated, $email, $mobile) {
            $slugBase = Str::slug($companyName) ?: 'customer';
            $customer = Customer::create([
                'name' => $companyName,
                'slug' => $slugBase.'-'.Str::lower(Str::random(6)),
                'status' => 'active',
            ]);

            return User::create([
                'customer_id' => $customer->id,
                'name' => trim($validated['name']),
                'email' => $email,
                'mobile' => $mobile,
                'password' => $validated['password'],
                'status' => 'active',
                'last_login_at' => now(),
            ]);
        });

        $token = $user->createToken('auth')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->load('customer'),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => ['required_without_all:email,mobile', 'nullable', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'mobile' => ['nullable', 'string', 'max:32'],
            'password' => ['required', 'string'],
        ]);

        $rawIdentifier = trim((string) ($request->input('identifier') ?? $request->input('email') ?? $request->input('mobile') ?? ''));

        $user = null;
        if (str_contains($rawIdentifier, '@')) {
            $user = User::where('email', strtolower($rawIdentifier))->first();
        } else {
            $normalized = Lead::phone($rawIdentifier);
            $user = User::where(function ($query) use ($normalized, $rawIdentifier) {
                if ($normalized !== null) {
                    $query->where('mobile', $normalized);
                }
                $query->orWhere('mobile', $rawIdentifier);
            })->first();
        }

        if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 422);
        }

        if ($user->status !== 'active') {
            return response()->json(['message' => 'Account is inactive.'], 422);
        }

        $user->update(['last_login_at' => now()]);
        $token = $user->createToken('auth')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->load('customer'),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => $request->user()->load('customer'),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Logged out.']);
    }
}
