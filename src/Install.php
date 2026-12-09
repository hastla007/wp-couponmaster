<?php
namespace VCAP;

defined( 'ABSPATH' ) || exit;

/**
 * Database schema, capabilities and versioned migrations.
 *
 * Migration strategy: VCAP_DB_VERSION is bumped whenever the schema changes; dbDelta() is idempotent
 * and adds new columns/indexes. Data migrations are registered in self::MIGRATIONS keyed by the version
 * that introduced them and run exactly once, in order.
 */
final class Install {
	public const OPTION_DB_VERSION = 'vcap_db_version';
	/** Set while the database schema is incomplete (cleared once an upgrade verified it). */
	public const SCHEMA_ERROR_OPTION = 'vcap_schema_error';
	/** Upgrade lock (options row holding its expiry time). */
	public const UPGRADE_LOCK = 'vcap_upgrade_lock';
	/** Marker of Plugin::ensure_schedules() (deleted to have the recurring tasks checked again). */
	public const SCHEDULES_OPTION = 'vcap_schedules_checked';
	/** Whether the ledger tables are InnoDB ('yes'/'no'), stored by verify_schema(). */
	public const INNODB_OPTION = 'vcap_tables_innodb';
	/** Set on activation: tasks removed on deactivation are scheduled again (Plugin::ensure_schedules()). */
	public const RESTORE_TASKS_OPTION = 'vcap_restore_tasks';
	/** Time of the deactivation of this site (cleared on activation; orders since then are caught up, see CatchUp). */
	public const DEACTIVATED_OPTION = 'vcap_deactivated_at';
	/** Orders to catch up after a reactivation: array{since:int, until:int} (queued by Plugin::ensure_schedules()). */
	public const CATCH_UP_OPTION = 'vcap_catch_up';
	/** Network option: time a network deactivation last worked on a site (no self-healing while it runs). */
	public const NETWORK_DEACTIVATING_OPTION = 'vcap_network_deactivating';
	/** Marker (post meta) of a coupon set to draft by suspend_balance_coupons(); only these are published again. */
	public const SUSPENDED_META = '_vcap_suspended';
	/** Schema step whose tables were created and verified ("{from}>{to}"); the data migrations continue without DDL. */
	public const SCHEMA_STEP_OPTION = 'vcap_schema_step';
	/** Action Scheduler action that continues an upgrade outside shop requests. */
	public const MIGRATE_HOOK = 'vcap_migrate';
	/** Set once the license data of earlier (licensed) builds has been removed from this site (autoloaded). */
	public const LICENSE_CLEANUP_OPTION = 'vcap_license_data_removed';
	/**
	 * Options of the license client of earlier builds (site and network options): server, credentials and the
	 * stored entitlement snapshot. The plugin no longer has a license; they are removed on upgrade and uninstall.
	 */
	public const LEGACY_LICENSE_OPTIONS = array(
		'vcap_wplc_server_url',
		'vcap_wplc_credentials',
		'vcap_wplc_credentials_entitlements_cache',
		'vcap_wplc_credentials_pending',
		'vcap_wplc_credentials_last_check',
		'vcap_wplc_credentials_copy_of',
		'vcap_wplc_credentials_migrated',
	);
	/** Background license check of earlier builds (WP-Cron event and recurring Action Scheduler action). */
	public const LEGACY_LICENSE_HOOK = 'vcap_license_refresh';
	/** Sites a network activation sets up at once; the others are set up on their first request (maybe_upgrade()). */
	public const NETWORK_ACTIVATION_SITES = 25;
	/** PHP extensions without which Voucher Captain cannot work (PDF rendering, text handling). */
	public const REQUIRED_EXTENSIONS = array( 'mbstring', 'dom' );
	/** PHP extensions some features need: QR codes, barcodes and images in PDFs (gd), spreadsheet import (zip). */
	public const RECOMMENDED_EXTENSIONS = array( 'gd', 'zip', 'iconv' );
	private const LOCK_SECONDS = 300;
	/** @var array<int, bool> InnoDB state per site (switch_to_blog() changes the tables). */
	private static array $transactional_tables = array();
	private static ?string $lock_value = null;

	/**
	 * Data migrations by the schema version that introduced them. A migration returns false while work is left
	 * (time budget), so it continues on the next request before the version is stored.
	 *
	 * @var array<string, string>
	 */
	private const MIGRATIONS = array(
		'1.4.0' => 'migrate_1_4_0',
		'1.5.0' => 'migrate_1_5_0',
		'1.6.0' => 'migrate_1_6_0',
		'1.7.0' => 'migrate_1_7_0',
		'1.8.0' => 'migrate_1_8_0',
		'1.9.0' => 'migrate_1_9_0',
		// 1.10.0 (DEC-D3-2): only the voucher index created_at (reports by date), added by the schema step; no data.
	);
	/**
	 * Schema version of the counter tables (B12 promotion use counters, B16 rate limit counters and scanner
	 * idempotency keys); they are used once STORAGE_OPTION reaches it (counters_ready()).
	 */
	public const COUNTERS_VERSION = '1.7.0';
	/** Time the counter tables took over while rate limit and scanner key options may still exist (B16). */
	public const LEGACY_THROTTLE_OPTION = 'vcap_legacy_throttle_rows';
	/** Option name prefix of the rate limit counters before schema 1.7 ("vcap_rl_{window end}_{key}"). */
	public const LEGACY_RATE_PREFIX = 'vcap_rl_';
	/** Option name prefix of the scanner idempotency keys before schema 1.7 ("_vcap_scan_{md5 of the key}"). */
	public const LEGACY_SCAN_PREFIX = '_vcap_scan_';
	/** Schema version that added the "source" column of the ledger (D8). */
	public const EVENT_SOURCE_VERSION = '1.6.0';

