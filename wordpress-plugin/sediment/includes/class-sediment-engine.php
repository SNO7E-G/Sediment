<?php
/**
 * The full scan: the Sediment analyzer, run on this site a few seconds at a
 * time.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the bundled analyzer over everything installed.
 *
 * A large plugin takes longer to read than most hosts let one request run, so
 * a scan is a job: each step reads files for a few seconds, stores how far it
 * got, and the next step carries on from there. Steps happen only while an
 * administrator has asked for a scan; nothing is scheduled. Closing the page
 * pauses the job, and scanned code is only ever read, never run.
 */
class Sediment_Engine {

	/** The option holding the queue and the progress of a running scan. */
	const JOB = 'sediment_scan_job';

	/** The option holding the half-finished scan of one plugin. */
	const STATE = 'sediment_scan_state';

	/** The lock's name, stored by WordPress as the option "sediment_scan.lock". */
	const LOCK = 'sediment_scan';

	/** Seconds one step reads for. */
	const BUDGET = 5;

	/** Steps in a row the host may end before the plugin being read is given up on. */
	const ATTEMPTS = 6;

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private static $locked = false;

	/**
	 * Whether the analyzer can run here: it needs PHP 8.1 and the tokenizer,
	 * and is part of the packaged plugin but not of the source repository.
	 * Where it cannot, the quick scan is used instead.
	 *
	 * @return bool
	 */
	public static function available() {
		return PHP_VERSION_ID >= 80100
			&& extension_loaded( 'tokenizer' )
			&& extension_loaded( 'json' )
			&& is_file( SEDIMENT_PLUGIN_DIR . 'vendor/sediment/Analyzer/Scanner.php' );
	}

	/**
	 * Make the analyzer's classes loadable. Called when a step runs, never on
	 * other requests.
	 *
	 * @param string $dir The vendor directory holding the analyzer.
	 * @return void
	 */
	public static function boot( $dir ) {
		static $booted = false;
		if ( $booted ) {
			return;
		}
		$booted = true;

		spl_autoload_register(
			static function ( $name ) use ( $dir ) {
				foreach ( array(
					'Sediment\\Vendor\\PhpParser\\' => '/php-parser/',
					'Sediment\\'                    => '/sediment/',
				) as $prefix => $folder ) {
					if ( 0 === strpos( $name, $prefix ) ) {
						$file = $dir . $folder . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
						if ( is_file( $file ) ) {
							require $file;
						}
						return;
					}
				}
			}
		);
	}

	/**
	 * The scan under way, or null when there is none.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function job() {
		$job = get_option( self::JOB );

		return is_array( $job ) && isset( $job['queue'], $job['total'], $job['current'], $job['failed'] ) ? $job : null;
	}

	/**
	 * Whether a target has no scan by this version of the analyzer at its
	 * installed version.
	 *
	 * @param array<string, mixed>      $target From Sediment_Scanner::targets().
	 * @param array<string, mixed>|null $scan   Its stored result.
	 * @return bool
	 */
	public static function is_due( array $target, $scan ) {
		return ! isset( $scan['engine'], $scan['version'] ) || SEDIMENT_PLUGIN_VERSION !== $scan['engine'] || $target['version'] !== $scan['version'];
	}

	/**
	 * Queue targets for scanning, replacing any scan under way.
	 *
	 * @param string[] $ids Target ids, in the order to read them.
	 * @return void
	 */
	public static function start( array $ids ) {
		delete_option( self::STATE );
		self::save_job(
			array(
				'queue'   => array_values( $ids ),
				'total'   => count( $ids ),
				'current' => '',
				'version' => '',
				'engine'  => SEDIMENT_PLUGIN_VERSION,
				'read'    => 0,
				'files'   => 0,
				'budget'  => self::budget(),
				'running' => false,
				'failed'  => 0,
			)
		);
	}

	/**
	 * Add targets to the scan under way, ahead of what is waiting, or start
	 * one with them. Under the lock, so two requests never replace each other's.
	 *
	 * @param string[] $ids Target ids.
	 * @return bool False when another request holds the scan; ask again.
	 */
	public static function request( array $ids ) {
		if ( ! self::lock() ) {
			return false;
		}
		wp_cache_delete( self::JOB, 'options' );
		$job = self::job();
		if ( null === $job ) {
			self::start( $ids );
		} else {
			$new           = array_values( array_diff( $ids, $job['queue'], array( $job['current'] ) ) );
			$job['queue']  = array_merge( $new, $job['queue'] );
			$job['total'] += count( $new );
			self::save_job( $job );
		}
		self::unlock();

		return true;
	}

