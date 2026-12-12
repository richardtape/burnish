<?php
// The unit suite: the two classes that use no WordPress functions, and no WordPress.
define( 'ABSPATH', '/nowhere/' );
$burnish_root = dirname( __DIR__, 2 );
foreach ( array( 'file', 'optimizer' ) as $burnish_class ) {
	if ( is_file( "$burnish_root/includes/class-burnish-$burnish_class.php" ) ) {
		require_once "$burnish_root/includes/class-burnish-$burnish_class.php";
	}
}
if ( is_file( __DIR__ . '/Fixtures.php' ) ) {
	require_once __DIR__ . '/Fixtures.php';
}
