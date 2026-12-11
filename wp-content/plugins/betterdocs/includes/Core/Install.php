<?php
namespace WPDeveloper\BetterDocs\Core;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


use WPDeveloper\BetterDocs\Utils\Base;
use WPDeveloper\BetterDocs\Utils\Database;
use WPDeveloper\BetterDocs\Dependencies\DI\Container;

class Install extends Base {
	/**
	 * Container
	 * @var Container
	 */
	public $container;
	/**
	 * Database
	 * @var Database
	 */
	public $database;

	public function __construct( Container $container ) {
		$this->container = $container;
		$this->database  = $this->container->get( Database::class );

		register_activation_hook( BETTERDOCS_PLUGIN_FILE, [ $this, 'activate' ] );
		register_deactivation_hook( BETTERDOCS_PLUGIN_FILE, [ $this, 'deactivate' ] );

		//Update message for showing notice for new release
		add_action( 'in_plugin_update_message-betterdocs/betterdocs.php', [ $this, 'plugin_update_message' ], 10, 2 );
		add_action( 'init', [ $this, 'check_db_updates' ], 1 );
		add_action( 'init', [ $this, 'check_version' ], 5 );

		// Background continuations for upgrade work too large for one request:
		// the analytics duplicate merge and the search keyword_hash backfill.
		add_action( 'betterdocs_continue_db_upgrade', [ $this, 'continue_db_upgrade' ] );
		add_action( 'betterdocs_backfill_search_keyword_hash', [ $this, 'continue_keyword_hash_backfill' ] );
	}

	/**
	 * This is for upgrade message.
	 *
	 * @param mixed $plugin_data
	 * @param mixed $response
	 * @return void
	 */
	public function plugin_update_message( $plugin_data, $response ) {
		if ( isset( $response->upgrade_notice ) ) {
			$new_version                = $plugin_data['new_version'];
			$current_version            = betterdocs()->version;
			$current_version_minor_part = explode( '.', $current_version )[1];
			$new_version_minor_part     = explode( '.', $new_version )[1];

			betterdocs()->views->get(
				'admin/notices/upgrade',
				[
					'response'    => $response,
					'plugin_data' => $plugin_data,
					'major'       => ! ( $current_version_minor_part === $new_version_minor_part )
				]
			);
		}
	}

	/**
	 * This method will run when version is updated.
	 * @return void
	 */
	public function check_version() {
		$betterdocs_version      = get_option( 'betterdocs_version', '2.3.6' );
		$betterdocs_code_version = betterdocs()->version;
		$requires_update         = version_compare( $betterdocs_version, $betterdocs_code_version, '<' );

		if ( $requires_update ) {
			/**
			 * This block of codes will execute
			 * if this plugin is activated via PRO PLUGIN.
			 */
			if ( $this->database->get_transient( 'maybe_betterdocs_installed_by_pro' ) ) {
				$this->activate();

				$this->database->delete_transient( 'maybe_betterdocs_installed_by_pro' );
			}

			// Re-check if any setup needed.
			$this->check_db_updates();

			if ( get_option( 'betterdocs_version' ) && str_replace( '.', '', $betterdocs_code_version ) >= 370 ) {
				$this->migrate_customizer();
			}

			// Re-check if any migration is needed.
			$this->container->get( Migration::class )->init( str_replace( '.', '', $betterdocs_code_version ) );

			// Updated current version number of plugin.
			$this->update_version();
		}
	}

	/**
	 * Update BetterDocs version to current.
	 */
	private function update_version() {
		update_option( 'betterdocs_version', betterdocs()->version );
	}