	/**
	 * Carry the scan on for a few seconds.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return array<string, mixed> Progress, from progress().
	 */
	public static function step( array $targets ) {
		if ( null === self::job() ) {
			return self::progress( null, $targets );
		}
		if ( ! self::lock() ) {
			// Another tab is on it; the caller asks again shortly.
			return array( 'busy' => true ) + self::progress( self::job(), $targets );
		}

		// Read again under the lock: the other tab may have moved it on.
		wp_cache_delete( self::JOB, 'options' );
		wp_cache_delete( self::STATE, 'options' ); // An object cache may refuse a value this large and keep an older one.
		$job = self::job();
		if ( null !== $job ) {
			wp_raise_memory_limit( 'admin' );
			self::boot( SEDIMENT_PLUGIN_DIR . 'vendor' );
			$job = self::work( $job, $targets );
		}
		self::unlock();

		return self::progress( $job, $targets );
	}

	/**
	 * How far a scan has got.
	 *
	 * @param array<string, mixed>|null           $job     From job().
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return array{finished: bool, done: int, total: int, percent: int, name: string}
	 */
	public static function progress( $job, array $targets ) {
		if ( null === $job ) {
			return array(
				'finished' => true,
				'done'     => 0,
				'total'    => 0,
				'percent'  => 100,
				'name'     => '',
			);
		}
		$done  = max( 0, $job['total'] - count( $job['queue'] ) - ( '' !== $job['current'] ? 1 : 0 ) );
		$part  = '' !== $job['current'] && $job['files'] ? $job['read'] / $job['files'] : 0;
		$total = max( 1, $job['total'] );

		return array(
			'finished' => false,
			'done'     => $done,
			'total'    => $job['total'],
			'percent'  => (int) min( 99, floor( 100 * ( $done + $part ) / $total ) ),
			'name'     => isset( $targets[ $job['current'] ] ) ? $targets[ $job['current'] ]['name'] : '',
		);
	}

