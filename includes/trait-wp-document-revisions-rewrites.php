<?php
/**
 * WP Document Revisions Rewrite Rules and Permalinks Trait
 *
 * @package WP_Document_Revisions
 */

// direct file access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrite rules and permalink functionality for WP_Document_Revisions.
 */
trait WP_Document_Revisions_Rewrites {

	/**
	 * Adds document CPT rewrite rules.
	 *
	 * @since 0.5
	 */
	public function inject_rules(): void {
		global $wp_rewrite;
		$wp_rewrite->add_rewrite_tag( '%document%', '([^.]+)\.[A-Za-z0-9]{1,7}?', 'document=' );
	}


	/**
	 * Adds document rewrite rules to the rewrite array.
	 *
	 * @since 0.5
	 * @param mixed $rules rewrite rules. `transient_rewrite_rules` passes false when the rules aren't cached.
	 * @return mixed rewrite rules
	 */
	public function revision_rewrite( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}

		$slug = $this->document_slug();

		// remove any previous versions of file matches (will be added back if same).
		$rules = array_filter( $rules, array( $this, 'remove_old_rules' ), ARRAY_FILTER_USE_KEY );

		$my_rules = array();

		// These rules will define the trailing / as optional, as will be the extension (since it not used in the search).

		// document revisions in the form of [doc_slug]/yyyy/mm/[slug]-revision-##.[extension], [doc_slug]/yyyy/mm/[slug]-revision-##.[extension]/, [doc_slug]/yyyy/mm/[slug]-revision-##/ and [doc_slug]/yyyy/mm/[slug]-revision-##.
		$my_rules[ $slug . '/(\d{4})/(\d{1,2})/([^./]+)-' . __( 'revision', 'wp-document-revisions' ) . '-(\d+)(\.[A-Za-z0-9]{1,7})?/?$' ] = 'index.php?year=$matches[1]&monthnum=$matches[2]&document=$matches[3]&revision=$matches[4]';

		// document revision feeds in the form of yyyy/mm/[slug]-revision-##.[extension]/feed/, yyyy/mm/[slug]-revision-##/feed/, etc.
		$my_rules[ $slug . '/(\d{4})/(\d{1,2})/([^./]+)(\.[A-Za-z0-9]{1,7})?/feed/?$' ] = 'index.php?year=$matches[1]&monthnum=$matches[2]&document=$matches[3]&feed=feed';

		// documents in the form of [doc_slug]/yyyy/mm/[slug].[extension], [doc_slug]/yyyy/mm/[slug].[extension]/.
		$my_rules[ $slug . '/(\d{4})/(\d{1,2})/([^./]+)(\.[A-Za-z0-9]{1,7})?/?$' ] = 'index.php?year=$matches[1]&monthnum=$matches[2]&document=$matches[3]';

		// documents in the form of [doc_slug]/yyyy/mm/.
		$my_rules[ $slug . '/(\d{4})/(\d{1,2})?/?$' ] = 'index.php?post_type=document&year=$matches[1]&monthnum=$matches[2]';

		// and their pages.
		$my_rules[ $slug . '/(\d{4})/(\d{1,2})/page/?(\d{1,})/?$' ] = 'index.php?post_type=document&year=$matches[1]&monthnum=$matches[2]&paged=$matches[3]';

		// document revisions in the form of [doc_slug]/[slug]-revision-##.[extension], [doc_slug]/yyyy/mm/[slug]-revision-##.[extension]/, [doc_slug]/yyyy/mm/[slug]-revision-##/ and [doc_slug]/yyyy/mm/[slug]-revision-##.
		$my_rules[ $slug . '/([^./]+)-' . __( 'revision', 'wp-document-revisions' ) . '-(\d+)(\.[A-Za-z0-9]{1,7})?/?$' ] = 'index.php?document=$matches[1]&revision=$matches[2]';

		// document revision feeds in the form of [doc_slug]/[slug].[extension]/feed/, [doc_slug]/[slug]/feed/, etc.
		$my_rules[ $slug . '/([^./]+)(\.[A-Za-z0-9]{1,7})?/feed/?$' ] = 'index.php?document=$matches[1]&feed=feed';

		// documents in the form of [doc_slug]/[slug]##.[extension], [doc_slug]/[slug]##.[extension]/.
		$my_rules[ $slug . '/([^./]+)(\.[A-Za-z0-9]{1,7})?/?$' ] = 'index.php?document=$matches[1]';

		// site.com/documents/ should list all documents that user has access to (private, public).
		$my_rules[ $slug . '/?$' ]                = 'index.php?post_type=document';
		$my_rules[ $slug . '/page/?(\d{1,})/?$' ] = 'index.php?post_type=document&paged=$matches[1]';

