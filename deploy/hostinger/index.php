<?php

/*
| DineAI: Laravel entry point for the shared web root (public_html/index.php).
|
| public_html holds only the built React app, this file, .htaccess and the storage link.
| The Laravel application (code, vendor/, .env, storage/) stays OUTSIDE public_html, in the
| Git checkout. public_html/.htaccess sends /api/*, /sanctum/* and /up here, and this file
| hands the request to Laravel's own front controller (backend/public/index.php), so Laravel
| upgrades never require changing it.
|
| deploy/hostinger/deploy-backend.sh installs this file and replaces the placeholder below
| with the real absolute path. Do not edit the copy in public_html by hand.
*/

$laravelPublicDir = '__DINEAI_LARAVEL_PUBLIC_DIR__';

if (! is_file($laravelPublicDir.'/index.php')) {
    http_response_code(503);
    header('Content-Type: application/json');
    header('Retry-After: 60');
    echo '{"message":"Service temporarily unavailable."}';

    exit;
}

require $laravelPublicDir.'/index.php';
