<?php

namespace App\Api;

use App\Api\Controllers\PeerController;
use App\Api\Controllers\ServerController;
use App\Api\Controllers\SharedLinkController;
use App\Api\Middlewares\WireguardErrorMiddleware;
use League\Route\RouteGroup;
use Override;
use Touch\Http\Route;

final class WireguardRoutes extends Route
{
    #[Override]
    protected function routes(RouteGroup $group): void
    {
        $group->middleware(new WireguardErrorMiddleware());

        $group->get('/server', [ServerController::class, 'index']);
        $group->post('/server', [ServerController::class, 'store']);
        $group->get('/server/recommended', [ServerController::class, 'recommended']);

        $group->get('/peers/next-address', [PeerController::class, 'nextAllowAddress']);

        // CRUD
        $group->get('/peers', [PeerController::class, 'index']);
        $group->post('/peers', [PeerController::class, 'store']);
        $group->put('/peers/{slug}', [PeerController::class, 'update']);
        $group->delete('/peers/{slug}', [PeerController::class, 'destroy']);

        $group->get('/peers/{slug}/share', [SharedLinkController::class, 'index']);
        $group->get('/peers/{slug}/config', [PeerController::class, 'config']);
    }
}
