<?php
/**
 * Main class for WP Document Revisions.
 *
 * @since 3.0.0
 * @package WP_Document_Revisions
 */

// direct file access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main WP_Document_Revisions class definition.
 */
class WP_Document_Revisions {
	use WP_Document_Revisions_Rewrites;
	use WP_Document_Revisions_File_Handler;
	use WP_Document_Revisions_Revisions;
	use WP_Document_Revisions_Query;

	/**
	 * Singleton instance.
	 *
	 * @var object
	 */
	public static $instance;

	/**
	 * The plugin version.
	 *
	 * Sourced from the WPDR_VERSION constant defined in the main plugin file
	 * so the version string lives in exactly one place.
	 *
	 * @var string
	 */
	public $version = WPDR_VERSION;

	/**
	 * The WP default upload directory cache.
	 *
	 * @var array<string, mixed>
	 *
	 * @since 3.2
	 */
	public static $wp_default_dir = array();

	/**
	 * The document upload directory cache.
	 *
	 * @var string | null
	 *
	 * @since 3.2
	 */
	public static $wpdr_document_dir = null;

	/**
	 * Set while resolving the default upload directory, so the document upload_dir
	 * filter doesn't apply to its own lookup.
	 *
	 * @var bool
	 *
	 * @since 5.6.0
	 */
	private static $resolving_upload_dir = false;

	/**
	 * The document admin class.
	 *
	 * @var object | null
	 *
	 * @since 3.5
	 */
	public $admin = null;

	/**
	 * Whether processing document or image directory.
	 *
	 * @var bool
	 *
	 * @since 3.2
	 */
	public static $doc_image = true;

	/**
	 * Whether a document file upload is in progress in this request.
	 *
	 * @var bool
	 *
	 * @since 5.6.0
	 */
	private static $document_upload = false;

	/**
	 * URL of the file just uploaded in this request that is not a document file (a featured
	 * image or an image for the description), or '' if none is pending.
	 *
	 * Set when WordPress has moved the file into place and used, then cleared, when its
	 * attachment record is created.
	 *
	 * @var string
	 *
	 * @since 5.8.3
	 */
	private static $media_upload_url = '';

	/**
	 * Parents of the attachments a Media Library Attach or Detach request names, read before
	 * core changes them.
	 *
	 * @var array<int, int> attachment id => parent id.
	 *
	 * @since 5.8.7
	 */
	private static $media_parents = array();

	/**
	 * Identify if processing document or image directory.
	 *
	 * @return bool
	 *
	 * @since 3.2
	 */
	public function is_doc_image(): bool {
		return self::$doc_image;
	}

	/**
	 * Taxonomy key - Workflow state or EditFlow or PublishPress statuses to use.
	 *
	 * @var string
	 *
	 * @since 3.3.0
	 */
	public static $taxonomy_key_val = 'workflow_state';

	/**
	 * Whether the default workflow states are being created.
	 *
	 * @var bool
	 */
	private static $seeding_workflow_states = false;

	/**
	 * Function to return Taxonomy key.
	 *
	 * @return string
	 *
	 * @since 3.3.0
	 */
	public static function taxonomy_key(): string {
		return self::$taxonomy_key_val;
	}

	/**
	 * Where admins can read the documentation, get support, suggest an idea or leave a review.
	 *
	 * Problems go to the WordPress.org support forum, which every WordPress.org user can post to;
	 * ideas go to GitHub Discussions, where they can be discussed and upvoted.
	 *
	 * @since 5.8.0
	 *
	 * @return array{docs: string, support: string, ideas: string, review: string}
	 */
	public static function feedback_urls(): array {
		$urls = array(
			'docs'    => 'https://wp-document-revisions.github.io/wp-document-revisions/',
			'support' => 'https://wordpress.org/support/plugin/wp-document-revisions/',
			'ideas'   => 'https://github.com/wp-document-revisions/wp-document-revisions/discussions/categories/ideas',
			'review'  => 'https://wordpress.org/support/plugin/wp-document-revisions/reviews/#new-post',
		);

		/**
		 * Filters the documentation, support, ideas and review links shown in the admin.
		 *
		 * Set a link to an empty string to hide it, e.g. on a managed site with its own help desk.
		 *
		 * @since 5.8.0
		 *
		 * @param array{docs: string, support: string, ideas: string, review: string} $urls links keyed by purpose.
		 */
		$filtered = (array) apply_filters( 'document_feedback_urls', $urls );
		foreach ( $urls as $key => $url ) {
			$urls[ $key ] = isset( $filtered[ $key ] ) && is_string( $filtered[ $key ] ) ? $filtered[ $key ] : '';
		}

		return $urls;
	}

	/**
	 * Initiates an instance of the class and adds hooks.
	 *
	 * @since 0.5
	 */
	public function __construct() {
		self::$instance = $this;

		// Kept for code that reads the static directly. The plugin itself resolves the
		// uploads directory when it's needed (default_upload_dir()), after other plugins,
		// such as S3-Uploads, have registered their upload_dir filters.
		self::$wp_default_dir = wp_upload_dir( null, true, true );

		// admin. translations need to be called on init, not plugins_loaded.
		add_action( 'plugins_loaded', array( $this, 'admin_init' ) );
		add_action( 'init', array( $this, 'i18n' ), 5 );
		add_action( 'admin_notices', array( $this, 'activation_error_notice' ) );

		// CPT/CT.
		add_action( 'init', array( $this, 'register_cpt' ) );
		add_action( 'init', array( $this, 'register_ct' ), 2000 ); // note: low priority to allow for edit flow/publishpress support.
		add_action( 'admin_init', array( $this, 'initialize_workflow_states' ) );
		add_filter( 'pre_insert_term', array( $this, 'restrict_workflow_state_insert' ), 10, 2 );
		add_filter( 'map_meta_cap', array( $this, 'map_document_attachment_caps' ), 10, 4 );

		// Abilities API (WP 6.9+).
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_ability_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );

		add_filter( 'update_post_term_count_statuses', array( $this, 'review_count_statuses' ), 30, 2 );
		add_action( 'rest_api_init', array( $this, 'filter_rest_term_counts' ) );
		add_filter( 'the_content', array( $this, 'content_filter' ), 1 );

		// filter the queries to ensure readable.
		add_action( 'pre_get_posts', array( $this, 'retrieve_documents' ) );
		add_filter( 'posts_where', array( $this, 'restrict_private_documents' ), 10, 2 );

