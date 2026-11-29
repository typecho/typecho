<?php
/**
 * Router for ApiEndpointTest's built-in web server: every request boots the site
 * through index.php (the fixture docroot only carries index.php + config.inc.php,
 * whose CWD-relative config include is why the test passes cwd=docroot to proc_open).
 */

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
