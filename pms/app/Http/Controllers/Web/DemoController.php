<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Demo\DemoScenario;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;

/** Botón «Regenerar demo»: solo en cuentas de demostración y solo para el propietario. */
class DemoController extends Controller
{
    public function regenerate(DemoScenario $demo, TenantContext $context): RedirectResponse
    {
        $tenant = $context->require();
        abort_unless(DemoScenario::allowed($tenant), 404);

        $n = $demo->regenerate($tenant);

        return redirect('/hoy')->with('success', __('Demo regenerada con las fechas de hoy: :n reservas nuevas.', ['n' => $n]));
    }
}
