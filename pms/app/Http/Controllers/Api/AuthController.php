<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Activity\Activity;
use App\Modules\Security\TwoFactor;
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
            'code' => ['nullable', 'string', 'max:20'], // con doble factor: el de la app o uno de recuperación
        ]);

        $activity = app(Activity::class);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            $activity->auth('login_failed', null, ['email' => mb_substr($data['email'], 0, 160), 'api' => true], $user);

            return response()->json(['message' => __('Credenciales incorrectas.')], 422);
        }
        $twoFactor = app(TwoFactor::class);
        if ($twoFactor->enabled($user) && ! $twoFactor->check($user, (string) ($data['code'] ?? ''))) {
            $activity->auth('two_factor_failed', null, ['api' => true], $user);

            return response()->json(['message' => __('Falta el código del doble factor o no es correcto.'), 'two_factor' => true], 422);
        }
        if ($user->two_factor_required && ! $twoFactor->enabled($user)) {
            return response()->json(['message' => __('Tu administrador pide el doble factor: actívalo para seguir.')], 403);
        }
        $activity->auth('api_token', $user, ['device' => $data['device'] ?? 'api']);

        return response()->json([
            'token' => $user->createToken($data['device'] ?? 'api')->plainTextToken,
            'user' => $user->only('id', 'name', 'email', 'role'),
        ]);
    }
}
