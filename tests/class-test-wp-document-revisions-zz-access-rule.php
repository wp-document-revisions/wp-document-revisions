<?php
/**
 * Tests the .htaccess rule that blocks direct access to document files (GHSA-27ff-q64q-m928).
 *
 * @author Ben Balter <ben@balter.com>
 * @package WP_Document_Revisions
 */

/**
 * Direct file access rule tests.
 *
 * Named with a zz- prefix so it runs after the order-dependent count tests.
 */
class Test_WP_Document_Revisions_Zz_Access_Rule extends WP_UnitTestCase {

	/**
	 * The rule written for a site at the domain root.
	 */
	public function test_rule_has_no_leading_slash_at_domain_root() {
		$this->assertSame(
			"RewriteCond %{REQUEST_FILENAME} -f\nRewriteRule wp-content/uploads/(\d{4}/\d{2}/)?[a-f0-9]{32}(\.\w{1,7})?/?$ /- [F,NC]",
			$this->rule( 'http://example.org', 'wp-content/uploads' )
		);
	}

	/**
	 * A site in a subdirectory gets the same rule, since .htaccess sits in that subdirectory.
	 */
	public function test_rule_has_no_home_path_in_subdirectory() {
		$this->assertSame(
			"RewriteCond %{REQUEST_FILENAME} -f\nRewriteRule wp-content/uploads/(\d{4}/\d{2}/)?[a-f0-9]{32}(\.\w{1,7})?/?$ /- [F,NC]",
			$this->rule( 'http://example.org/blog', '/wp-content/uploads/' )
		);
	}

	/**
	 * Sites that opted in get .htaccess rewritten once, then not again.
	 */
	public function test_refresh_flushes_once() {
		global $wpdr;
		update_option( 'wpdr_db_version', '1.0' );
		$flushes = 0;
		$count   = function ( $hard ) use ( &$flushes ) {
			++$flushes;
			return $hard;
		};
		add_filter( 'flush_rewrite_rules_hard', $count );

		$wpdr->refresh_access_rule();
		$wpdr->refresh_access_rule();

		remove_filter( 'flush_rewrite_rules_hard', $count );
		$this->assertSame( 1, $flushes );
		$this->assertSame( '1.1', get_option( 'wpdr_db_version' ) );
	}

	/**
	 * Generate the rule for a home URL and filter value.
	 *
	 * @param string $home    Home URL.
	 * @param string $pattern Value returned by document_stop_file_access_pattern.
	 */
	private function rule( string $home, string $pattern ): string {
		global $wpdr;
		$home_filter    = function () use ( $home ) {
			return $home;
		};
		$pattern_filter = function () use ( $pattern ) {
			return $pattern;
		};
		add_filter( 'home_url', $home_filter );
		add_filter( 'document_stop_file_access_pattern', $pattern_filter );
		$base  = wp_parse_url( $home, PHP_URL_PATH );
		$base  = $base ? trailingslashit( $base ) : '/';
		$rules = $wpdr->mod_rewrite_rules( 'RewriteRule ^WPDR ' . $base . '- [QSA,L]' );
		remove_filter( 'home_url', $home_filter );
		remove_filter( 'document_stop_file_access_pattern', $pattern_filter );
		return $rules;
	}
}
