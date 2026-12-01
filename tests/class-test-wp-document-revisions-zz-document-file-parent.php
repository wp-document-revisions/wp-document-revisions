<?php
/**
 * Tests that a document file stays attached to its document.
 *
 * @package WP_Document_Revisions
 */

/**
 * Document file parent tests.
 *
 * Named with a zz- prefix so it runs after the order-dependent count tests.
 */
class Test_WP_Document_Revisions_Zz_Document_File_Parent extends Test_Common_WPDR {

	/**
	 * Document.
	 *
	 * @var integer
	 */
	private static $doc;

	/**
	 * Another document.
	 *
	 * @var integer
	 */
	private static $other_doc;

	/**
	 * The document's file.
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

		self::$admin = $factory->user->create( array( 'role' => 'administrator' ) );

		$args            = array(
			'post_title'   => 'Doc',
			'post_status'  => 'private',
			'post_author'  => self::$admin,
			'post_type'    => 'document',
			'post_content' => '',
		);
		self::$doc       = $factory->post->create( $args );
		self::$other_doc = $factory->post->create( $args );
		self::add_document_attachment( $factory, self::$doc, self::$test_file );
		self::$attach = $wpdr->get_document( self::$doc )->ID;
	}

	/**
	 * Delete the posts.
	 */
	public static function wpTearDownAfterClass() {
		wp_delete_post( self::$attach, true );
		wp_delete_post( self::$doc, true );
		wp_delete_post( self::$other_doc, true );
	}

	/**
	 * The file's current parent, straight from the database.
	 *
	 * @param int $attach_id attachment id.
	 */
	private function parent_of( int $attach_id ): int {
		clean_post_cache( $attach_id );
		return (int) get_post_field( 'post_parent', $attach_id, 'raw' );
	}

	/**
	 * An image attached to the document that isn't one of its files, like an old featured image.
	 */
	private function media_child(): int {
		return self::factory()->attachment->create_object(
			array(
				'file'           => 'photo.jpg',
				'post_parent'    => self::$doc,
				'post_mime_type' => 'image/jpeg',
			)
		);
	}

	/**
	 * Tells document files from media.
	 */
	public function test_is_document_file() {
		global $wpdr;
		$media = $this->media_child();
		$this->assertTrue( $wpdr->is_document_file( self::$attach, self::$doc ) );
		$this->assertFalse( $wpdr->is_document_file( $media, self::$doc ) );
		$this->assertFalse( $wpdr->is_document_file( self::$attach, 0 ) );
		wp_delete_post( $media, true );
	}

	/**
	 * Even a user who may edit the document can't detach its file through the media endpoint.
	 */
	public function test_media_endpoint_cannot_unparent_document_file() {
		wp_set_current_user( self::$admin );

		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . self::$attach );
		$request->set_body_params( array( 'post' => 0 ) );
		rest_do_request( $request );

		$this->assertSame( self::$doc, $this->parent_of( self::$attach ) );
	}

	/**
	 * A document file can't be moved to another document.
	 */
	public function test_document_file_cannot_move_to_another_post() {
		wp_update_post(
			array(
				'ID'          => self::$attach,
				'post_parent' => self::$other_doc,
			)
		);
		$this->assertSame( self::$doc, $this->parent_of( self::$attach ) );
	}

	/**
	 * Other edits to a document file still save.
	 */
	public function test_document_file_other_edits_still_save() {
		wp_update_post(
			array(
				'ID'           => self::$attach,
				'post_excerpt' => 'caption',
			)
		);
		clean_post_cache( self::$attach );
		$this->assertSame( 'caption', get_post_field( 'post_excerpt', self::$attach, 'raw' ) );
		$this->assertSame( self::$doc, $this->parent_of( self::$attach ) );
	}

	/**
	 * Media attached to a document can still be detached.
	 */
	public function test_media_child_can_be_detached() {
		$media = $this->media_child();
		wp_update_post(
			array(
				'ID'          => $media,
				'post_parent' => 0,
			)
		);
		$this->assertSame( 0, $this->parent_of( $media ) );
		wp_delete_post( $media, true );
	}

	/**
	 * An unattached file can still be attached to a document.
	 */
	public function test_unattached_file_can_be_attached() {
		$file = self::factory()->attachment->create_object( array( 'file' => 'report.pdf' ) );
		wp_update_post(
			array(
				'ID'          => $file,
				'post_parent' => self::$doc,
			)
		);
		$this->assertSame( self::$doc, $this->parent_of( $file ) );
		wp_delete_post( $file, true );
	}

	/**
	 * The Media Library's Detach action changes the parent with direct SQL; the file is re-attached.
	 */
	public function test_media_library_detach_is_undone() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_parent' => 0 ), array( 'ID' => self::$attach ) );
		do_action( 'wp_media_attach_action', 'detach', self::$attach, self::$doc );
		$this->assertSame( self::$doc, $this->parent_of( self::$attach ) );
	}

	/**
	 * The Media Library's Attach action can't move a document's file to another post.
	 */
	public function test_media_library_attach_elsewhere_is_undone() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_parent' => self::$other_doc ), array( 'ID' => self::$attach ) );
		do_action( 'wp_media_attach_action', 'attach', self::$attach, self::$other_doc );
		$this->assertSame( self::$doc, $this->parent_of( self::$attach ) );
	}

	/**
	 * The Media Library's Detach action still works on media attached to a document.
	 */
	public function test_media_library_detach_of_media_child_sticks() {
		global $wpdb;
		$media = $this->media_child();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->posts, array( 'post_parent' => 0 ), array( 'ID' => $media ) );
		do_action( 'wp_media_attach_action', 'detach', $media, self::$doc );
		$this->assertSame( 0, $this->parent_of( $media ) );
		wp_delete_post( $media, true );
	}
}