		// rewrites and permalinks.
		/**
		 * Filter to stop direct file access to documents (specify the URL element (or trailing part) to traverse to the document directory.
		 *
		 * By default, documents can be accessed directly using a URL to the document file.
		 *
		 * To stop this, add an element to specify all or part of the URL to access the document.
		 *
		 * If you have a separate document library and you specify the access path to the library
		 * then it is safe to use.
		 *
		 * You should not use this if your document library contains files using MD5-encoded names
		 * that are not documents and that could be read directly since it creates a pattern-based rule
		 * to block access.
		 *
		 * @since 3.6
		 *
		 * @param string $pattern helps define a more specific sub-directory for no direct file access.
		 */
		if ( '' !== apply_filters( 'document_stop_file_access_pattern', '' ) ) {
			add_action( 'generate_rewrite_rules', array( $this, 'generate_rewrite_rules' ) );
			add_filter( 'mod_rewrite_rules', array( $this, 'mod_rewrite_rules' ) );
			add_action( 'admin_init', array( $this, 'refresh_access_rule' ) );
		}
		add_filter( 'rewrite_rules_array', array( $this, 'revision_rewrite' ) );
		add_filter( 'transient_rewrite_rules', array( $this, 'revision_rewrite' ) );
		add_action( 'init', array( $this, 'inject_rules' ) );
		add_filter( 'post_type_link', array( $this, 'permalink' ), 10, 3 );
		add_filter( 'post_link', array( $this, 'permalink' ), 10, 3 );
		add_filter( 'template_include', array( $this, 'serve_file' ), 10, 1 );
		add_filter( 'serve_document_auth', array( $this, 'serve_document_auth' ), 10, 3 );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'default_feed', array( $this, 'hijack_feed' ) );
		add_action( 'do_feed_revision_log', array( $this, 'do_feed_revision_log' ) );
		add_action( 'template_redirect', array( $this, 'revision_feed_auth' ) );
		add_filter( 'get_sample_permalink_html', array( $this, 'sample_permalink_html_filter' ), 10, 5 );
		add_filter( 'wp_get_attachment_url', array( $this, 'attachment_url_filter' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'image_downsize' ), 10, 3 );
		add_filter( 'document_path', array( $this, 'wamp_document_path_filter' ), 9, 1 );
		add_filter( 'redirect_canonical', array( $this, 'redirect_canonical_filter' ), 10, 2 );
		add_filter( 'old_slug_redirect_post_id', array( $this, 'old_slug_redirect_post_id' ) );
		add_action( 'wp_ajax_sample-permalink', array( $this, 'update_post_slug_field' ), 0 );

		// RSS.
		add_filter( 'private_title_format', array( $this, 'no_title_prepend' ), 20 );
		add_filter( 'protected_title_format', array( $this, 'no_title_prepend' ), 20 );
		add_filter( 'the_title', array( $this, 'add_revision_num_to_title' ), 20, 2 );
		add_filter( 'oembed_request_post_id', array( $this, 'oembed_request_post_id' ) );

		// uploads.
		add_filter( 'attachment_link', array( $this, 'attachment_link_filter' ), 10, 2 );
		add_filter( 'get_attached_file', array( $this, 'get_attached_file_filter' ), 10, 2 );
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'filename_rewrite' ) );
		add_filter( 'wp_handle_upload', array( $this, 'rewrite_file_url' ), 10, 1 );
		// Only document files are attached to a document; other uploads made on it are not.
		add_filter( 'wp_handle_upload', array( $this, 'note_media_upload' ), PHP_INT_MAX, 1 );
		// WP 6.0+ filters attachments with wp_insert_attachment_data; 5.9 with wp_insert_post_data.
		add_filter( 'wp_insert_attachment_data', array( $this, 'unparent_media_upload' ), 10, 3 );
		add_filter( 'wp_insert_post_data', array( $this, 'unparent_media_upload' ), 10, 3 );
		// A document file stays attached to its document, whoever edits it.
		add_filter( 'wp_insert_attachment_data', array( $this, 'keep_document_file_parent' ), 20, 2 );
		add_filter( 'wp_insert_post_data', array( $this, 'keep_document_file_parent' ), 20, 2 );
		add_action( 'load-upload.php', array( $this, 'note_media_parents' ) );
		add_action( 'wp_media_attach_action', array( $this, 'restore_document_file_parent' ), 10, 2 );
		// Core checks the new parent on media upload and in the Media Library, but not on a REST update.
		add_filter( 'rest_pre_insert_attachment', array( $this, 'check_rest_media_parent' ), 10, 2 );
		// Hide slug by changing metadata name - do early in case of WPML.
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'hide_doc_attach_slug' ), 5, 3 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'end_document_upload' ), 20, 2 );
		// Document-specific upload types and size limit (after core's multisite restrictions).
		add_filter( 'upload_mimes', array( $this, 'document_upload_mimes' ), 20 );
		add_filter( 'upload_size_limit', array( $this, 'document_upload_size_limit' ), 20 );
		add_filter( 'site_option_fileupload_maxk', array( $this, 'document_fileupload_maxk' ), 20 );
		// The document directory is resolved on first use and again after switch_blog().
		add_action( 'switch_blog', array( $this, 'reset_document_upload_dir' ) );

		// locking.
		add_action( 'wp_ajax_override_lock', array( $this, 'override_lock' ) );

		// cache clean.
		add_action( 'save_post_document', array( $this, 'clear_cache' ), 20, 3 );
		add_action( 'clean_post_cache', array( $this, 'flush_revision_cache' ), 10, 2 );

		// Edit Flow or PublishPress Statuses.
		add_action( 'ef_module_options_loaded', array( $this, 'edit_flow_support' ) );
		add_action( 'pp_statuses_init', array( $this, 'publishpress_statuses_support' ), 20 );
		// always called to determine whether user has turned off workflow_state support.
		add_action( 'init', array( $this, 'disable_workflow_states' ), 1900 );

		// don't leak summary information if user can't access admin pages.
		add_filter( 'get_the_excerpt', array( $this, 'empty_excerpt_return' ), 10, 2 );

		// no next/previous navigation links (would appear on password entry page).
		add_filter( 'get_next_post_where', array( $this, 'suppress_adjacent_doc' ), 10, 5 );
		add_filter( 'get_previous_post_where', array( $this, 'suppress_adjacent_doc' ), 10, 5 );

		// block external processes from deleting revisions.
		add_filter( 'pre_delete_post', array( $this, 'possibly_delete_revision' ), 9999, 3 );

		// only allow the attachment id meta to point at an attachment of the same document.
		add_filter( 'add_post_metadata', array( $this, 'guard_attachment_meta' ), 10, 4 );
		add_filter( 'update_post_metadata', array( $this, 'guard_attachment_meta' ), 10, 4 );

		// revisions management.
		add_filter( 'wp_revisions_to_keep', array( $this, 'manage_document_revisions_limit' ), 999, 2 );

		// load front-end features (shortcode, widgets, etc.).
		// For shortcode blocks, json endpoint need to link back to front end and widget so make global.
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 
		global $wpdr_fe, $wpdr_widget;

		if ( ! $wpdr_fe ) {
			require_once __DIR__ . '/class-wp-document-revisions-front-end.php';
			$wpdr_fe = new WP_Document_Revisions_Front_End( $this );
		}
		if ( ! $wpdr_widget ) {
			require_once __DIR__ . '/class-wp-document-revisions-recently-revised-widget.php';
			$wpdr_widget = new WP_Document_Revisions_Recently_Revised_Widget();
			add_action( 'widgets_init', array( $wpdr_widget, 'wpdr_widgets_init' ) );
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 

		// load validation code.
		require_once __DIR__ . '/class-wp-document-revisions-validate-structure.php';
		new WP_Document_Revisions_Validate_Structure( $this );

		// load the document library block and shortcode.
		require_once __DIR__ . '/class-wp-document-revisions-document-library.php';
		new WP_Document_Revisions_Document_Library();

		// load email notifications.
		require_once __DIR__ . '/class-wp-document-revisions-notifications.php';
		new WP_Document_Revisions_Notifications();

		// Manage REST interface for documents (include code).
		add_action( 'rest_api_init', array( $this, 'manage_rest' ) );
	}

	/**
	 * Callback called when the plugin is initially activated
	 *
	 * Registers custom capabilities and flushes rewrite rules.
	 *
	 * @return void
	 */
	public function activation_hook(): void {
		$this->add_caps();
		// The current user's capabilities were loaded before add_caps() gave their roles the
		// document capabilities, so reload them. Otherwise the check below fails on every first
		// activation (and on every WordPress Playground boot) and shows a false warning.
		$user = wp_get_current_user();
		if ( $user->exists() ) {
			$user->get_role_caps();
		}
		flush_rewrite_rules();
		update_option( 'wpdr_db_version', '1.1' );
		if ( ! current_user_can( 'edit_documents' ) ) {
			// Unfortunately we cannot create a message directly out of the activation process, so create transient data.
			set_transient( 'wpdr_activation_issue', get_current_user_id() );
		}
	}

	/**
	 * Rewrites .htaccess once on sites that opted in to blocking direct file access.
	 *
	 * Before 5.8.6 the rule started with a slash, so it never matched in .htaccess and files
	 * stayed reachable. The fixed rule only reaches .htaccess when the rules are flushed in
	 * admin, where WordPress can write the file.
	 *
	 * @since 5.8.6
	 * @return void
	 */
	public function refresh_access_rule(): void {
		if ( version_compare( (string) get_option( 'wpdr_db_version', '1.0' ), '1.1', '>=' ) ) {
			return;
		}
		flush_rewrite_rules();
		update_option( 'wpdr_db_version', '1.1' );
	}

	/**
	 * Requires the matching document capability to edit or delete a document's attachment.
	 *
	 * WordPress checks an attachment's own author and the generic post capabilities, so without
	 * this a user who may not touch a document could still edit its file through the Media
	 * endpoints, e.g. unparent it so its details are no longer hidden.
	 *
	 * @since 5.8.6
	 *
	 * @param string[] $caps    Primitive capabilities required.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User ID.
	 * @param mixed[]  $args    Arguments; the post ID first.
	 * @return string[]
	 */
	public function map_document_attachment_caps( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'edit_post', 'delete_post' ), true ) || empty( $args[0] ) ) {
			return $caps;
		}
		$attachment = get_post( (int) $args[0] );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! $attachment->post_parent || 'document' !== get_post_type( $attachment->post_parent ) ) {
			return $caps;
		}
		return array_values( array_unique( array_merge( $caps, map_meta_cap( $cap, $user_id, $attachment->post_parent ) ) ) );
	}

	/**
	 * Callback called when the plugin is deactivated.
	 *
	 * Flushes rewrite rules to remove document-specific URL rules.
	 *
	 * @since 3.9.1
	 * @return void
	 */
	public function deactivation_hook(): void {
		flush_rewrite_rules();
	}

	/**
	 * Whether to register the plugin's abilities (and their category) with the Abilities API.
	 *
	 * @since 5.6.0
	 * @return bool
	 */
	private function register_abilities_enabled(): bool {
		/**
		 * Filters whether to register WP Document Revisions' abilities with the Abilities API.
		 *
		 * Return false to keep documents out of the Abilities API entirely, including its
		 * REST endpoints and any MCP adapter.
		 *
		 * @since 5.6.0
		 *
		 * @param bool $register Whether to register the abilities. Default true.
		 */
		return (bool) apply_filters( 'document_register_abilities', true );
	}

	/**
	 * Whether the classic document edit screen shows the Document Description editor.
	 *
	 * @since 5.6.0
	 * @return bool
	 */
	public function show_description_editor(): bool {
		/**
		 * Filters whether to show the Document Description editor on the classic edit screen.
		 *
		 * Return false for sites that don't use document descriptions. Existing
		 * descriptions are kept. Has no effect in block editor mode, which needs the editor.
		 *
		 * @since 5.6.0
		 *
		 * @param bool $show Whether to show the editor. Default true.
		 */
		return (bool) apply_filters( 'document_show_description_editor', true );
	}

	/**
	 * Registers the document ability category for the Abilities API.
	 *
	 * @since 3.9.1
	 * @return void
	 */
	public function register_ability_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) || ! $this->register_abilities_enabled() ) {
			return;
		}

		wp_register_ability_category(
			'wp-document-revisions',
			array(
				'label'       => __( 'Documents', 'wp-document-revisions' ),
				// Core requires a description; without it the category (and therefore every
				// ability assigned to it) fails to register on WordPress 6.9+.
				'description' => __( 'Read and manage documents stored by WP Document Revisions.', 'wp-document-revisions' ),
			)
		);
	}

	/**
	 * Registers document abilities for the Abilities API (WP 6.9+).
	 *
	 * Exposes document operations as discoverable abilities for REST clients,
	 * AI agents, and the WordPress command palette.
	 *
	 * @since 3.9.1
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) || ! $this->register_abilities_enabled() ) {
			return;
		}

		wp_register_ability(
			'wp-document-revisions/check-document-access',
			array(
				'label'               => __( 'Check Document Access', 'wp-document-revisions' ),
				'description'         => __( 'Check whether the current user can perform a specific action on a document.', 'wp-document-revisions' ),
				'category'            => 'wp-document-revisions',
				'execute_callback'    => array( $this, 'ability_check_document_access' ),
				'permission_callback' => 'is_user_logged_in',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'document_id' => array(
							'type'        => 'integer',
							'description' => __( 'The document post ID to check access for.', 'wp-document-revisions' ),
						),
						'action'      => array(
							'type'        => 'string',
							'description' => __( 'The action to check: read, edit, delete, or publish.', 'wp-document-revisions' ),
							'enum'        => array( 'read', 'edit', 'delete', 'publish' ),
						),
					),
					'required'   => array( 'document_id', 'action' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'allowed' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the user can perform the action.', 'wp-document-revisions' ),
						),
					),
				),
				// Read-only ability; expose to REST and to the MCP Adapter (WordPress/mcp-adapter) for AI agents.
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);

		wp_register_ability(
			'wp-document-revisions/get-document-info',
			array(
				'label'               => __( 'Get Document Info', 'wp-document-revisions' ),
				'description'         => __( 'Retrieve metadata for a document including file type, revision count, and lock status.', 'wp-document-revisions' ),
				'category'            => 'wp-document-revisions',
				'execute_callback'    => array( $this, 'ability_get_document_info' ),
				'permission_callback' => function () {
					/**
					 * Filters the capability needed to use the get-document-info ability.
					 *
					 * The ability also checks read_document on the specific document.
					 *
					 * @since 5.6.0
					 *
					 * @param string $capability Capability. Default 'read_documents'.
					 */
					return current_user_can( (string) apply_filters( 'document_get_info_ability_capability', 'read_documents' ) );
				},
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'document_id' => array(
							'type'        => 'integer',
							'description' => __( 'The document post ID.', 'wp-document-revisions' ),
						),
					),
					'required'   => array( 'document_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'title'          => array( 'type' => 'string' ),
						'file_type'      => array( 'type' => 'string' ),
						'revision_count' => array( 'type' => 'integer' ),
						'locked_by'      => array( 'type' => array( 'string', 'null' ) ),
						'status'         => array( 'type' => 'string' ),
					),
				),
				// Read-only ability; expose to REST and to the MCP Adapter (WordPress/mcp-adapter) for AI agents.
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);

		wp_register_ability(
			'wp-document-revisions/get-document-revisions',
			array(
				'label'               => __( 'Get Document Revisions', 'wp-document-revisions' ),
				'description'         => __( 'Retrieve the revision history of a document.', 'wp-document-revisions' ),
				'category'            => 'wp-document-revisions',
				'execute_callback'    => array( $this, 'ability_get_document_revisions' ),
				'permission_callback' => function () {
					return current_user_can( 'read_document_revisions' );
				},
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'document_id' => array(
							'type'        => 'integer',
							'description' => __( 'The document post ID.', 'wp-document-revisions' ),
						),
					),
					'required'   => array( 'document_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'revisions' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'     => array( 'type' => 'integer' ),
									'date'   => array( 'type' => 'string' ),
									'author' => array( 'type' => 'string' ),
									'log'    => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				// Read-only ability; expose to REST and to the MCP Adapter (WordPress/mcp-adapter) for AI agents.
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);

		wp_register_ability(
			'wp-document-revisions/override-document-lock',
			array(
				'label'               => __( 'Override Document Lock', 'wp-document-revisions' ),
				'description'         => __( 'Override another user\'s lock on a document to allow editing.', 'wp-document-revisions' ),
				'category'            => 'wp-document-revisions',
				'execute_callback'    => array( $this, 'ability_override_document_lock' ),
				'permission_callback' => function () {
					return current_user_can( 'override_document_lock' );
				},
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'document_id' => array(
							'type'        => 'integer',
							'description' => __( 'The document post ID to unlock.', 'wp-document-revisions' ),
						),
					),
					'required'   => array( 'document_id' ),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'       => array( 'type' => 'boolean' ),
						'previous_lock' => array( 'type' => array( 'string', 'null' ) ),
					),
				),
				// Mutating ability: intentionally NOT exposed to MCP (read-only agent surface).
				// mcp.public => false guards against a future broad meta.public opt-in.
				'meta'                => array(
					'show_in_rest' => true,
					'mcp'          => array( 'public' => false ),
				),
			)
		);
	}

	/**
	 * Ability callback: Check if the current user can perform an action on a document.
	 *
	 * @since 3.9.1
	 * @param array<string, mixed> $input Input containing document_id and action.
	 * @return array<string, mixed> Result with 'allowed' boolean.
	 */
	public function ability_check_document_access( array $input ): array {
		$document_id = (int) $input['document_id'];
		$action      = $input['action'];
		$post        = get_post( $document_id );

		if ( ! $post || 'document' !== $post->post_type ) {
			return array( 'allowed' => false );
		}

		$cap_map = array(
			'read'    => 'read_document',
			'edit'    => 'edit_document',
			'delete'  => 'delete_document',
			'publish' => 'publish_documents',
		);

		$cap = isset( $cap_map[ $action ] ) ? $cap_map[ $action ] : 'read_document';

		// For meta caps (read/edit/delete), pass the post ID for object-level checks.
		if ( 'publish' === $action ) {
			$allowed = current_user_can( $cap );
		} else {
			$allowed = current_user_can( $cap, $document_id );
		}

		return array( 'allowed' => $allowed );
	}

	/**
	 * Ability callback: Get document metadata.
	 *
	 * @since 3.9.1
	 * @param array<string, mixed> $input Input containing document_id.
	 * @return array<string, mixed>|WP_Error Document info or error.
	 */
	public function ability_get_document_info( array $input ) {
		$document_id = (int) $input['document_id'];
		$post        = get_post( $document_id );

		if ( ! $post || 'document' !== $post->post_type ) {
			return new WP_Error(
				'document_not_found',
				__( 'Document not found.', 'wp-document-revisions' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'read_document', $document_id ) ) {
			return new WP_Error(
				'document_forbidden',
				__( 'You do not have permission to view this document.', 'wp-document-revisions' ),
				array( 'status' => 403 )
			);
		}

		$revisions = $this->get_revisions( $document_id );
		$lock      = $this->get_document_lock( $document_id );
		$file_type = $this->get_file_type( $post );

		return array(
			'title'          => $post->post_title,
			'file_type'      => $file_type,
			'revision_count' => is_array( $revisions ) ? count( $revisions ) : 0,
			'locked_by'      => $lock ? $lock : null,
			'status'         => $post->post_status,
		);
	}

	/**
	 * Ability callback: Get document revision history.
	 *
	 * @since 3.9.1
	 * @param array<string, mixed> $input Input containing document_id.
	 * @return array<string, mixed>|WP_Error Revision list or error.
	 */
	public function ability_get_document_revisions( array $input ) {
		$document_id = (int) $input['document_id'];
		$post        = get_post( $document_id );

		if ( ! $post || 'document' !== $post->post_type ) {
			return new WP_Error(
				'document_not_found',
				__( 'Document not found.', 'wp-document-revisions' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'read_document', $document_id ) || post_password_required( $post ) ) {
			return new WP_Error(
				'document_forbidden',
				__( 'You do not have permission to view revisions for this document.', 'wp-document-revisions' ),
				array( 'status' => 403 )
			);
		}

		if ( ! current_user_can( 'read_document_revisions' ) ) {
			return new WP_Error(
				'revisions_forbidden',
				__( 'You do not have permission to view document revisions.', 'wp-document-revisions' ),
				array( 'status' => 403 )
			);
		}

		$revisions = $this->get_revisions( $document_id );
		$result    = array();

		if ( is_array( $revisions ) ) {
			foreach ( $revisions as $revision ) {
				$author   = get_userdata( $this->get_revision_author( $revision ) );
				$result[] = array(
					'id'     => $revision->ID,
					'date'   => $revision->post_date,
					'author' => $author ? $author->display_name : __( 'Unknown', 'wp-document-revisions' ),
					'log'    => $revision->post_excerpt,
				);
			}
		}

		return array( 'revisions' => $result );
	}

	/**
	 * Ability callback: Override a document lock.
	 *
	 * @since 3.9.1
	 * @param array<string, mixed> $input Input containing document_id.
	 * @return array<string, mixed>|WP_Error Result or error.
	 */
	public function ability_override_document_lock( array $input ) {
		$document_id = (int) $input['document_id'];
		$post        = get_post( $document_id );

		if ( ! $post || 'document' !== $post->post_type ) {
			return new WP_Error(
				'document_not_found',
				__( 'Document not found.', 'wp-document-revisions' ),
				array( 'status' => 404 )
			);
		}

		// Mirror the AJAX `override_lock` path: require per-document edit access, not just the primitive
		// override cap, before saying anything about the document's lock.
		if ( ! current_user_can( 'edit_document', $document_id ) ) {
			return new WP_Error(
				'document_forbidden',
				__( 'You do not have permission to override the lock on this document.', 'wp-document-revisions' ),
				array( 'status' => 403 )
			);
		}

		$previous_lock = $this->get_document_lock( $document_id );

		if ( ! $previous_lock ) {
			return array(
				'success'       => true,
				'previous_lock' => null,
			);
		}

		// Take the lock the same way the editor's override button does, so the previous owner is
		// notified and document_lock_override fires.
		$this->take_document_lock( $document_id, (int) wp_check_post_lock( $document_id ) );

		return array(
			'success'       => true,
			'previous_lock' => $previous_lock,
		);
	}

	/**
	 * Called after the plugin is initially activated and checks whether there was a problem with the user not having edit_documents capability.
	 *
	 * This can occur if the (admin) user has multiple roles with one denying access overriding the admin access.
	 *
	 * @since 3.2.3
	 * @return void
	 */
	public function activation_error_notice(): void {
		$transient = get_transient( 'wpdr_activation_issue' );
		if ( false !== $transient && get_current_user_id() === (int) $transient ) {
			delete_transient( 'wpdr_activation_issue' );
			// timing of initial permissions being set as can give message before initial activation.
			?>
			<div class="notice notice-warning is-dismissible"><p>
			<?php esc_html_e( 'You have activated the plugin WP Document Revisions', 'wp-document-revisions' ); ?>
			</p><p>
			<?php esc_html_e( 'You do not have the edit_documents capability possibly due to multiple conflicting roles or use of a custom role!', 'wp-document-revisions' ); ?>
			</p><p>
			<?php esc_html_e( 'The Documents menu may not be displayed completely with the "All Documents" and "Add Document" options missing', 'wp-document-revisions' ); ?>
			</p><p>
			<?php esc_html_e( 'You should first check whether you have multiple roles and that each has edit_documents capability.', 'wp-document-revisions' ); ?>
			</p></div>
			<?php
		}
	}

	/**
	 * Init i18n files
	 * Must be done early on init because they need to be in place when register_cpt is called.
	 */
	public function i18n(): void {
		load_plugin_textdomain( 'wp-document-revisions', false, plugin_basename( dirname( __DIR__ ) ) . '/languages/' );
	}

	/**
	 * Extends class with admin functions when in admin backend.
	 *
	 * @since 0.5
	 * @param bool $test whether to force the test scenario.
	 */
	public function admin_init( bool $test = false ): void {

		// check not already defined.
		if ( ! is_null( $this->admin ) ) {
			return;
		}

		// Unless under test, only fire on admin + escape hatch to prevent fatal errors.
		if ( is_admin() || class_exists( 'WP_UnitTestCase' ) || $test ) {
			if ( ! class_exists( 'WP_Document_Revisions_Admin' ) ) {
				include_once __DIR__ . '/trait-wp-document-revisions-admin-editor.php';
				include_once __DIR__ . '/trait-wp-document-revisions-admin-list.php';
				include_once __DIR__ . '/trait-wp-document-revisions-admin-settings.php';
				include_once __DIR__ . '/class-wp-document-revisions-admin.php';
			}
			$this->admin = new WP_Document_Revisions_Admin( self::$instance );
		}
	}

	/**
	 * Blocks writes of the attachment id meta that name another document's attachment.
	 *
	 * The meta is writable over REST (and by other code paths from forgeable input), so it
	 * must not name an attachment that is parented to a different post.
	 *
	 * @since 5.5.0
	 * @param null|bool $check      Whether to allow the write. Null to carry on.
	 * @param int       $object_id  Post id.
	 * @param string    $meta_key   Meta key.
	 * @param mixed     $meta_value Meta value.
	 * @return null|bool Null to allow the write, false to block it.
	 */
	public function guard_attachment_meta( $check, $object_id, $meta_key, $meta_value ) {
		if ( '_document_attachment_id' !== $meta_key || null !== $check ) {
			return $check;
		}

		$attach_id = absint( $meta_value );
		if ( 0 === $attach_id ) {
			return $check;
		}

		// Only an existing attachment of another post is a threat; anything else never resolves.
		$attachment = get_post( $attach_id );
		if ( $attachment instanceof WP_Post && 'attachment' === $attachment->post_type && (int) $attachment->post_parent !== (int) $object_id ) {
			return false;
		}

		return $check;
	}

	/**
	 * Registers the document custom post type.
	 *
	 * @since 0.5
	 */
	public function register_cpt(): void {
		$labels = array(
			'name'                  => _x( 'Documents', 'post type general name', 'wp-document-revisions' ),
			'singular_name'         => _x( 'Document', 'post type singular name', 'wp-document-revisions' ),
			'add_new'               => _x( 'Add Document', 'document', 'wp-document-revisions' ),
			'add_new_item'          => __( 'Add New Document', 'wp-document-revisions' ),
			'edit_item'             => __( 'Edit Document', 'wp-document-revisions' ),
			'new_item'              => __( 'New Document', 'wp-document-revisions' ),
			'view_item'             => __( 'View Document', 'wp-document-revisions' ),
			'view_items'            => __( 'View Documents', 'wp-document-revisions' ),
			'search_items'          => __( 'Search Documents', 'wp-document-revisions' ),
			'not_found'             => __( 'No documents found', 'wp-document-revisions' ),
			'not_found_in_trash'    => __( 'No documents found in Trash', 'wp-document-revisions' ),
			'parent_item_colon'     => '',
			'menu_name'             => __( 'Documents', 'wp-document-revisions' ),
			'all_items'             => __( 'All Documents', 'wp-document-revisions' ),
			'featured_image'        => __( 'Document Image', 'wp-document-revisions' ),
			'set_featured_image'    => __( 'Set Document Image', 'wp-document-revisions' ),
			'remove_featured_image' => __( 'Remove Document Image', 'wp-document-revisions' ),
			'use_featured_image'    => __( 'Use as Document Image', 'wp-document-revisions' ),
		);

		$args = array(
			'labels'               => $labels,
			'publicly_queryable'   => true,
			'public'               => true,
			'show_ui'              => true,
			'show_in_menu'         => true,
			'query_var'            => true,
			'rewrite'              => true,
			'capability_type'      => array( 'document', 'documents' ),
			'map_meta_cap'         => true,
			'has_archive'          => true,
			'hierarchical'         => false,
			'menu_position'        => 42,
			'register_meta_box_cb' => array( $this->admin, 'meta_cb' ),
			'supports'             => array( 'title', 'editor', 'author', 'revisions', 'custom-fields', 'thumbnail' ),
			'menu_icon'            => plugins_url( '../img/menu-icon.png', __FILE__ ),
		);

		// Ordinarily show_in_rest is set to false, but can turn it on.
		/**
		 * Filters the show_in_rest parameter from its default value of fa1se.
		 *
		 * @since 3.4
		 *
		 * @param bool $show_in_rest default not to be in rest.
		 */
		if ( apply_filters( 'document_show_in_rest', false ) ) {
			$args['show_in_rest'] = true;
			$args['rest_base']    = $this->document_slug();
		}

		// Add excerpt support when block editor is enabled (used for Revision Summary).
		if ( apply_filters( 'document_use_block_editor', false ) ) {
			$args['supports'][] = 'excerpt';
		} elseif ( ! $this->show_description_editor() ) {
			// The block editor needs editor support, so this only applies to the classic editor.
			$args['supports'] = array_values( array_diff( $args['supports'], array( 'editor' ) ) );
		}

		// Ordinarily read_post (read_document) maps to read, but if read not to be used, we need to map to primitive read_documents.
		/**
		 * Filters the users capacities to require read (default) (or read_document) capability to read a document.
		 *
		 * @since 3.3
		 *
		 * @param bool $read_uses_read default action to capability read for documents (not read_document).
		 */
		// user requires read_document and not just read to read document.
		if ( ! apply_filters( 'document_read_uses_read', true ) ) {
			// invoke logic to require read_documents instead of default read .
			$args['capabilities'] = array(
				'read' => 'read_documents',
			);
			if ( ! current_user_can( 'read_documents' ) ) {
				// user does not have read_documents capability, so any need to be filtered out of results.
				add_filter( 'posts_results', array( $this, 'posts_results' ), 10, 2 );
			}
		}

		/**
		 * Filters the delivered document type definition prior to registering it.
		 *
		 * @since 0.5
		 *
		 * @param array $args delivered document type definition.
		 */
		register_post_type( 'document', apply_filters( 'document_revisions_cpt', $args ) );

		// Register the attachment ID meta so the block editor can read it. Only the server
		// writes it (on upload), so users may not edit it. REST writes also drop it (see
		// WP_Document_Revisions_Manage_Rest::drop_attachment_meta).
		register_post_meta(
			'document',
			'_document_attachment_id',
			array(
				'show_in_rest'      => array(
					'schema' => array( 'readonly' => true ),
				),
				'single'            => true,
				'type'              => 'integer',
				'default'           => 0,
				'sanitize_callback' => 'absint',
				'auth_callback'     => '__return_false',
			)
		);

		// Although default is to support thumbnails on document, this could be filtered away.
		if ( post_type_supports( 'document', 'thumbnail' ) && current_theme_supports( 'post-thumbnails', 'document' ) ) {
			// Thumbnails are supported.
			// Ensure that there is a post-thumbnail size set - could/should be set by theme - default copy from thumbnail.
			if ( ! array_key_exists( 'post-thumbnail', wp_get_additional_image_sizes() ) ) {
				// get sizing dynamically.
				add_filter( 'post_thumbnail_size', array( $this, 'document_featured_image_size' ), 10, 2 );
			}
		}

		// Set Global for Document Image from Cookie doc_image (may be updated later).
		self::$doc_image = ( isset( $_COOKIE['doc_image'] ) ? 'true' === $_COOKIE['doc_image'] : true );
	}

	/**
	 * Registers custom status taxonomy.
	 *
	 * @since 0.5
	 */
	public function register_ct(): void {
		$labels = array(
			'name'              => _x( 'Workflow States', 'taxonomy general name', 'wp-document-revisions' ),
			'singular_name'     => _x( 'Workflow State', 'taxonomy singular name', 'wp-document-revisions' ),
			'search_items'      => __( 'Search Workflow States', 'wp-document-revisions' ),
			'all_items'         => __( 'All Workflow States', 'wp-document-revisions' ),
			'parent_item'       => __( 'Parent Workflow State', 'wp-document-revisions' ),
			'parent_item_colon' => __( 'Parent Workflow State:', 'wp-document-revisions' ),
			'edit_item'         => __( 'Edit Workflow State', 'wp-document-revisions' ),
			'update_item'       => __( 'Update Workflow State', 'wp-document-revisions' ),
			'add_new_item'      => __( 'Add New Workflow State', 'wp-document-revisions' ),
			'new_item_name'     => __( 'New Workflow State Name', 'wp-document-revisions' ),
			'menu_name'         => __( 'Workflow States', 'wp-document-revisions' ),
		);

		/**
		 * Filters the default structure and label values of the workflow_state taxonomy on declaration.
		 *
		 * @since 0.5
		 *
		 * @param mixed[] array of default structure and label workflow_state values.
		 */
		register_taxonomy(
			'workflow_state',
			array( 'document' ),
			apply_filters(
				'document_revisions_ct',
				array(
					'hierarchical'          => false,
					'labels'                => $labels,
					'show_ui'               => true,
					'rewrite'               => false,
					'update_count_callback' => '',
					'show_admin_column'     => true,
					'show_in_rest'          => true,
				)
			)
		);
	}

	/**
	 * Propagates initial workflow states on plugin activation.
	 *
	 * @since 0.5
	 * @return void
	 */
	public function initialize_workflow_states(): void {
		$terms = get_terms(
			array(
				'taxonomy'   => 'workflow_state',
				'hide_empty' => false,
			)
		);

		if ( ! empty( $terms ) ) {
			return;
		}

		$states = array(
			__( 'In Progress', 'wp-document-revisions' )   => __( 'Document is in the process of being written', 'wp-document-revisions' ),
			__( 'Initial Draft', 'wp-document-revisions' ) => __( 'Document is being edited and refined', 'wp-document-revisions' ),
			__( 'Under Review', 'wp-document-revisions' )  => __( 'Document is pending final review', 'wp-document-revisions' ),
			__( 'Final', 'wp-document-revisions' )         => __( 'Document is in its final form', 'wp-document-revisions' ),
		);

		/**
		 * Filters the default workflow state values.
		 *
		 * @since 0.5
		 *
		 * @param array $states default workflow_state values.
		 */
		$states = apply_filters( 'default_workflow_states', $states ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		// Seeding runs for whoever loads the admin first, so bypass the creation check.
		self::$seeding_workflow_states = true;
		foreach ( $states as $state => $desc ) {
			wp_insert_term(
				$state,
				'workflow_state',
				array(
					'description' => $desc,
				)
			);
		}
		self::$seeding_workflow_states = false;
	}

	/**
	 * Stops users who can't edit workflow states from creating them.
	 *
	 * Assigning a term by name (e.g. quick edit, bulk edit or tax_input) creates it when it
	 * doesn't exist, and core only checks the taxonomy's assign_terms capability for that.
	 *
	 * @since 5.7.0
	 *
	 * @param string|WP_Error $term     the term name to add, or a WP_Error object.
	 * @param string          $taxonomy the taxonomy slug.
	 * @return string|WP_Error
	 */
	public function restrict_workflow_state_insert( $term, $taxonomy ) {
		if ( 'workflow_state' !== $taxonomy || self::$seeding_workflow_states || is_wp_error( $term ) || ! is_user_logged_in() ) {
			return $term;
		}

		$tax = get_taxonomy( $taxonomy );
		if ( $tax && ! current_user_can( $tax->cap->edit_terms ) ) {
			return new WP_Error( 'wpdr_cannot_create_workflow_state', __( 'Sorry, you are not allowed to create workflow states.', 'wp-document-revisions' ) );
		}

		return $term;
	}

	/**
	 * Checks if the attachment is a document.
	 *
	 * @since 3.5.0.
	 *
	 * @param WP_Post $attach An attachment object.
	 */
	public static function check_doc_attach( WP_Post $attach ): bool {
		if ( 'document' !== get_post_type( $attach->post_parent ) ) {
			return false;
		}
		// Core titles an upload from its original file name and derives the slug from that title,
		// so "My File.pdf" has title "My File" and slug "my-file". Accept either form.
		$bases = array_unique( array( $attach->post_title, sanitize_title( $attach->post_title ) ) );
		foreach ( $bases as $base ) {
			// normal document attachment, or a duplicate name with core's -N suffix.
			if ( $base === $attach->post_name || 0 === strpos( $attach->post_name, $base . '-' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Adds doc-specific caps to all roles so that 3rd party plugins can manage them
	 * Gives admins all caps.

	 * @since 1.0
	 */
	public function add_caps(): void {
		global $wp_roles;
		if ( ! is_object( $wp_roles ) ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$wp_roles = new WP_Roles();
		}

		// default role => capability mapping; based off of _post options
		// can be overridden by 3d party plugins.
		$defaults = array(
			'administrator' =>
			array(
				'edit_documents'             => true,
				'edit_others_documents'      => true,
				'edit_private_documents'     => true,
				'edit_published_documents'   => true,
				'read_documents'             => true,
				'read_document_revisions'    => true,
				'read_private_documents'     => true,
				'delete_documents'           => true,
				'delete_others_documents'    => true,
				'delete_private_documents'   => true,
				'delete_published_documents' => true,
				'publish_documents'          => true,
				'override_document_lock'     => true,
			),
			'editor'        =>
			array(
				'edit_documents'             => true,
				'edit_others_documents'      => true,
				'edit_private_documents'     => true,
				'edit_published_documents'   => true,
				'read_documents'             => true,
				'read_document_revisions'    => true,
				'read_private_documents'     => true,
				'delete_documents'           => true,
				'delete_others_documents'    => true,
				'delete_private_documents'   => true,
				'delete_published_documents' => true,
				'publish_documents'          => true,
				'override_document_lock'     => true,
			),
			'author'        =>
			array(
				'edit_documents'             => true,
				'edit_others_documents'      => false,
				'edit_private_documents'     => false,
				'edit_published_documents'   => true,
				'read_documents'             => true,
				'read_document_revisions'    => true,
				'read_private_documents'     => false,
				'delete_documents'           => true,
				'delete_others_documents'    => false,
				'delete_private_documents'   => false,
				'delete_published_documents' => true,
				'publish_documents'          => true,
				'override_document_lock'     => false,
			),
			'contributor'   =>
			array(
				'edit_documents'             => true,
				'edit_others_documents'      => false,
				'edit_private_documents'     => false,
				'edit_published_documents'   => false,
				'read_documents'             => true,
				'read_document_revisions'    => true,
				'read_private_documents'     => false,
				'delete_documents'           => true,
				'delete_others_documents'    => false,
				'delete_private_documents'   => false,
				'delete_published_documents' => false,
				'publish_documents'          => false,
				'override_document_lock'     => false,
			),
			'subscriber'    =>
			array(
				'edit_documents'             => false,
				'edit_others_documents'      => false,
				'edit_private_documents'     => false,
				'edit_published_documents'   => false,
				'read_documents'             => true,
				'read_document_revisions'    => false,
				'read_private_documents'     => false,
				'delete_documents'           => false,
				'delete_others_documents'    => false,
				'delete_private_documents'   => false,
				'delete_published_documents' => false,
				'publish_documents'          => false,
				'override_document_lock'     => false,
			),
		);

		$added = false;
		foreach ( $wp_roles->role_names as $role => $label ) {

			// if the role is a standard role, map the default caps, otherwise, map as a subscriber.
			$caps = ( array_key_exists( $role, $defaults ) ) ? $defaults[ $role ] : $defaults['subscriber'];

			/**
			 * Filter the default capabilities.
			 *
			 * @param array  $caps the default set of capabilities for the role.
			 * @param string $role the role being reviewed (all will be reviewed in turn).
			 */
			$caps = apply_filters( 'document_caps', $caps, $role );

			$role_caps = $wp_roles->roles[ $role ]['capabilities'];
			// if the 'read_documents' capability exists for the role, then assume others are as required.
			if ( array_key_exists( 'read_documents', $role_caps ) ) {
				continue;
			}
			// loop  through capacities for role.
			foreach ( $caps as $cap => $grant ) {
				// add only missing capabilities.
				if ( ! array_key_exists( $cap, $role_caps ) ) {
					$wp_roles->add_cap( $role, $cap, $grant );
					$added = true;
				}
			}
		}

		// WP_Roles::add_cap() updates the role arrays but not the WP_Role objects that get_role()
		// and WP_User::get_role_caps() read, so rebuild those for the rest of this request.
		if ( $added ) {
			$wp_roles->init_roles();
		}
	}

	/**
	 * Provides support for edit flow and disables the default workflow state taxonomy.
	 */
	public function edit_flow_support(): void {
		// verify edit flow is enabled.
		/**
		 * Filter to switch off integration with Edit_Flow statuses.
		 *
		 * @param bool $use_edit_flow default value to use Edit_Flow processes if installed and active.
		 */
		if ( ! class_exists( 'EF_Custom_Status' ) || ! apply_filters( 'document_revisions_use_edit_flow', true ) ) {
			return;
		}

		global $edit_flow;

		// verify custom_status is enabled.
		if ( ! $edit_flow->custom_status->module_enabled( 'custom_status' ) ) {
			return;
		}

		// prevent errors if options aren't init'd yet.
		if ( ! isset( $edit_flow->custom_status->module->options->post_types['document'] ) ) {
			return;
		}

		// check if enabled.
		if ( 'off' === $edit_flow->custom_status->module->options->post_types['document'] ) {
			return;
		}

		// update the taxonomy key.
		self::$taxonomy_key_val = EF_Custom_Status::taxonomy_key;

		// EF doesn't add Status to Document view so need to add it.
		add_filter( 'manage_document_posts_columns', array( $this, 'add_post_status_column' ) );
		add_action( 'manage_document_posts_custom_column', array( $this, 'post_status_column_cb' ), 10, 2 );

		// workflow_state will be used as a query_var, but is not one.
		add_filter( 'query_vars', array( $this, 'add_qv_workflow_state' ), 10 );

		// we are going to use Edit_Flow / Publish Press processes if installed and active.
		// make sure use_workflow_states returns false.
		add_filter( 'document_use_workflow_states', '__return_false' );
	}

	/**
	 * Provides support for PublishPress Statuses and disables the default workflow state taxonomy.
	 *
	 * @since 3.2.3
	 */
	public function publishpress_statuses_support(): void {
		// verify publishpress is enabled.
		/**
		 * Filter to switch off integration with PublishPress statuses.
		 *
		 * @param bool $use_publishpress default value to use PublishPress Statuses processes if installed and active.
		 */
		if ( ! class_exists( 'PublishPress_Statuses' ) || ! apply_filters( 'document_revisions_use_edit_flow', true ) ) {
			return;
		}

		// prevent errors if options aren't init'd yet.
		if ( ! isset( PublishPress_Statuses::instance()->options->post_types['document'] ) ) {
			return;
		}

		// check if enabled for documents.
		if ( 'off' === PublishPress_Statuses::instance()->options->enabled ) {
			return;
		}

		// update the taxonomy key.
		self::$taxonomy_key_val = 'post_status';

		// PPS doesn't add Status to Document view so need to add it.
		add_filter( 'manage_document_posts_columns', array( $this, 'add_post_status_column' ) );
		add_action( 'manage_document_posts_custom_column', array( $this, 'post_status_column_cb' ), 10, 2 );

		// workflow_state will be used as a query_var, but is not one.
		add_filter( 'query_vars', array( $this, 'add_qv_workflow_state' ), 10 );

		// we are going to use PPS processes if installed and active.
		// make sure use_workflow_states returns false.
		add_filter( 'document_use_workflow_states', '__return_false' );
	}

	/**
	 * Toggles workflow states on and off.
	 *
	 * @return bool true if workflow states are on, otherwise false
	 */
	public function use_workflow_states(): bool {
		/**
		 * Filter to switch off use of Edit_Flow statuses and taxonomy.
		 *
		 * @param bool $use_workflow default value to use Edit_Flow processes if installed and active. Normally internally used.
		 */
		return apply_filters( 'document_use_workflow_states', true );
	}

	/**
	 * Removes front-end hooks to add workflow state support.
	 */
	public function disable_workflow_states(): void {
		if ( $this->use_workflow_states() ) {
			return;
		}

		// Have not changed taxonomy key for EF/PP support, so user turned off and neither should exist.
		if ( 'workflow_state' === self::$taxonomy_key_val ) {
			self::$taxonomy_key_val = '';
		}

		remove_action( 'admin_init', array( $this, 'initialize_workflow_states' ) );
		remove_action( 'init', array( $this, 'register_ct' ), 2000 );
	}

	/**
	 * Manage Rest interface for documents.
	 * Information needs to be hidden when REST is used.
	 */
	public function manage_rest(): void {
		if ( ! class_exists( 'WP_Document_Revisions_Manage_Rest' ) ) {
			include_once __DIR__ . '/class-wp-document-revisions-manage-rest.php';
		}

		// Always initialize REST management to ensure document attachments
		// are cleaned via /wp/v2/media/ even when document REST is disabled.
		global $wpdr_mr;
		if ( ! $wpdr_mr ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound 
			$wpdr_mr = new WP_Document_Revisions_Manage_Rest( $this );
		}
	}

	/**
	 * Formerly removed nocache headers from document downloads on IE < 8. No longer hooked.
	 *
	 * @deprecated 5.5.0 Internet Explorer is no longer supported.
	 *
	 * @param WP $wp The global WP object.
	 * @return void
	 */
	public function ie_cache_fix( WP $wp ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		_deprecated_function( __METHOD__, '5.5.0' );
	}
}
