<?php
/**
 * WP Document Revisions Revisions Trait
 *
 * @package WP_Document_Revisions
 */

// direct file access protection.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Revision data, caching, and lock management functionality for WP_Document_Revisions.
 */
trait WP_Document_Revisions_Revisions {

	/**
	 * List of document revisions to keep (used to keep them if other processes would delete them).
	 *
	 * @var int[][]
	 *
	 * @since 3.7.0
	 */
	private static $revns = array();

	/**
	 * Retrieves all revisions for a given post (including the current post)
	 * Workaround for #16215 to ensure revision author is accurate
	 * http://core.trac.wordpress.org/ticket/16215.
	 * Workaround removed as a) 16215 fixed 6 years ago and b) gives erroneous results
	 *
	 * @since 1.0
	 * @param ?int $post_id the post ID.
	 * @return WP_Post[] array of post objects
	 */
	public function get_revisions( ?int $post_id ) {
		$document = get_post( $post_id );

		if ( ! $document || 'document' !== $document->post_type ) {
			return array();
		}

		$cache = wp_cache_get( $post_id, 'document_revisions' );
		if ( is_array( $cache ) && $cache ) {
			return $this->clone_revisions( $cache );
		}

		// Before post is saved GMT fields are zero.
		if ( '0000-00-00 00:00:00' === $document->post_modified_gmt ) {
			$document->post_modified_gmt = current_time( 'mysql', true );
		}
		// correct the modified date.
		$document->post_date = gmdate( 'Y-m-d H:i:s', (int) get_post_modified_time( 'U', false, $post_id ) );

		// fix for Quotes in the most recent post because it comes from get_post.
		$document->post_excerpt = html_entity_decode( $document->post_excerpt );

		// get revisions, remove autosaves, and prepend the post.
		// phpcs:disable WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters
		$get_revs = wp_get_post_revisions(
			$post_id,
			array(
				'order'            => 'DESC',
				'suppress_filters' => true,   // try to avoid 'perm' overrides.
			)
		);
		// phpcs:enable WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters

		$revs = array();
		foreach ( $get_revs as $id => &$get_rev ) {
			if ( ! wp_is_post_autosave( $get_rev ) ) {
				// not an autosave.
				$revs[ $id ] = $get_rev;
			}
		}
		array_unshift( $revs, $document );

		wp_cache_set( $post_id, $revs, 'document_revisions' );

		return $this->clone_revisions( $revs );
	}

	/**
	 * Counts a document's versions as its Revision Log lists them.
	 *
	 * The document comes first in get_revisions(), and usually its latest revision is a copy of
	 * it, so that copy isn't counted twice. When the latest revision holds a different file (e.g.
	 * after Validate Structure links a newer upload) or there is none, nothing is subtracted.
	 *
	 * @since 5.8.6
	 * @param int $post_id the document ID.
	 */
	public function count_revisions( int $post_id ): int {
		$revisions = array_values( $this->get_revisions( $post_id ) );
		$count     = count( $revisions );
		if ( $count > 1 && $this->extract_document_id( $revisions[0]->post_content ) === $this->extract_document_id( $revisions[1]->post_content ) ) {
			--$count;
		}
		return $count;
	}

	/**
	 * Copies a list of revisions so callers can't change the cached objects.
	 *
	 * The non-persistent object cache returns arrays by value, but the WP_Post objects
	 * inside are shared, so a caller changing one (as get_latest_revision() does)
	 * changed every later get_revisions() result in the request.
	 *
	 * @since 5.6.0
	 * @param WP_Post[] $revisions the cached revisions.
	 * @return WP_Post[]
	 */
	private function clone_revisions( array $revisions ): array {
		return array_map(
			static function ( $revision ) {
				return clone $revision;
			},
			$revisions
		);
	}

