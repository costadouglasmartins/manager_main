<?php

namespace App\Controllers;

use App\Core\Authorization;
use App\Core\Controller;
use ManagerShared\VoiceCall\Endpoint;

class VoiceCallController extends Controller
{
    public function signal(): void
    {
        $this->requireAuth();
        if (!Authorization::isRoot()) {
            $this->json(['message' => 'Acesso negado às ligações de suporte.'], 403);
        }

        $assets = getenv('SHARED_ASSETS_PATH') ?: dirname(ROOT_PATH) . '/manager_assets';
        require_once $assets . '/voice_call/Endpoint.php';

        Endpoint::run(
            (int) ($_SESSION['manager_main']['user']['id'] ?? 0),
            null,
            (string) ($_SESSION['manager_main']['voice_call_csrf'] ?? '')
        );
    }
}
