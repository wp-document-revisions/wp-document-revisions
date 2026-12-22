<?php
/**
 * Tests that /wp/v2/media collection counts don't reveal document files (GHSA-98p7-x7f9-3w8j).
 *
 * @package WP_Document_Revisions
 */

/**
 * Media query oracle tests.
 *
 * Named with a zz- prefix so it runs after the order-dependent count tests.
 */
class Test_WP_Document_Revisions_Zz_Media_Query_Oracle extends Test_Common_WPDR {

	/**
	 * Private document owned by the admin.
	 *
	 * @var integer
	 */
	private static $doc;

	/**
	 * Attachment of the private document.
	 *
	 * @var integer
	 */
	private static $attach;

	/**
	 * Admin user id.
	 *
	 * @var integer
	 */
	private static $admin;

	/**
	 * Author user id.
	 *
	 * @var integer
	 */
	private static $author;

	// phpcs:disable
	/**
	 * Set up common data before tests.
	 *
	 * @param WP_UnitTest_Factory $factory.
	 * @return void.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		// phpcs:enable
		global $wpdr;
		$wpdr->register_cpt();
		$wpdr->add_caps();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		self::$admin  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$author = $factory->user->create( array( 'role' => 'author' ) );

		self::$doc = $factory->post->create(
			array(
				'post_title'   => 'Private',
				'post_status'  => 'private',
				'post_author'  => self::$admin,
				'post_type'    => 'document',
				'post_content' => '',
			)
		);
		self::add_document_attachment( $factory, self::$doc, self::$test_file );
		self::$attach = $wpdr->get_document( self::$doc )->ID;
	}

	/**
	 * Delete the posts.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_post( self::$attach, true );
		wp_delete_post( self::$doc, true );
	}

	/**
	 * Re-adds the media query filters: the harness restores the hooks saved at the
	 * first test, which predate the shared $wpdr_mr instance.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdr_mr;
		add_filter( 'rest_attachment_query', array( $wpdr_mr, 'flag_media_query' ) );
		add_filter( 'posts_where', array( $wpdr_mr, 'hide_document_files_from_media_query' ), 10, 2 );
	}

	/**
	 * Runs a media collection request and returns its X-WP-Total header.
	 *
	 * @param string               $method GET or HEAD.
	 * @param array<string, mixed> $params query parameters.
	 * @return int
	 */
	private function media_total( string $method, array $params ): int {
		$request = new WP_REST_Request( $method, '/wp/v2/media' );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), 'Media collection should answer' );

		return (int) $response->get_headers()['X-WP-Total'];
	}

	/**
	 * Part of the stored (hashed) file name of the document's attachment.
	 *
	 * @return string
	 */
	private function stored_name_fragment(): string {
		$file = (string) get_post_meta( self::$attach, '_wp_attached_file', true );
		$this->assertNotSame( '', $file, 'Attachment has a stored file' );

		return substr( pathinfo( $file, PATHINFO_FILENAME ), 0, 8 );
	}

	/**
	 * Filters that would let an anonymous visitor confirm a match.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function probes(): array {
		return array(
			'search'  => array( 'search' => $this->stored_name_fragment() ),
			'slug'    => array( 'slug' => get_post_field( 'post_name', self::$attach ) ),
			'include' => array( 'include' => array( self::$attach ) ),
			'parent'  => array( 'parent' => array( self::$doc ) ),
			'author'  => array( 'author' => array( self::$admin ) ),
		);
	}

	/**
	 * The reported attack: anonymous probes see no count for a private document's file.
	 */
	public function test_anonymous_probes_count_nothing() {
		wp_set_current_user( 0 );
		foreach ( $this->probes() as $name => $params ) {
			$this->assertSame( 0, $this->media_total( 'GET', $params ), "GET {$name} leaks a count" );
			$this->assertSame( 0, $this->media_total( 'HEAD', $params ), "HEAD {$name} leaks a count" );
		}
	}

	/**
	 * Authors can't edit others' documents, so they can't probe them either.
	 */
	public function test_author_probes_count_nothing() {
		wp_set_current_user( self::$author );
		$this->assertTrue( current_user_can( 'edit_documents' ), 'Authors can edit their own documents' );
		$this->assertSame( 0, $this->media_total( 'GET', array( 'search' => $this->stored_name_fragment() ) ) );
	}

	/**
	 * Users who can edit every document still find its files.
	 */
	public function test_admin_still_finds_document_files() {
		wp_set_current_user( self::$admin );
		$this->assertSame( 1, $this->media_total( 'GET', array( 'search' => $this->stored_name_fragment() ) ) );
	}

	/**
	 * Media that doesn't belong to a document is still counted.
	 */
	public function test_other_media_still_counted() {
		$other = self::factory()->attachment->create(
			array(
				'post_author' => self::$admin,
				'post_title'  => 'wpdr-unrelated-media',
			)
		);
		wp_set_current_user( 0 );
		$this->assertSame( 1, $this->media_total( 'GET', array( 'search' => 'wpdr-unrelated-media' ) ) );
		wp_delete_post( $other, true );
	}

	/**
	 * Only the flagged REST query is filtered, and odd filter arguments are ignored.
	 */
	public function test_unflagged_queries_untouched() {
		global $wpdr_mr;
		$this->assertSame( 'x', $wpdr_mr->hide_document_files_from_media_query( 'x', new WP_Query() ) );
		$this->assertSame( 'x', $wpdr_mr->hide_document_files_from_media_query( 'x', null ) );
		$this->assertNull( $wpdr_mr->hide_document_files_from_media_query( null, new WP_Query() ) );
	}
}