	/**
	 * Clears a document's cached revisions when it, one of its revisions or one of its
	 * attachments changes.
	 *
	 * Hooked to clean_post_cache, which core runs whenever a post is inserted, updated
	 * or deleted, so revisions deleted with wp_delete_post_revision() and attachments
	 * added or deleted are covered, not just saves of the document.
	 *
	 * @since 5.6.0
	 * @param int          $post_id the post ID.
	 * @param WP_Post|null $post    the post object.
	 */
	public function flush_revision_cache( $post_id, $post = null ): void {
		$post = $post instanceof WP_Post ? $post : get_post( (int) $post_id );
		if ( ! $post ) {
			return;
		}

		$documents = array();
		if ( 'document' === $post->post_type ) {
			$documents[] = (int) $post->ID;
		}
		if ( $post->post_parent && 'document' === get_post_type( $post->post_parent ) ) {
			$documents[] = (int) $post->post_parent;
		}

		foreach ( $documents as $document_id ) {
			wp_cache_delete( $document_id, 'document_revision_indices' );
			wp_cache_delete( $document_id, 'document_revisions' );
		}
	}


	/**
	 * Returns the user who saved a document version.
	 *
	 * The document itself comes first in get_revisions(), and a document's post_author
	 * is its owner, not whoever uploaded the current file. For the document, this
	 * returns the author of its latest revision (WordPress records the saving user
	 * there), falling back to the owner when there are no revisions yet or the latest
	 * one has no author (e.g. saved by cron or WP-CLI). For a revision, it returns the
	 * revision's author.
	 *
	 * @since 5.6.0
	 * @param int|WP_Post $revision the document or revision.
	 * @return int user ID, or 0 if unknown.
	 */
	public function get_revision_author( $revision ): int {
		$revision = get_post( $revision );
		if ( ! $revision ) {
			return 0;
		}

		$author = (int) $revision->post_author;
		if ( 'document' === $revision->post_type ) {
			$revisions = $this->get_revisions( $revision->ID );
			if ( isset( $revisions[1] ) && (int) $revisions[1]->post_author > 0 ) {
				$author = (int) $revisions[1]->post_author;
			}
		}

		/**
		 * Filters the user shown as having saved a document version.
		 *
		 * @since 5.6.0
		 *
		 * @param int     $author   user ID.
		 * @param WP_Post $revision the document or revision.
		 */
		return (int) apply_filters( 'document_revision_author', $author, $revision );
	}

	/**
	 * Returns a modified WP Query object of a document and its revisions
	 * Corrects the authors bug.
	 *
	 * @since 1.0.4
	 * @param int  $post_id the ID of the document.
	 * @param bool $feed (optional) whether this is a feed.
	 * @return WP_Query|bool the WP_Query object, false on failure
	 */
	public function get_revision_query( int $post_id, bool $feed = false ) {
		$posts = $this->get_revisions( $post_id );

		if ( ! $posts ) {
			return false;
		}

		// suppress revisions if user cannot read them to keep just the document.
		if ( ! current_user_can( 'read_document_revisions' ) ) {
			$posts = array_slice( $posts, 0, 1, true );
		}

		$rev_query              = new WP_Query();
		$rev_query->posts       = $posts;
		$rev_query->post_count  = count( $posts );
		$rev_query->found_posts = $rev_query->post_count;
		$rev_query->is_404      = (bool) ( 0 === $rev_query->post_count );
		$rev_query->post        = ( $rev_query->is_404 ? null : $posts[0] );
		$rev_query->is_feed     = $feed;
		$rev_query->query_vars  = array(
			'cache_results' => false,
			'fields'        => 'all',
		);
		$rev_query->rewind_posts();

		return $rev_query;
	}


	/**
	 * Given a post ID, returns the latest revision attachment.
	 *
	 * @param int $post_id the post id.
	 * @return WP_Post|false latest revision object
	 */
	public function get_latest_revision( $post_id ) {
		if ( is_object( $post_id ) ) {
			$post_id = $post_id->ID;
		}

		$revisions = $this->get_revisions( $post_id );

		if ( ! $revisions ) {
			return false;
		}

		// verify that there's an upload ID in the content field
		// if there's no upload ID for some reason, default to latest attached upload.
		if ( ! $this->get_document( $revisions[0]->ID ) ) {
			$attachments = $this->get_attachments( $post_id );

			if ( empty( $attachments ) ) {
				return false;
			}

			$latest_attachment = reset( $attachments );
			if ( is_numeric( $revisions[0]->post_content ) ) {
				$revisions[0]->post_content = $this->format_doc_id( (int) $revisions[0]->post_content );
			} elseif ( empty( $revisions[0]->post_content ) ) {
				$revisions[0]->post_content = $this->format_doc_id( $latest_attachment->ID );
			}
		}

		return $revisions[0];
	}


