<?php
/**
 * Responsible for logging.
 *
 * @package    wp2fa
 * @subpackage utils
 * @copyright  2026 Melapress
 * @license    https://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 * @link       https://wordpress.org/plugins/wp-2fa/
 * @since      1.4.2
 */

declare(strict_types=1);

namespace WP2FA\Utils;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP2FA\Utils\Debugging' ) ) {
	/**
	 * Writes and expires private diagnostic logs.
	 *
	 * @package WP2FA\Utils
	 * @since 1.4.2
	 */
	class Debugging {

		public const CLEANUP_HOOK = 'wp_2fa_debug_log_cleanup';

		public const LOG_RETENTION = 7 * DAY_IN_SECONDS;

		/** @var string|null Directory checked for this request, or an empty string if unavailable. */
		private static $logging_dir_path = null;

		/** @var bool|null Whether this request can safely create log files. */
		private static $protected = null;

		/**
		 * Register debug log maintenance.
		 *
		 * @return void
		 * @since 4.3.0
		 */
		public static function init() {
			if ( self::is_logging_enabled() ) {
				self::schedule_cleanup();
			}

			add_action( self::CLEANUP_HOOK, array( __CLASS__, 'cleanup_logs' ) );
		}

		/** @return bool Whether diagnostic logging is enabled. */
		private static function is_logging_enabled(): bool {
			/**
			 * Enables diagnostic logging for the plugin.
			 *
			 * @param bool $enabled Whether logging is enabled. Default false.
			 * @since 4.3.0
			 */
			return (bool) apply_filters( WP_2FA_PREFIX . 'logging_enabled', false );
		}

		/**
		 * Logs the given message.
		 *
		 * @param string $message The message to log.
		 * @return void
		 * @since 1.4.2
		 */
		public static function log( $message ) {
			if ( ! self::is_logging_enabled() ) {
				return;
			}

			if ( null === self::$protected ) {
				self::cleanup_logs();
				self::$protected = self::prepare_directory( self::get_logging_dir_path() );
			}
			if ( ! self::$protected ) {
				return;
			}

			self::schedule_cleanup();
			$file = self::get_logging_dir_path() . 'wp-2fa-debug-' . gmdate( 'Y-m-d' ) . '.log';
			if ( \is_link( $file ) ) {
				return;
			}

			$data = '[' . gmdate( 'd-M-Y H:i:s' ) . " UTC]\n" . sanitize_text_field( $message ) . "\n" . sprintf(
				/* translators: %s: the current memory usage in bytes. */
				__( 'Current memory usage: %s', 'wp-2fa' ),
				memory_get_usage( true )
			) . "\n";

			// A locked append also creates the first log of the day without overwriting concurrent writes.
			if ( false !== @\file_put_contents( $file, $data, FILE_APPEND | LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@\chmod( $file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			}
		}

		/** @return string The site-specific private log directory with a trailing slash. */
		private static function get_logging_dir_path(): string {
			if ( null !== self::$logging_dir_path ) {
				return self::$logging_dir_path;
			}

			self::$logging_dir_path = '';
			$temp                   = \realpath( \sys_get_temp_dir() );
			if ( false === $temp ) {
				return '';
			}
			$temp = trailingslashit( wp_normalize_path( $temp ) );

			// The system temp directory is configurable, so check the resolved path.
			$document_root = $_SERVER['DOCUMENT_ROOT'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Server path, canonicalized below.
			$uploads       = wp_upload_dir( null, false );
			foreach ( array( ABSPATH, WP_CONTENT_DIR, $document_root, $uploads['basedir'] ?? '' ) as $root ) {
				$resolved = '' !== $root ? \realpath( $root ) : false;
				if ( false !== $resolved && 0 === strpos( $temp, trailingslashit( wp_normalize_path( $resolved ) ) ) ) {
					return '';
				}
			}

			$site                   = hash_hmac( 'sha256', ABSPATH . ':' . get_current_blog_id(), wp_salt( 'auth' ) );
			self::$logging_dir_path = $temp . WP_2FA_LOGS_DIR . '-' . substr( $site, 0, 32 ) . '/';
			return self::$logging_dir_path;
		}

		/** @return bool Whether PHP can write to a private, local directory. */
		private static function prepare_directory( string $path ): bool {
			$directory = untrailingslashit( $path );
			if ( '' === $directory || \is_link( $directory ) ) {
				return false;
			}

			if ( ! \is_dir( $directory ) ) {
				@\mkdir( $directory, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Another request can create the directory first.
			}
			$mode = @\fileperms( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false !== $mode && 0 === ( $mode & 0077 ) && \is_dir( $directory ) && \wp_is_writable( $directory );
		}

		/** @return void */
		private static function schedule_cleanup(): void {
			if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
			}
		}

		/**
		 * Expire old logs and move unexpired logs out of uploads.
		 *
		 * @return void
		 * @since 4.3.0
		 */
		public static function cleanup_logs() {
			$private   = self::get_logging_dir_path();
			$uploads   = wp_upload_dir( null, false );
			$legacy    = ! empty( $uploads['basedir'] ) ? trailingslashit( $uploads['basedir'] ) . WP_2FA_LOGS_DIR . '/' : '';
			$retention = (int) apply_filters( WP_2FA_PREFIX . 'debug_log_retention', self::LOG_RETENTION );
			$now       = time();
			$remaining = 0;

			foreach ( array( $private, $legacy ) as $directory ) {
				if ( '' === $directory || ! \is_dir( $directory ) || \is_link( untrailingslashit( $directory ) ) ) {
					continue;
				}

				$logs = glob( $directory . 'wp-2fa-debug-*.log' );
				if ( false === $logs ) {
					continue;
				}
				foreach ( $logs as $file ) {
					if ( \is_link( $file ) || ! \is_file( $file ) ) {
						continue;
					}

					$modified = @\filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( false !== $modified && $retention >= 0 && $modified + $retention <= $now ) {
						wp_delete_file( $file );
						if ( ! \file_exists( $file ) ) {
							continue;
						}
					} elseif ( false !== $modified && $legacy === $directory && self::prepare_directory( $private ) ) {
						$destination = $private . basename( $file );
						if ( ! \file_exists( $destination ) && ! \is_link( $destination ) ) {
							// The file stays eligible for expiry if migration fails.
							if ( @\rename( $file, $destination ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
								@\chmod( $destination, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod
								@\touch( $destination, $modified ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
							}
						}
					}

					++$remaining;
				}
			}

			if ( 0 === $remaining && ! self::is_logging_enabled() ) {
				wp_clear_scheduled_hook( self::CLEANUP_HOOK );
			}
		}
	}
}