	/**
	 * Read until the step's time is up.
	 *
	 * @param array<string, mixed>                $job     The job, as stored.
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return array<string, mixed>|null The job afterwards; null once it is finished.
	 */
	private static function work( array $job, array $targets ) {
		// Sediment was updated halfway through: read the current target again
		// from the start, and forget what went wrong under the old version.
		// The stored state goes before the job says it is the new version's.
		if ( ! isset( $job['engine'] ) || SEDIMENT_PLUGIN_VERSION !== $job['engine'] ) {
			delete_option( self::STATE );
			$job['engine']  = SEDIMENT_PLUGIN_VERSION;
			$job['running'] = false;
			$job['failed']  = 0;
			$job['budget']  = self::budget();
		}

		// Counted before anything is loaded: when the scan has outgrown the
		// memory here, loading or storing it is what ends each step, and no
		// smaller step helps.
		$job['failed'] = $job['running'] ? $job['failed'] + 1 : 0;
		if ( $job['failed'] ) {
			self::save_job( $job );
		}
		if ( $job['failed'] >= self::ATTEMPTS && '' !== $job['current'] ) {
			self::give_up( $job, $targets );
			$job['running'] = false;
			$job['failed']  = 0;
			$job['budget']  = 1;
		}

		$scanner = new \Sediment\Analyzer\Scanner();
		$state   = '' !== $job['current'] ? self::load_state() : null;

		// Still marked as running: the last step never got to its end, so the
		// host stopped it for time or memory. Try again in smaller steps, down
		// to one file at a time; if one file alone does it, leave it out and
		// say so in the result.
		if ( $job['running'] ) {
			if ( $job['budget'] > 0 ) {
				$job['budget'] = $job['budget'] > 1 ? $job['budget'] / 4 : 0;
			} else {
				$job['budget'] = 1;
				if ( null !== $state && 'done' !== $state->phase ) {
					$scanner->skip( $state );
					self::save_state( $state );
				} elseif ( '' !== $job['current'] ) {
					self::give_up( $job, $targets );
					$state = null;
				}
			}
		}
		$job['running'] = true;
		self::save_job( $job );

		$deadline = microtime( true ) + $job['budget'];
		do {
			if ( '' === $job['current'] ) {
				if ( ! $job['queue'] ) {
					delete_option( self::JOB );
					delete_option( self::STATE );
					return null;
				}
				$job['current'] = array_shift( $job['queue'] );
				$job['version'] = isset( $targets[ $job['current'] ] ) ? $targets[ $job['current'] ]['version'] : '';
				$job['read']    = 0;
				$job['files']   = 0;
				$state          = null;
				self::save_job( $job );
			}

			$id = $job['current'];
			if ( ! isset( $targets[ $id ] ) ) {
				$job['current'] = ''; // Deleted since the scan was queued.
				continue;
			}
			$target = $targets[ $id ];
			if ( $target['version'] !== $job['version'] ) {
				$job['version'] = $target['version']; // Updated halfway through: what was read no longer holds.
				$state          = null;
			}
			$path = Sediment_Scanner::inside_roots( $target['path'] );
			if ( null === $path || ! is_readable( $path ) ) {
				self::give_up( $job, $targets );
				$state = null;
				continue;
			}
			if ( null !== $state && $state->root !== $path ) {
				$state = null; // Left by another target, when the host ended a step between the two.
			}
			if ( null === $state ) {
				$state = $scanner->start( $path );
				if ( $job['budget'] <= 0 ) {
					self::save_state( $state ); // If the first file ends this step too, the next one knows to skip it.
				}
			}

			if ( ! $scanner->advance( $state, $deadline ) ) {
				break;
			}
			if ( ! self::save_result( $id, self::summary( $scanner, $state, $target ) ) ) {
				self::give_up( $job, $targets ); // Too large to store here: say it is unknown, not leave an old answer.
			}
			$job['current'] = '';
			$state          = null;
			delete_option( self::STATE );
			self::save_job( $job );
		} while ( microtime( true ) < $deadline );

		if ( null !== $state ) {
			$job['read']  = $state->progress();
			$job['files'] = $state->total();
			if ( ! self::save_state( $state ) ) {
				self::give_up( $job, $targets ); // Its progress cannot be stored here, so it could never finish.
			}
		}
		$job['running'] = false;
		$job['budget']  = min( self::budget(), max( 1, $job['budget'] * 2 ) );
		self::save_job( $job );

		return $job;
	}