		/**
		 * Filters the Document rewrite rules.
		 *
		 * @param array $my_rules Array of rewrite rules to add for for Documents.
		 * @param array $rules    Array of rewrite rules being built.
		 */
		$my_rules = apply_filters( 'document_rewrite_rules', $my_rules, $rules );

		return $my_rules + $rules;
	}


	/**
	 * Whether document permalinks omit the /yyyy/mm date element.
	 *
	 * The network settings page saves this with update_site_option(), like the
	 * document slug and upload directory, so read it the same way. A per-site value
	 * saved from the Media settings screen is used only when no network value exists.
	 *
	 * @since 5.6.0
	 * @return bool
	 */
	public function document_link_date(): bool {
		$link_date = get_network_option( null, 'document_link_date', null );
		if ( null === $link_date ) {
			$link_date = get_option( 'document_link_date' );
		}

		return (bool) $link_date;
	}

	/**
	 * Builds document post type permalink.
	 *
	 * @since 0.5
	 * @param mixed $link      original permalink.
	 * @param mixed $document  post object.
	 * @param mixed $leavename whether to leave the %document% placeholder.
	 * @return mixed the real permalink
	 */
	public function permalink( $link, $document = null, $leavename = false ) {
		global $wp_rewrite;
		$revision_num = false;
		if ( ! $document instanceof WP_Post ) {
			$document = is_numeric( $document ) && $document > 0 ? get_post( (int) $document ) : null;
		}

		// if this isn't our post type, kick.
		if ( ! is_string( $link ) || ! $document || ! $this->verify_post_type( $document ) ) {
			return $link;
		}

		// check if it's a revision.
		if ( 'revision' === $document->post_type ) {
			$parent            = clone get_post( $document->post_parent );
			$revision_num      = $this->get_revision_number( $document->ID );
			$parent->post_name = $parent->post_name . __( '-revision-', 'wp-document-revisions' ) . $revision_num;
			$document          = $parent;
		}

		/**
		 * Filters the home_url() for WPML and translated documents.
		 *
		 * @param string  $home_url generated permalink.
		 * @param WP_Post $document document object.
		 */
		$home_url = apply_filters( 'document_home_url', home_url(), $document );

		// if no permastruct. Use the front-end URL, not site_url(), which points at the WordPress
		// install directory (e.g. /wp/ on Bedrock) rather than the site.
		if ( '' === $wp_rewrite->permalink_structure || empty( $document->post_name ) || in_array( $document->post_status, array( 'pending', 'draft' ), true ) ) {
			// add_query_arg() keeps any query string the document_home_url filter added (e.g. ?lang=fr).
			$base = false === strpos( $home_url, '?' ) ? trailingslashit( $home_url ) : $home_url;
			$link = add_query_arg(
				array(
					'post_type' => 'document',
					'p'         => $document->ID,
				),
				$base
			);
			if ( $revision_num ) {
				$link = add_query_arg( 'revision', $revision_num, $link );
			}
		} else {
			// build documents(/yyyy/mm)/slug.
			$extension  = $this->get_file_type( $document );
			$year_month = ( $this->document_link_date() ? '' : '/' . str_replace( '-', '/', substr( $document->post_date, 0, 7 ) ) );

			$link  = trailingslashit( $home_url ) . $this->document_slug() . $year_month . '/';
			$link .= ( $leavename ) ? '%document%' : $document->post_name;
			$link .= $extension;
			// add trailing slash if user has set it as their permalink.
			$link = user_trailingslashit( $link );
		}

		/**
		 * Filters the Document permalink.
		 *
		 * @param string  $link     generated permalink.
		 * @param WP_Post $document Post object.
		 */
		$link = apply_filters( 'document_permalink', $link, $document );

		return $link;
	}


	/**
	 * Tells WP to recognize document query vars.
	 *
	 * @since 0.5
	 * @param string[] $vars the query vars.
	 * @return string[] the modified query vars
	 */
	public function add_query_var( array $vars ): array {
		$vars[] = 'revision';
		$vars[] = 'document';
		return $vars;
	}


	/**
	 * Callback called when the plugin is rewrite rules are flushed (including activation).
	 *
	 * @since 3.6
	 *
	 * @return void
	 */
	public function generate_rewrite_rules(): void {
		global $wp_rewrite;
		// forbid access to documents directly. Use a placeholder.
		$wp_rewrite->add_external_rule( 'WPDR', '-' );
	}

	/**
	 * Called when the htaccess rules have been created to stop document access (403 error).
	 *
	 * @since 3.6
	 *
	 * @param string $rules Mod_rewrite rewrite rules formatted for .htaccess.
	 */
	public function mod_rewrite_rules( string $rules ): string {
		// forbid access to documents directly.
		// Find the path.
		$home_root = wp_parse_url( home_url() );
		if ( isset( $home_root['path'] ) ) {
			$home_root = trailingslashit( $home_root['path'] );
		} else {
			$home_root = '/';
		}

		/**
		 * Filter to stop direct file access to documents (specify the URL element (or trailing part) to traverse to the document directory).
		 *
		 * See above for definition.
		 */
		// In .htaccess, Apache matches the path relative to the site's directory, with no leading
		// slash, so the pattern must not include the home path or start with a slash. It stays
		// unanchored because the filter may return just the trailing part of the path, and NC
		// keeps it matching on case-insensitive file systems.
		$path_to = trailingslashit( ltrim( apply_filters( 'document_stop_file_access_pattern', '' ), '/' ) );
		// check that the URL points to a file with an MD5 format name. If so, return Forbidden.
		$rules = preg_replace( '|RewriteRule \^WPDR ' . $home_root . '- \[QSA,L\]|', "RewriteCond %{REQUEST_FILENAME} -f\nRewriteRule $path_to(\d{4}/\d{2}/)?[a-f0-9]{32}(\.\w{1,7})?/?$ /- [F,NC]", $rules );
		return $rules;
	}

	/**
	 * Filters permalink displayed on edit screen in the event that there is no attachment yet uploaded.
	 *
	 * @rerurns string modified HTML
	 * @since 0.5
	 * @param string      $html      original HTML.
	 * @param int         $id        Post ID.
	 * @param string|null $new_title New sample permalink title.
	 * @param string|null $new_slug  New sample permalink slug.
	 * @param WP_Post     $document  Post object.
	 * @return string
	 */
	public function sample_permalink_html_filter( string $html, int $id, ?string $new_title, ?string $new_slug, WP_Post $document ): string {
		// verify post type.
		if ( ! $this->verify_post_type( $document ) ) {
			return $html;
		}

		// grab attachments.
		$attachments = $this->get_attachments( $document );

		// if no attachments, return nothing.
		if ( empty( $attachments ) ) {
			return '';
		}

		// otherwise return html unfiltered.
		return $html;
	}

	/**
	 * Hides file's true location from users in the Gallery.
	 *
	 * @since 0.5
	 * @param mixed $link URL to file's tru location.
	 * @param mixed $id attachment ID.
	 * @return mixed empty string
	 */
	public function attachment_link_filter( $link, $id = 0 ) {

		if ( ! is_numeric( $id ) || (int) $id <= 0 || ! $this->verify_post_type( (int) $id ) ) {
			return $link;
		}

		return '';
	}

	/**
	 * Rewrites a file URL to its public URL.
	 *
	 * @since 0.5
	 * @param array<string, mixed> $file file object from WP.
	 * @return array<string, mixed> modified file array
	 */
	public function rewrite_file_url( array $file ): array {
		// verify this is a document load as self::$doc_image has been set false if a WPDR document.
		if ( self::$doc_image ) {
			// not a WPDR Document.
			return $file;
		}

		// Resolve the parent document for the public URL. During an (async) upload the
		// global $post is not reliably the parent document, so prefer the explicit
		// upload target sent with the request and fall back to the global only if absent.
		// The upload is itself nonce-verified by core/media_handle_upload; this is a
		// read-only lookup of the upload target, so the nonce sniff is suppressed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parent = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;
		if ( ! $parent ) {
			global $post;
			$parent = $post;
		}

		$file['url'] = get_permalink( $parent );

		return $file;
	}

	/**
	 * Tells WP to recognize workflow_state as a query vars.
	 *
	 * @since 3.3.0
	 * @param string[] $vars the query vars.
	 * @return string[] the modified query vars
	 */
	public function add_qv_workflow_state( array $vars ): array {
		$vars[] = 'workflow_state';
		return $vars;
	}

	/**
	 * Removes auto-appended trailing slash from document requests prior to serving.
	 *
	 * WordPress SEO rules properly dictate that all post requests should be 301 redirected with a trailing slash
	 * Because documents end with a phaux file extension, we don't want that unless there is a named extension
	 * Removes trailing slash from documents, while allowing all other SEO goodies to continue working.
	 *
	 * @param mixed $redirect    the redirect URL. Another filter may already have set it to false to cancel the redirect.
	 * @param mixed $do_redirect whether to redirect.
	 * @return mixed the redirect URL without the trailing slash
	 */
	public function redirect_canonical_filter( $redirect, $do_redirect = true ) {  // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_string( $redirect ) || '' === $redirect || ! $this->verify_post_type() ) {
			return $redirect;
		}

		// if the URL already has an extension, then no need to remove.
		$path = wp_parse_url( $redirect, PHP_URL_PATH );

		if ( preg_match( '#(^.+)\.[A-Za-z0-9]{1,7}/?$#', $path ) ) {
			return $redirect;
		}

		return untrailingslashit( $redirect );
	}

	/**
	 * Allows the post slug to be updated.
	 *
	 * Replaces the WordPress supplied one.
	 *
	 * @since 3.5.0
	 */
	public function update_post_slug_field(): void {
		check_ajax_referer( 'samplepermalink', 'samplepermalinknonce' );
		$post_id = isset( $_POST['post_id'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['post_id'] ) ) : 0;
		$title   = isset( $_POST['new_title'] ) ? sanitize_text_field( wp_unslash( $_POST['new_title'] ) ) : '';
		$slug    = isset( $_POST['new_slug'] ) ? sanitize_title( wp_unslash( $_POST['new_slug'] ) ) : null;

		if ( ! $this->verify_post_type( $post_id ) ) {
			// not a document so do nothing. If another function linked, then exit otherwise do as sample.
			return;
		}

		// Verify user can edit this document.
		if ( ! current_user_can( 'edit_document', $post_id ) ) {
			wp_die( esc_html__( 'Not authorized', 'wp-document-revisions' ) );
		}

		// update the post name with the slug and then the guid - direct in the database.
		$doc            = get_post( $post_id );
		$old_slug       = $doc->post_name;
		$slug           = wp_unique_post_slug( $slug, $post_id, $doc->post_status, 'document', 0 );
		$doc->post_name = $slug;
		$guid           = $this->permalink( $doc->guid, $doc, false );

		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		$post_table = "{$wpdb->posts}";
		$sql        = $wpdb->prepare(
			"UPDATE `$post_table` SET `post_name` = %s, guid = %s WHERE `id` = %d ",
			$slug,
			$guid,
			$post_id
		);
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
		$this->clear_cache( $post_id, $doc, true );

		if ( $old_slug !== $slug ) {
			$this->record_old_slug( $post_id, $old_slug, $slug, $doc->post_status );

			/**
			 * Fires after a document's slug is changed from the edit screen.
			 *
			 * @since 5.6.0
			 *
			 * @param int    $post_id  the document ID.
			 * @param string $slug     the new slug.
			 * @param string $old_slug the previous slug.
			 */
			do_action( 'document_permalink_updated', $post_id, $slug, $old_slug );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput
		wp_die( wp_kses_post( get_sample_permalink_html( $post_id, $title, $slug ) ) );
	}

	/**
	 * Remembers a document's previous slug so its old URL redirects to the new one.
	 *
	 * The slug is written directly to the database above, so core's
	 * wp_check_for_changed_slugs() never sees the change. This mirrors it, but for any
	 * status that has a pretty permalink (private documents too), not just published.
	 * wp_old_slug_redirect() then redirects the old URL.
	 *
	 * @since 5.6.0
	 * @param int    $post_id     the document ID.
	 * @param string $old_slug    the previous slug.
	 * @param string $slug        the new slug.
	 * @param string $post_status the document status.
	 */
	private function record_old_slug( int $post_id, string $old_slug, string $slug, string $post_status ): void {
		// Drafts and pending documents use ?p= links, so there's no old URL to redirect.
		if ( '' === $old_slug || in_array( $post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			return;
		}

		$old_slugs = (array) get_post_meta( $post_id, '_wp_old_slug', false );
		if ( ! in_array( $old_slug, $old_slugs, true ) ) {
			add_post_meta( $post_id, '_wp_old_slug', $old_slug );
		}

		// The new slug is no longer an old one.
		if ( in_array( $slug, $old_slugs, true ) ) {
			delete_post_meta( $post_id, '_wp_old_slug', $slug );
		}
	}

	/**
	 * Stops old slug redirects to documents the visitor can't see.
	 *
	 * Core's wp_old_slug_redirect() doesn't check the post status, so an old URL of a
	 * private document would redirect anyone to its new URL, revealing the new slug.
	 *
	 * @since 5.7.0
	 * @param int $id the post ID found for the old slug (0 if none).
	 * @return int the post ID, or 0 to cancel the redirect.
	 */
	public function old_slug_redirect_post_id( $id ) {
		$id = absint( $id );
		if ( $id && 'document' === get_post_type( $id ) && ! $this->can_list_document( $id ) ) {
			return 0;
		}

		return $id;
	}

	/**
	 * Filter to remove previous rewrite rules.
	 *
	 * @since 3.3.0
	 * @param string $key key of rewrite rule.
	 */
	private function remove_old_rules( string $key ): bool {
		$slug = $this->document_slug();
		if ( 0 === strpos( $key, $slug . '/' ) ) {
			return false;
		}
		return true;
	}
}
