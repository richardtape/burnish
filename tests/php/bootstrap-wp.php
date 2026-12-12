<?php
// The wp suite: the throwaway WordPress itself (tests/wp), with Burnish active in it.
$_SERVER['HTTP_HOST']      = 'localhost:8190';
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
if ( is_file( __DIR__ . '/Fixtures.php' ) ) {
	require_once __DIR__ . '/Fixtures.php';
}
