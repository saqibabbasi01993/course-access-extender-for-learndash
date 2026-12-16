<?php
/**
 * Upgrade Routine
 *
 * WordPress does not run activation hooks when a plugin is updated by
 * uploading a new zip, so schema checks and data migrations run here,
 * once per version, on plugins_loaded.
 *
 * Every step is non-destructive: data is only copied or repaired,
 * never deleted. Each step is safe to run more than once.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.1.6
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Upgrade
 */
class CAEL_Upgrade {

	/** Option holding the last version whose upgrade steps completed. */
	const VERSION_OPTION = 'cael_db_version';

	/** Lock option so two simultaneous requests cannot run the upgrade twice. */
	const LOCK_OPTION = 'cael_upgrade_lock';

	/** Set when the settings were repaired, so the admin sees a one-time notice. */
	const REPAIRED_NOTICE_OPTION = 'cael_settings_repaired_notice';

	/** Flag: legacy ldce log table already copied. */
	const LEGACY_LOGS_FLAG = 'cael_legacy_logs_migrated';

	/** Plugin settings and their defaults. */
	const SETTINGS = array(
		'cael_extension_days'           => 90,
		'cael_enable_logging'           => 1,
		'cael_log_retention_days'       => 30,
		'cael_delete_data_on_uninstall' => 0,
	);

	/**
	 * Run pending upgrade steps if the stored version is older than the code.
	 */
	public static function maybe_upgrade() {
		$stored = (string) get_option( self::VERSION_OPTION, '' );
		if ( '' !== $stored && version_compare( $stored, CAEL_VERSION, '>=' ) ) {
			return;
		}

		// add_option() is atomic: it fails if another request already holds the lock.
		if ( ! add_option( self::LOCK_OPTION, time(), '', false ) ) {
			$locked_at = absint( get_option( self::LOCK_OPTION ) );
			if ( $locked_at && ( time() - $locked_at ) < 10 * MINUTE_IN_SECONDS ) {
				return;
			}
			update_option( self::LOCK_OPTION, time(), false ); // Stale lock: take it over.
		}

		// Ensure the log table exists (dbDelta; never drops anything).
		CAEL_Logger::create_table();

		// Steps that only apply to installs older than 1.1.6.
		if ( '' === $stored || version_compare( $stored, '1.1.6', '<' ) ) {
			self::migrate_settings();
			self::migrate_legacy_product_meta();
			self::migrate_legacy_user_meta();
			self::migrate_legacy_log_table();
			wp_clear_scheduled_hook( 'ldce_cleanup_logs' );
		}

		if ( ! wp_next_scheduled( 'cael_cleanup_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'cael_cleanup_logs' );
		}

		update_option( self::VERSION_OPTION, CAEL_VERSION );
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Restore real settings values.
	 *
	 * Versions 1.1.2 to 1.1.5 had a Settings form that posted the wrong
	 * field names, so clicking "Save Settings" wrote 0 into every option
	 * (logging off, 0 extension days). The form never let anyone choose
	 * 0 extension days on purpose, so a 0 there is a reliable sign the
	 * bug happened. In that case we restore the values from before the
	 * rename (ldce_ options) if they exist, otherwise the defaults.
	 */
	private static function migrate_settings() {
		$legacy = array();
		foreach ( array_keys( self::SETTINGS ) as $key ) {
			$old = get_option( 'ldce_' . substr( $key, 5 ) );
			if ( false !== $old ) {
				$legacy[ $key ] = absint( $old );
			}
		}

		$current_days = get_option( 'cael_extension_days' );
		$was_zeroed   = ( false !== $current_days && 0 === absint( $current_days ) );

		if ( ! $was_zeroed && empty( $legacy ) ) {
			return; // Healthy settings and nothing to bring over.
		}

		foreach ( self::SETTINGS as $key => $default ) {
			// B10 (since 1.2.1): a healthy current value always wins. Legacy
			// values only fill in settings that are missing or were zeroed.
			if ( ! $was_zeroed && false !== get_option( $key ) ) {
				continue;
			}
			if ( isset( $legacy[ $key ] ) ) {
				$value = $legacy[ $key ];
			} elseif ( $was_zeroed ) {
				$value = $default;
			} else {
				continue;
			}
			if ( 'cael_extension_days' === $key && ! $value ) {
				$value = $default;
			}
			update_option( $key, $value );
		}

		if ( $was_zeroed ) {
			update_option( self::REPAIRED_NOTICE_OPTION, 1, false );
			CAEL_Logger::log(
				0,
				0,
				0,
				'settings_repaired',
				__( 'Plugin settings were reset to 0 by a bug in an earlier version. They have been restored automatically. Please review the Settings tab.', 'course-access-extender-for-learndash' )
			);
		}
	}

	/**
	 * Copy product meta saved before the 1.1.2 rename (_ldce_*) to _cael_*.
	 * Only fills in keys the product does not already have.
	 */
	private static function migrate_legacy_product_meta() {
		global $wpdb;
		$map = array(
			'_ldce_is_course_extension' => '_cael_is_course_extension',
			'_ldce_linked_course_id'    => '_cael_linked_course_id',
			'_ldce_access_days'         => '_cael_access_days',
		);
		foreach ( $map as $old => $new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", $old ) );
			foreach ( (array) $rows as $row ) {
				if ( ! metadata_exists( 'post', $row->post_id, $new ) ) {
					add_post_meta( $row->post_id, $new, $row->meta_value, true );
				}
			}
		}
	}

	/**
	 * Copy per-student admin overrides saved before the 1.1.2 rename.
	 * Only fills in keys the student does not already have.
	 */
	private static function migrate_legacy_user_meta() {
		global $wpdb;
		$prefixes = array(
			'_ldce_admin_expiry_'   => CAEL_Access_Extender::ADMIN_EXPIRY_META_PREFIX,
			'_ldce_enrolled_since_' => CAEL_Access_Extender::ENROLLED_SINCE_META_PREFIX,
		);
		foreach ( $prefixes as $old => $new ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( $old ) . '%' ) );
			foreach ( (array) $rows as $row ) {
				$course_id = absint( substr( $row->meta_key, strlen( $old ) ) );
				if ( ! $course_id ) {
					continue;
				}
				if ( ! metadata_exists( 'user', $row->user_id, $new . $course_id ) ) {
					add_user_meta( $row->user_id, $new . $course_id, $row->meta_value, true );
				}
			}
		}
	}

