<?php
/**
 * WP Document Revisions Query and Document Retrieval Trait
 *
 * @package WP_Document_Revisions
 */

// direct file access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Document retrieval, taxonomy, and display functionality for WP_Document_Revisions.
 */
trait WP_Document_Revisions_Query {

	/**
	 * Excludes children of documents from a posts query.
	 *
	 * Uses an uncorrelated subquery rather than joining wp_posts on itself, so the
	 * set of document children is built once from the post_parent and
	 * type_status_date indexes instead of being looked up for every attachment,
	 * which is slow on large media libraries. (#725)
	 *
	 * @param string $where the original where statement.
	 * @return string the modified where statement
	 */
	public function exclude_document_children( string $where ): string {
		global $wpdb;

		return $where . " AND {$wpdb->posts}.ID NOT IN ( SELECT wpdr_child.ID FROM {$wpdb->posts} wpdr_child WHERE wpdr_child.post_parent IN ( SELECT wpdr_document.ID FROM {$wpdb->posts} wpdr_document WHERE wpdr_document.post_type = 'document' ) )";
	}

	/**
	 * Returns the.document attachment associated with a post.
	 *
	 * The attachment id comes from (forgeable) post_content, so the attachment is only
	 * returned if it is parented to the document that owns the post.
	 *
	 * @param int $post_id ID of a post object (document or revision).
	 * @return WP_Post|false
	 */
	public function get_document( $post_id ) {
		$content   = get_post_field( 'post_content', $post_id );
		$attach_id = $this->extract_document_id( $content );
		if ( $attach_id ) {
			$attach = get_post( $attach_id );
			if ( (bool) $attach && 'attachment' === $attach->post_type ) {
				// For a revision (or autosave) the owning document is its parent.
				$post   = get_post( $post_id );
				$doc_id = ( $post && 'revision' === $post->post_type ) ? $post->post_parent : ( $post ? $post->ID : 0 );
				if ( $doc_id && (int) $attach->post_parent === (int) $doc_id ) {
					return $attach;
				}
			}
		}
		// not a valid attachment.
		return false;
	}


	/**
	 * Returns array of document objects matching supplied criteria.
	 *
	 * See https://developer.wordpress.org/reference/classes/wp_query/ for more information on potential parameters
	 *
	 * @param ?array<string, mixed> $args (optional) an array of WP_Query arguments.
	 * @param boolean               $return_attachments (optional).
	 * @return WP_Post[] an array of post objects
	 */
	public function get_documents( ?array $args = array(), bool $return_attachments = false ): array {
		$args              = (array) $args;
		$args['post_type'] = 'document';
		$args['perm']      = 'readable';
		if ( isset( $args['numberposts'] ) ) {
			// get all of them.
			$args['posts_per_page'] = $args['numberposts'];
		}

		$query  = new WP_Query( $args );
		$output = array();

		// perm=readable only restricts private statuses, so check each document.
		$query->posts = array_values( array_filter( $query->posts, array( $this, 'can_list_document' ) ) );

		if ( $return_attachments ) {

			// loop through each document and build an array of attachment objects
			// this would be the same output as a query for post_type = attachment
			// but allows querying of document metadata and returns only latest revision.
			foreach ( $query->posts as $document ) {
				$document_object               = $this->get_latest_revision( $document->ID );
				$attachmt_object               = $this->get_document( $document_object->ID );
				$attachmt_object->post_content = $document_object->post_content;
				$output[]                      = $attachmt_object;
			}
		} else {

			// used internal get_revision function so that filter work and revision bug is offset.
			foreach ( $query->posts as $document ) {
				$output[] = $this->get_latest_revision( $document->ID );
			}
		}

		// remove empty rows, e.g., created by autodraft, etc. This can reduce the number of rows returned.
		$output = array_filter( $output );

		return $output;
	}


