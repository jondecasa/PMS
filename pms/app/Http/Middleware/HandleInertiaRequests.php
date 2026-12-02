<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $tenant = app(TenantContext::class)->current();

        return [
            ...parent::share($request),
            'tenant' => $tenant?->only('name', 'slug'),
            'auth' => ['user' => $request->user()?->only('id', 'name', 'email', 'role')],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'undo' => fn () => $request->session()->get('undo'),
                'opened' => fn () => $request->session()->get('opened'),
                'checked_in' => fn () => $request->session()->get('checked_in'),
                'checkin_link' => fn () => $request->session()->get('checkin_link'),
            ],
        ];
    }
}
