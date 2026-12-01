<?php
/**
 * Router for ApiEndpointTest's built-in web server. Requests that map to a real file
 * (index.php, admin/extending.php through the docroot's admin symlink, ...) are served
 * directly — the built-in server then chdirs into the script's directory, which is what
 * makes admin's relative include('common.php') work. Everything else boots the site
 * through index.php.
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = $_SERVER['DOCUMENT_ROOT'] . $path;

if ($path !== '/' && is_file($file)) {
    return false;
}

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