	/**
	 * Whether the current user may see a document in a list.
	 *
	 * Published documents are listed like other published posts (unless document_read_uses_read
	 * is turned off), other statuses need read_document, and trashed documents need edit_document.
	 *
	 * @since 5.5.1
	 *
	 * @param WP_Post|int $document document post or ID.
	 * @return bool
	 */
	public function can_list_document( $document ): bool {
		$document = get_post( $document );
		if ( ! $document instanceof WP_Post ) {
			return false;
		}

		if ( 'trash' === $document->post_status ) {
			return current_user_can( 'edit_document', $document->ID );
		}

		// Don't hide published documents from logged-in users without a role here (e.g. on multisite).
		if ( 'publish' === $document->post_status && apply_filters( 'document_read_uses_read', true ) ) {
			return true;
		}

		return current_user_can( 'read_document', $document->ID );
	}

	/**
	 * Try to retrieve only correct documents.
	 *
	 * Queries by post_status do not do proper permissions check.
	 * See https://developer.wordpress.org/reference/classes/wp_query/
	 *
	 * @since 3.3.0
	 *
	 * @param WP_Query $query  Query object.
	 */
	public function retrieve_documents( WP_Query $query ): void {
		$query_fields = (array) $query->query;

		// Only queries that ask for specific statuses skip WordPress's own visibility rules.
		if ( empty( $query_fields['post_status'] ) || isset( $query_fields['perm'] ) ) {
			return;
		}

		// Does the query include documents? post_type can be a string, an array, or 'any'.
		$post_types = isset( $query_fields['post_type'] ) ? (array) $query_fields['post_type'] : array();
		if ( ! in_array( 'document', $post_types, true ) && ! in_array( 'any', $post_types, true ) ) {
			return;
		}

		// Users who can read every private document see them all anyway.
		$doc_type = get_post_type_object( 'document' );
		if ( ! $doc_type || current_user_can( $doc_type->cap->read_private_posts ) ) {
			return;
		}

		if ( array( 'document' ) === $post_types ) {
			$query->set( 'perm', 'readable' );
			return;
		}

		// For several post types, core would check one combined capability that nobody
		// has, hiding other users' private posts of every type. Only restrict documents.
		$query->set( 'wpdr_restrict_private_documents', true );
	}

	/**
	 * Hides other users' private documents from a multi-post-type query flagged by
	 * retrieve_documents().
	 *
	 * @since 5.6.0
	 * @param string   $where the WHERE clause.
	 * @param WP_Query $query the query.
	 * @return string
	 */
	public function restrict_private_documents( $where, $query ) {
		if ( ! $query instanceof WP_Query || ! $query->get( 'wpdr_restrict_private_documents' ) ) {
			return $where;
		}

		global $wpdb;
		return $where . $wpdb->prepare(
			" AND NOT ( {$wpdb->posts}.post_type = 'document' AND {$wpdb->posts}.post_status = 'private' AND {$wpdb->posts}.post_author <> %d )",
			get_current_user_id()
		);
	}


	/**
	 * Returns the.document id associated with a post from the content.
	 *
	 * @param ?string $post_content post_content from a post object (document or revision).
	 * @return int|false
	 */
	public function extract_document_id( ?string $post_content ) {
		if ( empty( $post_content ) ) {
			return false;
		} elseif ( is_numeric( $post_content ) ) {
			return absint( $post_content );
		} else {
			// Early return if content doesn't contain WPDR marker to avoid regex cost.
			if ( false === stripos( $post_content, 'WPDR' ) ) {
				return false;
			}
			// find document id. Might have white space from the screen upload process.
			preg_match( '/<!-- WPDR \s*(\d+) -->/i', $post_content, $id );
			if ( isset( $id[1] ) ) {
				// if a match return the id (Zero will be no document attached - WPML scenario).
				return absint( $id[1] );
			}
		}
		// no document found.
		return false;
	}


