<?php

declare(strict_types=1);

// This file must load without the Composer autoloader: the release workflow
// reads 'version' from it before dependencies are installed. The home
// directory lookup therefore repeats ZeltaCli\Services\HomeDirectory instead
// of calling it (Windows sets USERPROFILE and usually no HOME).
$home = (static function (): string {
    foreach (['HOME', 'USERPROFILE'] as $name) {
        $value = $_SERVER[$name] ?? getenv($name);
        if (is_string($value) && $value !== '') {
            return rtrim($value, '/\\');
        }
    }

    return '';
})();

return [
    'base_url'         => 'https://api.zelta.app',
    'credentials_path' => $home . '/.zelta/credentials.json',
    'config_path'      => $home . '/.zelta/config.json',
    'timeout'          => 30,
    'version'          => '0.2.10',
];
