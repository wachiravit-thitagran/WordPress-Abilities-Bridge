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
		$fixture            = $this->fixture;
		$this->roots_filter = static function ( $roots ) use ( $fixture ) {
			$roots['workspace'] = array(
				'path'     => $fixture,
				'writable' => true,
			);
			$roots['updraft']   = array(
				'path'     => $fixture,
				'writable' => false,
			);
			return $roots;
		};
		add_filter( 'wp_ability_filesystem_roots', $this->roots_filter );
		$this->filesystem = new Filesystem_Abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Remove test-only temporary files. */
	public function tearDown(): void {
		remove_filter( 'wp_ability_filesystem_roots', $this->roots_filter );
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
		$this->assertContains( 'workspace', array_column( $roots, 'root' ) );
		$this->assertContains( 'updraft', array_column( $roots, 'root' ) );
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'updraft',
					'path'    => 'no.txt',
					'content' => 'x',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->move_file(
				array(
					'source_root'      => 'updraft',
					'source_path'      => 'a.txt',
					'destination_root' => 'workspace',
					'destination_path' => 'b.txt',
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( $this->filesystem->can_read() );
		$this->assertFalse( $this->filesystem->can_write() );
		$this->assertWPError( wp_get_ability( 'wordpress/filesystem-list' )->execute( array( 'root' => 'workspace' ) ) );
	}

	/** Exercise disk IO through the actual registered ability. */
	public function test_file_roundtrip_with_native_ability(): void {
		$write = wp_get_ability( 'wordpress/filesystem-write' )->execute(
			array(
				'root'    => 'workspace',
				'path'    => 'one.txt',
				'content' => 'Hello scoped files',
			)
		);
		$this->assertIsArray( $write );
		$this->assertTrue( $write['written'] );
		$this->assertSame( 18, $write['bytes'] );
		$stat = $this->filesystem->stat(
			array(
				'root' => 'workspace',
				'path' => 'one.txt',
			)
		);
		$this->assertSame( 18, $stat['entry']['size_bytes'] );
		$list = $this->filesystem->files_list(
			array(
				'root'  => 'workspace',
				'limit' => 1,
			)
		);
		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'one.txt', $list['entries'][0]['name'] );
		$this->assertNull( $list['next_offset'] );
		$usage = $this->filesystem->usage( array( 'root' => 'workspace' ) );
		$this->assertSame( 18, $usage['total_bytes'] );
		$this->assertSame( 1, $usage['files'] );
		$this->assertTrue( $usage['complete'] );
		$read = wp_get_ability( 'wordpress/filesystem-read' )->execute(
			array(
				'root'      => 'workspace',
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
			'root'    => 'workspace',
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
			'source_root'      => 'workspace',
			'source_path'      => 'first.txt',
			'destination_root' => 'workspace',
			'destination_path' => 'copy.txt',
		);
		$this->assertTrue( $this->filesystem->copy_file( $copy )['copied'] );
		$this->assertWPError( $this->filesystem->copy_file( $copy ) );
		$move = array(
			'source_root'      => 'workspace',
			'source_path'      => 'copy.txt',
			'destination_root' => 'workspace',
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
						'source_root' => 'updraft',
						'source_path' => 'first.txt',
					)
				)
			)
		);
	}

	/** Reject traversal, hidden paths, executable code and symlink escapes. */
	public function test_path_hardening(): void {
		$paths = array( '../wp-config.php', '/etc/passwd', 'nested/../../secret.txt', '.env', 'notes.php', 'x.phtml', 'a%2fb.txt', 'x\\secret.txt' );
		foreach ( $paths as $path ) {
			$result = $this->filesystem->write_file(
				array(
					'root'    => 'workspace',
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
					'root' => 'workspace',
					'path' => 'outside',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->read_file(
				array(
					'root' => 'workspace',
					'path' => 'outside/safe.txt',
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'workspace',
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
					'root' => 'workspace',
					'path' => 'subdir',
				)
			)['created']
		);
		$this->filesystem->write_file(
			array(
				'root'    => 'workspace',
				'path'    => 'subdir/a.txt',
				'content' => 'ABC',
			)
		);
		$this->filesystem->write_file(
			array(
				'root'    => 'workspace',
				'path'    => 'one.txt',
				'content' => '012345',
			)
		);
		$partial = $this->filesystem->usage(
			array(
				'root'      => 'workspace',
				'max_depth' => 0,
			)
		);
		$this->assertFalse( $partial['complete'] );
		$limited = $this->filesystem->usage(
			array(
				'root'        => 'workspace',
				'max_entries' => 1,
			)
		);
		$this->assertFalse( $limited['complete'] );
		$read = $this->filesystem->read_file(
			array(
				'root'      => 'workspace',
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
					'root'   => 'workspace',
					'path'   => 'one.txt',
					'offset' => 99,
				)
			)
		);
		$this->assertWPError(
			$this->filesystem->write_file(
				array(
					'root'    => 'workspace',
					'path'    => 'large.txt',
					'content' => str_repeat( 'a', 262145 ),
				)
			)
		);
	}
}
