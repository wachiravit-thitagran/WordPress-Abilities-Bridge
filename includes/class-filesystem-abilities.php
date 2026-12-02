<?php
/**
 * Sandboxed, capability-checked file operations for WordPress administrators.
 *
 * @package WordPress_Abilities_Bridge
 */

namespace WP_Ability;

defined( 'ABSPATH' ) || exit;

/**
 * Portable WordPress filesystem inspection and bounded data-file operations.
 *
 * Roots are computed from WordPress runtime paths, with no plugin-specific folders.
 * No arbitrary absolute paths, symlink traversal, executable writes, or deletes.
 */
final class Filesystem_Abilities extends Domain_Abilities_Base {
	const READ_LIMIT  = 131072;
	const WRITE_LIMIT = 262144;
	const COPY_LIMIT  = 10485760;
	const SCAN_LIMIT  = 10000;

	/**
	 * Register filesystem hooks.
	 *
	 * @return void
	 */
	public function __construct() {
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/** Register all scoped file operations. */
	public function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$path  = array(
			'type'    => 'string',
			'default' => '',
		);
		$root  = array(
			'type'      => 'string',
			'minLength' => 1,
		);
		$base  = array(
			'type'                 => 'object',
			'properties'           => array(
				'root' => $root,
				'path' => $path,
			),
			'required'             => array( 'root' ),
			'additionalProperties' => false,
		);
		$dest  = array(
			'type'                 => 'object',
			'properties'           => array(
				'source_root'      => $root,
				'source_path'      => array(
					'type'      => 'string',
					'minLength' => 1,
				),
				'destination_root' => $root,
				'destination_path' => array(
					'type'      => 'string',
					'minLength' => 1,
				),
				'overwrite'        => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			'required'             => array( 'source_root', 'source_path', 'destination_root', 'destination_path' ),
			'additionalProperties' => false,
		);
		$read  = array( $this, 'can_read' );
		$write = array( $this, 'can_write' );

		$this->register( 'wordpress/filesystem-roots', __( 'List File Roots', 'wp-ability' ), __( 'Lists portable WordPress filesystem scopes and their read/write policies; no custom root setup required.', 'wp-ability' ), $this->empty_schema(), array( $this, 'roots_list' ), $read, true, false, true );
		$this->register( 'wordpress/filesystem-stat', __( 'Inspect File Metadata', 'wp-ability' ), __( 'Returns file or folder size and modification time within a scoped root.', 'wp-ability' ), $base, array( $this, 'stat' ), $read, true, false, true );
		$this->register(
			'wordpress/filesystem-list',
			__( 'List Files', 'wp-ability' ),
			__( 'Lists bounded directory entries with size and modification time; symlinks are never followed.', 'wp-ability' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'root'   => $root,
					'path'   => $path,
					'offset' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'limit'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 200,
						'default' => 100,
					),
				),
				'required'             => array( 'root' ),
				'additionalProperties' => false,
			),
			array( $this, 'files_list' ),
			$read,
			true,
			false,
			true
		);
		$this->register(
			'wordpress/filesystem-usage',
			__( 'Measure Directory Usage', 'wp-ability' ),
			__( 'Scans directory sizes with depth and entry limits; reports incomplete scans and never follows symlinks.', 'wp-ability' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'root'        => $root,
					'path'        => $path,
					'max_depth'   => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 12,
						'default' => 5,
					),
					'max_entries' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::SCAN_LIMIT,
						'default' => 5000,
					),
				),
				'required'             => array( 'root' ),
				'additionalProperties' => false,
			),
			array( $this, 'usage' ),
			$read,
			true,
			false,
			true
		);
		$this->register(
			'wordpress/filesystem-read',
			__( 'Read File Chunk', 'wp-ability' ),
			__( 'Reads a bounded chunk of allowed text or image content from a scoped root; secrets and executable files are excluded.', 'wp-ability' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'root'      => $root,
					'path'      => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'offset'    => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'max_bytes' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::READ_LIMIT,
						'default' => 65536,
					),
					'encoding'  => array(
						'type'    => 'string',
						'enum'    => array( 'utf8', 'base64' ),
						'default' => 'utf8',
					),
				),
				'required'             => array( 'root', 'path' ),
				'additionalProperties' => false,
			),
			array( $this, 'read_file' ),
			$read,
			true,
			false,
			true
		);
		$this->register(
			'wordpress/filesystem-mkdir',
			__( 'Create Private Directory', 'wp-ability' ),
			__( 'Creates one directory in a standard writable WordPress data scope without symlink traversal.', 'wp-ability' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'root' => $root,
					'path' => array(
						'type'      => 'string',
						'minLength' => 1,
					),
				),
				'required'             => array( 'root', 'path' ),
				'additionalProperties' => false,
			),
			array( $this, 'make_directory' ),
			$write,
			false,
			false,
			false
		);
		$this->register(
			'wordpress/filesystem-write',
			__( 'Write Private File', 'wp-ability' ),
			__( 'Atomically writes bounded data files in WordPress content or uploads; WordPress code directories are protected.', 'wp-ability' ),
			array(
				'type'                 => 'object',
				'properties'           => array(
					'root'      => $root,
					'path'      => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'content'   => array( 'type' => 'string' ),
					'encoding'  => array(
						'type'    => 'string',
						'enum'    => array( 'utf8', 'base64' ),
						'default' => 'utf8',
					),
					'overwrite' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'required'             => array( 'root', 'path', 'content' ),
				'additionalProperties' => false,
			),
			array( $this, 'write_file' ),
			$write,
			false,
			true,
			false
		);
		$this->register( 'wordpress/filesystem-copy', __( 'Copy File', 'wp-ability' ), __( 'Copies an approved data file to a writable WordPress data scope; overwrite requires opt-in.', 'wp-ability' ), $dest, array( $this, 'copy_file' ), $write, false, true, false );
		$this->register( 'wordpress/filesystem-move', __( 'Move Private File', 'wp-ability' ), __( 'Moves approved data files between writable WordPress content and uploads scopes; overwrite requires opt-in.', 'wp-ability' ), $dest, array( $this, 'move_file' ), $write, false, true, false );
	}

	/** Restrict inspection to administrators. */
	public function can_read() {
		return current_user_can( 'manage_options' );
	}

	/** All writes require both administrative and upload capabilities. */
	public function can_write() {
		return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' );
	}

	/**
	 * Discover portable scopes from the live WordPress installation.
	 *
	 * The caller selects any relative subdirectory. No plugin-specific folder
	 * names, filesystem paths, custom roots or server-side filters are needed.
	 *
	 * @return array
	 */
	private function roots() {
		$uploads = wp_upload_dir( null, false );
		return array(
			'site'    => array(
				'path'     => ABSPATH,
				'writable' => false,
			),
			'content' => array(
				'path'     => WP_CONTENT_DIR,
				'writable' => true,
			),
			'uploads' => array(
				'path'     => $uploads['basedir'],
				'writable' => true,
			),
		);
	}

	/**
	 * Protect the WordPress-managed executable code trees on any site.
	 *
	 * These paths are discovered from WordPress rather than guessed from
	 * folder names or deployment-specific configuration.
	 *
	 * @param string $path Resolved destination or source path.
	 * @return bool
	 */
	private function is_code_path( $path ) {
		$protected = array( WP_PLUGIN_DIR, get_theme_root(), WPMU_PLUGIN_DIR );
		foreach ( $protected as $directory ) {
			$base = realpath( $directory );
			if ( false !== $base && ( $path === $base || 0 === strpos( $path, $base . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Return available logical root names and their policies. */
	public function roots_list() {
		$items = array();
		foreach ( $this->roots() as $name => $config ) {
			if ( ! is_string( $name ) || ! is_array( $config ) || ! isset( $config['path'] ) || ! is_string( $config['path'] ) ) {
				continue;
			}
			$items[] = array(
				'root'            => $name,
				'base'            => $config['path'],
				'exists'          => is_dir( $config['path'] ),
				'writable_policy' => ! empty( $config['writable'] ),
			);
		}
		return array( 'roots' => $items );
	}

	/**
	 * Resolve each component individually; reject traversal, hidden paths and symlinks.
	 * Existence is checked after validating the trusted root, never via user paths.
	 *
	 * @param string $name Root key.
	 * @param string $relative Relative path (or empty for root).
	 * @param bool   $exists Must exist.
	 * @param bool   $mutate Requires write policy.
	 * @return string|\WP_Error
	 */
	private function resolve( $name, $relative, $exists = true, $mutate = false ) {
		$roots = $this->roots();
		if ( ! is_string( $name ) || ! isset( $roots[ $name ] ) || ! is_array( $roots[ $name ] ) ) {
			return new \WP_Error( 'wp_ability_filesystem_root_invalid', 'Unknown filesystem root.' );
		}
		$policy = $roots[ $name ];
		if ( empty( $policy['path'] ) || ! is_string( $policy['path'] ) ) {
			return new \WP_Error( 'wp_ability_filesystem_root_invalid', 'Filesystem root has no valid base path.' );
		}
		if ( $mutate && empty( $policy['writable'] ) ) {
			return new \WP_Error( 'wp_ability_filesystem_readonly', 'This filesystem root is read-only.' );
		}
		// WordPress may not create the uploads directory until first use.
		// Initialize only its WordPress-derived base when a mutation is requested.
		if ( $mutate && 'uploads' === $name && ! is_dir( $policy['path'] ) && ! is_link( $policy['path'] ) ) {
			wp_mkdir_p( $policy['path'] );
		}
		// Trusted WordPress constants may legitimately resolve through a symlink.
		$real_base = realpath( untrailingslashit( $policy['path'] ) );
		if ( false === $real_base || ! is_dir( $real_base ) ) {
			return new \WP_Error( 'wp_ability_filesystem_root_missing', 'Filesystem root is unavailable.' );
		}
		if ( ! is_string( $relative ) || strlen( $relative ) > 1024 ||
			false !== strpos( $relative, '\\' ) || false !== strpos( $relative, "\0" ) ||
			( '' !== $relative && '/' === $relative[0] )
		) {
			return new \WP_Error( 'wp_ability_filesystem_path_invalid', 'Expected a bounded relative path.' );
		}
		$parts = '' === $relative ? array() : explode( '/', $relative );
		if ( count( $parts ) > 24 ) {
			return new \WP_Error( 'wp_ability_filesystem_path_invalid', 'Too many path components.' );
		}
		$walk = $real_base;
		foreach ( $parts as $piece ) {
			if ( '' === $piece || '.' === $piece || '..' === $piece || '.' === $piece[0] ||
				false !== strpos( $piece, '%' ) || preg_match( '/[\x00-\x1F\x7F]/', $piece )
			) {
				return new \WP_Error( 'wp_ability_filesystem_path_invalid', 'Hidden paths and traversal are disallowed.' );
			}
			$walk .= '/' . $piece;
			if ( is_link( $walk ) ) {
				return new \WP_Error( 'wp_ability_filesystem_symlink', 'Symlinks cannot be traversed.' );
			}
			if ( file_exists( $walk ) ) {
				$resolved = realpath( $walk );
				if ( false === $resolved || ( $resolved !== $real_base && 0 !== strpos( $resolved, $real_base . '/' ) ) ) {
					return new \WP_Error( 'wp_ability_filesystem_escape', 'Path escapes its filesystem root.' );
				}
			}
		}
		if ( $mutate && $this->is_code_path( $walk ) ) {
			return new \WP_Error( 'wp_ability_filesystem_code_protected', 'WordPress-managed code directories are not writable through this ability.' );
		}
		if ( $exists && ! file_exists( $walk ) ) {
			return new \WP_Error( 'wp_ability_filesystem_missing', 'File or directory does not exist.' );
		}
		return $walk;
	}

	/** Explicit content extensions: never expose PHP, configuration or backup archive bytes. */
	/**
	 * Verify a file extension is approved.
	 *
	 * @param string $path Absolute file path.
	 * @param bool   $writing Whether this is a write operation.
	 * @return bool
	 */
	private function content_allowed( $path, $writing = false ) {
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$allowed   = array( 'txt', 'md', 'log', 'json', 'csv', 'yaml', 'yml' );
		if ( ! $writing ) {
			$allowed = array_merge( $allowed, array( 'xml', 'css', 'js', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'pdf' ) );
		}
		return in_array( $extension, $allowed, true );
	}

	/** Metadata without following symlinks. */
	/**
	 * Read file metadata without following links.
	 *
	 * @param string $file Absolute file path.
	 * @param string $name Entry name.
	 * @return array
	 */
	private function metadata( $file, $name ) {
		$type = is_link( $file ) ? 'symlink' : ( is_dir( $file ) ? 'directory' : 'file' );
		return array(
			'name'          => $name,
			'type'          => $type,
			'size_bytes'    => 'file' === $type ? (int) @filesize( $file ) : 0, // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			'modified_unix' => (int) @filemtime( $file ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		);
	}

	/**
	 * Inspect file or directory metadata.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function stat( array $input ) {
		$relative = isset( $input['path'] ) ? $input['path'] : '';
		$file     = $this->resolve( $input['root'], $relative );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		return array(
			'root'  => $input['root'],
			'path'  => $relative,
			'entry' => $this->metadata( $file, basename( $file ) ),
		);
	}

	/**
	 * List paginated directory entries.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function files_list( array $input ) {
		$path = isset( $input['path'] ) ? $input['path'] : '';
		$dir  = $this->resolve( $input['root'], $path );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'wp_ability_filesystem_not_directory', 'Expected a directory.' );
		}
		$offset = isset( $input['offset'] ) ? max( 0, (int) $input['offset'] ) : 0;
		$limit  = isset( $input['limit'] ) ? min( 200, max( 1, (int) $input['limit'] ) ) : 100;
		$names  = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $names ) {
			return new \WP_Error( 'wp_ability_filesystem_unreadable', 'Unable to list this directory.' );
		}
		$names = array_values(
			array_filter(
				$names,
				static function ( $item ) {
					return '' !== $item && '.' !== $item[0];
				}
			)
		);
		$total = count( $names );
		$files = array();
		foreach ( array_slice( $names, $offset, $limit ) as $name ) {
			$files[] = $this->metadata( $dir . '/' . $name, $name );
		}
		return array(
			'root'        => $input['root'],
			'path'        => $path,
			'entries'     => $files,
			'total'       => $total,
			'next_offset' => $offset + count( $files ) < $total ? $offset + count( $files ) : null,
		);
	}

	/**
	 * Scan disk usage with strict bounds.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function usage( array $input ) {
		$path = isset( $input['path'] ) ? $input['path'] : '';
		$dir  = $this->resolve( $input['root'], $path );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_dir( $dir ) ) {
			return new \WP_Error( 'wp_ability_filesystem_not_directory', 'Expected a directory.' );
		}
		$depth    = isset( $input['max_depth'] ) ? min( 12, max( 0, (int) $input['max_depth'] ) ) : 5;
		$limit    = isset( $input['max_entries'] ) ? min( self::SCAN_LIMIT, max( 1, (int) $input['max_entries'] ) ) : 5000;
		$queue    = array( array( $dir, 0 ) );
		$bytes    = 0;
		$count    = 0;
		$folders  = 0;
		$files    = 0;
		$skipped  = 0;
		$complete = true;
		$start    = microtime( true );
		while ( $queue ) {
			$frame = array_shift( $queue );
			$names = @scandir( $frame[0] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $names ) {
				++$skipped;
				$complete = false;
				continue;
			}
			foreach ( $names as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				if ( $count >= $limit || ( microtime( true ) - $start ) > 5 ) {
					$complete = false;
					break 2;
				}
				++$count;
				$child = $frame[0] . '/' . $name;
				if ( is_link( $child ) ) {
					++$skipped;
				} elseif ( is_dir( $child ) ) {
					++$folders;
					if ( $frame[1] < $depth ) {
						$queue[] = array( $child, $frame[1] + 1 );
					} else {
						$complete = false;
					}
				} elseif ( is_file( $child ) ) {
					++$files;
					$bytes += max( 0, (int) @filesize( $child ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}
		return array(
			'root'            => $input['root'],
			'path'            => $path,
			'total_bytes'     => $bytes,
			'files'           => $files,
			'directories'     => $folders,
			'scanned_entries' => $count,
			'skipped'         => $skipped,
			'complete'        => $complete,
		);
	}

	/**
	 * Read bounded file contents.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function read_file( array $input ) {
		$file = $this->resolve( $input['root'], $input['path'] );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! is_file( $file ) || ! $this->content_allowed( $file ) ) {
			return new \WP_Error( 'wp_ability_filesystem_content_denied', 'This file type cannot be read.' );
		}
		$offset   = isset( $input['offset'] ) ? max( 0, (int) $input['offset'] ) : 0;
		$limit    = isset( $input['max_bytes'] ) ? min( self::READ_LIMIT, max( 1, (int) $input['max_bytes'] ) ) : 65536;
		$encoding = isset( $input['encoding'] ) ? $input['encoding'] : 'utf8';
		$size     = (int) filesize( $file );
		if ( $offset > $size ) {
			return new \WP_Error( 'wp_ability_filesystem_offset_invalid', 'Read offset exceeds file size.' );
		}
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $handle ) {
			return new \WP_Error( 'wp_ability_filesystem_unreadable', 'Cannot open file for reading.' );
		}
		$seek = fseek( $handle, $offset );
		$data = 0 === $seek ? fread( $handle, $limit ) : false;
		fclose( $handle );
		if ( false === $data ) {
			return new \WP_Error( 'wp_ability_filesystem_unreadable', 'Unable to read file.' );
		}
		$next    = $offset + strlen( $data );
		$encoded = 'base64' === $encoding ? base64_encode( $data ) : wp_check_invalid_utf8( $data, true );
		if ( 'utf8' === $encoding && $encoded !== $data ) {
			return new \WP_Error( 'wp_ability_filesystem_encoding_invalid', 'Use base64 for binary or non-UTF-8 content.' );
		}
		return array(
			'root'        => $input['root'],
			'path'        => $input['path'],
			'content'     => $encoded,
			'encoding'    => $encoding,
			'total_bytes' => $size,
			'bytes_read'  => strlen( $data ),
			'next_offset' => $next < $size ? $next : null,
		);
	}

	/**
	 * Create a private directory.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function make_directory( array $input ) {
		$dir = $this->resolve( $input['root'], $input['path'], false, true );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( file_exists( $dir ) || ! is_dir( dirname( $dir ) ) || ! @mkdir( $dir, 0700 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new \WP_Error( 'wp_ability_filesystem_mkdir_failed', 'The new directory must not exist and its parent must be writable.' );
		}
		return array(
			'created' => true,
			'root'    => $input['root'],
			'path'    => $input['path'],
		);
	}

	/** Finalize a temporary file in the same directory. */
	/**
	 * Install a temporary file atomically.
	 *
	 * @param string $temp Temporary file path.
	 * @param string $target Destination file path.
	 * @param bool   $overwrite Replace existing destination.
	 * @return true|\WP_Error
	 */
	private function install_temp( $temp, $target, $overwrite ) {
		if ( file_exists( $target ) && ! $overwrite ) {
			return new \WP_Error( 'wp_ability_filesystem_exists', 'Destination exists; overwrite is disabled.' );
		}
		if ( $overwrite ? ! @rename( $temp, $target ) : ! @link( $temp, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new \WP_Error( 'wp_ability_filesystem_write_failed', 'Could not place file at destination.' );
		}
		return true;
	}

	/**
	 * Write approved private file content.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function write_file( array $input ) {
		$target = $this->resolve( $input['root'], $input['path'], false, true );
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( ! $this->content_allowed( $target, true ) || ! is_dir( dirname( $target ) ) ||
			( file_exists( $target ) && ! is_file( $target ) )
		) {
			return new \WP_Error( 'wp_ability_filesystem_content_denied', 'Only approved non-executable file types in an existing directory can be written.' );
		}
		$content = isset( $input['encoding'] ) && 'base64' === $input['encoding'] ? base64_decode( $input['content'], true ) : $input['content'];
		if ( ! is_string( $content ) || strlen( $content ) > self::WRITE_LIMIT ) {
			return new \WP_Error( 'wp_ability_filesystem_size_invalid', 'Invalid encoding or content exceeds 256 KiB.' );
		}
		$tmp = @tempnam( dirname( $target ), 'wpab-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $tmp || realpath( dirname( $tmp ) ) !== realpath( dirname( $target ) ) ) {
			if ( is_string( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return new \WP_Error( 'wp_ability_filesystem_temp_failed', 'Cannot create temporary file inside destination directory.' );
		}
		try {
			if ( strlen( $content ) !== @file_put_contents( $tmp, $content, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new \WP_Error( 'wp_ability_filesystem_write_failed', 'Cannot write temporary file.' );
			}
			$done = $this->install_temp( $tmp, $target, ! empty( $input['overwrite'] ) );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			return array(
				'written' => true,
				'root'    => $input['root'],
				'path'    => $input['path'],
				'bytes'   => strlen( $content ),
				'sha256'  => hash( 'sha256', $content ),
			);
		} finally {
			if ( file_exists( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Copy allowed content into a writable root.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function copy_file( array $input ) {
		$source = $this->resolve( $input['source_root'], $input['source_path'] );
		$target = $this->resolve( $input['destination_root'], $input['destination_path'], false, true );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( ! is_file( $source ) || ! $this->content_allowed( $source ) ||
			! $this->content_allowed( $target, true ) || filesize( $source ) > self::COPY_LIMIT ||
			! is_dir( dirname( $target ) ) || ( file_exists( $target ) && ! is_file( $target ) )
		) {
			return new \WP_Error( 'wp_ability_filesystem_copy_denied', 'Copy requires a supported file <= 10 MiB and a writable existing destination directory.' );
		}
		$tmp = @tempnam( dirname( $target ), 'wpab-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $tmp || realpath( dirname( $tmp ) ) !== realpath( dirname( $target ) ) ) {
			if ( is_string( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return new \WP_Error( 'wp_ability_filesystem_temp_failed', 'Cannot create a temporary file.' );
		}
		try {
			if ( ! @copy( $source, $tmp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new \WP_Error( 'wp_ability_filesystem_copy_failed', 'Cannot copy source content.' );
			}
			$done = $this->install_temp( $tmp, $target, ! empty( $input['overwrite'] ) );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			return array(
				'copied' => true,
				'bytes'  => (int) filesize( $target ),
			);
		} finally {
			if ( file_exists( $tmp ) ) {
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Move a file between writable roots.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 */
	public function move_file( array $input ) {
		$source = $this->resolve( $input['source_root'], $input['source_path'], true, true );
		$target = $this->resolve( $input['destination_root'], $input['destination_path'], false, true );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( is_wp_error( $target ) ) {
			return $target;
		}
		if ( $source === $target || ! is_file( $source ) ||
			! $this->content_allowed( $source, true ) || ! $this->content_allowed( $target, true ) ||
			! is_dir( dirname( $target ) ) || ( file_exists( $target ) && ! is_file( $target ) )
		) {
			return new \WP_Error( 'wp_ability_filesystem_move_denied', 'Move requires distinct files in writable roots.' );
		}
		if ( file_exists( $target ) && empty( $input['overwrite'] ) ) {
			return new \WP_Error( 'wp_ability_filesystem_exists', 'Destination exists; overwrite is disabled.' );
		}
		if ( ! @rename( $source, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new \WP_Error( 'wp_ability_filesystem_move_failed', 'Unable to move the source file.' );
		}
		return array( 'moved' => true );
	}
}