	/**
	 * A finished scan in the shape the screen draws: the same as a looked-up
	 * Index entry, plus the source line behind each item and what was left out.
	 *
	 * @param \Sediment\Analyzer\Scanner   $scanner The scanner.
	 * @param \Sediment\Analyzer\ScanState $state   A scan that has read every file.
	 * @param array<string, mixed>         $target  What was scanned.
	 * @return array<string, mixed>
	 */
	private static function summary( $scanner, $state, array $target ) {
		$scan     = $scanner->finish( $state );
		$grade    = ( new \Sediment\Manifest\Grader() )->grade( $scan['findings'], $scan['cleanup'] );
		$manifest = \Sediment\Manifest\Manifest::build( $scan, $grade, $state->root, gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$summary  = (array) Sediment_Index::summarize( $manifest, true );

		if ( 'plugin' !== $target['kind'] ) {
			// WordPress runs an uninstall routine for plugins only. A theme's,
			// a drop-in's or a must-use plugin's never runs, so nothing is
			// removed and there is no cleanup to grade.
			$summary['grade']            = '';
			$summary['has_uninstall']    = false;
			$summary['condition_option'] = '';
			foreach ( $summary['items'] as $i => $item ) {
				$summary['items'][ $i ]['cleaned'] = false;
			}
		}
		if ( 'theme' === $target['kind'] ) {
			// Customizer settings, which the analyzer does not follow yet.
			$quick = Sediment_Scanner::scan_path( $state->root, $target['theme'] );
			foreach ( $quick['items'] as $item ) {
				if ( 'theme_mods_' . $target['theme'] === $item['key'] ) {
					$summary['items'][] = $item;
				}
			}
		}

		// Settings a form saves: WordPress writes the row, so no write names it.
		$settings = array_unique( array_column( $scan['settings'], 'key' ) );
		foreach ( $summary['items'] as $item ) {
			if ( 'options' === $item['group'] ) {
				$settings = array_diff( $settings, array( $item['key'] ) );
			}
		}

		return array(
			'settings'   => array_values( $settings ),
			'status'     => 'scanned',
			'version'    => $target['version'],
			'scanned'    => time(),
			'engine'     => SEDIMENT_PLUGIN_VERSION,
			'files'      => count( $scan['files'] ),
			'skipped'    => count( array_unique( array_column( $scan['errors'], 'file' ) ) ),
			'unresolved' => (int) $manifest['coverage']['dynamic'],
		) + $summary;
	}

	/**
	 * Record that the current target could not be scanned, and move past it.
	 *
	 * @param array<string, mixed>                $job     The job; its current target is cleared.
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return void
	 */
	private static function give_up( array &$job, array $targets ) {
		self::save_result(
			$job['current'],
			array(
				'status'  => 'error',
				'version' => isset( $targets[ $job['current'] ] ) ? $targets[ $job['current'] ]['version'] : '',
				'scanned' => time(),
				'engine'  => SEDIMENT_PLUGIN_VERSION,
			)
		);
		delete_option( self::STATE );
		$job['current'] = '';
	}

	/**
	 * Store one target's result.
	 *
	 * @param string               $id     Target id.
	 * @param array<string, mixed> $result Its result.
	 * @return bool
	 */
	private static function save_result( $id, array $result ) {
		$scans        = Sediment_Scanner::cached();
		$scans[ $id ] = $result;

		return update_option( Sediment_Scanner::OPTION, $scans, false ) || get_option( Sediment_Scanner::OPTION ) === $scans;
	}

	/**
	 * Store the job.
	 *
	 * @param array<string, mixed> $job The job.
	 * @return void
	 */
	private static function save_job( array $job ) {
		update_option( self::JOB, $job, false );
	}

	/**
	 * Store a half-finished scan. Base64, because the names in it are in
	 * whatever encoding the scanned file uses, which a text column may refuse.
	 *
	 * @param \Sediment\Analyzer\ScanState $state The scan so far.
	 * @return bool
	 */
	private static function save_state( $state ) {
		$data = serialize( $state ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- our own objects, read back below with their classes named.
		$data = function_exists( 'gzcompress' ) ? 'gz:' . base64_encode( (string) gzcompress( $data, 1 ) ) : 'raw:' . base64_encode( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- makes binary data safe for a text column.

		return update_option( self::STATE, $data, false ) || get_option( self::STATE ) === $data;
	}

	/**
	 * Read a half-finished scan back, or null if there is none to continue.
	 *
	 * @return \Sediment\Analyzer\ScanState|null
	 */
	private static function load_state() {
		$data = get_option( self::STATE );
		if ( ! is_string( $data ) || false === strpos( $data, ':' ) ) {
			return null;
		}
		list( $format, $body ) = explode( ':', $data, 2 );
		$body                  = (string) base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- written by save_state().
		if ( 'gz' === $format ) {
			$body = function_exists( 'gzuncompress' ) ? (string) @gzuncompress( $body ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- damaged data starts this plugin's scan over.
		}
		if ( '' === $body ) {
			return null;
		}
		$state = @unserialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- only these four plain data classes can be created.
			$body,
			array(
				'allowed_classes' => array(
					'Sediment\\Analyzer\\ScanState',
					'Sediment\\Analyzer\\SymbolTable',
					'Sediment\\Analyzer\\CallSites',
					'Sediment\\Analyzer\\Finding',
				),
			)
		);

		return $state instanceof \Sediment\Analyzer\ScanState ? $state : null;
	}

	/**
	 * Seconds a step may read for here: well inside the host's own limit.
	 *
	 * @return float
	 */
	private static function budget() {
		$limit = (int) ini_get( 'max_execution_time' );

		return $limit > 0 ? min( self::BUDGET, $limit / 3 ) : self::BUDGET;
	}

	/**
	 * Take the lock, so two tabs never write the same scan. WordPress's own
	 * updater lock, which gives way by itself after a minute.
	 *
	 * @return bool
	 */
	private static function lock() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! WP_Upgrader::create_lock( self::LOCK, MINUTE_IN_SECONDS ) ) {
			return false;
		}
		self::$locked = true;
		// Also after a fatal error, so the next step need not wait the minute out.
		register_shutdown_function( array( __CLASS__, 'unlock' ) );

		return true;
	}

	/**
	 * Let go of the lock, if this request holds it.
	 *
	 * @return void
	 */
	public static function unlock() {
		if ( self::$locked ) {
			self::$locked = false;
			WP_Upgrader::release_lock( self::LOCK );
		}
	}
}
