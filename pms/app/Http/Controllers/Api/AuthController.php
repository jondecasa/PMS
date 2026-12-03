<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /** Emite un token para un usuario del cliente activo (la búsqueda ya va filtrada por cliente). */
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device' => ['nullable', 'string', 'max:60'],
        ]);

        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => __('Credenciales incorrectas.')], 422);
        }

        return response()->json([
            'token' => $user->createToken($data['device'] ?? 'api')->plainTextToken,
            'user' => $user->only('id', 'name', 'email', 'role'),
        ]);
    }
}
