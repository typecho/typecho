<?php
/** Run the real installer in an isolated docroot and capture its static language option. */

$docroot = $argv[1];
$langDirectory = $argv[2];
$result = $argv[3];
$source = $argv[4];
$value = $argv[5];

define('__TYPECHO_LANG_DIR__', $langDirectory);
define('__TYPECHO_DEBUG__', true);

if ('server' === $source) {
    $_SERVER['TYPECHO_LANG'] = $value;
} elseif ('request' === $source) {
    $_GET['lang'] = $value;
} elseif ('cookie' === $source) {
    $_COOKIE['lang'] = $value;
}

register_shutdown_function(function () use ($result) {
    $options = install_get_default_options();
    file_put_contents($result, json_encode([
        'lang' => $options['lang'],
        'cookies' => $_COOKIE,
    ]));
});

require $docroot . '/install.php';
