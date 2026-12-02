<?php
/**
 * Sandboxed filesystem abilities tests.
 *
 * @package WordPress_Abilities_Bridge
 */

use WP_Ability\Filesystem_Abilities;

/**
 * Validate WordPress authorization and filesystem containment.
 */
class FilesystemAbilitiesTest extends WP_UnitTestCase {
	/**
	 * Fixture path.
	 *
	 * @var string
	 */
	private $fixture;

	/**
	 * Root policy callback.
	 *
	 * @var callable
	 */
	private $roots_filter;

	/**
	 * Subject under test.
	 *
	 * @var Filesystem_Abilities
	 */
	private $filesystem;

	/** Prepare a temporary root and administrator. */
	public function setUp(): void {
		parent::setUp();
		$this->fixture = trailingslashit( WP_CONTENT_DIR ) . 'filesystem-test-' . wp_generate_password( 10, false );
		wp_mkdir_p( $this->fixture );
		$fixture = $this->fixture;
		$this->roots_filter = static function ( $uploads ) use ( $fixture ) {
			$uploads['basedir'] = $fixture;
			$uploads['path'] = $fixture;
			return $uploads;
		};
		add_filter( 'upload_dir', $this->roots_filter );
		$this->filesystem = new Filesystem_Abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Remove test-only temporary files. */
	public function tearDown(): void {
		remove_filter( 'upload_dir', $this->roots_filter );
		if ( is_dir( $this->fixture ) ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $this->fixture, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $iterator as $child ) {
				if ( $child->isDir() && ! $child->isLink() ) {
					rmdir( $child->getPathname() );
				} else {
					unlink( $child->getPathname() );
				}
			}
			rmdir( $this->fixture );
		}
		parent::tearDown();
	}

	/** Names and structured output schemas are available. */
	public function test_registered_surface(): void {
		foreach ( array( 'roots', 'list', 'stat', 'usage', 'read', 'mkdir', 'write', 'move', 'copy' ) as $suffix ) {
			$name = 'wordpress/filesystem-' . $suffix;
			$this->assertNotNull( wp_get_ability( $name ), $name );
			$this->assertArrayHasKey( 'roots', wp_get_ability( $name )->get_output_schema()['properties'] );
		}
	}

	/** Policy and ability callback authorization are separate from path validation. */
	public function test_permissions_and_roots(): void {
		$this->assertTrue( $this->filesystem->can_read() );
		$this->assertTrue( $this->filesystem->can_write() );
		$roots = $this->filesystem->roots_list()['roots'];
		$this->assertSame( array( 'site', 'content', 'uploads' ), array_column( $roots, 'root' ) );
		$this->assertFalse( $roots[0]['writable_policy'] );
		$this->assertTrue( $roots[1]['writable_policy'] );
		$this->assertTrue( $roots[2]['writable_policy'] );
		$this->assertSame( $this->fixture, $roots[2]['base'] );
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'site',
					'path'    => 'no.txt',
					'content' => 'x',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->move_file(
				array(
					'source_root'      => 'site',
					'source_path'      => 'a.txt',
					'destination_root' => 'uploads',
					'destination_path' => 'b.txt',
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->filesystem->can_read() );
		$this->assertFalse( $this->filesystem->can_write() );
		$this->assertWPError( wp_get_ability( 'wordpress/filesystem-list' )->execute( array( 'root' => 'uploads' ) ) );
	}

	/** Exercise disk IO through the actual registered ability. */
	public function test_file_roundtrip_with_native_ability(): void {
		$write = wp_get_ability( 'wordpress/filesystem-write' )->execute(
			array(
				'root'    => 'uploads',
				'path'    => 'one.txt',
				'content' => 'Hello scoped files',
			)
		);
		$this->assertIsArray( $write );
		$this->assertTrue( $write['written'] );
		$this->assertSame( 18, $write['bytes'] );
		$stat = $this->filesystem->stat(
			array(
				'root' => 'uploads',
				'path' => 'one.txt',
			)
		);
		$this->assertSame( 18, $stat['entry']['size_bytes'] );
		$list = $this->filesystem->files_list(
			array(
				'root'  => 'uploads',
				'limit' => 1,
			)
		);
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'one.txt', $list['entries'][0]['name'] );
		$this->assertNull( $list['next_offset'] );
		$usage = $this->filesystem->usage( array( 'root' => 'uploads' ) );
		$this->assertSame( 18, $usage['total_bytes'] );
		$this->assertSame( 1, $usage['files'] );
		$this->assertTrue( $usage['complete'] );
		$read = wp_get_ability( 'wordpress/filesystem-read' )->execute(
			array(
				'root'      => 'uploads',
				'path'      => 'one.txt',
				'offset'    => 6,
				'max_bytes' => 6,
			)
		);
		$this->assertSame( 'scoped', $read['content'] );
		$this->assertSame( 12, $read['next_offset'] );
	}