	/**
	 * Whether the ledger has its "source" column: the schema of EVENT_SOURCE_VERSION is installed, or its tables
	 * were created by an upgrade whose data migrations still run (SCHEMA_STEP_OPTION).
	 */
	public static function event_source_ready(): bool {
		$installed = version_compare( (string) get_option( self::OPTION_DB_VERSION, '0' ), self::EVENT_SOURCE_VERSION, '>=' );
		$step      = (string) get_option( self::SCHEMA_STEP_OPTION, '' );
		$to        = (string) substr( (string) strrchr( $step, '>' ), 1 );
		if ( ! $installed && ( '' === $to || version_compare( $to, self::EVENT_SOURCE_VERSION, '<' ) ) ) {
			return false;
		}
		// The column itself is checked once per site and request: a ledger write must never fail on a schema that
		// is not what the version says (e.g. a failed or interrupted upgrade).
		$site = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		if ( ! isset( self::$event_source[ $site ] ) ) {
			global $wpdb;
			self::$event_source[ $site ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::tables()['events'], 'source' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return self::$event_source[ $site ];
	}

	/** @var array<int, bool> Whether the ledger of a site has its "source" column (event_source_ready()). */
	private static array $event_source = array();

	/** Schema version that added the ledger columns "till" and "receipt" of counter bookings (R6). */
	public const EVENT_TILL_VERSION = '1.8.0';
	/** Highest ledger id whose till/receipt was read from its note (schema 1.8.0; newer rows are written with them). */
	public const EVENT_TILL_CURSOR = 'vcap_event_till_cursor';
	/** @var array<int, bool> Whether the ledger of a site has its "till" column (event_till_ready()). */
	private static array $event_till = array();

	/**
	 * Whether the ledger has the columns "till" and "receipt" (R6): the schema of EVENT_TILL_VERSION is installed,
	 * or its tables were created by an upgrade whose data migrations still run – same rules as event_source_ready().
	 */
	public static function event_till_ready(): bool {
		$installed = version_compare( (string) get_option( self::OPTION_DB_VERSION, '0' ), self::EVENT_TILL_VERSION, '>=' );
		$step      = (string) get_option( self::SCHEMA_STEP_OPTION, '' );
		$to        = (string) substr( (string) strrchr( $step, '>' ), 1 );
		if ( ! $installed && ( '' === $to || version_compare( $to, self::EVENT_TILL_VERSION, '<' ) ) ) {
			return false;
		}
		$site = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		if ( ! isset( self::$event_till[ $site ] ) ) {
			global $wpdb;
			self::$event_till[ $site ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::tables()['events'], 'till' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return self::$event_till[ $site ];
	}

	/** Schema version that added the voucher column "voucher_number" (SET-VC-13, sequential voucher number). */
	public const VOUCHER_NUMBER_VERSION = '1.9.0';
	/** @var array<int, bool> Whether the voucher table of a site has its "voucher_number" column. */
	private static array $voucher_number = array();

	/**
	 * Whether the voucher table has the column "voucher_number" (SET-VC-13): the schema of VOUCHER_NUMBER_VERSION
	 * is installed, or its tables were created by an upgrade whose data migrations still run – same rules as
	 * event_till_ready(). Until then no number is assigned or read.
	 */
	public static function voucher_number_ready(): bool {
		$installed = version_compare( (string) get_option( self::OPTION_DB_VERSION, '0' ), self::VOUCHER_NUMBER_VERSION, '>=' );
		$step      = (string) get_option( self::SCHEMA_STEP_OPTION, '' );
		$to        = (string) substr( (string) strrchr( $step, '>' ), 1 );
		if ( ! $installed && ( '' === $to || version_compare( $to, self::VOUCHER_NUMBER_VERSION, '<' ) ) ) {
			return false;
		}
		$site = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0;
		if ( ! isset( self::$voucher_number[ $site ] ) ) {
			global $wpdb;
			self::$voucher_number[ $site ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::tables()['vouchers'], 'voucher_number' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return self::$voucher_number[ $site ];
	}

	/**
	 * Indexes of earlier schemas that a later one replaced (dbDelta never drops an index): table key => names.
	 * events.voucher_id is covered by voucher_ledger, vouchers.status by status_expires (both 1.5.0).
	 */
	private const OBSOLETE_INDEXES = array(
		'events'   => array( 'voucher_id' ),
		'vouchers' => array( 'status' ),
	);
	/** Highest ledger id whose actor_email_hash was filled from its note (schema 1.5.0; newer rows are written with it). */
	public const EVENT_HASH_CURSOR = 'vcap_event_hash_cursor';
	/** Schema version of the own storage in use (promotion usage, claims, delivery state per role). */
	public const STORAGE_OPTION = 'vcap_storage_version';
	/** Time the storage switched while rows were still in post meta / options (cleared once they all moved). */
	public const LEGACY_OPTION = 'vcap_legacy_rows';

	/**
	 * Activation hook. Network activation sets up the first NETWORK_ACTIVATION_SITES sites at once (each site has
	 * its own tables, options and coupons; more would risk a timeout of the activation request); the other sites,
	 * and sites added later, are set up on their first request by maybe_upgrade().
	 */
	public static function activate( $network_wide = false ): void {
		$missing = self::missing_extensions( self::REQUIRED_EXTENSIONS );
		if ( $missing ) {
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: comma separated PHP extension names */
						__( 'Voucher Captain needs the PHP extensions %s, which are not available on this server. Please ask your host to enable them, then activate the plugin again.', 'voucher-captain' ),
						implode( ', ', $missing )
					)
				),
				esc_html__( 'Plugin could not be activated', 'voucher-captain' ),
				array( 'back_link' => true )
			);
		}
		if ( is_multisite() && $network_wide ) {
			self::for_each_site( array( self::class, 'activate_site' ), self::NETWORK_ACTIVATION_SITES );
			return;
		}
		self::activate_site();
	}

	/**
	 * PHP extensions of $extensions that are not loaded.
	 *
	 * @param string[] $extensions Extension names.
	 * @return string[]
	 */
	public static function missing_extensions( array $extensions ): array {
		return array_values( array_filter( $extensions, static fn( string $ext ): bool => ! extension_loaded( $ext ) ) );
	}

	/**
	 * Deactivation hook. A network deactivation must reach every site: without the plugin, balance coupons of a
	 * site that was skipped would stay usable for their full balance on every order (see suspend_balance_coupons()).
	 * Each site is idempotent, so a network deactivation that stopped (time-out) can simply be run again; a site it
	 * already handled heals itself while the plugin stays active (Plugin::ensure_schedules(), resume()).
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			if ( function_exists( 'wp_raise_memory_limit' ) ) {
				wp_raise_memory_limit( 'admin' );
			}
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions -- large networks, best effort.
			}
			self::for_each_site(
				static function (): void {
					// Heartbeat: sites handled already do not heal themselves while this request still runs.
					update_site_option( self::NETWORK_DEACTIVATING_OPTION, time() );
					self::deactivate_site();
				}
			);
			delete_site_option( self::NETWORK_DEACTIVATING_OPTION );
			return;
		}
		self::deactivate_site();
	}

	/** Whether a network deactivation worked on a site in the last 15 minutes (it may still be running). */
	public static function network_deactivation_running(): bool {
		return is_multisite() && (int) get_site_option( self::NETWORK_DEACTIVATING_OPTION, 0 ) > time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Runs a callback in the context of each site of the network, in batches of 100 sites.
	 *
	 * @param int $limit Maximum number of sites (0 = all).
	 */
	private static function for_each_site( callable $callback, int $limit = 0 ): void {
		$batch  = 100;
		$offset = 0;
		do {
			$number = $limit > 0 ? min( $batch, $limit - $offset ) : $batch;
			if ( $number <= 0 ) {
				break;
			}
			$ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => $number,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'order'                  => 'ASC',
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					$callback();
				} finally {
					restore_current_blog();
				}
			}
			$offset += count( $ids );
			$more = count( $ids ) === $number;
		} while ( $more );
	}

	/**
	 * SET-VC-24: language of the current site (on a multisite the site switched to, whose locale WordPress may not
	 * have loaded yet): its WPLANG option, else the network's, else get_locale(); '' stands for en_US.
	 */
	public static function site_locale(): string {
		$locale = get_option( 'WPLANG', '' );
		if ( ( ! is_string( $locale ) || '' === $locale ) && is_multisite() ) {
			$locale = get_site_option( 'WPLANG', '' );
		}
		if ( ! is_string( $locale ) || '' === $locale ) {
			$locale = (string) get_locale();
		}
		return $locale;
	}

	public static function activate_site(): void {
		// Schema work only under the upgrade lock; when another request holds it, that request finishes the schema.
		$locked = self::lock();
		// M12-03: a new installation settles multi-purpose vouchers as a payment after tax (VAT on the full price,
		// the voucher pays shipping and fees too). Existing shops keep their setting (missing option = off).
		if ( '' === self::stored_version() ) {
			add_option( PaymentVouchers::OPTION, SettingsRegistry::fresh_default( PaymentVouchers::OPTION ) );
			// SET-VC-24 (E10 a): the link parameter by the site language ("gutschein" for German, else "voucher"),
			// stored before Settings::store_request_defaults() would store the default. Existing shops keep theirs.
			add_option( 'vcap_coupon_link_param', CouponLink::fresh_param( self::site_locale() ), '', 'yes' );
		}
		$fresh  = '' === self::stored_version(); // M12-48: a first installation on this site.
		try {
			if ( $locked ) {
				$installed = self::stored_version();
				// After a downgrade the newer schema stays as it is (see maybe_upgrade()).
				if ( '' === $installed || version_compare( $installed, VCAP_DB_VERSION, '<=' ) ) {
					delete_option( self::SCHEMA_STEP_OPTION ); // Activation always checks the tables again.
					self::upgrade_schema( $installed );
				}
			}
			if ( ! get_option( 'vcap_secret' ) ) {
				update_option( 'vcap_secret', wp_generate_password( 64, true, true ), false );
				// M12-95: a first installation (no secret yet) offers the delivery date on new voucher products.
				add_option( 'vcap_new_product_delivery', SettingsRegistry::fresh_default( 'vcap_new_product_delivery' ) );
			}
			add_option( 'vcap_needs_default_template', 'yes' );
			if ( $fresh ) {
				// M12-48: new installs attach one PDF to bundled emails up to 20 vouchers (existing shops keep 50).
				add_option( 'vcap_bundle_pdf_limit', SettingsRegistry::fresh_default( 'vcap_bundle_pdf_limit' ) );
			}
			update_option( 'vcap_flush_rewrite', 'yes' );
			self::resume();
		} finally {
			if ( $locked ) {
				self::unlock();
			}
		}
	}

	/**
	 * Undoes a deactivation of this site: publishes the suspended coupons, has the removed tasks scheduled again
	 * and the orders of the time in between caught up (both on the next request, Plugin::ensure_schedules()).
	 * Called on activation, and on a request of an active plugin that finds a deactivation which never completed
	 * (network deactivation stopped half-way) or was never followed by an activation hook (update by upload after
	 * a rollback): Plugin::ensure_schedules().
	 */
	public static function resume(): void {
		$since = (int) get_option( self::DEACTIVATED_OPTION, 0 );
		if ( $since > 0 ) {
			update_option( self::CATCH_UP_OPTION, array( 'since' => $since, 'until' => time() ), false );
			delete_option( self::DEACTIVATED_OPTION );
		}
		// Recurring tasks and the tasks removed on deactivation are scheduled on the next request.
		delete_option( self::SCHEDULES_OPTION );
		update_option( self::RESTORE_TASKS_OPTION, 'yes', false );
		self::restore_balance_coupons();
	}

	/** Whether coupons suspended by a deactivation (or an uninstall that kept the data) are still drafts. */
	public static function has_suspended_coupons(): bool {
		global $wpdb;
		return (bool) get_option( self::SUSPENDED_OPTION ) || (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1", self::SUSPENDED_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery
	}

	public static function deactivate_site(): void {
		if ( ! self::table_exists( self::tables()['vouchers'] ) ) {
			return; // Never set up on this site (network activation reaches other sites lazily): no coupons, no tasks.
		}
		// Pending tasks would fail without the plugin: remove the whole group (deliveries, retries, reservation
		// releases, recurring maintenance); activation schedules them again (Delivery::restore_tasks()).
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Delivery::GROUP );
			as_unschedule_all_actions( 'vcap_daily_maintenance' );
			as_unschedule_all_actions( 'vcap_release_stale_order_reservations' );
		}
		wp_clear_scheduled_hook( self::LEGACY_LICENSE_HOOK );
		delete_option( self::SCHEDULES_OPTION );
		// The first deactivation counts (a network deactivation run again keeps it): orders since then are caught up.
		add_option( self::DEACTIVATED_OPTION, time() );
		self::suspend_balance_coupons();
	}

	/** Whether a table exists (one SHOW TABLES). */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Ids of coupons drafted by releases before the per-coupon marker (and their uninstall), read on restore only. */
	public const SUSPENDED_OPTION = 'vcap_suspended_coupons';

	/**
	 * Takes the coupons out of use that would be wrong without the plugin, by setting them to draft (WooCommerce
	 * refuses them) until reactivation:
	 * - gift cards and store credit: coupons without a usage limit whose amount is the remaining balance; only
	 *   Voucher Captain deducts that balance, without it every code would take its full balance off every order;
	 * - vouchers that may not be redeemed in the shop (redemption channels of their order line);
	 * - coupons with rules only Voucher Captain checks: "First order only", referral codes (not with their owner),
	 *   SKU rules.
	 * Each coupon gets the marker SUSPENDED_META first; only a coupon whose marker was written is set to draft, so a
	 * reactivation finds every one of them (no list in one option that could grow beyond what MySQL accepts).
	 *
	 * @param int[]|null $ids Coupons to suspend (default: suspendable_coupon_ids()).
	 * @return int Coupons suspended.
	 */
	public static function suspend_balance_coupons( ?array $ids = null ): int {
		global $wpdb;
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ?? self::suspendable_coupon_ids() ) ) ) );
		$done = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in     = implode( ',', $chunk );
			$values = implode( ',', array_map( static fn( int $id ): string => $wpdb->prepare( '(%d, %s, %s)', $id, self::SUSPENDED_META, '1' ), $chunk ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) AND meta_key = %s", self::SUSPENDED_META ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer ids.
			if ( false === $wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES {$values}" ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- prepared rows.
				Logger::error( 'Deactivation: coupons could not be marked as suspended and stay published.', array( 'coupons' => count( $chunk ) ) );
				continue;
			}
			$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'draft' WHERE ID IN ({$in}) AND post_status = 'publish'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer ids.
			foreach ( $chunk as $id ) {
				clean_post_cache( $id );
			}
			$done += count( $chunk );
		}
		if ( $done ) {
			self::flush_coupon_cache();
		}
		return $done;
	}

	/**
	 * Published coupons that suspend_balance_coupons() takes out of use (see there).
	 *
	 * @return int[]
	 */
	public static function suspendable_coupon_ids(): array {
		global $wpdb;
		$vouchers = self::tables()['vouchers'];
		$ids      = array();
		$suppress = $wpdb->suppress_errors( true );
		if ( self::table_exists( $vouchers ) ) {
			$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p INNER JOIN %i v ON v.coupon_id = p.ID WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish' AND v.usage_mode = 'balance'", $wpdb->posts, $vouchers ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Vouchers with redemption channels (order line "_vcap_line"): suspended unless the shop is one of them.
			$itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';
			$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, im.meta_value FROM %i p INNER JOIN %i v ON v.coupon_id = p.ID INNER JOIN %i im ON im.order_item_id = v.order_item_id AND im.meta_key = %s WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish' AND v.order_item_id > 0 AND v.usage_mode <> 'balance' AND im.meta_value LIKE %s", $wpdb->posts, $vouchers, $itemmeta, Issuer::LINE_META, '%' . $wpdb->esc_like( 's:8:"channels";a:' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $rows as $row ) {
				$line = maybe_unserialize( (string) $row['meta_value'] );
				if ( is_array( $line ) && ! empty( $line['channels'] ) && ! in_array( Channels::SHOP, (array) $line['channels'], true ) ) {
					$ids[] = $row['ID'];
				}
			}
		}
		$ids = array_merge(
			$ids,
			(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'shop_coupon' AND p.post_status = 'publish' AND ( ( m.meta_key = %s AND m.meta_value = 'yes' ) OR ( m.meta_key = %s AND m.meta_value NOT IN ('', '0') ) OR ( m.meta_key IN (%s, %s) AND m.meta_value <> '' ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					FirstOrderCoupons::META,
					Referrals::OWNER,
					CouponSkuRules::META,
					CouponSkuRules::META_EXCLUDE
				)
			)
		);
		$wpdb->suppress_errors( $suppress );
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Fail-safe while the plugin is active but does not boot (e.g. WooCommerce older than required): balance
	 * coupons are refused at checkout, because nothing would deduct their balance. Registered by the version gate
	 * in voucher-captain.php only; with the plugin running, CouponManager validates these coupons instead.
	 *
	 * @param bool       $valid  Validity so far.
	 * @param \WC_Coupon $coupon Coupon.
	 * @throws \Exception For a gift card or store credit coupon (WooCommerce shows the message).
	 */
	public static function refuse_balance_coupon( $valid, $coupon ) {
		if ( ! $valid || ! $coupon instanceof \WC_Coupon || ! $coupon->get_id() || 'yes' !== $coupon->get_meta( '_vcap_voucher' ) ) {
			return $valid;
		}
		if ( self::is_balance_coupon( (int) $coupon->get_id() ) ) {
			throw new \Exception( esc_html__( 'Gift cards and store credit cannot be redeemed at the moment. Please try again later or contact the shop.', 'voucher-captain' ), 9090 );
		}
		return $valid;
	}

	/** Whether a coupon belongs to a gift card or store credit account (one indexed lookup). */
	public static function is_balance_coupon( int $coupon_id ): bool {
		global $wpdb;
		$table    = self::tables()['vouchers'];
		$suppress = $wpdb->suppress_errors( true );
		$mode     = $wpdb->get_var( $wpdb->prepare( 'SELECT usage_mode FROM %i WHERE coupon_id = %d LIMIT 1', $table, $coupon_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $suppress );
		return 'balance' === $mode;
	}

	/** WooCommerce caches "code → coupon id"; a cached id would keep a suspended coupon usable. */
	private static function flush_coupon_cache(): void {
		if ( class_exists( '\WC_Cache_Helper' ) && method_exists( '\WC_Cache_Helper', 'invalidate_cache_group' ) ) {
			\WC_Cache_Helper::invalidate_cache_group( 'coupons' );
		}
	}

	/**
	 * Publishes the coupons suspended on deactivation again: only those with the marker SUSPENDED_META, never
	 * coupons drafted by hand. The id list of earlier releases ("vcap_suspended_coupons") is read as well, but
	 * only ids that still belong to a gift card or store credit coupon count – a list left over in an object cache
	 * after an uninstall must not publish coupons whose voucher is gone.
	 */
	public static function restore_balance_coupons(): void {
		global $wpdb;
		$changed = false;
		$legacy  = array_values( array_filter( array_map( 'intval', (array) get_option( self::SUSPENDED_OPTION, array() ) ) ) );
		if ( $legacy && self::table_exists( self::tables()['vouchers'] ) ) {
			$vouchers = self::tables()['vouchers'];
			foreach ( array_chunk( $legacy, 500 ) as $chunk ) {
				$in    = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				$valid = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT coupon_id FROM {$vouchers} WHERE usage_mode = 'balance' AND coupon_id IN ({$in})", $chunk ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
				$changed = self::publish_drafts( $valid ) || $changed;
			}
		}
		delete_option( self::SUSPENDED_OPTION );
		$after = 0;
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id > %d ORDER BY post_id LIMIT 500", self::SUSPENDED_META, $after ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery
			if ( ! $ids ) {
				break;
			}
			$changed = self::publish_drafts( $ids ) || $changed;
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) AND meta_key = %s", array_merge( $ids, array( self::SUSPENDED_META ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
			foreach ( $ids as $id ) {
				wp_cache_delete( $id, 'post_meta' );
			}
			$after = (int) end( $ids );
			$more = 500 === count( $ids );
		} while ( $more );
		if ( $changed ) {
			self::flush_coupon_cache();
		}
	}

	/**
	 * Publishes the given coupons that are drafts.
	 *
	 * @param int[] $ids Coupon ids.
	 */
	private static function publish_drafts( array $ids ): bool {
		global $wpdb;
		if ( ! $ids ) {
			return false;
		}
		$ids = array_map( 'intval', $ids );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_status = 'publish' WHERE ID IN ({$in}) AND post_type = 'shop_coupon' AND post_status = 'draft'", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
		}
		return true;
	}

	/**
	 * Brings the schema of this site to VCAP_DB_VERSION. Runs on every request until the stored version matches,
	 * but only one request at a time does the work (upgrade lock); the others carry on with the old schema.
	 * The tables are created and verified once per upgrade (SCHEMA_STEP_OPTION; the new code needs them at once),
	 * the data migrations then continue in batches without DDL – only in admin, cron and WP-CLI requests and the
	 * Action Scheduler action MIGRATE_HOOK, which shop requests (front end, REST) queue instead of migrating. A newer stored version (the plugin was downgraded) is never lowered:
	 * migrations would otherwise run twice after the next update. Administrators see a notice instead.
	 */
	public static function maybe_upgrade(): void {
		if ( ! get_option( self::LICENSE_CLEANUP_OPTION ) ) {
			// Once per site after the update from a licensed build; Action Scheduler is ready from "init" on.
			if ( did_action( 'init' ) ) {
				self::remove_license_data();
			} else {
				add_action( 'init', array( self::class, 'remove_license_data' ), 30 );
			}
		}
		$installed = (string) get_option( self::OPTION_DB_VERSION );
		if ( VCAP_DB_VERSION === $installed ) {
			return;
		}
		if ( '' !== $installed && version_compare( $installed, VCAP_DB_VERSION, '>' ) ) {
			add_action( 'admin_notices', array( self::class, 'downgrade_notice' ) );
			return;
		}
		if ( get_transient( 'vcap_schema_retry' ) ) {
			return;
		}
		$background = self::background_context();
		if ( '' !== $installed && ! $background && get_option( self::SCHEMA_STEP_OPTION ) === $installed . '>' . VCAP_DB_VERSION ) {
			self::queue_migration(); // Tables are ready; the data migration continues in the background.
			return;
		}
		if ( ! self::lock() ) {
			return;
		}
		try {
			// The request that held the lock before may have finished the upgrade meanwhile.
			$installed = self::stored_version();
			if ( VCAP_DB_VERSION === $installed || ( '' !== $installed && version_compare( $installed, VCAP_DB_VERSION, '>' ) ) ) {
				return;
			}
			if ( '' === $installed && ! get_option( self::SCHEMA_ERROR_OPTION ) ) {
				// Never activated on this site (a network-activated plugin on a new or not yet visited site).
				self::unlock();
				self::activate_site();
				return;
			}
			// An upgrade, or a first installation whose tables could not be completed: only the schema is retried
			// (no rewrite flush, no task or coupon restore on every attempt).
			if ( ! self::upgrade_schema( $installed, '' === $installed || $background ) && '' !== $installed ) {
				self::queue_migration();
			}
		} finally {
			self::unlock();
		}
	}

	/**
	 * Removes what the license client of earlier builds left on this site (options, WP-Cron event, Action
	 * Scheduler action, cached update check) and, on a multisite, the network license options. Voucher data is not
	 * touched. Idempotent; runs once per site after the update (LICENSE_CLEANUP_OPTION) and on uninstall.
	 *
	 * @param bool $mark Remember that this site is clean (not during an uninstall, which removes everything).
	 */
	public static function remove_license_data( bool $mark = true ): void {
		foreach ( self::LEGACY_LICENSE_OPTIONS as $option ) {
			delete_option( $option );
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			foreach ( self::LEGACY_LICENSE_OPTIONS as $option ) {
				delete_site_option( $option );
			}
		}
		delete_site_transient( 'vcap_update_check' );
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::LEGACY_LICENSE_HOOK );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::LEGACY_LICENSE_HOOK );
		}
		if ( $mark ) {
			update_option( self::LICENSE_CLEANUP_OPTION, time(), true );
		}
	}

	/** Whether this request may do schema and migration work (admin, cron, Action Scheduler, WP-CLI). */
	private static function background_context(): bool {
		return is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/** Has the upgrade continued by an Action Scheduler action (queued at most every five minutes). */
	private static function queue_migration(): void {
		if ( get_transient( 'vcap_migrate_queued' ) ) {
			return;
		}
		$queue = static function (): void {
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::MIGRATE_HOOK, array(), Delivery::GROUP ) ) {
				as_enqueue_async_action( self::MIGRATE_HOOK, array(), Delivery::GROUP );
			}
			set_transient( 'vcap_migrate_queued', 1, 5 * MINUTE_IN_SECONDS );
		};
		// Action Scheduler accepts actions once its data store is initialised (init).
		did_action( 'init' ) ? $queue() : add_action( 'init', $queue, 30 );
	}

	/** Action MIGRATE_HOOK: continues the upgrade; plans itself again (in a minute) while work is left. */
	public static function run_queued_migration(): void {
		delete_transient( 'vcap_migrate_queued' );
		self::maybe_upgrade();
		if ( VCAP_DB_VERSION !== self::stored_version() && ! get_transient( 'vcap_schema_retry' ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::MIGRATE_HOOK, array(), Delivery::GROUP );
			set_transient( 'vcap_migrate_queued', 1, 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Schema work of an activation or upgrade (under the upgrade lock): tables created and verified once per
	 * upgrade step, then the data migrations; the version is stored when both are complete.
	 *
	 * @param bool $migrate Whether this request runs the data migrations (not in shop requests).
	 * @return bool Whether the schema is complete now.
	 */
	private static function upgrade_schema( string $installed, bool $migrate = true ): bool {
		$step = $installed . '>' . VCAP_DB_VERSION;
		if ( get_option( self::SCHEMA_STEP_OPTION ) !== $step ) {
			self::create_tables();
			self::add_caps();
			self::ensure_upload_dir();
			Settings::store_request_defaults(); // AP-P1-7: saved values are kept.
			if ( ! get_option( 'vcap_secret' ) ) {
				update_option( 'vcap_secret', wp_generate_password( 64, true, true ), false );
			}
			// Recurring tasks are checked again after an update (see Plugin::ensure_schedules()).
			delete_option( self::SCHEDULES_OPTION );
			$problems = self::verify_schema();
			if ( $problems ) {
				// Reported to administrators and retried in five minutes; the version stays, so nothing is skipped.
				update_option( self::SCHEMA_ERROR_OPTION, implode( '; ', $problems ), false );
				set_transient( 'vcap_schema_retry', 1, 5 * MINUTE_IN_SECONDS );
				return false;
			}
			delete_option( self::SCHEMA_ERROR_OPTION );
			update_option( self::SCHEMA_STEP_OPTION, $step, false );
		}
		// A data migration that stopped after its time budget continues on the next run.
		$pending = '' !== $installed && array_filter( array_keys( self::MIGRATIONS ), static fn( $version ): bool => version_compare( $installed, (string) $version, '<' ) );
		if ( ( $pending && ! $migrate ) || ! self::run_migrations( $installed ) ) {
			return false;
		}
		$stored = self::stored_version();
		if ( '' === $stored || version_compare( $stored, VCAP_DB_VERSION, '<' ) ) {
			// Never lowered (downgrade), see maybe_upgrade().
			update_option( self::OPTION_DB_VERSION, VCAP_DB_VERSION );
		}
		delete_option( self::SCHEMA_STEP_OPTION );
		return true;
	}

	/**
	 * Runs the data migrations newer than $installed, in order.
	 *
	 * @return bool False while a migration still has work left (it continues on the next request).
	 */
	private static function run_migrations( string $installed ): bool {
		if ( '' === $installed ) {
			// New installation: nothing to migrate, the tables of the current schema are used right away.
			update_option( self::STORAGE_OPTION, VCAP_DB_VERSION );
			return true;
		}
		foreach ( self::MIGRATIONS as $version => $method ) {
			if ( version_compare( $installed, $version, '<' ) && false === self::$method() ) {
				return false;
			}
		}
		return true;
	}

	/** The stored schema version, read from the database (the options cache can be stale under the lock). */
	private static function stored_version(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_DB_VERSION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Upgrade lock: one options row created with INSERT IGNORE (only one request succeeds), holding its expiry
	 * time. A lock left behind by a request that died is taken over once it has expired.
	 */
	private static function lock(): bool {
		global $wpdb;
		$now    = time();
		$expiry = (string) ( $now + self::LOCK_SECONDS );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::UPGRADE_LOCK, $expiry ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$taken = 1 === (int) $wpdb->rows_affected;
		if ( ! $taken ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $expiry, self::UPGRADE_LOCK, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$taken = 1 === (int) $wpdb->rows_affected;
		}
		if ( $taken ) {
			self::$lock_value = $expiry;
			wp_cache_delete( self::UPGRADE_LOCK, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
		}
		return $taken;
	}

	/** Gives the upgrade lock back (only the lock this request holds). */
	private static function unlock(): bool {
		global $wpdb;
		if ( null === self::$lock_value ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::UPGRADE_LOCK, self::$lock_value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		self::$lock_value = null;
		wp_cache_delete( self::UPGRADE_LOCK, 'options' );
		return true;
	}

	/** The database was updated by a newer Voucher Captain than the one running now. */
	public static function downgrade_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html(
			sprintf(
				/* translators: 1: database version in use, 2: database version of the running plugin */
				__( 'Voucher Captain: the voucher database was updated by a newer plugin version (database version %1$s; this version expects %2$s). The data is left unchanged. Install the newer version again, or restore the backup taken before the update together with this version.', 'voucher-captain' ),
				(string) get_option( self::OPTION_DB_VERSION ),
				VCAP_DB_VERSION
			)
		) . '</p></div>';
	}

	/**
	 * Table names of the current site (read on every call, never kept: switch_to_blog() changes the prefix).
	 *
	 * @param string|null $prefix Table prefix of another site (default: the current one).
	 */
	public static function tables( ?string $prefix = null ): array {
		global $wpdb;
		$prefix = $prefix ?? $wpdb->prefix;
		return array(
			'vouchers' => $prefix . 'vcap_vouchers',
			'events'   => $prefix . 'vcap_events',
			'pool'     => $prefix . 'vcap_code_pool',
			'redemptions' => $prefix . 'vcap_redemptions',
			'usage'       => $prefix . 'vcap_promotion_usage',
			'claims'      => $prefix . 'vcap_claims',
			'counts'      => $prefix . 'vcap_promotion_counts',
			'rate'        => $prefix . 'vcap_rate_limits',
			'scan'        => $prefix . 'vcap_scan_keys',
		);
	}

	/**
	 * Multisite: a deleted site takes its voucher tables with it (filter "wpmu_drop_tables").
	 *
	 * @param string[] $tables  Tables WordPress drops.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public static function drop_site_tables( $tables, $site_id = 0 ): array {
		global $wpdb;
		$tables = (array) $tables;
		if ( (int) $site_id > 0 ) {
			$tables = array_values( array_unique( array_merge( $tables, array_values( self::tables( $wpdb->get_blog_prefix( (int) $site_id ) ) ) ) ) );
		}
		return $tables;
	}

	/**
	 * Name of a MySQL named lock (GET_LOCK) for this site: named locks are server-wide, so the database name and the
	 * table prefix keep sites of a network and shops sharing a MySQL server apart. At most 64 characters.
	 */
	public static function lock_name( string $name ): string {
		global $wpdb;
		$scope = substr( md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . $wpdb->prefix ), 0, 12 );
		return substr( 'vcap_' . $scope . '_' . $name, 0, 64 );
	}

	/**
	 * Whether the tables of schema 1.4 hold promotion usage, claims and the delivery state (set when they exist;
	 * before that, e.g. while another request still runs the upgrade, the old storage is used).
	 */
	public static function storage_ready(): bool {
		return version_compare( (string) get_option( self::STORAGE_OPTION, '0' ), '1.4.0', '>=' );
	}

	/**
	 * Whether the counter tables of schema 1.7 are in use: promotion use counters (vcap_promotion_counts), rate
	 * limit counters (vcap_rate_limits) and scanner idempotency keys (vcap_scan_keys). Before that – e.g. while
	 * another request still runs the upgrade – uses are counted from the usage table and options are used.
	 */
	public static function counters_ready(): bool {
		return version_compare( (string) get_option( self::STORAGE_OPTION, '0' ), self::COUNTERS_VERSION, '>=' );
	}

	/** Whether rate limit counters or scanner keys may still be stored as options (moved by move_throttle_rows()). */
	public static function legacy_throttle_rows(): bool {
		return (int) get_option( self::LEGACY_THROTTLE_OPTION, 0 ) > 0;
	}

	/** Whether rows of the old storage may still exist (read as well until moved). */
	public static function legacy_rows(): bool {
		return (int) get_option( self::LEGACY_OPTION, 0 ) > 0;
	}

	/**
	 * 1.4.0: promotion uses ("_vcap_used_by" post meta, one row per use) and claims ("_vcap_claim_*" options) move
	 * into their own tables. New rows go to the tables from now on; the old rows are moved in batches.
	 */
	private static function migrate_1_4_0(): bool {
		global $wpdb;
		$tables = self::tables();
		foreach ( array( 'usage', 'claims' ) as $key ) {
			if ( $tables[ $key ] !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tables[ $key ] ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false; // Never switch to tables that could not be created (upgrade_schema() reports them).
			}
		}
		// Also after a rollback to an older version, which wrote the old way again: read and move those rows.
		if ( ! self::legacy_rows() ) {
			update_option( self::LEGACY_OPTION, time() );
		}
		if ( ! self::storage_ready() ) {
			update_option( self::STORAGE_OPTION, '1.4.0' );
			delete_option( 'vcap_stale_release_cursor' ); // The hourly sweep reads order meta now, not the ledger.
		}
		// Storefront requests spend little time on it; admin, cron and WP-CLI more.
		return self::move_legacy_rows( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ? 8.0 : 2.0 );
	}

	/**
	 * Moves rows of the old storage into the tables until none are left or the time budget is used up. The
	 * daily maintenance calls it again, so rows a request wrote just before the switch are moved as well.
	 *
	 * @param float $budget Seconds.
	 * @return bool True when nothing is left.
	 */
	public static function move_legacy_rows( float $budget ): bool {
		if ( ! self::storage_ready() || ! self::legacy_rows() ) {
			return true;
		}
		$start = microtime( true );
		do {
			$usage  = self::move_usage_batch( 500 );
			$claims = self::move_claim_batch( 500 );
			if ( $usage < 0 || $claims < 0 ) {
				return false;
			}
			if ( 0 === $usage && 0 === $claims ) {
				// Requests that started before the switch may still write the old way: keep reading it for an hour.
				if ( time() - (int) get_option( self::LEGACY_OPTION, 0 ) > HOUR_IN_SECONDS ) {
					delete_option( self::LEGACY_OPTION );
				}
				return true;
			}
		} while ( microtime( true ) - $start < $budget );
		return false;
	}

	/**
	 * move_legacy_rows() for the daily maintenance: only under the upgrade lock, so it never runs alongside the
	 * migration (rows moved twice would count promotion uses twice). Skipped while another request holds the lock.
	 */
	public static function move_legacy_rows_locked( float $budget ): bool {
		$usage    = self::storage_ready() && self::legacy_rows();
		$throttle = self::counters_ready() && self::legacy_throttle_rows();
		if ( ! $usage && ! $throttle ) {
			return true;
		}
		if ( ! self::lock() ) {
			return true; // The request holding the lock moves them.
		}
		try {
			$done = ! $usage || self::move_legacy_rows( $budget );
			return ( ! $throttle || self::move_throttle_rows( $budget ) ) && $done;
		} finally {
			self::unlock();
		}
	}

	/** @return int Rows moved, -1 on a database error. */
	private static function move_usage_batch( int $limit ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id LIMIT %d", '_vcap_used_by', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.SlowDBQuery
		if ( ! $rows ) {
			return 0;
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$values = array();
		$args   = array();
		foreach ( $rows as $row ) {
			$values[] = '(%d, %s, 0, %s)';
			array_push( $args, (int) $row['post_id'], substr( (string) $row['meta_value'], 0, 200 ), $now );
		}
		$ids    = array_map( 'intval', array_column( $rows, 'meta_id' ) );
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$values = implode( ',', $values );
		$table  = self::tables()['usage'];
		// B12: the moved uses are added to the promotions' counters in the same transaction.
		$moved = array_count_values( array_map( 'intval', array_column( $rows, 'post_id' ) ) );
		$ok    = self::in_transaction(
			static fn() => false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (campaign_id, customer_key, order_id, created_at) VALUES {$values}", $args ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $values holds only placeholder groups built above.
				&& false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$in})", $ids ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
				&& ( ! self::counters_ready() || Discounts\Usage::add_to_counters( $moved ) ),
			'migrate_usage_batch'
		);
		foreach ( array_unique( array_map( 'intval', array_column( $rows, 'post_id' ) ) ) as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
		return $ok ? count( $rows ) : -1;
	}

	/** @return int Rows moved, -1 on a database error. */
	private static function move_claim_batch( int $limit ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d", $wpdb->esc_like( '_vcap_claim_' ) . '%', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $rows ) {
			return 0;
		}
		$values = array();
		$args   = array();
		foreach ( $rows as $row ) {
			$time     = (int) $row['option_value'];
			$values[] = '(%s, %s, %s)';
			array_push( $args, substr( (string) $row['option_name'], strlen( '_vcap_claim_' ), 32 ), 'legacy', gmdate( 'Y-m-d H:i:s', $time > 0 ? $time : time() ) );
		}
		$ids    = array_map( 'intval', array_column( $rows, 'option_id' ) );
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$values = implode( ',', $values );
		$table  = self::tables()['claims'];
		$ok     = self::in_transaction(
			static fn() => false !== $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (claim_key, kind, created_at) VALUES {$values}", $args ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $values holds only placeholder groups built above.
				&& false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_id IN ({$in})", $ids ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
			'migrate_claim_batch'
		);
		foreach ( array_column( $rows, 'option_name' ) as $name ) {
			wp_cache_delete( (string) $name, 'options' );
		}
		return $ok ? count( $rows ) : -1;
	}

	/**
	 * 1.7.0: counter tables (B12, B16).
	 *
	 * Promotion use counters (vcap_promotion_counts) are filled from the usage table, once before the switch and
	 * once after it: the second recount replaces what the first one and the increments of requests in between left,
	 * so uses written while the first recount ran are not missed. Requests that still run the old code (no counter
	 * increment) are corrected by the daily recount (Usage::reconcile()). Rate limit counters of running windows and
	 * scanner idempotency keys move from wp_options into their tables in batches (move_throttle_rows()); until none
	 * is left, a scanner key is also looked up as option (Tickets), so a repeat never acts twice.
	 */
	private static function migrate_1_7_0(): bool {
		global $wpdb;
		$tables = self::tables();
		foreach ( array( 'counts', 'rate', 'scan' ) as $key ) {
			if ( $tables[ $key ] !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $tables[ $key ] ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				return false; // Never switch to tables that could not be created (upgrade_schema() reports them).
			}
		}
		if ( ! self::counters_ready() ) {
			if ( ! self::storage_ready() || ! Discounts\Usage::recount() ) {
				return false; // The 1.4.0 step switches to the usage table first.
			}
			update_option( self::LEGACY_THROTTLE_OPTION, time() );
			update_option( self::STORAGE_OPTION, self::COUNTERS_VERSION );
			if ( ! Discounts\Usage::recount() ) {
				return false;
			}
		} elseif ( ! self::legacy_throttle_rows() ) {
			// Also after a rollback to an older version, which wrote options again: look for them once more.
			update_option( self::LEGACY_THROTTLE_OPTION, time() );
		}
		return self::move_throttle_rows( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ? 8.0 : 2.0 );
	}

	/**
	 * Moves rate limit counters of running windows and scanner idempotency keys from wp_options into their tables
	 * (finished windows and keys older than two days are dropped), until none is left or the time budget is used.
	 * The daily maintenance calls it again (move_legacy_rows_locked()), so options an older version wrote just
	 * before the switch are moved as well.
	 *
	 * @param float $budget Seconds.
	 * @return bool True when nothing is left.
	 */
	public static function move_throttle_rows( float $budget ): bool {
		if ( ! self::counters_ready() || ! self::legacy_throttle_rows() ) {
			return true;
		}
		$start = microtime( true );
		do {
			$rate = self::move_rate_batch( 500 );
			$scan = self::move_scan_batch( 500 );
			if ( $rate < 0 || $scan < 0 ) {
				return false;
			}
			if ( 0 === $rate && 0 === $scan ) {
				// Requests that started before the switch may still write options: keep looking for an hour.
				if ( time() - (int) get_option( self::LEGACY_THROTTLE_OPTION, 0 ) > HOUR_IN_SECONDS ) {
					delete_option( self::LEGACY_THROTTLE_OPTION );
				}
				return true;
			}
		} while ( microtime( true ) - $start < $budget );
		return false;
	}

	/** @return int Options handled (moved or dropped), -1 on a database error. */
	private static function move_rate_batch( int $limit ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d", $wpdb->esc_like( self::LEGACY_RATE_PREFIX ) . '%', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $rows ) {
			return 0;
		}
		$values = array();
		$args   = array();
		foreach ( $rows as $row ) {
			// "vcap_rl_{10-digit window end}_{64 hex key}"; counters of finished windows are dropped.
			if ( ! preg_match( '/^vcap_rl_(\d{10})_([0-9a-f]{64})$/', (string) $row['option_name'], $m ) || (int) $m[1] <= time() ) {
				continue;
			}
			$values[] = '(%d, %s, %d)';
			array_push( $args, (int) $m[1], $m[2], max( 0, (int) $row['option_value'] ) );
		}
		$ids   = array_map( 'intval', array_column( $rows, 'option_id' ) );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$table = self::tables()['rate'];
		$sql   = implode( ',', $values );
		$ok    = self::in_transaction(
			static fn() => ( ! $values || false !== $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (window_end, counter_key, hits) VALUES {$sql} ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits)", $args ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $sql holds only placeholder groups built above.
				&& false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_id IN ({$in})", $ids ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
			'migrate_rate_batch'
		);
		foreach ( array_column( $rows, 'option_name' ) as $name ) {
			wp_cache_delete( (string) $name, 'options' );
		}
		return $ok ? count( $rows ) : -1;
	}

	/** @return int Options handled (moved or dropped), -1 on a database error. */
	private static function move_scan_batch( int $limit ): int {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT %d", $wpdb->esc_like( self::LEGACY_SCAN_PREFIX ) . '%', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $rows ) {
			return 0;
		}
		$ids = array_map( 'intval', array_column( $rows, 'option_id' ) );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$ok  = self::in_transaction(
			static function () use ( $wpdb, $rows, $ids, $in ): bool {
				foreach ( $rows as $row ) {
					if ( ! Tickets::adopt_scan_option( substr( (string) $row['option_name'], strlen( self::LEGACY_SCAN_PREFIX ) ), (string) $row['option_value'] ) ) {
						return false;
					}
				}
				return false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_id IN ({$in})", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above.
			},
			'migrate_scan_batch'
		);
		foreach ( array_column( $rows, 'option_name' ) as $name ) {
			wp_cache_delete( (string) $name, 'options' );
		}
		return $ok ? count( $rows ) : -1;
	}

	/**
	 * 1.6.0: the ledger column "source" (D8, created by the schema step). Earlier rows keep '' – their source is
	 * unknown and shown without one; nothing to fill. The column is written as soon as it exists
	 * (event_source_ready()), so this step only re-checks it after the DDL.
	 */
	private static function migrate_1_6_0(): bool {
		self::$event_source = array();
		return true;
	}

	/**
	 * 1.8.0 (R6): the ledger columns "till" and "receipt" of counter bookings (created by the schema step, written by
	 * new counter bookings as soon as they exist). Counter redemptions booked before carry both only inside their
	 * note ("… · Receipt 4711 · Till Shop 1", Tickets::counter_note()); they are read from it in id batches, and a
	 * cancellation ("Cancels redemption #N: …") takes the till and receipt of the redemption it cancels.
	 */
	private static function migrate_1_8_0(): bool {
		self::$event_till = array();
		return self::fill_event_tills( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ? 8.0 : 2.0 );
	}

	/**
	 * 1.9.0 (SET-VC-13): the voucher column "voucher_number" (created by the schema step, empty for every existing
	 * voucher – numbers are given to new vouchers only, once the feature is switched on). No data to move.
	 *
	 * RV-P4-3 (same upgrade, 1.3.0): a field group field with the key "consent" – possible before 1.3.0 – would
	 * replace the built-in consent checkbox (SET-VC-12) on the product page; it is renamed like saving the group does.
	 */
	private static function migrate_1_9_0(): bool {
		self::$voucher_number = array();
		self::rename_consent_group_fields();
		return true;
	}

	/**
	 * RV-P4-3: renames the field "consent" of every field group (rename_consent_fields()). Orders and vouchers that
	 * already hold such a field keep it; without the mark "builtin" it is no consent (Consent::is_builtin()).
	 *
	 * @since 1.3.0
	 */
	public static function rename_consent_group_fields(): void {
		foreach ( get_posts( array( 'post_type' => Fields::POST_TYPE, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $post_id ) {
			$fields = json_decode( (string) get_post_meta( (int) $post_id, '_vcap_fields', true ), true );
			if ( ! is_array( $fields ) ) {
				continue;
			}
			$renamed = self::rename_consent_fields( $fields );
			if ( $renamed !== $fields ) {
				update_post_meta( (int) $post_id, '_vcap_fields', wp_slash( (string) wp_json_encode( $renamed ) ) );
			}
		}
	}

	/**
	 * RV-P4-3: the fields of a field group with the key "consent" renamed to "consent_2" (or the next free number),
	 * the rule of Fields::save_group(); the label and everything else stay.
	 *
	 * @since 1.3.0
	 * @param array<int|string, mixed> $fields Stored fields of a group.
	 * @return array<int|string, mixed>
	 */
	public static function rename_consent_fields( array $fields ): array {
		$taken = array();
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && isset( $field['key'] ) ) {
				$taken[ (string) $field['key'] ] = true;
			}
		}
		foreach ( $fields as $i => $field ) {
			if ( ! is_array( $field ) || Consent::KEY !== (string) ( $field['key'] ?? '' ) ) {
				continue;
			}
			$n = 2;
			while ( isset( $taken[ Consent::KEY . '_' . $n ] ) ) {
				++$n;
			}
			$fields[ $i ]['key']              = Consent::KEY . '_' . $n;
			$taken[ Consent::KEY . '_' . $n ] = true;
		}
		return $fields;
	}

	/**
	 * Fills till/receipt of counter bookings after EVENT_TILL_CURSOR from their notes (Counter::parse_note()), in
	 * batches of 1000 rows, until the newest row or the time budget.
	 *
	 * @param float $budget Seconds.
	 * @return bool True when every row is done.
	 */
	public static function fill_event_tills( float $budget ): bool {
		global $wpdb;
		$table = self::tables()['events'];
		if ( ! self::table_exists( $table ) || ! self::event_till_ready() ) {
			return false;
		}
		$start  = microtime( true );
		$cursor = (int) get_option( self::EVENT_TILL_CURSOR, 0 );
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, event, note FROM %i WHERE id > %d AND ( ( event = 'redeemed' AND order_id = 0 ) OR event = 'redeem_reversed' ) ORDER BY id LIMIT 1000", $table, $cursor ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $rows ) {
				return true;
			}
			foreach ( $rows as $row ) {
				$parts = 'redeem_reversed' === $row['event'] ? Counter::reversed_context( (string) $row['note'] ) : Counter::parse_note( (string) $row['note'] );
				if ( '' !== $parts['till'] || '' !== $parts['receipt'] ) {
					// Only rows without a structured value (new bookings write it themselves).
					$wpdb->query( $wpdb->prepare( "UPDATE %i SET till = %s, receipt = %s WHERE id = %d AND till = '' AND receipt = ''", $table, $parts['till'], $parts['receipt'], (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			$cursor = (int) end( $rows )['id'];
			$full   = 1000 === count( $rows );
			update_option( self::EVENT_TILL_CURSOR, $cursor, false );
		} while ( $full && microtime( true ) - $start < $budget );
		return ! $full;
	}

	/**
	 * 1.5.0: ledger notes that are an e-mail address (WooCommerce "used by") get its hash in actor_email_hash, so
	 * privacy exports and erasures find them through an index instead of scanning every note. New rows are
	 * written with the hash; existing ones are filled in id batches.
	 */
	private static function migrate_1_5_0(): bool {
		return self::hash_event_notes( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ? 8.0 : 2.0 );
	}

	/**
	 * Fills actor_email_hash of ledger rows after EVENT_HASH_CURSOR, in batches of 2000 ids, until the newest row
	 * or the time budget. The daily maintenance calls it again: rows an older version wrote after a rollback
	 * (without the hash) are filled as well. Rows after the cursor are also matched by their note
	 * (VoucherRepository::events_noting()), so nothing is missed meanwhile.
	 *
	 * @param float $budget Seconds.
	 * @return bool True when every row is done.
	 */
	public static function hash_event_notes( float $budget ): bool {
		global $wpdb;
		$table = self::tables()['events'];
		if ( ! self::table_exists( $table ) ) {
			return false;
		}
		$start  = microtime( true );
		$cursor = (int) get_option( self::EVENT_HASH_CURSOR, 0 );
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, note, actor_email_hash FROM %i WHERE id > %d ORDER BY id LIMIT 2000', $table, $cursor ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! $rows ) {
				return true;
			}
			foreach ( $rows as $row ) {
				$hash = VoucherRepository::note_hash( (string) $row['note'] );
				if ( $hash !== (string) $row['actor_email_hash'] ) {
					$wpdb->update( $table, array( 'actor_email_hash' => $hash ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			$cursor = (int) end( $rows )['id'];
			update_option( self::EVENT_HASH_CURSOR, $cursor, false );
			$more = count( $rows ) === 2000 && microtime( true ) - $start < $budget;
		} while ( $more );
		return count( $rows ) < 2000;
	}

	/**
	 * Runs $work in a transaction: committed when it returns true, rolled back otherwise. D2: a database error is
	 * logged with $context and a reference (migration batches otherwise only report -1). D6: through the shared
	 * helper Db::transaction() (savepoint when nested, buffered actions only after COMMIT).
	 */
	private static function in_transaction( callable $work, string $context = 'migration_batch' ): bool {
		return Db::transaction( $work, $context );
	}

	/**
	 * Whether the ledger tables are InnoDB (transactions). The answer is stored in an option by verify_schema()
	 * (activation, upgrade), so checkouts and admin pages do not query information_schema; a stored "no" is
	 * checked again at most every ten minutes, so tables converted by hand are noticed.
	 */
	public static function tables_support_transactions(): bool {
		if ( isset( self::$transactional_tables[ get_current_blog_id() ] ) ) {
			return self::$transactional_tables[ get_current_blog_id() ];
		}
		$stored = get_option( self::INNODB_OPTION );
		if ( 'yes' === $stored || ( 'no' === $stored && get_transient( 'vcap_innodb_recheck' ) ) ) {
			return self::$transactional_tables[ get_current_blog_id() ] = 'yes' === $stored;
		}
		return self::store_engine_state();
	}

	/** Reads the table engines from information_schema and stores the result. */
	private static function store_engine_state(): bool {
		global $wpdb;
		$tables = self::tables();
		$ok     = true;
		foreach ( array( 'vouchers', 'events', 'redemptions' ) as $key ) {
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$tables[ $key ]
				)
			);
			if ( 'innodb' !== strtolower( (string) $engine ) ) {
				$ok = false;
				break;
			}
		}
		update_option( self::INNODB_OPTION, $ok ? 'yes' : 'no', true );
		if ( ! $ok ) {
			set_transient( 'vcap_innodb_recheck', 1, 10 * MINUTE_IN_SECONDS );
		}
		return self::$transactional_tables[ get_current_blog_id() ] = $ok;
	}

	private static function ensure_transactional_tables( array $tables ): void {
		global $wpdb;
		unset( self::$transactional_tables[ get_current_blog_id() ] );
		foreach ( array( 'vouchers', 'events', 'redemptions' ) as $key ) {
			$engine = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
					$tables[ $key ]
				)
			);
			if ( $engine && 'innodb' !== strtolower( (string) $engine ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $tables[ $key ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
		delete_option( self::INNODB_OPTION );
	}

	/** CREATE TABLE statements (dbDelta format) per table key. */
	private static function schema(): array {
		global $wpdb;
		$collate = $wpdb->get_charset_collate();
		$t       = self::tables();
		// redemptions: external (order-less) redemptions, see API\V1\RedemptionService; redemption_key is the caller's idempotency key.
		return array(
			'vouchers' => "CREATE TABLE {$t['vouchers']} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					code varchar(100) NOT NULL,
					coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
					type varchar(20) NOT NULL DEFAULT 'voucher',
					status varchar(20) NOT NULL DEFAULT 'active',
					order_id bigint(20) unsigned NOT NULL DEFAULT 0,
					order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
					item_index int(11) unsigned NOT NULL DEFAULT 0,
					product_id bigint(20) unsigned NOT NULL DEFAULT 0,
					variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
					template_id bigint(20) unsigned NOT NULL DEFAULT 0,
					usage_mode varchar(20) NOT NULL DEFAULT 'single',
					discount_type varchar(20) NOT NULL DEFAULT 'fixed_cart',
					initial_amount decimal(19,4) NOT NULL DEFAULT 0,
					balance decimal(19,4) NOT NULL DEFAULT 0,
					currency varchar(10) NOT NULL DEFAULT '',
					expires_at datetime NULL DEFAULT NULL,
					buyer_name varchar(200) NOT NULL DEFAULT '',
					buyer_email varchar(200) NOT NULL DEFAULT '',
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					recipient_name varchar(200) NOT NULL DEFAULT '',
					recipient_email varchar(200) NOT NULL DEFAULT '',
					message text NULL,
					fields longtext NULL,
					send_to varchar(20) NOT NULL DEFAULT 'buyer',
					delivery_at datetime NULL DEFAULT NULL,
					delivered_at datetime NULL DEFAULT NULL,
					token varchar(64) NOT NULL,
					transferable tinyint(1) NOT NULL DEFAULT 1,
					terms text NULL,
					max_checkins int(11) unsigned NOT NULL DEFAULT 1,
					checkins int(11) unsigned NOT NULL DEFAULT 0,
					last_checkin_at datetime NULL DEFAULT NULL,
					delivered_roles varchar(30) NOT NULL DEFAULT '',
					voucher_number varchar(64) NOT NULL DEFAULT '',
					created_at datetime NOT NULL,
					updated_at datetime NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY code (code),
					UNIQUE KEY token (token),
					UNIQUE KEY order_item_slot (order_item_id,item_index),
					KEY order_id (order_id),
					KEY coupon_id (coupon_id),
					KEY status_expires (status,expires_at),
					KEY status_updated (status,updated_at),
					KEY expires_at (expires_at),
					KEY delivery_due (delivered_at,status,delivery_at),
					KEY product_id (product_id),
					KEY recipient_email (recipient_email(100)),
					KEY buyer_email (buyer_email(100)),
					KEY user_type (user_id,type),
					KEY voucher_number (voucher_number),
					KEY created_at (created_at)
				) ENGINE=InnoDB $collate;",
			'events' => "CREATE TABLE {$t['events']} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					voucher_id bigint(20) unsigned NOT NULL,
					event varchar(30) NOT NULL,
					amount decimal(19,4) NULL DEFAULT NULL,
					balance_after decimal(19,4) NULL DEFAULT NULL,
					order_id bigint(20) unsigned NOT NULL DEFAULT 0,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					source varchar(20) NOT NULL DEFAULT '',
					till varchar(100) NOT NULL DEFAULT '',
					receipt varchar(64) NOT NULL DEFAULT '',
					note text NULL,
					actor_email_hash char(64) NOT NULL DEFAULT '',
					created_at datetime NOT NULL,
					PRIMARY KEY  (id),
					KEY voucher_ledger (voucher_id,id,created_at,event,balance_after),
					KEY voucher_order (voucher_id,order_id,id),
					KEY actor_email_hash (actor_email_hash),
					KEY event (event),
					KEY created_at (created_at)
				) ENGINE=InnoDB $collate;",
			'pool' => "CREATE TABLE {$t['pool']} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					code varchar(100) NOT NULL,
					batch varchar(100) NOT NULL DEFAULT '',
					voucher_id bigint(20) unsigned NOT NULL DEFAULT 0,
					imported_at datetime NOT NULL,
					used_at datetime NULL DEFAULT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY code (code),
					KEY batch_free (batch,voucher_id),
					KEY batch_used (batch,used_at)
				) ENGINE=InnoDB $collate;",
			'redemptions' => "CREATE TABLE {$t['redemptions']} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					redemption_key varchar(64) NOT NULL,
					voucher_id bigint(20) unsigned NOT NULL,
					user_id bigint(20) unsigned NOT NULL DEFAULT 0,
					target varchar(191) NOT NULL DEFAULT '',
					amount decimal(19,4) NOT NULL DEFAULT 0,
					state varchar(20) NOT NULL DEFAULT 'reserved',
					request_hash char(64) NOT NULL,
					meta longtext NULL,
					expires_at datetime NULL DEFAULT NULL,
					created_at datetime NOT NULL,
					updated_at datetime NOT NULL,
					PRIMARY KEY  (id),
					UNIQUE KEY redemption_key (redemption_key),
					KEY voucher_id (voucher_id),
					KEY user_id (user_id),
					KEY state_expires (state,expires_at)
				) ENGINE=InnoDB $collate;",
			// usage: one row per use of a promotion (Discounts\Usage); customer_key "u:{user id}", "e:{email}" or "o:{order id}".
			'usage' => "CREATE TABLE {$t['usage']} (
					id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
					campaign_id bigint(20) unsigned NOT NULL,
					customer_key varchar(200) NOT NULL DEFAULT '',
					order_id bigint(20) unsigned NOT NULL DEFAULT 0,
					created_at datetime NOT NULL,
					PRIMARY KEY  (id),
					KEY campaign_customer (campaign_id,customer_key(100)),
					KEY order_campaign (order_id,campaign_id)
				) ENGINE=InnoDB $collate;",
			// claims: one-time claims of side effects (Claim); claim_key is a hash of the claim name.
			'claims' => "CREATE TABLE {$t['claims']} (
					claim_key char(32) NOT NULL,
					kind varchar(40) NOT NULL DEFAULT '',
					created_at datetime NOT NULL,
					PRIMARY KEY  (claim_key),
					KEY kind_created (kind,created_at)
				) ENGINE=InnoDB $collate;",
			// counts: uses per promotion (B12), kept with the usage table by Discounts\Usage (the checkout counts under
			// the promotion's lock) and recounted by the daily maintenance.
			'counts' => "CREATE TABLE {$t['counts']} (
					campaign_id bigint(20) unsigned NOT NULL,
					uses bigint(20) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (campaign_id)
				) ENGINE=InnoDB $collate;",
			// rate: fixed-window rate limit counters (Plugin::rate_limited()); counter_key is a keyed hash of bucket and visitor.
			'rate' => "CREATE TABLE {$t['rate']} (
					window_end int(10) unsigned NOT NULL,
					counter_key char(64) NOT NULL,
					hits int(10) unsigned NOT NULL DEFAULT 0,
					PRIMARY KEY  (window_end,counter_key)
				) ENGINE=InnoDB $collate;",
			// scan: scanner idempotency keys (Tickets); key_hash is the md5 of the key, response the stored answer (NULL while running).
			'scan' => "CREATE TABLE {$t['scan']} (
					key_hash char(32) NOT NULL,
					signature char(32) NOT NULL DEFAULT '',
					event_mark bigint(20) unsigned NULL DEFAULT NULL,
					claimed_at int(10) unsigned NOT NULL DEFAULT 0,
					response longtext NULL,
					PRIMARY KEY  (key_hash),
					KEY claimed_at (claimed_at)
				) ENGINE=InnoDB $collate;",
		);
	}

	public static function create_tables(): void {
		self::$event_source   = array();
		self::$event_till     = array();
		self::$voucher_number = array();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::schema() as $sql ) {
			dbDelta( $sql );
		}
		self::drop_obsolete_indexes();
		self::ensure_transactional_tables( self::tables() );
	}

	/**
	 * Drops indexes that a newer schema replaced by a covering one (OBSOLETE_INDEXES): each costs a write per
	 * ledger insert or voucher change. Idempotent; only an index that exists is dropped, and only once its
	 * replacement exists.
	 */
	private static function drop_obsolete_indexes(): void {
		global $wpdb;
		$tables = self::tables();
		$schema = self::schema();
		foreach ( self::OBSOLETE_INDEXES as $key => $names ) {
			$table = $tables[ $key ];
			if ( ! self::table_exists( $table ) ) {
				continue;
			}
			$have = array_map( 'strtolower', array_unique( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			preg_match_all( '/KEY ([a-z_]+) \(/', $schema[ $key ], $wanted );
			if ( array_diff( $wanted[1], $have ) ) {
				continue; // A replacement is still missing (verify_schema() reports it): keep the old index meanwhile.
			}
			foreach ( array_intersect( $names, $have ) as $name ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX %i', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- names from OBSOLETE_INDEXES.
			}
		}
	}

	/**
	 * Checks the installed schema against schema(): every table, column, unique key and index exists and the
	 * ledger tables are InnoDB (transactions). Returns the problems found ([] = complete).
	 *
	 * @return string[]
	 */
	public static function verify_schema(): array {
		global $wpdb;
		$problems = array();
		$tables   = self::tables();
		foreach ( self::schema() as $key => $sql ) {
			$table = $tables[ $key ];
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$problems[] = sprintf( 'table %s is missing', $table );
				continue;
			}
			$have = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			preg_match_all( '/^\s*([a-z_]+) (?:bigint|int|varchar|char|decimal|datetime|text|longtext|tinyint)/m', $sql, $cols );
			foreach ( array_diff( $cols[1], $have ) as $missing ) {
				$problems[] = sprintf( 'column %s.%s is missing', $table, $missing );
			}
			$indexes = array_map( 'strtolower', array_unique( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			preg_match_all( '/(UNIQUE )?KEY ([a-z_]+) \(/', $sql, $keys, PREG_SET_ORDER );
			foreach ( $keys as $key ) {
				if ( ! in_array( $key[2], $indexes, true ) ) {
					$problems[] = sprintf( '' !== $key[1] ? 'unique key %s.%s is missing' : 'index %s.%s is missing', $table, $key[2] );
				}
			}
		}
		unset( self::$transactional_tables[ get_current_blog_id() ] );
		if ( ! self::store_engine_state() && ! $problems ) {
			$problems[] = 'the voucher tables are not InnoDB (transactions unavailable)';
		}
		return $problems;
	}

	/** Role for till and entrance staff: the scanner only (no orders, customers or settings). */
	public const CASHIER_ROLE = 'vcap_cashier';

	/** Stored (English) name of the cashier role; translated on display (translate_role_name()). */
	public const CASHIER_ROLE_NAME = 'Voucher cashier';

	/**
	 * The rights of the plugin on the WordPress roles. Administrator and shop manager get all three – unless an
	 * administrator saved the table "Rights per role" (SET-VC-21): then only the administrator's rights are ensured
	 * and the saved assignment is kept.
	 */
	public static function add_caps(): void {
		$customised = 'yes' === get_option( Admin\RoleCaps::CUSTOMISED_OPTION );
		foreach ( $customised ? array( Admin\RoleCaps::FIXED_ROLE ) : array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				// Raising a remaining value ("Add", "Set to" above it) creates value: its own right (vcap_increase_balance).
				foreach ( Admin\RoleCaps::CAPS as $cap ) {
					$role->add_cap( $cap );
				}
			}
		}
		if ( ! get_role( self::CASHIER_ROLE ) ) {
			// English, like the core roles: add_caps() runs at plugins_loaded (too early to translate) and the stored
			// name must not depend on the language of whoever triggered the upgrade. Shown translated through
			// translate_user_role() (see translate_role_name()).
			add_role(
				self::CASHIER_ROLE,
				self::CASHIER_ROLE_NAME,
				array(
					'read'              => true,
					'vcap_scan_tickets' => true,
				)
			);
		} else {
			// Uninstalls of earlier builds took the rights from every role but kept the role with the data: given back.
			$cashier = get_role( self::CASHIER_ROLE );
			if ( ! $customised && $cashier && ! $cashier->has_cap( 'vcap_scan_tickets' ) ) {
				$cashier->add_cap( 'vcap_scan_tickets' );
			}
			// Installs before AP-W1-1 stored the name in the language of that request: stored in English once.
			$roles = wp_roles();
			if ( isset( $roles->roles[ self::CASHIER_ROLE ] ) && self::CASHIER_ROLE_NAME !== ( $roles->roles[ self::CASHIER_ROLE ]['name'] ?? '' ) ) {
				$roles->roles[ self::CASHIER_ROLE ]['name'] = self::CASHIER_ROLE_NAME;
				$roles->role_names[ self::CASHIER_ROLE ]    = self::CASHIER_ROLE_NAME;
				if ( $roles->use_db ) {
					update_option( $roles->role_key, $roles->roles );
				}
			}
		}
	}

	/**
	 * Filter gettext_with_context_default: translate_user_role() looks role names up in the "default" text domain
	 * with the context "User role"; the cashier role's name comes from the plugin's translation.
	 *
	 * @param string $translation Translated text.
	 * @param string $text        Text to translate.
	 * @param string $context     Context.
	 */
	public static function translate_role_name( $translation, $text, $context ) {
		if ( self::CASHIER_ROLE_NAME === $text && 'User role' === $context ) {
			return _x( 'Voucher cashier', 'User role', 'voucher-captain' );
		}
		return $translation;
	}

	/** Option with the name of the private upload folder ("vcap-<random>", M12-43). */
	public const PRIVATE_DIR_OPTION = 'vcap_private_dir';

	public static function upload_dir(): string {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . self::private_dir_name();
	}

	/**
	 * M12-43: name of the private upload folder. A random suffix makes its URL unguessable where the web server
	 * ignores .htaccess (nginx): nothing in it can be fetched without knowing the name. The folder "vcap" of
	 * earlier versions is renamed once; where that fails it keeps being used (Site Health reports it if it is
	 * reachable).
	 */
	public static function private_dir_name(): string {
		$name = (string) get_option( self::PRIVATE_DIR_OPTION, '' );
		if ( preg_match( '/^vcap(-[a-z0-9]{16,40})?$/', $name ) ) {
			return $name;
		}
		$base = trailingslashit( wp_upload_dir( null, false )['basedir'] );
		$name = 'vcap-' . strtolower( wp_generate_password( 20, false ) );
		if ( ! add_option( self::PRIVATE_DIR_OPTION, $name, '', true ) ) {
			// A parallel request chose the name first.
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( self::PRIVATE_DIR_OPTION, 'options' );
			$other = (string) get_option( self::PRIVATE_DIR_OPTION, '' );
			return preg_match( '/^vcap(-[a-z0-9]{16,40})?$/', $other ) ? $other : 'vcap';
		}
		if ( is_dir( $base . 'vcap' ) && ! is_dir( $base . $name ) && ! @rename( $base . 'vcap', $base . $name ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors -- reported below.
			update_option( self::PRIVATE_DIR_OPTION, 'vcap', true );
			Logger::warning( 'The private upload folder "vcap" could not be renamed to a name with a random suffix; it is kept.' );
			return 'vcap';
		}
		return $name;
	}

	/**
	 * .htaccess of the private folders: Apache 2.4 ("Require all denied") and 2.2 ("Deny from all"). nginx ignores
	 * it: see the snippet in COMPATIBILITY.md and the Site Health check, which tries to fetch a file.
	 */
	public const HTACCESS = "# Voucher Captain: private files (voucher PDFs, fonts, temp files).\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	/**
	 * Creates the private upload folders (PDFs, fonts, temp files, image cache) with their protection files.
	 *
	 * @return bool False when a folder or protection file could not be written (remembered for an admin notice).
	 */
	public static function ensure_upload_dir(): bool {
		$dir = self::upload_dir();
		$ok  = true;
		foreach ( array( $dir, $dir . '/fonts', $dir . '/tmp', $dir . '/img' ) as $d ) {
			if ( ! is_dir( $d ) && ! wp_mkdir_p( $d ) ) {
				$ok = false;
				continue;
			}
			if ( ! file_exists( $d . '/index.html' ) && false === @file_put_contents( $d . '/index.html', '' ) ) { // phpcs:ignore
				$ok = false;
			}
			// The Apache 2.2 line of earlier versions is replaced by the 2.4 syntax (M12-43).
			$current = is_readable( $d . '/.htaccess' ) ? (string) file_get_contents( $d . '/.htaccess' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( self::HTACCESS !== $current && ( '' === $current || "Deny from all\n" === $current ) && false === @file_put_contents( $d . '/.htaccess', self::HTACCESS ) ) { // phpcs:ignore
				$ok = false;
			}
		}
		if ( $ok ) {
			delete_option( 'vcap_upload_dir_error' );
		} else {
			update_option( 'vcap_upload_dir_error', $dir, false );
		}
		return $ok;
	}

	/**
	 * M12-43: removes temp files older than $age seconds from the private folder: temp PDFs and previews (they
	 * show voucher codes), downloaded template images ("img-*"), unfinished writes ("*.part") and dompdf's temp
	 * images in its temp folder (e.g. "ca_dompdf_img_*", barcode SVGs carrying the code). Old cached template
	 * images are removed after 30 days without use.
	 *
	 * @return int Number of files removed.
	 */
	public static function purge_temp_files( int $age = HOUR_IN_SECONDS ): int {
		$dir     = self::upload_dir();
		$before  = time() - $age;
		$removed = 0;
		$sets    = array(
			array( $dir . '/tmp', array( '*.pdf', 'img-*', '*.part', 'probe-*' ), $before ),
			array( $dir . '/fonts', array( 'ca_dompdf_*', 'dompdf_*', '*.part', '*.tmp' ), $before ),
			array( $dir . '/img', array( '*.part' ), $before ),
			array( $dir . '/img', array( '*.png', '*.jpg' ), time() - 30 * DAY_IN_SECONDS ),
		);
		foreach ( $sets as $set ) {
			foreach ( $set[1] as $pattern ) {
				foreach ( glob( $set[0] . '/' . $pattern ) ?: array() as $file ) {
					// The cache keeps images in use: their access time is not reliable, the modification time is
					// refreshed when an image is used (see PdfRenderer::optimized_image()).
					if ( is_file( $file ) && (int) filemtime( $file ) < $set[2] ) {
						wp_delete_file( $file );
						++$removed;
					}
				}
			}
		}
		return $removed;
	}
}