	/**
	 * Given a revision id (post->ID) returns the revisions spot in the sequence.
	 *
	 * @since 0.5
	 * @param int $revision_id the revision ID.
	 * @return int|false revision number, or false if the revision has no parent.
	 */
	public function get_revision_number( int $revision_id ) {
		$revision = get_post( $revision_id );

		if ( ! isset( $revision->post_parent ) ) {
			return false;
		}

		$index = $this->get_revision_indices( $revision->post_parent );

		return array_search( $revision_id, $index, true );
	}


	/**
	 * Ajax Callback to change filelock on lock override.
	 *
	 * @since 0.5
	 * @param bool $send_notice (optional) whether or not to send an e-mail to the former lock owner.
	 */
	public function override_lock( bool $send_notice = true ): void {
		check_ajax_referer( 'wp-document-revisions', 'nonce' );

		$post_id = ( isset( $_POST['post_id'] ) ? (int) sanitize_text_field( wp_unslash( $_POST['post_id'] ) ) : false );

		// verify current user can edit
		// consider a specific permission check here.
		if ( ! $post_id || ! current_user_can( 'edit_document', $post_id ) || ! current_user_can( 'override_document_lock' ) ) {
			wp_die( esc_html__( 'Not authorized', 'wp-document-revisions' ) );
		}

		// verify that there is a lock.
		$current_owner = wp_check_post_lock( $post_id );
		if ( ! ( $current_owner ) ) {
			wp_die( '-1' );
		}

		$this->take_document_lock( $post_id, $current_owner, $send_notice );

		wp_die( '1' );
	}

	/**
	 * Gives the current user the lock on a document, notifying the previous owner.
	 *
	 * Callers are responsible for checking that the current user may override the lock.
	 *
	 * @since 5.6.0
	 * @param int  $post_id     the document ID.
	 * @param int  $owner_id    the user who held the lock, or 0 if unknown.
	 * @param bool $send_notice (optional) whether or not to send an e-mail to the former lock owner.
	 */
	public function take_document_lock( int $post_id, int $owner_id, bool $send_notice = true ): void {
		// update the lock.
		wp_set_post_lock( $post_id );

		// get the current user ID.
		$current_user_id = get_current_user_id();

		/**
		 * Filters the option to send a locked document override email.
		 *
		 * @param boolean $send_notice selector whether to send the locked document.
		 */
		if ( apply_filters( 'send_document_override_notice', $send_notice ) && $owner_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			$this->send_override_notice( $post_id, $owner_id, $current_user_id );
		}

		/**
		 * Fires after a user overrides another user's lock on a document.
		 *
		 * @param int $post_id         the document ID.
		 * @param int $current_user_id the user who now holds the lock.
		 * @param int $owner_id        the user who held the lock.
		 */
		do_action( 'document_lock_override', $post_id, $current_user_id, $owner_id );
	}


	/**
	 * Clears cache on post_save_document.
	 *
	 * @param int     $post_id the post ID.
	 * @param WP_Post $post    Post object.
	 * @param bool    $update  Whether this is an existing post being updated.
	 */
	public function clear_cache( int $post_id, WP_Post $post, bool $update ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		wp_cache_delete( $post_id, 'document_revision_indices' );
		wp_cache_delete( $post_id, 'document_revisions' );
		clean_post_cache( $post_id );
	}


	/**
	 * Given a post object, returns all attached uploads.
	 *
	 * @since 0.5
	 * @param WP_Post|int|null $document (optional) post object.
	 * @return WP_Post[] all attached uploads
	 */
	public function get_attachments( $document = null ) {
		if ( is_null( $document ) || '' === $document ) {
			global $post;
			$document = $post;
		}

		// verify that it's an object.
		if ( ! is_object( $document ) ) {
			$document = get_post( $document );
		}

		// check for revisions.
		$parent = wp_is_post_revision( $document );
		if ( $parent ) {
			$document = get_post( $parent );
		}

		// check for attachments.
		if ( 'attachment' === $document->post_type ) {
			$document = get_post( $document->post_parent );
		}

		if ( ! isset( $document->ID ) ) {
			return array();
		}

		$args = array(
			'post_parent' => $document->ID,
			'post_status' => 'inherit',
			'post_type'   => 'attachment',
			'order'       => 'DESC',
			'orderby'     => 'post_date',
		);

		/**
		 * Filters the plugin query to fetch all the attachments of a parent post.
		 *
		 * @param mixed[] $args Delivered WP Query to fetch all attachments for a document.
		 */
		$args = apply_filters( 'document_revision_query', $args );

		return get_children( $args );
	}