	/** Repeated writes and copies reject target collisions by default. */
	public function test_copy_move_and_explicit_overwrite(): void {
		$first = array(
			'root'    => 'uploads',
			'path'    => 'first.txt',
			'content' => 'old',
		);
		$this->assertTrue( $this->filesystem->write_file( $first )['written'] );
		$this->assertWPError( $this->filesystem->write_file( $first ) );
		$replace = $this->filesystem->write_file(
			array_merge(
				$first,
				array(
					'overwrite' => true,
					'content'   => 'new',
				)
			)
		);
		$this->assertTrue( $replace['written'] );
		$copy = array(
			'source_root'      => 'uploads',
			'source_path'      => 'first.txt',
			'destination_root' => 'uploads',
			'destination_path' => 'copy.txt',
		);
		$this->assertTrue( $this->filesystem->copy_file( $copy )['copied'] );
		$this->assertWPError( $this->filesystem->copy_file( $copy ) );
		$move = array(
			'source_root'      => 'uploads',
			'source_path'      => 'copy.txt',
			'destination_root' => 'uploads',
			'destination_path' => 'moved.txt',
		);
		$this->assertTrue( $this->filesystem->move_file( $move )['moved'] );
		$this->assertFileDoesNotExist( $this->fixture . '/copy.txt' );
		$this->assertSame( 'new', file_get_contents( $this->fixture . '/moved.txt' ) );
		$this->assertWPError(
			$this->filesystem->move_file(
				array_merge(
					$move,
					array(
						'source_root' => 'site',
						'source_path' => 'first.txt',
					)
				)
			)
		);
	}

	/** Any arbitrary content folder is reachable without a plugin-specific root or filter. */
	public function test_generic_content_folder_and_code_protection(): void {
		$folder = basename( $this->fixture );
		$written = $this->filesystem->write_file(
			array(
				'root'    => 'content',
				'path'    => $folder . '/portable.json',
				'content' => '{"generic":true}',
			)
		);
		$this->assertTrue( $written['written'] );
		$this->assertSame(
			'{"generic":true}',
			$this->filesystem->read_file(
				array(
					'root' => 'content',
					'path' => $folder . '/portable.json',
				)
			)['content']
		);
		$plugin_base = realpath( WP_PLUGIN_DIR );
		$content_base = realpath( WP_CONTENT_DIR );
		if ( false !== $plugin_base && false !== $content_base && 0 === strpos( $plugin_base, $content_base . '/' ) ) {
			$relative = ltrim( substr( $plugin_base, strlen( $content_base ) ), '/' ) . '/cannot-write.json';
			$this->assertWPError(
				$this->filesystem->write_file(
					array(
						'root'    => 'content',
						'path'    => $relative,
						'content' => '{}',
					)
				)
			);
		}
	}

	/** Reject traversal, hidden paths, executable code and symlink escapes. */
	public function test_path_hardening(): void {
		$paths = array( '../wp-config.php', '/etc/passwd', 'nested/../../secret.txt', '.env', 'notes.php', 'x.phtml', 'a%2fb.txt', 'x\\secret.txt' );
		foreach ( $paths as $path ) {
			$result = $this->filesystem->write_file(
				array(
					'root'    => 'uploads',
					'path'    => $path,
					'content' => 'data',
				)
			);
			$this->assertWPError( $result, $path );
		}
		$this->assertWPError(
			$this->filesystem->read_file(
				array(
					'root' => 'site',
					'path' => 'wp-config.php',
				)
			)
		);
		$this->assertWPError( $this->filesystem->files_list( array( 'root' => 'bogus' ) ) );
		file_put_contents( $this->fixture . '/safe.txt', 'safe' );
		symlink( dirname( $this->fixture ), $this->fixture . '/outside' );
		$this->assertWPError(
			$this->filesystem->stat(
				array(
					'root' => 'uploads',
					'path' => 'outside',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->read_file(
				array(
					'root' => 'uploads',
					'path' => 'outside/safe.txt',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'uploads',
					'path'    => 'outside/bad.txt',
					'content' => 'bad',
				)
			)
		);
	}

	/** Partial directory scans and chunk bounds are explicit. */
	public function test_bounded_scan_and_read(): void {
		$this->assertTrue(
			$this->filesystem->make_directory(
				array(
					'root' => 'uploads',
					'path' => 'subdir',
				)
			)['created']
		);
		$this->filesystem->write_file(
			array(
				'root'    => 'uploads',
				'path'    => 'subdir/a.txt',
				'content' => 'ABC',
			)
		);
		$this->filesystem->write_file(
			array(
				'root'    => 'uploads',
				'path'    => 'one.txt',
				'content' => '012345',
			)
		);
		$partial = $this->filesystem->usage(
			array(
				'root'      => 'uploads',
				'max_depth' => 0,
			)
		);
		$this->assertFalse( $partial['complete'] );
		$limited = $this->filesystem->usage(
			array(
				'root'        => 'uploads',
				'max_entries' => 1,
			)
		);
		$this->assertFalse( $limited['complete'] );
		$read = $this->filesystem->read_file(
			array(
				'root'      => 'uploads',
				'path'      => 'one.txt',
				'offset'    => 0,
				'max_bytes' => 3,
				'encoding'  => 'base64',
			)
		);
		$this->assertSame( 'MDEy', $read['content'] );
		$this->assertSame( 3, $read['next_offset'] );
		$this->assertWPError(
			$this->filesystem->read_file(
				array(
					'root'   => 'uploads',
					'path'   => 'one.txt',
					'offset' => 99,
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'uploads',
					'path'    => 'large.txt',
					'content' => str_repeat( 'a', 262145 ),
				)
			)
		);
	}
}
