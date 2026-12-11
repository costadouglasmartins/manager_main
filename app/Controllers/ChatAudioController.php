<?php

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Authorization;
class ChatAudioController extends Controller
{
    public function index(): void
    {
        $this->requireAuth();
        if (!Authorization::isRoot()) {
            $this->json(['message' => 'Acesso negado ao áudio de suporte.'], 403);
        }
        $assets = getenv('SHARED_ASSETS_PATH') ?: dirname(ROOT_PATH) . '/manager_assets';
        require_once $assets . '/chat_audio/Endpoint.php';
        \ManagerShared\ChatAudio\Endpoint::run(
            (int) ($_SESSION['manager_main']['user']['id'] ?? 0),
            null,
            (string) ($_SESSION['manager_main']['chat_audio_csrf'] ?? '')
        );
    }
}
