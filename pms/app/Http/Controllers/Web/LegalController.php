<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Modules\Sales\LegalInfo;
use Inertia\Inertia;
use Inertia\Response;

/** Aviso legal y política de privacidad de la web de Kaku (dominio central). */
class LegalController extends Controller
{
    public function __construct(private LegalInfo $legal) {}

    public function notice(): Response
    {
        return $this->page('notice');
    }

    public function privacy(): Response
    {
        return $this->page('privacy');
    }

    private function page(string $page): Response
    {
        return Inertia::render('Central/Legal', [
            'page' => $page,
            'info' => $this->legal->get(),
            'updated_at' => config('legal.updated_at'),
            'retention_months' => (int) config('legal.lead_retention_months'),
            'cookies' => [config('session.cookie'), 'XSRF-TOKEN'],
            'session_minutes' => (int) config('session.lifetime'),
        ]);
    }
}