	/**
	 * Copy rows from the pre-1.1.2 log table (wp_ldce_access_log) into the
	 * current one, once. The old table is left untouched.
	 */
	private static function migrate_legacy_log_table() {
		global $wpdb;
		if ( get_option( self::LEGACY_LOGS_FLAG ) ) {
			return;
		}

		$old = $wpdb->prefix . 'ldce_access_log';
		$new = $wpdb->prefix . CAEL_Logger::TABLE_NAME;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) === $old ) {
			$t_old      = esc_sql( $old );
			$t_new      = esc_sql( $new );
			$has_course = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$t_old} LIKE %s", 'course_id' ) );

			// Fixed column lists (no dynamic SQL). The id column is left out so
			// copied rows get fresh IDs and never collide with existing ones.
			if ( $has_course ) {
				$wpdb->query( "INSERT INTO {$t_new} (user_id, order_id, product_id, course_id, action, message, created_at) SELECT user_id, order_id, product_id, course_id, action, message, created_at FROM {$t_old} ORDER BY id ASC" );
			} else {
				$wpdb->query( "INSERT INTO {$t_new} (user_id, order_id, product_id, action, message, created_at) SELECT user_id, order_id, product_id, action, message, created_at FROM {$t_old} ORDER BY id ASC" );
			}
		}
		// phpcs:enable

		update_option( self::LEGACY_LOGS_FLAG, 1, false );
	}
}