	/**
	 * Checks if a given post is a document.
	 *
	 * When called with `false`, will look to other available global data to determine whether
	 * this request is for a document post type. Will *not* look to the global `$post` object.
	 *
	 * Note: We can't use the screen API because A) used on front end, and B) admin_init is too early (enqueue scripts).
	 *
	 * @param WP_Post|int|bool $documentish a post object, postID, or false.
	 * @since 0.5
	 * @return bool true if document, false if not
	 */
	public function verify_post_type( $documentish = false ): bool {
		global $wp_query;

		if ( false === $documentish ) {

			// check for post_type query arg (post new).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['post_type'] ) && 'document' === $_GET['post_type'] ) {
				return true;
			}

			// Assume that a document feed is a document feed, even without a post object.
			if ( isset( $wp_query->query_vars ) && is_array( $wp_query->query_vars ) &&
			( array_key_exists( 'post_type', $wp_query->query_vars ) ) && 'document' === $wp_query->query_vars['post_type'] && is_feed() ) {
				return true;
			}

			// if post isn't set, try get vars (edit post).
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( isset( $_GET['post'] ) ) {
				$documentish = intval( $_GET['post'] );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			}

			// look for post_id via post or get (media upload).
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			if ( isset( $_REQUEST['post_id'] ) ) {
				$documentish = intval( $_REQUEST['post_id'] );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		if ( false === $documentish ) {
			return false;
		}

		// if not a WP_Post, then get it.
		if ( $documentish instanceof WP_Post ) {
			$post = $documentish;
		} else {
			$post = get_post( $documentish );
		}

		if ( ! $post ) {
			return false;
		}

		$post_type = $post->post_type;

		// if post is really an attachment or revision, look to the post's parent.
		if ( ( 'attachment' === $post_type || 'revision' === $post_type ) && 0 !== $post->post_parent ) {
			$post_type = get_post_type( $post->post_parent );
		}

		return 'document' === $post_type;
	}


	/**
	 * Prevents Attachment ID from being displayed on front end.
	 *
	 * @since 1.0.3
	 * @param mixed $content the post content (a string, unless another filter misbehaves).
	 * @return mixed either the original content or none
	 */
	public function content_filter( $content ) {
		if ( ! $this->verify_post_type( get_post() ) ) {
			return $content;
		}

		// allow password prompt to display.
		if ( post_password_required() ) {
			return $content;
		}

		return '';
	}


	/**
	 * Whether a post is a document's attachment that the current user can't edit the document of.
	 *
	 * @since 5.8.2
	 * @param mixed $post the post.
	 * @return bool
	 */
	private function is_hidden_document_attachment( $post ): bool {
		return $post instanceof WP_Post
			&& 'attachment' === $post->post_type
			&& 'document' === get_post_type( $post->post_parent )
			&& ! current_user_can( 'edit_document', $post->post_parent );
	}

	/**
	 * Keeps oEmbed from describing a document's attachments.
	 *
	 * Core treats the attachments of a published document as public, including one that's
	 * password protected or an earlier revision's file, and returns their title, the stored
	 * file name, in the oEmbed response.
	 *
	 * @since 5.8.2
	 * @param mixed $post_id ID of the post the oEmbed URL resolved to.
	 * @return mixed the post ID, or 0 for a document's attachment.
	 */
	public function oembed_request_post_id( $post_id ) {
		if ( is_numeric( $post_id ) && 'attachment' === get_post_type( (int) $post_id ) && 'document' === get_post_type( wp_get_post_parent_id( (int) $post_id ) ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * Adds revision number to document titles.
	 *
	 * @since 1.0
	 * @param mixed $title   the title (a string, unless another filter misbehaves).
	 * @param mixed $post_id The ID of the post for which the title is being generated.
	 * @return mixed the title possibly with the revision number
	 */
	public function add_revision_num_to_title( $title, $post_id = null ) {
		// If a post ID is not provided, do not attempt to filter the title.
		if ( ! is_string( $title ) || ! is_numeric( $post_id ) ) {
			return $title;
		}

		$post = get_post( $post_id );

		// A document's attachment is titled with its stored file name, which is enough to fetch
		// the file straight from the uploads folder, so show the document's title instead to
		// anyone who can't edit the document.
		if ( $this->is_hidden_document_attachment( $post ) ) {
			$title = get_post_field( 'post_title', $post->post_parent );
			$post  = get_post( $post->post_parent );
		}

		// verify post type.
		if ( ! $this->verify_post_type( $post ) ) {
			return $title;
		}

		// if this is a document, and not a revision, just filter and return the title.
		if ( 'revision' !== $post->post_type ) {

			if ( is_feed() ) {
				// translators: %s is the document title.
				$title = sprintf( __( '%s - Latest Revision', 'wp-document-revisions' ), $title );
			}

			/**
			 * Filter the document title from the post.
			 *
			 * @param string $title the title retrieved from the post.
			 */
			return apply_filters( 'document_title', $title );
		}

		// get revision num.
		$revision_num = $this->get_revision_number( $post->ID );

		// if for some reason there's no revision num.
		if ( ! $revision_num ) {
			return apply_filters( 'document_title', $title );
		}

		// add title, apply filters, and return.
		// translators: %1$s is the document title, %2$d is the revision ID.
		return apply_filters( 'document_title', sprintf( __( '%1$s - Revision %2$d', 'wp-document-revisions' ), $title, $revision_num ) );
	}


	/**
	 * Filters the term_count post_statuses for all custom taxonomies associated with documents
	 * Unless taxonomy already has a custom callback.
	 *
	 * @since 3.3.0
	 * @param string[]    $statuses  List of post statuses to include in the count. Default is 'publish'.
	 * @param WP_Taxonomy $taxonomy  Current taxonomy object.
	 * @return string[] the (possibly modified) list of post statuses.
	 */
	public function review_count_statuses( array $statuses, WP_Taxonomy $taxonomy ): array {
		$tax_name   = $taxonomy->name;
		$tax_status = wp_cache_get( 'wpdr_statuses_' . $tax_name );
		if ( false === $tax_status ) {
			if ( ! $this->counts_all_statuses( $taxonomy ) ) {
				$tax_status = $statuses;
			} else {
				// get the list of statuses.
				$tax_status = get_post_stati();
				// trash, inherit and auto-draft to be excluded.
				unset( $tax_status['trash'] );
				unset( $tax_status['inherit'] );
				unset( $tax_status['auto-draft'] );
			}
			wp_cache_set( 'wpdr_statuses_' . $tax_name, $tax_status, '', 60 );
		}

		return $tax_status;
	}


	/**
	 * Whether review_count_statuses() widens a taxonomy's term counts to every non-trashed status.
	 *
	 * @since 5.8.2
	 * @param WP_Taxonomy $taxonomy the taxonomy.
	 * @return bool
	 */
	public function counts_all_statuses( WP_Taxonomy $taxonomy ): bool {
		// if filtered out, don't need to look at taxonomy. N.B. Odd format for compatibility.
		/**
		 * Filter to select which taxonomies with default term count to be modified to count all non-trashed posts.
		 *
		 * In prior versions input parameter was an array of all affected post types.
		 *
		 * @param array $taxs document taxonomies .
		 */
		if ( ! in_array( $taxonomy->name, apply_filters( 'document_taxonomy_term_count', array( $taxonomy->name ) ), true ) ) {
			return false;
		}

		// check if taxonomy has a callback defined or is not for documents.
		return '' === $taxonomy->update_count_callback && in_array( 'document', $taxonomy->object_type, true );
	}

	/**
	 * Hooks the REST term responses of taxonomies whose counts include non-public documents.
	 *
	 * @since 5.8.2
	 * @return void
	 */
	public function filter_rest_term_counts(): void {
		foreach ( get_object_taxonomies( 'document', 'objects' ) as $taxonomy ) {
			if ( $taxonomy->show_in_rest && $this->counts_all_statuses( $taxonomy ) ) {
				add_filter( 'rest_' . $taxonomy->name . '_query', array( $this, 'rest_term_public_query' ), 10, 2 );
				add_filter( 'rest_prepare_' . $taxonomy->name, array( $this, 'rest_term_public_count' ), 10, 2 );
			}
		}
	}

	/**
	 * Whether the current user may see term counts that include every user's non-public documents.
	 *
	 * @since 5.8.2
	 * @return bool
	 */
	private function can_see_all_status_counts(): bool {
		return current_user_can( 'edit_others_documents' ) && current_user_can( 'read_private_documents' );
	}

	/**
	 * Makes hide_empty and orderby=count in REST term queries use published-only counts.
	 *
	 * Both otherwise use the stored all-status count, which would reveal terms that only
	 * non-public documents carry, and their relative sizes.
	 *
	 * @since 5.8.2
	 * @param array<string, mixed> $args    get_terms() arguments.
	 * @param WP_REST_Request      $request the request.
	 * @return array<string, mixed>
	 */
	public function rest_term_public_query( $args, $request ) {
		unset( $request );
		if ( $this->can_see_all_status_counts() || ! is_array( $args ) || empty( $args['taxonomy'] ) ) {
			return $args;
		}

		if ( isset( $args['orderby'] ) && 'count' === $args['orderby'] ) {
			$args['orderby'] = 'name';
		}

		if ( ! empty( $args['hide_empty'] ) ) {
			$tt_ids  = array_keys( $this->published_term_counts( (string) $args['taxonomy'] ) );
			$visible = get_terms(
				array(
					'taxonomy'         => $args['taxonomy'],
					'term_taxonomy_id' => $tt_ids ? $tt_ids : array( 0 ),
					'hide_empty'       => false,
					'fields'           => 'ids',
				)
			);
			$visible = is_array( $visible ) ? array_map( 'intval', $visible ) : array();
			if ( ! empty( $args['include'] ) ) {
				$visible = array_intersect( $visible, wp_parse_id_list( $args['include'] ) );
			}
			$args['include']    = $visible ? array_values( $visible ) : array( 0 );
			$args['hide_empty'] = false;
		}

		return $args;
	}

	/**
	 * Replaces a REST term's count with its published-only count for users who can't see every non-public document.
	 *
	 * The stored count includes drafts, pending and private documents (see review_count_statuses()),
	 * which the Documents screens show on purpose but anonymous REST requests mustn't see.
	 *
	 * @since 5.8.2
	 * @param WP_REST_Response $response the term response.
	 * @param WP_Term          $term     the term.
	 * @return WP_REST_Response
	 */
	public function rest_term_public_count( $response, $term ) {
		if ( $this->can_see_all_status_counts() || ! $response instanceof WP_REST_Response || ! $term instanceof WP_Term ) {
			return $response;
		}

		$data = $response->get_data();
		if ( isset( $data['count'] ) ) {
			$counts        = $this->published_term_counts( $term->taxonomy );
			$data['count'] = $counts[ (int) $term->term_taxonomy_id ] ?? 0;
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Published-only term counts for a taxonomy, keyed by term_taxonomy_id, computed once per request.
	 *
	 * Counts what core would count without review_count_statuses(): published objects of the taxonomy's post types.
	 *
	 * @since 5.8.2
	 * @param string $taxonomy taxonomy name.
	 * @return array<int, int>
	 */
	private function published_term_counts( string $taxonomy ): array {
		wp_cache_add_non_persistent_groups( 'wpdr_term_counts' );
		$counts = wp_cache_get( $taxonomy, 'wpdr_term_counts' );
		if ( is_array( $counts ) ) {
			return $counts;
		}

		global $wpdb;
		$tax_obj    = get_taxonomy( $taxonomy );
		$post_types = $tax_obj ? array_values( array_filter( $tax_obj->object_type, 'post_type_exists' ) ) : array();

		$counts = array();
		if ( empty( $post_types ) ) {
			return $counts;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.term_taxonomy_id, COUNT(*) AS cnt FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy = %s AND p.post_status = 'publish' AND p.post_type IN ( {$placeholders} )
				GROUP BY tr.term_taxonomy_id",
				array_merge( array( $taxonomy ), $post_types )
			)
		);
		// phpcs:enable

		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->term_taxonomy_id ] = (int) $row->cnt;
		}
		wp_cache_set( $taxonomy, $counts, 'wpdr_term_counts' );

		return $counts;
	}

	/**
	 * Ensures that any system limit on revisions does not apply to documents.
	 *
	 * @since 3.2.2
	 *
	 * @param int      $num  default value for the number of revisions for the post_type.
	 * @param ?WP_Post $post current post.
	 */
	public function manage_document_revisions_limit( int $num, ?WP_Post $post ): int {
		if ( ! $post || ! $this->verify_post_type( $post ) ) {
			return $num;
		}

		// Set default number as unlimited.
		$num = -1;
		/**
		 * Filters the number of revisions to keep for documents.
		 *
		 * This should normally be unlimited and setting it can make attachments unaccessible.
		 *
		 * Note particularly that Autosaves are revisions, so count towards the total.
		 *
		 * @since 3.2.2
		 *
		 * @param int $limit Number of revisions to keep (-1 for unlimited).
		 */
		$num = apply_filters( 'document_revisions_limit', $num );

		return $num;
	}


	/**
	 * Returns the.document id associated with a post in a standard format.
	 *
	 * @param int $post_id ID of a post object that is an attachment.
	 * @return string
	 */
	public function format_doc_id( int $post_id ): string {
		return '<!-- WPDR ' . trim( (string) $post_id ) . ' -->';
	}


	/**
	 * Gets a file extension from a post.
	 *
	 * @since 0.5
	 * @param object|int|string $document_or_attachment document or attachment.
	 * @return string the extension to the latest revision
	 */
	public function get_file_type( $document_or_attachment = '' ): string {
		if ( '' === $document_or_attachment ) {
			global $post;
			$document_or_attachment = $post;
		}

		if ( ! is_object( $document_or_attachment ) ) {
			$document_or_attachment = get_post( $document_or_attachment );
		}

		// note, changing $post here would break $post in the global scope
		// rename $post to attachment, or grab the attachment from $post
		// either way, $attachment is now the object we're looking to query.
		if ( 'attachment' === get_post_type( $document_or_attachment ) ) {
			$attachment = $document_or_attachment;
		} elseif ( 'document' === get_post_type( $document_or_attachment ) ) {
			$latest_revision = $this->get_latest_revision( $document_or_attachment->ID );

			// verify a previous revision exists.
			if ( ! $latest_revision ) {
				return '';
			}

			$attachment = $this->get_document( $latest_revision->ID );

			// quick check in case post_content somehow doesn't represent an attachment,
			// or in case some sort of non-document, non-attachment object/ID was passed.
			if ( ! $attachment ) {
				return '';
			}
		} else {
			return '';
		}

		// no need to get the correct directory as we just want the extension.
		return $this->get_extension( get_attached_file( $attachment->ID ) );
	}


	/**
	 * Dynamically sets the Featured Image Size for Documents when not set by theme.
	 *
	 * @since 3.7
	 * @param string|int[] $size    Requested image size. Can be any registered image size name, or
	 *                              an array of width and height values in pixels (in that order).
	 * @param int          $post_id The post ID.
	 * @return string|array<int, mixed> the (possibly overridden) image size.
	 */
	public function document_featured_image_size( $size, int $post_id ) {
		if ( 'post-thumbnail' !== $size || ! $this->verify_post_type( $post_id ) ) {
			return $size;
		}

		$size = array(
			get_option( 'thumbnail_size_w' ),
			get_option( 'thumbnail_size_h' ),
		);

		/**
		 * Filters the post-thumbnail size parameters (used only if this image size has not been set).
		 *
		 * @since 3.6
		 *
		 * @param mixed[] $size default values for the image size.
		 */
		return apply_filters( 'document_post_thumbnail', $size );
	}

	/**
	 * Return an empty excerpt for documents on front end views to avoid leaking
	 * revision notes (except if the user could see them by editting the post).
	 *
	 * @since 3.3.0
	 * @param mixed $excerpt The original excerpt text associated with a post.
	 * @param mixed $post    The post object. Defaults to the current post.
	 *
	 * @return mixed
	 */
	public function empty_excerpt_return( $excerpt, $post = null ) {
		$post = get_post( $post );
		if ( ! is_string( $excerpt ) || '' === $excerpt || ! $post || ! $this->verify_post_type( $post ) ) {
			return $excerpt;
		}

		// suppress only if user could not edit the (parent) post and see it.
		$post_test = ( 0 === $post->post_parent ? $post->ID : $post->post_parent );
		if ( ! current_user_can( 'edit_document', $post_test ) ) {
			return '';
		}

		return $excerpt;
	}

	/**
	 * Filters the WHERE clause in the SQL for an adjacent post query.
	 *
	 * Add 1=0 test to WHERE clause for documents for a single page.
	 *
	 * @since 3.3.0
	 *
	 * Core always passes all five arguments, but themes and plugins sometimes apply
	 * this filter themselves with fewer or non-canonical ones (#732), so accept
	 * anything and fall back to the current post.
	 *
	 * @param mixed $where          The `WHERE` clause in the SQL.
	 * @param mixed $in_same_term   Whether post should be in a same taxonomy term.
	 * @param mixed $excluded_terms Array of excluded term IDs, or comma-separated string.
	 * @param mixed $taxonomy       Taxonomy. Used to identify the term used when `$in_same_term` is true.
	 * @param mixed $post           WP_Post object. Defaults to the current post.
	 *
	 * @return mixed
	 */
	public function suppress_adjacent_doc( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = 'category', $post = null ) {
		$post = $post instanceof WP_Post ? $post : get_post();
		if ( ! is_string( $where ) || ! $post || ! $this->verify_post_type( $post ) ) {
			return $where;
		}

		// Leakage arises on queries on a single page.
		if ( ! is_singular() ) {
			return $where;
		}

		return $where . ' AND 1 = 0 ';
	}

	/**
	 * Review WP_Query SQL results.
	 *
	 * Only invoked when user should NOT access documents via 'read' but does not have 'read_documents'. Remove any documents.
	 *
	 * @param WP_Post[] $results      Array of post objects.
	 * @param WP_Query  $query_object Query object.
	 * @return WP_Post[] Array of post objects.
	 */
	public function posts_results( array $results, WP_Query $query_object ): array {
		$match = false;
		foreach ( $results as $key => $result ) {
			// confirm a document.
			if ( $this->verify_post_type( $result ) ) {
				// user has no access, remove from result.
				unset( $results[ $key ] );
				$match = true;
			}
		}
		// re-evaluate count.
		if ( $match ) {
			// reindex array.
			$results = array_values( $results );

			$query_object->post_count  = count( $results );
			$query_object->found_posts = $query_object->post_count;
			$query_object->is_404      = (bool) ( 0 === $query_object->post_count );
		}

		return $results;
	}

	/**
	 * Removes Private or Protected from document titles in RSS feeds.
	 *
	 * @since 1.0
	 * @param string $prepend the sprintf formatted string to prepend to the title.
	 * @return string just the string
	 */
	public function no_title_prepend( string $prepend ): string {
		global $post;

		if ( ! isset( $post->ID ) || ! $this->verify_post_type( $post ) ) {
			return $prepend;
		}

		return '%s';
	}

	/**
	 * Adds EditFlow / PublishPress Status support for post status to the admin table.
	 *
	 * @since 3.3.0
	 * @param array<string, string> $defaults the column chosen of the all documents list.
	 * @return array<string, string> the updated column list.
	 */
	public function add_post_status_column( array $defaults ): array {
		// find place to slice (after author).
		$author_col = 0;
		foreach ( $defaults as $key => $dflt ) {
			++$author_col;
			if ( 'author' === $key ) {
				break;
			}
		}

		// get checkbox and title.
		$output = array_slice( $defaults, 0, $author_col );

		// splice in workflow state.
		$output['status'] = __( 'Status', 'wp-document-revisions' );

		// get the rest of the columns.
		$output = array_merge( $output, array_slice( $defaults, $author_col ) );

		return $output;
	}

	/**
	 * Adds EditFlow / PublishPress Status support for post status to the admin table (when using Custom statuses).
	 *
	 * @since 3.3.0
	 * @param string $column_name the column name of the all documents list to be populated.
	 * @param int    $post_id     the post id of the all documents list to be populated.
	 */
	public function post_status_column_cb( string $column_name, $post_id ): void {

		// verify column.
		if ( 'status' !== $column_name || ! $this->verify_post_type( $post_id ) ) {
			return;
		}

		$wp_status = array(
			'publish' => __( 'Published', 'wp-document-revisions' ),
			'draft'   => __( 'Draft', 'wp-document-revisions' ),
			'future'  => __( 'Scheduled', 'wp-document-revisions' ),
			'private' => __( 'Private', 'wp-document-revisions' ),
			'pending' => __( 'Pending Review', 'wp-document-revisions' ),
			'trash'   => __( 'Trash', 'wp-document-revisions' ),
		);

		$post   = get_post( $post_id );
		$status = $post->post_status;
		// Try builtin first.
		if ( array_key_exists( $status, $wp_status ) ) {
			echo esc_html( $wp_status[ $status ] );
			return;
		}

		// Try to see if EF Custom Status.
		$res = get_term_by( 'slug', $status, self::$taxonomy_key_val );
		if ( ! $res ) {
			// not found.
			echo esc_html( $status );
		} else {
			echo esc_html( $res->name );
		}
	}
}
