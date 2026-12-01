<?php
/**
 * Tests that a document's attachment needs document capabilities to edit (GHSA-2gvq-4h79-7hpx).
 *
 * @package WP_Document_Revisions
 */

/**
 * Document attachment capability tests.
 *
 * Named with a zz- prefix so it runs after the order-dependent count tests.
 */
class Test_WP_Document_Revisions_Zz_Attachment_Caps extends Test_Common_WPDR {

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
	 * Editor user id.
	 *
	 * @var integer
	 */
	private static $editor;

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

		$admin        = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor = $factory->user->create( array( 'role' => 'editor' ) );

		self::$doc = $factory->post->create(
			array(
				'post_title'   => 'Private',
				'post_status'  => 'private',
				'post_author'  => $admin,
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
	 * Give the editor role its document capabilities back.
	 */
	public function tear_down() {
		global $wpdr;
		$wpdr->add_caps();
		parent::tear_down();
	}

	/**
	 * Take the document capabilities away from editors, as a site with custom roles might.
	 */
	private function strip_editor_document_caps() {
		$role = get_role( 'editor' );
		foreach ( array_keys( $role->capabilities ) as $cap ) {
			if ( false !== strpos( $cap, 'document' ) ) {
				$role->remove_cap( $cap );
			}
		}
		wp_set_current_user( 0 );
		wp_set_current_user( self::$editor );
		$this->assertTrue( current_user_can( 'edit_others_posts' ), 'Editor keeps generic post capabilities' );
		$this->assertFalse( current_user_can( 'edit_document', self::$doc ), 'Editor lost document capabilities' );
	}

	/**
	 * By default, an editor can still edit and delete a document's attachment.
	 */
	public function test_editor_with_document_caps_can_edit_attachment() {
		wp_set_current_user( self::$editor );
		$this->assertTrue( current_user_can( 'edit_post', self::$attach ) );
		$this->assertTrue( current_user_can( 'delete_post', self::$attach ) );
	}

	/**
	 * Without document capabilities, the generic ones don't reach the document's attachment.
	 */
	public function test_editor_without_document_caps_cannot_edit_attachment() {
		$this->strip_editor_document_caps();
		$this->assertFalse( current_user_can( 'edit_post', self::$attach ) );
		$this->assertFalse( current_user_can( 'delete_post', self::$attach ) );
	}

	/**
	 * The reported attack: unparent the attachment through core's media endpoint.
	 */
	public function test_media_endpoint_cannot_unparent_document_attachment() {
		$this->strip_editor_document_caps();

		$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . self::$attach );
		$request->set_body_params( array( 'post' => 0 ) );
		$response = rest_do_request( $request );

		$this->assertTrue( $response->is_error(), 'Unparenting should be refused' );
		$this->assertSame( 'rest_cannot_edit', $response->as_error()->get_error_code() );
		clean_post_cache( self::$attach );
		$this->assertSame( self::$doc, (int) get_post_field( 'post_parent', self::$attach ) );
	}

	/**
	 * Attachments that don't belong to a document are untouched.
	 */
	public function test_other_attachments_unaffected() {
		$this->strip_editor_document_caps();
		$other = self::factory()->attachment->create( array( 'post_author' => 1 ) );
		$this->assertTrue( current_user_can( 'edit_post', $other ) );
		wp_delete_post( $other, true );
	}
}
