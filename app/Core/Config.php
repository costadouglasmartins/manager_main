<?php

/**
 * Load environment-specific settings without relying on the request domain.
 * Keep this configuration in sync with manager/app/Core/Config.php.
 **/
(static function (): void {
    /** Read environment overrides while preserving empty strings and zero values. **/
    $readEnvironment = static function (string $name, string $default): string {
        /** Read settings shared by PHP-FPM and CLI processes. **/
        $value = getenv($name);

        return $value === false ? $default : $value;
    };

    /** Prefer APP_ENV; otherwise detect Docker without relying on the request domain. **/
    $environment = strtolower(trim($readEnvironment('APP_ENV', '')));
    if ($environment === '') {
        $environment = is_file('/.dockerenv') ? 'docker' : 'production';
    }

    /** Keep compatibility with the existing Docker Compose environment. **/
    if ($environment === 'development') {
        $environment = 'docker';
    }

    if (!in_array($environment, ['production', 'docker'], true)) {
        throw new RuntimeException('APP_ENV must be production or docker (development is an alias for docker).');
    }

    define('APP_ENV', $environment);

    /** Keep production and Docker database credentials and WebSocket settings separate. **/
    $environmentDefaults = [
        'production' => [
            'DB_HOST' => '127.0.0.1',
            'DB_USERNAME' => 'root',
            'DB_PASSWORD' => '62a3d3053e58b1c070f32295b4f645a1b6462b108b54b833447ba7c2f10ef5bb',
            'SUPPORT_CHAT_WS_HOST' => '127.0.0.1',
        ],
        'docker' => [
            'DB_HOST' => 'mariadb',
            'DB_USERNAME' => 'manager_app',
            'DB_PASSWORD' => '9ffce7b667303e3b544b4150b84eb5bf5b2ed74a19cd1e303a7cb9b2f9f36f82',
            'SUPPORT_CHAT_WS_HOST' => '127.0.0.1',
        ],
    ];

    $settings = array_merge([
        'DB_PORT' => '3306',
        'DB_DATABASE_MANAGER' => 'manager_main',
        'DB_CHARSET' => 'utf8mb4',
        'SUPPORT_CHAT_SECRET' => 'fcbaf020a6527abf9335aee513989c8615454ce01594034f6ed40390b4a366c1',
        'SUPPORT_CHAT_WS_PORT' => '8081',
    ], $environmentDefaults[$environment]);

    $dockerSecretFiles = $environment === 'docker' ? [
        'DB_PASSWORD' => '/run/secrets/mariadb-app-password',
        'SUPPORT_CHAT_SECRET' => '/run/secrets/support-chat-secret',
    ] : [];

    foreach ($settings as $name => $default) {
        $secretFile = $dockerSecretFiles[$name] ?? null;
        if ($secretFile !== null && is_file($secretFile)) {
            $secret = file_get_contents($secretFile);
            $value = $secret === false ? '' : rtrim($secret, "\n");
            if ($value === '') {
                throw new RuntimeException("Docker secret {$secretFile} is empty or unreadable.");
            }
        } else {
            $value = $readEnvironment($name, $default);
        }

        /** Preserve the WebSocket port's integer type used by the chat server. **/
        define($name, $name === 'SUPPORT_CHAT_WS_PORT' ? (int) $value : $value);
    }
})();