	/**
	 * This method will run when activation hit
	 * @return void
	 */
	public function activate() {
		// Create DB Tables if not created. An activation always tries now,
		// even while a failed upgrade is waiting for its retry: after a
		// delete-and-reinstall there would otherwise be no tables at all
		// until the wait is over.
		delete_transient( 'betterdocs_db_update_retry' );
		$this->check_db_updates();

		// Set admin roles
		$this->container->get( Roles::class )->setup();

		// Save default settings.
		// $this->container->get( Settings::class )->save_default_settings();

		// Set redirect transient
		// Core capability on purpose: BetterDocs' own caps were granted to the
		// role a moment ago and may not be on this request's user object yet.
		if ( current_user_can( 'manage_options' ) ) {
			$this->database->set_transient( 'betterdocs_maybe_redirect', true );
		}

		$this->database->set_transient( 'betterdocs_flush_rewrite_rules', true );
	}

	/**
	 * This method will run when deactivation hit.
	 * @return void
	 */
	public function deactivate() {
		// Flush all the existing rewrite rules
		flush_rewrite_rules();

		// Reset admin roles
		$this->container->get( Roles::class )->setup( true );
	}

	/**
	 * This method responsible for setup db tables for the plugin
	 * @return void
	 */
	public function check_db_updates() {
		$_db_version      = get_option( 'betterdocs_db_version', '1.0' );
		$_db_code_version = betterdocs()->db_version;
		$requires_update  = version_compare( $_db_version, $_db_code_version, '<' );

		if ( ! $requires_update ) {
			// The version used to be recorded even when dbDelta() failed, so a
			// site can claim the current version without its schema (#253).
			// Check once per code version; run the upgrade again if it's short.
			// The flag is read on every request, so it is autoloaded.
			if ( get_option( 'betterdocs_db_schema_verified' ) === $_db_code_version ) {
				return;
			}

			// While a failed upgrade waits for its retry, don't inspect the
			// schema again on every request.
			if ( get_transient( 'betterdocs_db_update_retry' ) ) {
				return;
			}

			if ( ! $this->db_schema_problems() ) {
				update_option( 'betterdocs_db_schema_verified', $_db_code_version, true );
				return;
			}
		}

		// A failing upgrade is retried, but not on every request.
		if ( get_transient( 'betterdocs_db_update_retry' ) ) {
			return;
		}

		// One upgrade at a time: concurrent requests would otherwise repair the
		// same rows and run dbDelta() together.
		if ( ! $this->acquire_db_upgrade_lock() ) {
			return;
		}

		$this->run_db_upgrade( $_db_code_version );

		$this->release_db_upgrade_lock();
	}

	/**
	 * Cron continuation of an upgrade that is still merging duplicate
	 * analytics rows: run the next batch now instead of waiting for the retry.
	 *
	 * @return void
	 */
	public function continue_db_upgrade() {
		delete_transient( 'betterdocs_db_update_retry' );
		$this->check_db_updates();
	}

	/**
	 * Cron continuation of the search keyword_hash backfill, which fills a
	 * bounded number of rows per run and schedules the next run itself until
	 * every keyword has its hash.
	 *
	 * @return void
	 */
	public function continue_keyword_hash_backfill() {
		$this->container->get( Migration::class )->backfill_search_keyword_hash();
	}

	/**
	 * Create or upgrade the plugin tables, and record the DB version only once
	 * the schema is really there. Runs under the upgrade lock.
	 *
	 * @param string $_db_code_version The DB version this code expects.
	 * @return void
	 */
	private function run_db_upgrade( $_db_code_version ) {
		global $wpdb;

		// true when the analytics table can take its UNIQUE key; 'pending' while
		// duplicate rows are still being merged in batches; otherwise the error.
		$repair = $this->repair_analytics_duplicates();

		$charset_collate = $wpdb->get_charset_collate();

		// keyword_hash exists purely to make the lookup indexable: `keyword` is
		// TEXT and is matched with BINARY (for collation safety), which no index
		// can serve — so every front-end search used to full-scan this table.
		// The hash narrows to a single row via the index; the BINARY comparison
		// still decides the match, so behaviour is unchanged.
		$search_keyword_table = $wpdb->prefix . 'betterdocs_search_keyword';
		$search_keyword       = "CREATE TABLE $search_keyword_table (
            id bigint NOT NULL AUTO_INCREMENT,
            keyword text NOT NULL,
            keyword_hash char(32) NOT NULL DEFAULT '',
            PRIMARY KEY (id),
            KEY keyword_hash (keyword_hash)
        ) {$charset_collate};";