	/**
	 * Checks if document is locked, if so, returns the lock holder's name.
	 *
	 * @since 0.5
	 * @param WP_Post|int $document the post object or postID.
	 * @return bool|string false if no lock, user's display name if locked
	 */
	public function get_document_lock( $document ) {
		if ( ! is_object( $document ) ) {
			$document = get_post( $document );
		}

		if ( ! $document ) {
			return false;
		}

		// get the post lock.
		$user = wp_check_post_lock( $document->ID );
		if ( ! ( $user ) ) {
			$user = false;
		}

		// allow others to shortcircuit.
		/**
		 * Filters the user locking the document file.
		 *
		 * @param int|false $user     user ID locking the document, or false if none.
		 * @param WP_Post   $document Post object.
		 */
		$user = apply_filters( 'document_lock_check', $user, $document );

		if ( ! $user ) {
			return false;
		}

		// get displayname from userID.
		$last_user = get_userdata( $user );
		return ( $last_user ) ? $last_user->display_name : __( 'Somebody', 'wp-document-revisions' );
	}

	/**
	 * For a given post, builds a 1-indexed array of revision post ID's.
	 *
	 * @since 0.5
	 * @param int $post_id the parent post id.
	 * @return int[] 1-indexed array of revision post IDs
	 */
	public function get_revision_indices( int $post_id ): array {
		$cache = wp_cache_get( $post_id, 'document_revision_indices' );
		if ( $cache ) {
			return $cache;
		}

		$revs = wp_get_post_revisions(
			$post_id,
			array(
				'order' => 'ASC',
			)
		);

		$i = 1;

		// ignore autosaves keeping only real revisions.
		$output = array();
		foreach ( $revs as $rev ) {
			if ( ! wp_is_post_autosave( $rev ) ) {
				// not an autosave.
				$output[ $i++ ] = $rev->ID;
			}
		}

		if ( ! empty( $output ) ) {
			wp_cache_set( $post_id, $output, 'document_revision_indices' );
		}

		return $output;
	}

	/**
	 * Given a revision number (e.g., 4 from foo-revision-4) returns the revision ID.
	 *
	 * @since 0.5
	 * @param int $revision_num the 1-indexed revision #.
	 * @param int $post_id the ID of the parent post.
	 * @return int the ID of the revision
	 */
	public function get_revision_id( int $revision_num, int $post_id ) {
		$index = $this->get_revision_indices( $post_id );

		return $index[ $revision_num ] ?? false;
	}

