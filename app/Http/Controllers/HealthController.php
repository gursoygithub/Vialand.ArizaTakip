<?php

namespace App\Http\Controllers;

use App\Services\SystemHealth;
use Illuminate\Http\Response;

/**
 * GET /health for whoever watches us from outside (our other site, IT's
 * monitor): 200 when the site works and can report its own problems. Public,
 * so it never says what is wrong.
 */
class HealthController extends Controller
{
    public function __invoke(): Response
    {
        $answer = rescue(fn (): string => SystemHealth::canReport() ? 'ok' : SystemHealth::ANSWER_SILENT, 'down', false);

        return response($answer, $answer === 'ok' ? 200 : 503, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
