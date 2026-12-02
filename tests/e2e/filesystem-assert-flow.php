<?php
/**
 * Native WordPress filesystem E2E, disposable installation only.
 *
 * @package WordPress_Abilities_Bridge
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 0 !== strpos( ABSPATH, '/tmp/wp-e2e' ) ) {
	WP_CLI::error( 'Filesystem E2E must run under /tmp/wp-e2e.' );
}

foreach ( array( 'roots', 'list', 'stat', 'usage', 'read', 'mkdir', 'write', 'copy', 'move' ) as $suffix ) {
	if ( ! wp_get_ability( 'wordpress/filesystem-' . $suffix ) ) {
		WP_CLI::error( 'Missing filesystem ability: ' . $suffix );
	}
}
$roots = wp_get_ability( 'wordpress/filesystem-roots' )->execute( array() );
if ( is_wp_error( $roots ) || array( 'site', 'content', 'uploads' ) !== array_column( $roots['roots'], 'root' ) ) {
	WP_CLI::error( 'Portable scopes were not discovered.' );
}
$folder = 'ci-files-' . wp_generate_password( 10, false );
$created = wp_get_ability( 'wordpress/filesystem-mkdir' )->execute(
	array(
		'root' => 'uploads',
		'path' => $folder,
	)
);
if ( is_wp_error( $created ) || empty( $created['created'] ) ) {
	WP_CLI::error( 'Cannot make test folder without custom configuration.' );
}

$write = wp_get_ability( 'wordpress/filesystem-write' )->execute(
	array(
		'root'      => 'uploads',
		'path'      => $folder . '/ci-fixture.json',
		'content'   => '{"ok":true}',
		'overwrite' => true,
	)
);
if ( is_wp_error( $write ) || empty( $write['written'] ) ) {
	WP_CLI::error( 'Native filesystem write failed.' );
}
$read = wp_get_ability( 'wordpress/filesystem-read' )->execute(
	array(
		'root' => 'uploads',
		'path' => $folder . '/ci-fixture.json',
	)
);
if ( is_wp_error( $read ) || '{"ok":true}' !== $read['content'] ) {
	WP_CLI::error( 'Native filesystem read failed.' );
}
$listing = wp_get_ability( 'wordpress/filesystem-list' )->execute(
	array(
		'root' => 'uploads',
		'path' => $folder,
	)
);
if ( is_wp_error( $listing ) || empty( $listing['entries'] ) ) {
	WP_CLI::error( 'Native filesystem listing failed.' );
}
$usage = wp_get_ability( 'wordpress/filesystem-usage' )->execute( array( 'root' => 'uploads' ) );
if ( is_wp_error( $usage ) || $usage['total_bytes'] < strlen( '{"ok":true}' ) ) {
	WP_CLI::error( 'Native filesystem usage scan failed.' );
}
$denied = wp_get_ability( 'wordpress/filesystem-write' )->execute(
	array(
		'root'    => 'content',
		'path'    => 'plugins/unsafe.json',
		'content' => '<?php exit;',
	)
);
if ( ! is_wp_error( $denied ) ) {
	WP_CLI::error( 'Plugin PHP writes were not rejected.' );
}
$denied = wp_get_ability( 'wordpress/filesystem-read' )->execute(
	array(
		'root' => 'site',
		'path' => '../wp-config.php',
	)
);
if ( ! is_wp_error( $denied ) ) {
	WP_CLI::error( 'Path traversal was not rejected.' );
}
$copied = wp_get_ability( 'wordpress/filesystem-copy' )->execute(
	array(
		'source_root'      => 'uploads',
		'source_path'      => $folder . '/ci-fixture.json',
		'destination_root' => 'uploads',
		'destination_path' => $folder . '/ci-copy.json',
		'overwrite'        => true,
	)
);
$moved  = wp_get_ability( 'wordpress/filesystem-move' )->execute(
	array(
		'source_root'      => 'uploads',
		'source_path'      => $folder . '/ci-copy.json',
		'destination_root' => 'uploads',
		'destination_path' => $folder . '/ci-moved.json',
		'overwrite'        => true,
	)
);
if ( is_wp_error( $copied ) || is_wp_error( $moved ) || empty( $copied['copied'] ) || empty( $moved['moved'] ) ) {
	WP_CLI::error( 'Native filesystem copy/move failed.' );
}
WP_CLI::success( 'Filesystem abilities passed real WordPress smoke tests.' );