	/**
	 * E-mails current lock owner to notify them that they lost their file lock.
	 *
	 * @since 0.5
	 * @param int $post_id id of document lock being overridden.
	 * @param int $owner_id id of current document owner.
	 * @param int $current_user_id id of user overriding lock.
	 * @return bool true on success, false on fail
	 */
	public function send_override_notice( int $post_id, int $owner_id, int $current_user_id ): bool {
		// get lock owner's details.
		$lock_owner = get_userdata( $owner_id );

		// get the current user's details.
		$current_user = get_userdata( $current_user_id );

		// get the post.
		$document = get_post( $post_id );

		// build the subject.
		// translators: %1$s is the blog name, %2$s is the overriding user, %3$s is the document title.
		$subject = sprintf( __( '%1$s: %2$s has overridden your lock on %3$s', 'wp-document-revisions' ), get_bloginfo( 'name' ), $current_user->display_name, $document->post_title );
		/**
		 * Filters the locked document email subject text.
		 *
		 * @param string $subject delivered email subject text.
		 */
		$subject = apply_filters( 'lock_override_notice_subject', $subject ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		// build the message.
		// translators: %s is the user's name.
		$message = sprintf( __( 'Dear %s:', 'wp-document-revisions' ), $lock_owner->display_name ) . "\n\n";
		// translators: %1$s is the overriding user, %2$s is the user's email, %3$s is the document title, %4$s is the document URL.
		$message .= sprintf( __( '%1$s (%2$s), has overridden your lock on the document %3$s (%4$s).', 'wp-document-revisions' ), $current_user->display_name, $current_user->user_email, $document->post_title, get_permalink( $document->ID ) ) . "\n\n";
		$message .= __( 'Any changes you have made will be lost.', 'wp-document-revisions' ) . "\n\n";
		// translators: %s is the blog name.
		$message .= sprintf( __( '- The %s Team', 'wp-document-revisions' ), get_bloginfo( 'name' ) );
		/**
		 * Filters the locked document email message text.
		 *
		 * @param string $message delivered email message text.
		 */
		$message = apply_filters( 'lock_override_notice_message', $message ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

		/**
		 * Filters the lost lock document email text.
		 *
		 * @param string  $message         lost lock email message text.
		 * @param int     $post_id         document id.
		 * @param int     $current_user_id current user id (who has lost lock).
		 * @param WP_User $lock_owner      locking user details.
		 */
		$message = apply_filters( 'document_lock_override_email', $message, $post_id, $current_user_id, $lock_owner );

		// send mail.
		return wp_mail( $lock_owner->user_email, $subject, $message );
	}

	/**
	 * Check whether we can delete a document revision (to block external functionality).
	 *
	 * @since 3.7
	 * @param WP_Post|false|null $delete       Whether to go forward with deletion.
	 * @param WP_Post            $post         Post object.
	 * @param bool               $force_delete Whether to bypass the Trash.
	 * @return WP_Post|false|null  Null - No opinion (will run deletion); $post - Bypass delete.
	 */
	public function possibly_delete_revision( $delete, WP_Post $post, bool $force_delete ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// bail if not a revision, an autosave or already decided not to delete.
		if ( 'revision' !== $post->post_type || wp_is_post_autosave( $post ) || ! is_null( $delete ) ) {
			// only process revisions.
			return $delete;
		}

		// is it for a document.
		$doc = $post->post_parent;
		if ( 0 === $doc || ! $this->verify_post_type( $doc ) ) {
			// not a document revision.
			return $delete;
		}

		// do we want to allow deletion by known processes (eg PublishPress Revisions).
		/**
		 * Filter to allow revision deletion. Set to true to bypass these tests and allow delete.
		 *
		 * @since 3.7
		 *
		 * @param bool    $allow_deletion default to not allow deletion.
		 * @param WP_Post $post  Post object.
		 */
		if ( apply_filters( 'document_allow_revision_deletion', false, $post ) ) {
			return null;
		}

		// Have we loaded our admin.
		// If not, we need to continue as it is external functionality trying to delete our revision.
		if ( is_null( $this->admin ) ) {
			$this->admin_init( true );
		}
		// are we in the scope of deleting a document so OK to delete.
		// we can delete a revision if we started with a document or is beyond limit.
		if ( $this->admin->is_deleting() ) {
			return $delete;
		}

		// have we processed the document (so have the keep list).
		if ( array_key_exists( $doc, self::$revns ) ) {
			return ( in_array( $post->ID, self::$revns[ $doc ], true ) ? false : $delete );
		}

		// do we keep all document revisions.
		$keep = wp_revisions_to_keep( get_post( $doc ) );
		if ( -1 === $keep ) {
			// keep all.
			return false;
		}

		// or none. (But we won't respect that for documents).
		if ( 0 === $keep ) {
			return false;
		}

		// have we created the keep list of revisions.
		if ( ! array_key_exists( $doc, self::$revns ) ) {
			global $wpdr;
			$all_revns           = $wpdr->get_revisions( $doc );
			self::$revns[ $doc ] = array_map(
				static function ( WP_Post $revision ): int {
					return (int) $revision->ID;
				},
				array_slice( $all_revns, 0, $keep )
			);
		}

		if ( in_array( $post->ID, self::$revns[ $doc ], true ) ) {
			// in the keep list, do not delete.
			return false;
		}

		return $delete;
	}
}
