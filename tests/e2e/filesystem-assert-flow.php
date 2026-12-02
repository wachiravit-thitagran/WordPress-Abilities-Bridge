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
if ( is_wp_error( $roots ) || empty( $roots['roots'] ) ) {
	WP_CLI::error( 'Cannot enumerate filesystem roots.' );
}
$write = wp_get_ability( 'wordpress/filesystem-write' )->execute(
	array(
		'root'      => 'workspace',
		'path'      => 'ci-fixture.json',
		'content'   => '{"ok":true}',
		'overwrite' => true,
	)
);
if ( is_wp_error( $write ) || empty( $write['written'] ) ) {
	WP_CLI::error( 'Native filesystem write failed.' );
}
$read = wp_get_ability( 'wordpress/filesystem-read' )->execute(
	array(
		'root' => 'workspace',
		'path' => 'ci-fixture.json',
	)
);
if ( is_wp_error( $read ) || '{"ok":true}' !== $read['content'] ) {
	WP_CLI::error( 'Native filesystem read failed.' );
}
$listing = wp_get_ability( 'wordpress/filesystem-list' )->execute( array( 'root' => 'workspace' ) );
if ( is_wp_error( $listing ) || empty( $listing['entries'] ) ) {
	WP_CLI::error( 'Native filesystem listing failed.' );
}
$usage = wp_get_ability( 'wordpress/filesystem-usage' )->execute( array( 'root' => 'workspace' ) );
if ( is_wp_error( $usage ) || $usage['total_bytes'] < strlen( '{"ok":true}' ) ) {
	WP_CLI::error( 'Native filesystem usage scan failed.' );
}
$denied = wp_get_ability( 'wordpress/filesystem-write' )->execute(
	array(
		'root'    => 'plugins',
		'path'    => 'unsafe.php',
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
		'source_root'      => 'workspace',
		'source_path'      => 'ci-fixture.json',
		'destination_root' => 'workspace',
		'destination_path' => 'ci-copy.json',
		'overwrite'        => true,
	)
);
$moved  = wp_get_ability( 'wordpress/filesystem-move' )->execute(
	array(
		'source_root'      => 'workspace',
		'source_path'      => 'ci-copy.json',
		'destination_root' => 'workspace',
		'destination_path' => 'ci-moved.json',
		'overwrite'        => true,
	)
);
if ( is_wp_error( $copied ) || is_wp_error( $moved ) || empty( $copied['copied'] ) || empty( $moved['moved'] ) ) {
	WP_CLI::error( 'Native filesystem copy/move failed.' );
}
WP_CLI::success( 'Filesystem abilities passed real WordPress smoke tests.' );
