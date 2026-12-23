<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in web server, used by the tests only.
 *
 * Apache sets REMOTE_USER after HTTP Basic authentication. The built-in
 * server does not, so the tests send the user in an X-Test-Remote-User
 * header and this router copies it to REMOTE_USER before running the
 * endpoint's index.php, exactly as the web server would.
 */

$user = $_SERVER['HTTP_X_TEST_REMOTE_USER'] ?? '';

if ($user !== '') {
    $_SERVER['REMOTE_USER'] = $user;
}

$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (!preg_match('#^/api/noc-[a-z]+/$#', $path)) {
    http_response_code(404);
    echo 'not found';
    return true;
}

$script = $_SERVER['DOCUMENT_ROOT'] . $path . 'index.php';

if (!is_file($script)) {
    http_response_code(404);
    echo 'not found';
    return true;
}

chdir(dirname($script));
require $script;
