<?php
// php manager_main/tests/chat_recording.php [--database]
$project = dirname(__DIR__, 2);
$temporaryRoot = sys_get_temp_dir() . '/manager-chat-recording-' . bin2hex(random_bytes(6));
mkdir($temporaryRoot, 0700, true);
define('ROOT_PATH', $temporaryRoot);
require $project . '/manager/app/Services/InternalChatRecordingService.php';
require $project . '/manager_main/app/Services/SupportChatTypingService.php';

use App\Services\InternalChatRecordingService as InternalRecording;
use App\Services\SupportChatTypingService as SupportTyping;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    echo "OK: $message\n";
}

try {
    InternalRecording::setRecording(1, 10, 20, true);
    InternalRecording::setRecording(1, 10, 21, true);
    check(count(InternalRecording::recordingUsers(1, 10)) === 2, 'simultaneous internal recordings');
    check(InternalRecording::recordingUsers(2, 10) === [], 'internal tenant isolation');
    check(InternalRecording::recordingUsers(1, 11) === [], 'internal conversation isolation');
    InternalRecording::setRecording(1, 10, 20, false);
    check(!isset(InternalRecording::recordingUsers(1, 10)[20]) && isset(InternalRecording::recordingUsers(1, 10)[21]), 'stop clears only its sender');
    file_put_contents(ROOT_PATH . '/tmp/internal_chat_recording/1-10.json', json_encode([21 => time() - 1]));
    check(InternalRecording::recordingUsers(1, 10) === [], 'internal activity expires');

    SupportTyping::setTyping(10, 20, 'customer', 'Cliente', true, true);
    SupportTyping::setTyping(10, 21, 'attendant', 'Atendente', true);
    $users = SupportTyping::getTypingUsers(10);
    check(count($users) === 2 && $users[0]['is_recording'] === false && $users[1]['is_recording'] === true, 'support recording and legacy typing coexist');
    SupportTyping::setTyping(10, 20, 'customer', 'Cliente', false);
    check(count(SupportTyping::getTypingUsers(10)) === 1, 'support recording stops');
    $path = ROOT_PATH . '/storage/support_chats/typing.json';
    file_put_contents($path, json_encode([10 => ['customer:20' => ['user_id' => 20, 'role' => 'customer', 'user_name' => 'Cliente', 'updated_at' => time()]]]));
    check(SupportTyping::getTypingUsers(10)[0]['is_recording'] === false, 'old support cache remains compatible');
    file_put_contents($path, json_encode([10 => ['customer:20' => ['user_id' => 20, 'updated_at' => time() - 10, 'is_recording' => true]]]));
    check(SupportTyping::getTypingUsers(10) === [], 'support activity expires');

    if (in_array('--database', $argv, true)) {
        putenv('SHARED_ASSETS_PATH=' . $project . '/manager_assets');
        require $project . '/manager/app/Core/Config.php';
        require $project . '/manager/app/Core/Database.php';
        require $project . '/manager/app/Core/AuditsChanges.php';
        require $project . '/manager/app/Core/Model.php';
        require $project . '/manager/app/Models/InternalChat.php';
        $db = App\Core\Database::getManagerConnection();
        $fixture = $db->query("SELECT c.id, c.tenant_id, MIN(p.user_id) AS sender, MAX(p.user_id) AS recipient FROM internal_chats c JOIN internal_chat_participants p ON p.internal_chat_id = c.id WHERE c.status = 'active' GROUP BY c.id, c.tenant_id HAVING COUNT(*) >= 2 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$fixture) throw new RuntimeException('Need one existing active conversation with two participants.');
        $otherTenant = (int) $db->query('SELECT id FROM tenants WHERE id <> ' . (int) $fixture['tenant_id'] . ' LIMIT 1')->fetchColumn();
        if (!$otherTenant) throw new RuntimeException('Need a second tenant to check isolation.');
        $model = new App\Models\InternalChat();
        $chat = (int) $fixture['id']; $tenant = (int) $fixture['tenant_id'];
        $sender = (int) $fixture['sender']; $recipient = (int) $fixture['recipient'];
        $db->beginTransaction();
        try {
            check($model->setTypingState($chat, $tenant, $sender, true, true), 'participant can announce recording');
            $users = $model->listTypingUsers($chat, $tenant, $recipient);
            $sending = array_values(array_filter($users, fn ($user) => (int) $user['id'] === $sender));
            check(count($sending) === 1 && $sending[0]['is_recording'], 'recipient receives recording through existing polling');
            check(!$model->setTypingState($chat, $otherTenant, $sender, true, true), 'another tenant cannot announce activity');
            check($model->listTypingUsers($chat, $otherTenant, $recipient) === [], 'another tenant cannot read activity');
            check(!$model->setTypingState($chat, $tenant, 2147483647, true, true), 'nonparticipant cannot announce activity');
            check($model->listTypingUsers($chat, $tenant, 2147483647) === [], 'nonparticipant cannot read activity');
            check($model->setTypingState($chat, $tenant, $sender, true), 'text typing still works');
            $users = $model->listTypingUsers($chat, $tenant, $recipient);
            $sending = array_values(array_filter($users, fn ($user) => (int) $user['id'] === $sender));
            check(count($sending) === 1 && !$sending[0]['is_recording'], 'text typing replaces recording');
            $model->setTypingState($chat, $tenant, $sender, false);
            check(!array_filter($model->listTypingUsers($chat, $tenant, $recipient), fn ($user) => (int) $user['id'] === $sender), 'stopping clears recipient activity');
        } finally {
            $db->rollBack();
        }
    }
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporaryRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($temporaryRoot);
}