		$search_log_table = $wpdb->prefix . 'betterdocs_search_log';
		$search_log       = "CREATE TABLE $search_log_table (
            id bigint NOT NULL AUTO_INCREMENT,
            keyword_id bigint NOT NULL,
            count mediumint(9) NULL,
            not_found_count mediumint(9) NULL,
            created_at date DEFAULT '0000-00-00' NOT NULL,
            language varchar(20) DEFAULT '' NOT NULL,
            PRIMARY KEY (id),
            KEY keyword_id (keyword_id),
            KEY created_at (created_at),
            KEY keyword_created (keyword_id, created_at),
            KEY language (language)
        ) {$charset_collate};";

		$_analytics_table = $wpdb->prefix . 'betterdocs_analytics';
		$analytics_table  = "CREATE TABLE $_analytics_table (
            id bigint NOT NULL AUTO_INCREMENT,
            post_id bigint DEFAULT 0 NOT NULL,
            impressions bigint DEFAULT 0 NOT NULL,
            unique_visit bigint DEFAULT 0 NOT NULL,
            happy bigint DEFAULT 0 NOT NULL,
            sad bigint DEFAULT 0 NOT NULL,
            normal bigint DEFAULT 0 NOT NULL,
            created_at date DEFAULT '0000-00-00' NOT NULL,
            PRIMARY KEY (id),
            KEY post_id (post_id),
            KEY impressions (impressions),
            KEY unique_visit (unique_visit),
            KEY happy (happy),
            KEY sad (sad),
            KEY normal (normal),
            KEY created_at (created_at),
            UNIQUE KEY post_created (post_id, created_at)
        ) {$charset_collate};";

		// The betterdocs_api_specs table moved to Pro (API Documentation is a
		// Pro-only feature; Pro's Install creates it).

		// The analytics table only gets its UNIQUE key once every duplicate is
		// merged; the search tables don't need to wait for that.
		$tables = $search_keyword . $search_log;
		if ( true === $repair ) {
			$tables .= $analytics_table;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $tables );

		// dbDelta() reports nothing when a statement fails. Only record the
		// version once the schema is really there; otherwise keep the reason
		// for support and try again in an hour (#253). A merge that has more
		// batches to go continues from cron in a minute, and from a request
		// after five minutes if cron doesn't run.
		$problems = $this->db_schema_problems();
		if ( $problems ) {
			if ( 'pending' === $repair ) {
				array_unshift( $problems, "{$wpdb->prefix}betterdocs_analytics duplicate rows are still being merged" );
				set_transient( 'betterdocs_db_update_retry', 1, 5 * MINUTE_IN_SECONDS );
				if ( ! wp_next_scheduled( 'betterdocs_continue_db_upgrade' ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'betterdocs_continue_db_upgrade' );
				}
			} else {
				if ( true !== $repair ) {
					array_unshift( $problems, $repair );
				}
				set_transient( 'betterdocs_db_update_retry', 1, HOUR_IN_SECONDS );
			}
			update_option( 'betterdocs_db_update_error', $problems, false );
			return;
		}

		delete_option( 'betterdocs_db_update_error' );
		wp_clear_scheduled_hook( 'betterdocs_continue_db_upgrade' );

		// Update DB Version
		update_option( 'betterdocs_db_version', $_db_code_version );
		update_option( 'betterdocs_db_schema_verified', $_db_code_version, true );

		// An upgrade that only succeeds on a retry adds keyword_hash outside a
		// plugin update, when Migration::init() (which fills it) doesn't run.
		// Fill it now, or every existing keyword stops matching. A large table
		// is finished from cron (see Migration::backfill_search_keyword_hash()).
		$this->container->get( Migration::class )->backfill_search_keyword_hash();
	}

	/**
	 * Take the DB upgrade lock, the same way WP_Upgrader::create_lock() does:
	 * the INSERT only succeeds for one request. A lock older than five minutes
	 * belongs to a request that died mid-upgrade and is taken over.
	 *
	 * @return bool Whether this request holds the lock.
	 */
	private function acquire_db_upgrade_lock() {
		global $wpdb;

		$name = 'betterdocs_db_upgrade.lock';
		$now  = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock row; the options API has no insert-if-absent.
		$created = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` ( `option_name`, `option_value`, `autoload` ) VALUES ( %s, %s, 'no' ) /* LOCK */", $name, $now )
		);
		if ( $created ) {
			return true;
		}

		$locked_at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", $name ) );
		if ( $locked_at > $now - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}

		// Only one request can swap a stale timestamp for its own.
		$taken = $wpdb->query(
			$wpdb->prepare( "UPDATE `{$wpdb->options}` SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, $name, $locked_at )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return 1 === $taken;
	}

	/**
	 * @return void
	 */
	private function release_db_upgrade_lock() {
		delete_option( 'betterdocs_db_upgrade.lock' );
	}

	/**
	 * What the current schema is missing, if anything.
	 *
	 * Lists the parts the last upgrades added that dbDelta() can fail to
	 * create: the search keyword hash, the search log's composite index, and
	 * the analytics table's one-row-per-doc-per-day UNIQUE key.
	 *
	 * @return string[] Empty when the schema is complete.
	 */
	public function db_schema_problems() {
		global $wpdb;

		$problems  = [];
		$keyword   = $wpdb->prefix . 'betterdocs_search_keyword';
		$log       = $wpdb->prefix . 'betterdocs_search_log';
		$analytics = $wpdb->prefix . 'betterdocs_analytics';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- schema introspection of the plugin's own tables.
		// A table that isn't there at all is the problem to report, not the
		// column or key it would have had.
		$missing = [];
		foreach ( [ $keyword, $log, $analytics ] as $table ) {
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				$missing[ $table ] = true;
				$problems[]        = "{$table} table is missing";
			}
		}

		if ( empty( $missing[ $keyword ] ) && ! $wpdb->get_var( "SHOW COLUMNS FROM `{$keyword}` LIKE 'keyword_hash'" ) ) {
			$problems[] = "{$keyword}.keyword_hash column is missing";
		}

		if ( empty( $missing[ $log ] ) && ! $wpdb->get_var( "SHOW INDEX FROM `{$log}` WHERE Key_name = 'keyword_created'" ) ) {
			$problems[] = "{$log} keyword_created index is missing";
		}

		if ( empty( $missing[ $log ] ) && ! $wpdb->get_var( "SHOW COLUMNS FROM `{$log}` LIKE 'language'" ) ) {
			$problems[] = "{$log}.language column is missing";
		}

		if ( empty( $missing[ $analytics ] ) ) {
			$post_created = $wpdb->get_row( "SHOW INDEX FROM `{$analytics}` WHERE Key_name = 'post_created'" );
			if ( ! $post_created || (int) $post_created->Non_unique !== 0 ) {
				$problems[] = "{$analytics} post_created UNIQUE key is missing";
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $problems;
	}

	/**
	 * Clear what stops dbDelta() adding the analytics UNIQUE (post_id,
	 * created_at) key: duplicate rows for a doc and day, and an older
	 * non-unique index already named post_created. Duplicates are merged into
	 * the oldest row by adding their counters, so no view or reaction is lost.
	 *
	 * Runs in bounded batches (the caller continues from cron), each doc/day
	 * group merged atomically: in a transaction with its rows locked on InnoDB,
	 * under a table lock otherwise. Nothing is deleted unless its counters were
	 * added to the kept row.
	 *
	 * @return true|string True when the table is ready for the UNIQUE key,
	 *                     'pending' while duplicates remain, or what failed.
	 */
	private function repair_analytics_duplicates() {
		global $wpdb;

		$table = $wpdb->prefix . 'betterdocs_analytics';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off repair of the plugin's own table before its upgrade.
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return true;
		}

		// With the UNIQUE key in place there can't be duplicates.
		$post_created = $wpdb->get_row( "SHOW INDEX FROM `{$table}` WHERE Key_name = 'post_created'" );
		if ( $post_created && 0 === (int) $post_created->Non_unique ) {
			return true;
		}

		/**
		 * Filter how many duplicate doc/day groups one upgrade run merges.
		 *
		 * @since 4.9.7
		 *
		 * @param int $batch_size Default 200.
		 */
		$batch_size = max( 1, (int) apply_filters( 'betterdocs_analytics_repair_batch_size', 200 ) );

		$groups = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, created_at FROM `{$table}` GROUP BY post_id, created_at HAVING COUNT(*) > 1 LIMIT %d",
				$batch_size + 1
			)
		);
		if ( $wpdb->last_error ) {
			return "{$table} duplicate rows could not be read: {$wpdb->last_error}";
		}

		if ( $groups ) {
			$more   = count( $groups ) > $batch_size;
			$groups = array_slice( $groups, 0, $batch_size );

			$engine        = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			$transactional = 0 === strcasecmp( (string) $engine, 'InnoDB' );

			// Without transactions, hold analytics writers off for the batch.
			if ( ! $transactional && false === $wpdb->query( "LOCK TABLES `{$table}` WRITE" ) ) {
				return "{$table} could not be locked to merge duplicate rows: {$wpdb->last_error}";
			}

			$result = true;
			foreach ( $groups as $group ) {
				$result = $this->merge_analytics_group( $table, (int) $group->post_id, $group->created_at, $transactional );
				if ( true !== $result ) {
					break;
				}
			}

			if ( ! $transactional ) {
				$wpdb->query( 'UNLOCK TABLES' );
			}

			if ( true !== $result ) {
				return $result;
			}

			if ( $more ) {
				return 'pending';
			}
		}

		if ( $post_created ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX post_created" );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return true;
	}

	/**
	 * Merge one doc/day's analytics rows into its oldest row, all or nothing.
	 *
	 * @param string $table         Analytics table name.
	 * @param int    $post_id       Doc ID.
	 * @param string $created_at    Day (Y-m-d).
	 * @param bool   $transactional Whether the table supports transactions.
	 * @return true|string True on success, otherwise what failed.
	 */
	private function merge_analytics_group( $table, $post_id, $created_at, $transactional ) {
		global $wpdb;

		$counters = [ 'impressions', 'unique_visit', 'happy', 'sad', 'normal' ];
		$failed   = function ( $what ) use ( $wpdb, $table, $post_id, $created_at, $transactional ) {
			$error = $wpdb->last_error;
			if ( $transactional ) {
				$wpdb->query( 'ROLLBACK' );
			}
			return "{$table} rows for post {$post_id} on {$created_at} could not be merged ({$what}): {$error}";
		};

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- one-off repair of the plugin's own table before its upgrade; the interpolated parts are a fixed string and integer ids.
		if ( $transactional ) {
			$wpdb->query( 'START TRANSACTION' );
		}

		// FOR UPDATE makes concurrent increments to these rows wait for the merge.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, impressions, unique_visit, happy, sad, normal FROM `{$table}` WHERE post_id = %d AND created_at = %s ORDER BY id" . ( $transactional ? ' FOR UPDATE' : '' ),
				$post_id,
				$created_at
			)
		);
		if ( $wpdb->last_error ) {
			return $failed( 'read' );
		}

		if ( count( $rows ) < 2 ) {
			if ( $transactional ) {
				$wpdb->query( 'COMMIT' );
			}
			return true;
		}

		$keep   = array_shift( $rows );
		$ids    = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$totals = [];
		foreach ( $counters as $counter ) {
			$totals[ $counter ] = array_sum( array_map( 'intval', wp_list_pluck( $rows, $counter ) ) );
		}

		// Added to the kept row's own value, so an increment that lands on it
		// before the lock is kept too.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}` SET impressions = impressions + %d, unique_visit = unique_visit + %d, happy = happy + %d, sad = sad + %d, normal = normal + %d WHERE id = %d",
				$totals['impressions'],
				$totals['unique_visit'],
				$totals['happy'],
				$totals['sad'],
				$totals['normal'],
				$keep->id
			)
		);
		if ( false === $updated ) {
			return $failed( 'update' );
		}

		$deleted = $wpdb->query( "DELETE FROM `{$table}` WHERE id IN (" . implode( ',', $ids ) . ')' );
		if ( count( $ids ) !== $deleted ) {
			if ( ! $transactional && false === $deleted ) {
				// Nothing was deleted, so take the added counters back off.
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE `{$table}` SET impressions = impressions - %d, unique_visit = unique_visit - %d, happy = happy - %d, sad = sad - %d, normal = normal - %d WHERE id = %d",
						$totals['impressions'],
						$totals['unique_visit'],
						$totals['happy'],
						$totals['sad'],
						$totals['normal'],
						$keep->id
					)
				);
			}
			return $failed( 'delete' );
		}

		if ( $transactional && false === $wpdb->query( 'COMMIT' ) ) {
			return $failed( 'commit' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return true;
	}

	public function migrate_customizer() {
		/**
		 * Seed the layout Customizer settings for installs that never explicitly
		 * picked a layout. Some consumers read the raw theme_mod without a fallback
		 * (e.g. FrontEnd::article_reactions()), so an unseeded mod can render
		 * differently from the layout the front-end otherwise defaults to.
		 *
		 * Two rules keep this safe and correct:
		 *   1. Only seed a mod that has never been set ( get_theme_mod() === false ).
		 *      An explicit choice — including an explicit 'layout-1' — is never
		 *      overwritten, so existing sites cannot change layout on update.
		 *   2. Pull the value from Customizer\Defaults (the single source of truth
		 *      the front-end already renders from) instead of a hardcoded string, so
		 *      it can never drift from the real default again. Pro defaults are merged
		 *      in automatically when BetterDocs Pro is active.
		 */
		$defaults    = betterdocs()->customizer->defaults->defaults();
		$layout_mods = [
			'betterdocs_search_layout_select',
			'betterdocs_docs_layout_select',
			'betterdocs_single_layout_select',
			'betterdocs_archive_layout_select',
			'betterdocs_select_faq_template',
			'betterdocs_multikb_layout_select',   // BetterDocs Pro.
			'betterdocs_select_faq_template_mkb', // BetterDocs Pro.
		];

		foreach ( $layout_mods as $mod ) {
			// Respect an explicit user choice (including an explicit 'layout-1').
			if ( get_theme_mod( $mod, false ) !== false ) {
				continue;
			}

			// Only seed when a real default is registered (skips inactive add-ons).
			if ( empty( $defaults[ $mod ] ) ) {
				continue;
			}

			set_theme_mod( $mod, $defaults[ $mod ] );
		}

		$search_heading = get_theme_mod( 'betterdocs_live_search_heading_switch' );
		if ( empty( $search_heading ) ) {
			set_theme_mod( 'betterdocs_live_search_heading_switch', false );
		}

		if ( get_option( 'betterdocs_settings' ) && betterdocs()->settings->get( 'enable_estimated_reading_time' ) == false ) {
			betterdocs()->settings->save( 'enable_estimated_reading_time', false );
		}
	}
}
