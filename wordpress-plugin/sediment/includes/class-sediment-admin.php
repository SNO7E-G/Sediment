<?php
/**
 * The Sediment screen, its Site Health check, and the notes on the Plugins
 * screen.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * The Sediment screen: every installed plugin with what the Index says it
 * leaves behind, and a look at what this database carries on every request.
 */
class Sediment_Admin {

	const PAGE       = 'sediment';
	const CAPABILITY = 'activate_plugins';
	const ACTION     = 'sediment_lookup';
	const SCAN       = 'sediment_scan';

	/** Where people are pointed for the full analyzer, the Index and contributing. */
	const REPO = 'https://github.com/SNO7E-G/Sediment';

	/**
	 * The menu icon: assets/menu-icon.svg, base64-encoded ahead of time so
	 * WordPress can recolour it to match the admin colour scheme.
	 */
	const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0iYmxhY2siIGQ9Ik02IDdWNWE0IDQgMCAwIDEgOCAwdjF6bTAgMS41bDgtMXYzbC04IDF6bTAgNC41bDgtMXYzYTQgNCAwIDAgMS04IDB6Ii8+PGNpcmNsZSBmaWxsPSJibGFjayIgY3g9IjE2LjYiIGN5PSIyLjYiIHI9IjEuNSIvPjwvc3ZnPgo=';

	/**
	 * Artifact groups as the manifest names them, gathered into the layers the
	 * screen draws. Each layer has its own colour in admin.css.
	 */
	const LAYERS = array(
		'options'       => 'options',
		'transients'    => 'transients',
		'tables'        => 'tables',
		'post_meta'     => 'meta',
		'user_meta'     => 'meta',
		'term_meta'     => 'meta',
		'comment_meta'  => 'meta',
		'cron'          => 'schedule',
		'actions'       => 'schedule',
		'post_types'    => 'structure',
		'taxonomies'    => 'structure',
		'roles'         => 'structure',
		'capabilities'  => 'structure',
		'rewrite_rules' => 'structure',
		'directories'   => 'files',
		'dropins'       => 'files',
		'muplugins'     => 'files',
	);

	/**
	 * The screen's hook suffix, so assets load on this screen only.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_lookup' ) );
		add_action( 'admin_post_' . self::SCAN, array( __CLASS__, 'handle_scan' ) );
		add_action( 'wp_ajax_' . self::SCAN, array( __CLASS__, 'handle_step' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SEDIMENT_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 3 );
		add_filter( 'site_status_tests', array( __CLASS__, 'health_tests' ) );
	}

	/**
	 * Add the Sediment menu.
	 *
	 * @return void
	 */
	public static function menu() {
		self::$hook = (string) add_menu_page(
			__( 'Sediment', 'sediment' ),
			__( 'Sediment', 'sediment' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' ),
			self::MENU_ICON,
			'75.6' // Just below Tools, as a string so it never replaces another menu.
		);
	}

	/**
	 * Styles and the small sorting script, on this screen only.
	 *
	 * @param string $hook The current screen's hook suffix.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook ) {
			return;
		}
		wp_enqueue_style( 'sediment-admin', plugins_url( 'assets/admin.css', SEDIMENT_PLUGIN_FILE ), array(), SEDIMENT_PLUGIN_VERSION );
		wp_enqueue_script( 'sediment-admin', plugins_url( 'assets/admin.js', SEDIMENT_PLUGIN_FILE ), array(), SEDIMENT_PLUGIN_VERSION, true );
		wp_localize_script(
			'sediment-admin',
			'sedimentScan',
			array(
				'url'      => admin_url( 'admin-ajax.php' ),
				'done'     => add_query_arg( 'scan', 'done', self::url() ),
				/* translators: 1: name of the plugin being read, 2: number read, 3: number to read. */
				'reading'  => __( 'Reading %1$s. %2$s of %3$s done.', 'sediment' ),
				'starting' => __( 'Starting the scan…', 'sediment' ),
				'retrying' => __( 'The server stopped that step. Trying again in smaller ones…', 'sediment' ),
				'failed'   => __( 'The scan stopped. What it has read is saved: reload this page to carry on.', 'sediment' ),
			)
		);
	}

	/**
	 * A link to the screen from this plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open Sediment', 'sediment' ) . '</a>';

		return $links;
	}

	/**
	 * On the Plugins screen, under each plugin scanned or looked up, a line
	 * saying what deleting it would leave: the moment someone needs to know.
	 *
	 * @param string[] $meta        Existing row meta.
	 * @param string   $plugin_file Plugin path relative to the plugins directory.
	 * @param string[] $data        The plugin's headers.
	 * @return string[]
	 */
	public static function row_meta( $meta, $plugin_file, $data = array() ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $meta;
		}
		$slug  = Sediment_Index::slug_of( $plugin_file );
		$scans = Sediment_Scanner::cached();
		$entry = isset( $scans[ 'plugin:' . $plugin_file ] ) ? $scans[ 'plugin:' . $plugin_file ] : null;
		if ( ! self::is_full( $entry ) ) {
			$cache = null !== $slug ? Sediment_Index::cached() : array();
			if ( null === $slug || ! isset( $cache[ $slug ]['status'] ) || 'found' !== $cache[ $slug ]['status'] ) {
				return $meta;
			}
			$entry = $cache[ $slug ];
		}

		$left = count( array_filter( $entry['items'], array( __CLASS__, 'is_left' ) ) );
		$text = $left
			/* translators: %s: number of things left in the database. */
			? sprintf( _n( 'Leaves %s thing behind when deleted', 'Leaves %s things behind when deleted', $left, 'sediment' ), number_format_i18n( $left ) )
			: __( 'Leaves nothing behind that Sediment can name', 'sediment' );
		if ( ! empty( $entry['skipped'] ) ) {
			/* translators: %s: what a plugin leaves behind. */
			$text = sprintf( __( '%s (not read in full)', 'sediment' ), $text );
		}
		if ( ! empty( $entry['version'] ) && isset( $data['Version'] ) && $data['Version'] !== $entry['version'] ) {
			/* translators: 1: what a plugin leaves behind, 2: the version that was read. */
			$text = sprintf( __( '%1$s (as of version %2$s)', 'sediment' ), $text, $entry['version'] );
		}

		$meta[] = '<a href="' . esc_url( self::url() . ( null !== $slug ? '#sdm-' . $slug : '' ) ) . '">' . esc_html( $text ) . '</a>';

		return $meta;
	}

	/**
	 * Add Sediment's check to Site Health once the site has been scanned or looked up.
	 *
	 * @param array<string, mixed> $tests Site Health tests.
	 * @return array<string, mixed>
	 */
	public static function health_tests( $tests ) {
		if ( Sediment_Index::cached() || Sediment_Scanner::cached() ) {
			$tests['direct']['sediment_scheduled_events'] = array(
				'label' => __( 'Scheduled events nothing listens for', 'sediment' ),
				'test'  => array( __CLASS__, 'health_test' ),
			);
		}

		return $tests;
	}

	/**
	 * The Site Health check: scheduled events that nothing on the site
	 * answers. Reads this site only; it never contacts the Index.
	 *
	 * @return array<string, mixed>
	 */
	public static function health_test() {
		$silent = count( array_filter( Sediment_Site::scheduled(), array( __CLASS__, 'is_silent' ) ) );

		return array(
			'label'       => $silent
				/* translators: %s: number of scheduled hooks. */
				? sprintf( _n( '%s scheduled event has nothing listening for it', '%s scheduled events have nothing listening for them', $silent, 'sediment' ), number_format_i18n( $silent ) )
				: __( 'Every scheduled event has something listening for it', 'sediment' ),
			'status'      => $silent ? 'recommended' : 'good',
			'badge'       => array(
				'label' => __( 'Performance', 'sediment' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Plugins schedule events and often leave them behind when they are deleted. WordPress then wakes up to run them on schedule, with nothing to run. A plugin can also attach its handler only while cron is running, so treat this as a list to check, not a list to delete.', 'sediment' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( self::url( 'database' ) ) . '">' . esc_html__( 'See them in Sediment', 'sediment' ) . '</a></p>',
			'test'        => 'sediment_scheduled_events',
		);
	}

	/**
	 * Look up every installed plugin, then return to the screen.
	 *
	 * @return void
	 */
	public static function handle_lookup() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'sediment' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$slugs = array();
		foreach ( array_keys( self::installed() ) as $file ) {
			$slug = Sediment_Index::slug_of( $file );
			if ( null !== $slug ) {
				$slugs[] = $slug;
			}
		}
		$slugs = array_values( array_unique( $slugs ) );
		$done  = Sediment_Index::lookup( $slugs );

		wp_safe_redirect(
			add_query_arg(
				array(
					'looked-up' => $done,
					'remaining' => count( $slugs ) - $done,
				),
				self::url()
			)
		);
		exit;
	}

	/**
	 * The scan button without JavaScript: work for one step, then return to
	 * the screen, which offers to carry on. Reads files on this server only;
	 * nothing is sent anywhere.
	 *
	 * @return void
	 */
	public static function handle_scan() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'sediment' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SCAN );

		$targets = Sediment_Scanner::targets();
		if ( Sediment_Engine::available() ) {
			self::begin( $targets );
			$progress = Sediment_Engine::step( $targets );
			$args     = $progress['finished'] ? array( 'scan' => 'done' ) : array( 'scan' => 'paused' );
		} else {
			$targets = self::uncovered( $targets, Sediment_Index::cached() );
			$done    = Sediment_Scanner::scan( $targets );
			$args    = array(
				'scanned'   => $done,
				'remaining' => count( $targets ) - $done,
			);
		}

		$view = isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '';
		wp_safe_redirect( add_query_arg( $args, self::url( in_array( $view, array( 'database', 'coverage' ), true ) ? $view : '' ) ) );
		exit;
	}

	/**
	 * One step of the scan, for the script on the screen, which calls it
	 * until the scan is finished and shows how far it is.
	 *
	 * @return void
	 */
	public static function handle_step() {
		if ( ! current_user_can( self::CAPABILITY ) || ! Sediment_Engine::available() ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::SCAN );

		$targets = Sediment_Scanner::targets();
		if ( ! empty( $_POST['begin'] ) ) {
			// Only queued here: a request whose answer is lost can then be sent
			// again and finds the scan it asked for, instead of starting another.
			$begun = self::begin( $targets );
			wp_send_json_success( array( 'busy' => ! $begun ) + Sediment_Engine::progress( Sediment_Engine::job(), $targets ) );
		}
		wp_send_json_success( Sediment_Engine::step( $targets ) );
	}

	/**
	 * Start the scan a form asked for: one plugin, or whatever is new or
	 * changed since its last scan, or everything if nothing is. A scan already
	 * under way is carried on instead.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return bool False when another request holds the scan; ask again.
	 */
	private static function begin( array $targets ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- both callers check it first.
		$only = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		if ( isset( $targets[ $only ] ) ) {
			return Sediment_Engine::request( array( $only ) );
		}
		if ( null !== Sediment_Engine::job() ) {
			return true; // Carry on with the one under way.
		}
		$due = self::due( $targets );

		return Sediment_Engine::request( $due ? $due : array_keys( $targets ) );
	}

	/**
	 * The targets that are new or changed since their last full scan.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return string[] Target ids.
	 */
	private static function due( array $targets ) {
		$scans = Sediment_Scanner::cached();
		$due   = array();
		foreach ( $targets as $id => $target ) {
			if ( Sediment_Engine::is_due( $target, isset( $scans[ $id ] ) ? $scans[ $id ] : null ) ) {
				$due[] = (string) $id;
			}
		}

		return $due;
	}

	/**
	 * Everything installed that the Index has no entry for: plugins it does
	 * not have, must-use plugins, drop-ins and themes.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @param array<string, array<string, mixed>> $cache   Looked-up Index entries by slug.
	 * @return array<string, array<string, mixed>>
	 */
	private static function uncovered( array $targets, array $cache ) {
		return array_filter(
			$targets,
			static function ( $target ) use ( $cache ) {
				$slug = $target['slug'];
				if ( null === $slug ) {
					return true;
				}

				// A plugin not looked up yet may well be in the Index: look it up rather than read it.
				return isset( $cache[ $slug ]['status'] ) && 'found' !== $cache[ $slug ]['status'];
			}
		);
	}

	/**
	 * Plugin files WordPress itself checks against wordpress.org for updates,
	 * from its own last update check. Null if that has not run yet.
	 *
	 * @return array<string, true>|null
	 */
	private static function wporg_files() {
		$updates = get_site_transient( 'update_plugins' );
		if ( ! is_object( $updates ) || ! isset( $updates->checked ) ) {
			return null;
		}

		$files = array();
		foreach ( array( 'response', 'no_update' ) as $list ) {
			if ( empty( $updates->$list ) || ! is_array( $updates->$list ) ) {
				continue;
			}
			foreach ( $updates->$list as $file => $info ) {
				if ( is_object( $info ) && isset( $info->id ) && 0 === strpos( (string) $info->id, 'w.org/plugins/' ) ) {
					$files[ (string) $file ] = true;
				}
			}
		}

		return $files;
	}

	/**
	 * What stays and what goes, by layer, for a list of items.
	 *
	 * @param array<int, array<string, mixed>> $items Items with group and cleaned.
	 * @return array{left: int, removed: int, layers: array<string, int>}
	 */
	private static function tally( array $items ) {
		$tally = array(
			'left'    => 0,
			'removed' => 0,
			'layers'  => array(),
		);
		foreach ( $items as $item ) {
			if ( self::is_left( $item ) ) {
				$layer                     = isset( self::LAYERS[ $item['group'] ] ) ? self::LAYERS[ $item['group'] ] : 'files';
				$tally['layers'][ $layer ] = ( isset( $tally['layers'][ $layer ] ) ? $tally['layers'][ $layer ] : 0 ) + 1;
				++$tally['left'];
			} else {
				++$tally['removed'];
			}
		}

		return $tally;
	}

	/**
	 * The screen's address, optionally on one of its views.
	 *
	 * @param string $view A view other than the default.
	 * @return string
	 */
	private static function url( $view = '' ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );

		return '' === $view ? $url : add_query_arg( 'view', $view, $url );
	}

	/**
	 * Installed plugins, as WordPress lists them.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function installed() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return get_plugins();
	}

	/**
	 * Whether an item stays behind after the plugin is deleted.
	 *
	 * @param array<string, mixed> $item A summarized item.
	 * @return bool
	 */
	private static function is_left( $item ) {
		return empty( $item['cleaned'] );
	}

	/**
	 * Whether nothing on the site listens for a scheduled hook right now.
	 *
	 * @param array<string, mixed> $hook A hook from Sediment_Site::scheduled().
	 * @return bool
	 */
	private static function is_silent( $hook ) {
		return empty( $hook['listening'] );
	}

	/**
	 * Everything the screen shows about one plugin, theme, must-use plugin or
	 * drop-in. A full scan of the code installed here comes before the Index,
	 * which may describe another version.
	 *
	 * @param array<string, mixed>      $target From Sediment_Scanner::targets().
	 * @param array<string, mixed>|null $entry  The cached Index entry, if any.
	 * @param array<string, mixed>|null $scan   The scan of it on this site, if any.
	 * @return array<string, mixed>
	 */
	private static function describe( array $target, $entry, $scan ) {
		$plugin = array(
			'file'     => isset( $target['file'] ) ? $target['file'] : '',
			'slug'     => $target['slug'],
			'owner'    => $target['owner'],
			'name'     => $target['name'],
			'version'  => $target['version'],
			'kind'     => $target['kind'],
			'parent'   => $target['parent'],
			'active'   => $target['active'],
			'state'    => 'unmatched',
			'source'   => '',
			'entry'    => $entry,
			'quick'    => null,
			'left'     => 0,
			'removed'  => 0,
			'present'  => 0,
			'autoload' => 0,
			'layers'   => array(),
			'presence' => array(),
			'likely'   => array(),
		);
		if ( null !== $plugin['slug'] ) {
			$plugin['state'] = null === $entry ? 'pending' : $entry['status'];
		}
		$plugin['index'] = $plugin['state'];

		if ( self::is_full( $scan ) ) {
			$plugin['state']  = 'found';
			$plugin['source'] = 'site';
			$plugin['entry']  = $scan;
		} elseif ( 'found' === $plugin['state'] ) {
			$plugin['source'] = 'index';
		} else {
			$plugin['quick'] = self::quick( $scan );
			return $plugin;
		}

		$plugin = array_merge( $plugin, self::tally( $plugin['entry']['items'] ) );

		$autoload           = 0;
		$plugin['presence'] = Sediment_Index::presence( $plugin['entry']['items'], $autoload );
		$plugin['autoload'] = $autoload;
		foreach ( $plugin['presence'] as $here ) {
			$plugin['present'] += is_int( $here ) ? $here : (int) $here;
		}

		return $plugin;
	}

	/**
	 * Whether a stored scan came from the full analyzer and finished.
	 *
	 * @param array<string, mixed>|null $scan A cached scan result.
	 * @return bool
	 */
	private static function is_full( $scan ) {
		return isset( $scan['engine'], $scan['status'], $scan['items'], $scan['grade'] ) && 'scanned' === $scan['status'];
	}

	/**
	 * A quick scan ready to draw: the stored result with what stays, what
	 * goes, and what is in the database now. Null if never scanned.
	 *
	 * @param array<string, mixed>|null $result A cached scan result.
	 * @return array<string, mixed>|null
	 */
	private static function quick( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['status'] ) ) {
			return null;
		}
		if ( 'scanned' !== $result['status'] || ! isset( $result['items'] ) || ! is_array( $result['items'] ) ) {
			return array( 'status' => 'error' ) + $result;
		}

		$autoload = 0;
		$presence = Sediment_Index::presence( $result['items'], $autoload );

		return self::tally( $result['items'] ) + array(
			'presence' => $presence,
			'autoload' => $autoload,
		) + $result;
	}

	/**
	 * Must-use plugins, drop-ins and themes, described like plugins. They are
	 * never in the Index, so all the screen knows is what a scan here found.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @param array<string, array<string, mixed>> $scans   Scans by target id.
	 * @return array<string, array<int, array<string, mixed>>> By kind.
	 */
	private static function others( array $targets, array $scans ) {
		$others = array();
		foreach ( $targets as $id => $target ) {
			if ( 'plugin' !== $target['kind'] ) {
				$others[ $target['kind'] ][] = self::describe( $target, null, isset( $scans[ $id ] ) ? $scans[ $id ] : null );
			}
		}

		return $others;
	}

	/**
	 * Draw the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which view to show; nothing is changed.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$view = in_array( $view, array( 'database', 'coverage' ), true ) ? $view : 'plugins';

		$cache   = Sediment_Index::cached();
		$scans   = Sediment_Scanner::cached();
		$targets = Sediment_Scanner::targets();
		$plugins = array();
		foreach ( $targets as $id => $target ) {
			if ( 'plugin' === $target['kind'] ) {
				$plugins[] = self::describe( $target, null !== $target['slug'] && isset( $cache[ $target['slug'] ] ) ? $cache[ $target['slug'] ] : null, isset( $scans[ $id ] ) ? $scans[ $id ] : null );
			}
		}
		$others = self::others( $targets, $scans );

		$totals = array(
			'left'     => 0,
			'removed'  => 0,
			'present'  => 0,
			'found'    => 0,
			'missing'  => 0,
			'pending'  => 0,
			'deepest'  => 1,
			'checked'  => 0,
			'plugins'  => count( $plugins ),
			'layers'   => array(),
			'autoload' => Sediment_Site::autoload_total(),
		);
		foreach ( $plugins as $plugin ) {
			$totals['left']    += $plugin['left'];
			$totals['removed'] += $plugin['removed'];
			$totals['present'] += $plugin['present'];
			foreach ( $plugin['layers'] as $layer => $count ) {
				$totals['layers'][ $layer ] = ( isset( $totals['layers'][ $layer ] ) ? $totals['layers'][ $layer ] : 0 ) + $count;
			}
			$totals['deepest'] = max( $totals['deepest'], $plugin['left'] + $plugin['removed'] );
			if ( isset( $totals[ $plugin['state'] ] ) ) {
				++$totals[ $plugin['state'] ];
			}
		}
		foreach ( $cache as $entry ) {
			$totals['checked'] = max( $totals['checked'], isset( $entry['checked'] ) ? (int) $entry['checked'] : 0 );
		}
		$all    = array_merge( $plugins, ...array_values( $others ) );
		$known  = $cache || $totals['found'];
		$named  = $known || in_array( 'site', array_column( $all, 'source' ), true ); // A scanned theme says whose a row is, though it counts for nothing above.
		$owners = 'coverage' !== $view && $named ? self::owners( $all, $cache ) : array();
		if ( 'plugins' === $view && $named ) {
			$likely = Sediment_Site::likely( $owners );
			foreach ( $plugins as $i => $plugin ) {
				$plugins[ $i ]['likely'] = isset( $likely[ $plugin['owner'] ] ) ? $likely[ $plugin['owner'] ] : array();
			}
			foreach ( $others as $kind => $list ) {
				foreach ( $list as $i => $other ) {
					$others[ $kind ][ $i ]['likely'] = isset( $likely[ $other['owner'] ] ) ? $likely[ $other['owner'] ] : array();
				}
			}
		}
		// Quick scans and themes share the bar scale, never the totals: those count what deleting a plugin leaves.
		foreach ( array_merge( $plugins, ...array_values( $others ) ) as $any ) {
			$totals['deepest'] = max( $totals['deepest'], $any['left'] + $any['removed'] );
			if ( isset( $any['quick']['left'] ) ) {
				$totals['deepest'] = max( $totals['deepest'], $any['quick']['left'] + $any['quick']['removed'] );
			}
		}
		?>
		<div class="wrap sdm">
			<?php self::render_hero( $totals, (bool) $known ); ?>
			<hr class="wp-header-end" />

			<?php self::render_notice(); ?>

			<nav class="sdm-tabs" aria-label="<?php esc_attr_e( 'Sediment views', 'sediment' ); ?>">
				<a class="sdm-tabs__tab" href="<?php echo esc_url( self::url() ); ?>"<?php echo 'plugins' === $view ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Plugins', 'sediment' ); ?>
					<span class="sdm-tabs__count"><?php echo esc_html( number_format_i18n( $totals['plugins'] ) ); ?></span>
				</a>
				<a class="sdm-tabs__tab" href="<?php echo esc_url( self::url( 'database' ) ); ?>"<?php echo 'database' === $view ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Database', 'sediment' ); ?>
				</a>
				<a class="sdm-tabs__tab" href="<?php echo esc_url( self::url( 'coverage' ) ); ?>"<?php echo 'coverage' === $view ? ' aria-current="page"' : ''; ?>>
					<?php esc_html_e( 'Coverage', 'sediment' ); ?>
				</a>
			</nav>

			<?php
			if ( 'database' === $view ) {
				self::render_database( $plugins, $others, $owners, (bool) $named, $totals['autoload'] );
			} elseif ( 'coverage' === $view ) {
				self::render_coverage( $plugins, $others, (bool) $cache, $targets );
			} elseif ( ! $known ) {
				self::render_welcome( $targets );
			} else {
				if ( Sediment_Engine::available() ) {
					self::render_scan_panel( $targets );
				}
				self::render_list( $plugins, $totals['deepest'] );
				self::render_others( $others, $totals['deepest'] );
			}
			?>

			<footer class="sdm-foot">
				<?php self::mark( 'sdm-foot__mark', 24 ); ?>
				<p>
					<?php
					printf(
						/* translators: 1: link to the Sediment Index, 2: link to how grades work. */
						esc_html__( 'Read from the code on this site, or taken from the %1$s, an open dataset made the same way. Counts are a floor: a plugin may store more than the analysis could name. %2$s', 'sediment' ),
						'<a href="https://github.com/SNO7E-G/Sediment/blob/main/docs/index.md">' . esc_html__( 'Sediment Index', 'sediment' ) . '</a>',
						'<a href="https://github.com/SNO7E-G/Sediment/blob/main/docs/grading.md">' . esc_html__( 'How grades work', 'sediment' ) . '</a>'
					);
					?>
				</p>
			</footer>
		</div>
		<?php
	}

	/**
	 * The dark header: the mark, the site's figures, and its core sample.
	 *
	 * @param array<string, mixed> $totals    Sums over every plugin.
	 * @param bool                 $looked_up Whether anything is known yet, from a scan or a lookup.
	 * @return void
	 */
	private static function render_hero( array $totals, $looked_up ) {
		?>
		<header class="sdm-hero">
			<div class="sdm-hero__top">
				<?php self::mark( 'sdm-hero__mark', 56 ); ?>
				<div class="sdm-hero__title">
					<h1><?php esc_html_e( 'Sediment', 'sediment' ); ?></h1>
					<p><?php esc_html_e( 'Deleting a plugin removes its files. This is what it leaves in your database.', 'sediment' ); ?></p>
				</div>
				<?php if ( $totals['checked'] ) : ?>
					<div class="sdm-hero__action">
						<?php self::render_lookup_form( __( 'Look up in the Index again', 'sediment' ), 'sdm-lookup--hero' ); ?>
						<p class="sdm-hero__when">
							<?php
							/* translators: %s: time since the last lookup, e.g. "3 hours". */
							echo esc_html( sprintf( __( 'Last looked up %s ago', 'sediment' ), human_time_diff( $totals['checked'] ) ) );
							?>
						</p>
					</div>
				<?php endif; ?>
			</div>

			<dl class="sdm-stats">
				<?php if ( $looked_up ) : ?>
					<div class="sdm-stat sdm-stat--left">
						<dt><?php esc_html_e( 'Left behind on delete', 'sediment' ); ?></dt>
						<dd><?php echo esc_html( number_format_i18n( $totals['left'] ) ); ?></dd>
					</div>
					<div class="sdm-stat sdm-stat--removed">
						<dt><?php esc_html_e( 'Cleaned up on delete', 'sediment' ); ?></dt>
						<dd><?php echo esc_html( number_format_i18n( $totals['removed'] ) ); ?></dd>
					</div>
					<div class="sdm-stat">
						<dt><?php esc_html_e( 'Their rows in your database', 'sediment' ); ?></dt>
						<dd><?php echo esc_html( number_format_i18n( $totals['present'] ) ); ?></dd>
					</div>
				<?php endif; ?>
				<div class="sdm-stat sdm-stat--autoload">
					<dt><?php esc_html_e( 'Loaded on every request', 'sediment' ); ?></dt>
					<dd><?php echo esc_html( size_format( $totals['autoload']['bytes'], 1 ) ); ?></dd>
				</div>
				<?php if ( $looked_up ) : ?>
					<div class="sdm-stat sdm-stat--quiet">
						<dt><?php esc_html_e( 'Plugins read', 'sediment' ); ?></dt>
						<dd>
							<?php
							/* translators: 1: plugins scanned here or found in the Index, 2: plugins installed. */
							echo esc_html( sprintf( __( '%1$s of %2$s', 'sediment' ), number_format_i18n( $totals['found'] ), number_format_i18n( $totals['plugins'] ) ) );
							?>
						</dd>
					</div>
				<?php endif; ?>
			</dl>

			<?php self::render_core( $totals['layers'] ); ?>
		</header>
		<?php
	}

	/**
	 * What the last lookup did.
	 *
	 * @return void
	 */
	private static function render_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of two counts set by our own redirect.
		$scan = isset( $_GET['scan'] ) ? sanitize_key( wp_unslash( $_GET['scan'] ) ) : '';
		if ( 'done' === $scan ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Scan finished.', 'sediment' ) . '</p></div>';
			return;
		}
		if ( 'paused' === $scan ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'There is more to read: press the scan button again to carry on.', 'sediment' ) . '</p></div>';
			return;
		}
		$scanned = isset( $_GET['scanned'] );
		if ( ! $scanned && ! isset( $_GET['looked-up'] ) ) {
			return;
		}
		$done      = absint( wp_unslash( $scanned ? $_GET['scanned'] : $_GET['looked-up'] ) );
		$remaining = isset( $_GET['remaining'] ) ? absint( wp_unslash( $_GET['remaining'] ) ) : 0;
		// phpcs:enable

		if ( $scanned ) {
			$message = $remaining
				/* translators: 1: number scanned, 2: number still to go. */
				? sprintf( __( 'Quick-scanned %1$s. %2$s more to go: scan again to finish.', 'sediment' ), number_format_i18n( $done ), number_format_i18n( $remaining ) )
				/* translators: %s: number of plugins and themes scanned. */
				: sprintf( _n( 'Quick-scanned %s plugin or theme.', 'Quick-scanned %s plugins and themes.', $done, 'sediment' ), number_format_i18n( $done ) );
			$type    = $remaining ? 'warning' : 'success';
		} elseif ( $remaining ) {
			/* translators: 1: plugins looked up, 2: plugins still to go. */
			$message = sprintf( __( 'Looked up %1$s plugins. %2$s more to go: run the lookup again to finish.', 'sediment' ), number_format_i18n( $done ), number_format_i18n( $remaining ) );
			$type    = 'warning';
		} else {
			/* translators: %s: number of plugins looked up. */
			$message = sprintf( _n( 'Looked up %s plugin.', 'Looked up %s plugins.', $done, 'sediment' ), number_format_i18n( $done ) );
			$type    = 'success';
		}
		echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * The lookup button, with what pressing it sends.
	 *
	 * @param string $label Button text.
	 * @param string $class Extra class for the form.
	 * @return void
	 */
	private static function render_lookup_form( $label, $class = '' ) {
		?>
		<form class="sdm-lookup <?php echo esc_attr( $class ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
			<?php wp_nonce_field( self::ACTION ); ?>
			<button type="submit" class="button<?php echo Sediment_Engine::available() ? '' : ' button-primary'; ?> sdm-lookup__button"><?php echo esc_html( $label ); ?></button>
			<p class="sdm-lookup__privacy">
				<?php esc_html_e( 'Sends each plugin\'s folder name to raw.githubusercontent.com, where the Index is published. Nothing else leaves your site, and nothing is sent until you click.', 'sediment' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the privacy disclosure names the host; nothing is loaded from it. ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Before the first scan or lookup.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return void
	 */
	private static function render_welcome( array $targets ) {
		?>
		<section class="sdm-welcome">
			<?php self::strata(); ?>
			<div class="sdm-welcome__body">
				<h2><?php esc_html_e( 'What will your plugins leave behind?', 'sediment' ); ?></h2>
				<p><?php esc_html_e( 'Most plugins store settings, tables, scheduled tasks and metadata as they run. Far fewer remove them when you delete the plugin, so they build up for years: autoloaded on every page, firing cron hooks that no longer exist, filling tables nobody reads.', 'sediment' ); ?></p>
				<?php if ( Sediment_Engine::available() ) : ?>
					<p><?php esc_html_e( 'Scan this site to see, for each plugin, what it stores, what it cleans up, and what is sitting in this database right now.', 'sediment' ); ?></p>
					<?php self::render_scan_form( self::scan_label( $targets ), '', '', true ); ?>
					<p class="sdm-welcome__or"><?php esc_html_e( 'In a hurry? The Sediment Index already has answers for popular wordpress.org plugins.', 'sediment' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Look up your installed plugins to see, for each one, what it stores, what it cleans up, and what is sitting in this database right now.', 'sediment' ); ?></p>
				<?php endif; ?>
				<?php self::render_lookup_form( __( 'Look up my plugins', 'sediment' ) ); ?>
			</div>
		</section>
		<?php
	}

	/**
	 * The whole site's leftovers as one drilled core, laid on its side: what
	 * stays, by layer. Before a lookup it is an empty core waiting to be
	 * filled. The figures above carry the same information as text.
	 *
	 * @param array<string, int> $layers Items left behind, by layer.
	 * @return void
	 */
	private static function render_core( array $layers ) {
		?>
		<figure class="sdm-core">
			<div class="sdm-core__sample" aria-hidden="true">
				<?php
				foreach ( array_keys( self::layer_labels() ) as $layer ) {
					if ( ! empty( $layers[ $layer ] ) ) {
						printf( '<span class="sdm-layer--%1$s" style="flex-grow:%2$d"></span>', esc_attr( $layer ), (int) $layers[ $layer ] );
					}
				}
				?>
			</div>
			<?php if ( $layers ) : ?>
				<figcaption>
					<ul class="sdm-legend">
						<?php foreach ( self::layer_labels() as $layer => $label ) : ?>
							<?php if ( ! empty( $layers[ $layer ] ) ) : ?>
								<li>
									<span class="sdm-swatch sdm-layer--<?php echo esc_attr( $layer ); ?>" aria-hidden="true"></span>
									<?php echo esc_html( $label ); ?>
									<span class="sdm-legend__n"><?php echo esc_html( number_format_i18n( $layers[ $layer ] ) ); ?></span>
								</li>
							<?php endif; ?>
						<?php endforeach; ?>
						<li><span class="sdm-swatch sdm-layer--removed" aria-hidden="true"></span><?php esc_html_e( 'Removed on uninstall', 'sediment' ); ?></li>
					</ul>
				</figcaption>
			<?php endif; ?>
		</figure>
		<?php
	}

	/**
	 * Names of the layers, in the order the bars stack them.
	 *
	 * @return array<string, string>
	 */
	private static function layer_labels() {
		return array(
			'options'    => __( 'Options', 'sediment' ),
			'transients' => __( 'Transients', 'sediment' ),
			'tables'     => __( 'Tables', 'sediment' ),
			'meta'       => __( 'Metadata', 'sediment' ),
			'schedule'   => __( 'Scheduled tasks', 'sediment' ),
			'structure'  => __( 'Types, roles and rules', 'sediment' ),
			'files'      => __( 'Files', 'sediment' ),
		);
	}

	/**
	 * The toolbar and one row per plugin.
	 *
	 * @param array<int, array<string, mixed>> $plugins Described plugins.
	 * @param int                              $deepest The largest footprint, which sets the bar scale.
	 * @return void
	 */
	private static function render_list( array $plugins, $deepest ) {
		?>
		<div class="sdm-toolbar" hidden>
			<label class="sdm-toolbar__search">
				<span class="screen-reader-text"><?php esc_html_e( 'Filter plugins', 'sediment' ); ?></span>
				<input type="search" data-sdm-filter placeholder="<?php esc_attr_e( 'Filter by name', 'sediment' ); ?>" />
			</label>
			<label class="sdm-toolbar__sort">
				<?php esc_html_e( 'Sort by', 'sediment' ); ?>
				<select data-sdm-sort>
					<option value="left"><?php esc_html_e( 'Most left behind', 'sediment' ); ?></option>
					<option value="autoload"><?php esc_html_e( 'Heaviest on every request', 'sediment' ); ?></option>
					<option value="name"><?php esc_html_e( 'Name', 'sediment' ); ?></option>
					<option value="inactive"><?php esc_html_e( 'Inactive first', 'sediment' ); ?></option>
				</select>
			</label>
			<p class="sdm-toolbar__count" aria-live="polite" data-sdm-count data-template="<?php /* translators: 1: plugins shown, 2: plugins installed. */ esc_attr_e( '%1$s of %2$s plugins', 'sediment' ); ?>"></p>
		</div>

		<ol class="sdm-list" data-sdm-list>
			<?php
			foreach ( $plugins as $plugin ) {
				self::render_plugin( $plugin, $deepest );
			}
			?>
		</ol>
		<?php
	}

	/**
	 * Themes, must-use plugins and drop-ins, under the plugins.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $others  From others().
	 * @param int                                             $deepest The bar scale.
	 * @return void
	 */
	private static function render_others( array $others, $deepest ) {
		$titles = array(
			'theme'  => __( 'Themes', 'sediment' ),
			'mu'     => __( 'Must-use plugins', 'sediment' ),
			'dropin' => __( 'Drop-ins', 'sediment' ),
		);
		$scanned = false;
		foreach ( $others as $targets ) {
			foreach ( $targets as $target ) {
				$scanned = $scanned || null !== $target['quick'];
			}
		}
		if ( ! Sediment_Engine::available() ) :
			?>
		<section class="sdm-quickbar">
			<div>
				<h2><?php esc_html_e( 'Beyond the Index', 'sediment' ); ?></h2>
				<p>
					<?php esc_html_e( 'The Index covers popular wordpress.org plugins. Everything else here, from premium plugins to your theme, can be read on this site with a quick scan: a floor, never a grade.', 'sediment' ); ?>
					<a href="<?php echo esc_url( self::url( 'coverage' ) . '#sdm-analyzer' ); ?>"><?php esc_html_e( 'What it can and cannot see', 'sediment' ); ?></a>
				</p>
			</div>
			<?php self::render_scan_form( $scanned ? __( 'Scan again', 'sediment' ) : __( 'Quick-scan the rest', 'sediment' ) ); ?>
		</section>
			<?php
		endif;
		foreach ( $titles as $kind => $title ) {
			if ( empty( $others[ $kind ] ) ) {
				continue;
			}
			?>
			<h2 class="sdm-section"><?php echo esc_html( $title ); ?></h2>
			<ol class="sdm-list">
				<?php
				foreach ( $others[ $kind ] as $target ) {
					self::render_plugin( $target, $deepest );
				}
				?>
			</ol>
			<?php
		}
	}

	/**
	 * The scan button, with what pressing it does. With JavaScript the scan
	 * runs in place behind a progress bar; without, one step per click.
	 *
	 * @param string $label   Button text.
	 * @param string $view    The view to come back to.
	 * @param string $target  Scan only this target id.
	 * @param bool   $primary Whether it is the main thing to do on the screen.
	 * @return void
	 */
	private static function render_scan_form( $label, $view = '', $target = '', $primary = false ) {
		$full = Sediment_Engine::available();
		?>
		<form class="sdm-lookup sdm-lookup--scan<?php echo '' !== $target ? ' sdm-lookup--one' : ''; ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo $full ? ' data-sdm-scan' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SCAN ); ?>" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
			<?php if ( '' !== $target ) : ?>
				<input type="hidden" name="target" value="<?php echo esc_attr( $target ); ?>" />
			<?php endif; ?>
			<?php wp_nonce_field( self::SCAN, '_wpnonce', true ); ?>
			<button type="submit" class="button<?php echo $primary ? ' button-primary' : ''; ?> sdm-lookup__button"><?php echo esc_html( $label ); ?></button>
			<?php if ( $full ) : ?>
				<div class="sdm-progress" hidden>
					<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Scan progress', 'sediment' ); ?>"></progress>
					<p role="status"></p>
				</div>
			<?php endif; ?>
			<?php if ( '' === $target ) : ?>
				<p class="sdm-lookup__privacy">
					<?php
					if ( $full ) {
						esc_html_e( 'Reads the PHP files of your plugins and themes, here on your server. Nothing is sent anywhere and no code is run. You can leave this page and carry on later.', 'sediment' );
					} else {
						esc_html_e( 'Reads the PHP files of everything the Index does not cover, here on your server. Nothing is sent anywhere and no code is run.', 'sediment' );
					}
					?>
				</p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * The scan button's text: what pressing it would do now.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return string
	 */
	private static function scan_label( array $targets ) {
		$job = Sediment_Engine::job();
		if ( null !== $job ) {
			$progress = Sediment_Engine::progress( $job, $targets );
			/* translators: 1: number read so far, 2: number to read. */
			return sprintf( __( 'Continue the scan (%1$s of %2$s)', 'sediment' ), number_format_i18n( $progress['done'] ), number_format_i18n( $progress['total'] ) );
		}
		$due = count( self::due( $targets ) );
		if ( $due === count( $targets ) ) {
			return __( 'Scan this site', 'sediment' );
		}

		return $due
			/* translators: %s: number of plugins and themes. */
			? sprintf( _n( 'Scan %s new or changed', 'Scan %s new or changed', $due, 'sediment' ), number_format_i18n( $due ) )
			: __( 'Scan everything again', 'sediment' );
	}

	/**
	 * The invitation to scan, above the list.
	 *
	 * @param array<string, array<string, mixed>> $targets From Sediment_Scanner::targets().
	 * @return void
	 */
	private static function render_scan_panel( array $targets ) {
		?>
		<section class="sdm-quickbar">
			<div>
				<h2><?php esc_html_e( 'Read from your own code', 'sediment' ); ?></h2>
				<p>
					<?php esc_html_e( 'A scan reads the exact versions installed here, premium and custom ones included, and shows the file and line behind what it finds.', 'sediment' ); ?>
					<a href="<?php echo esc_url( self::url( 'coverage' ) . '#sdm-analyzer' ); ?>"><?php esc_html_e( 'What it can and cannot see', 'sediment' ); ?></a>
				</p>
			</div>
			<?php self::render_scan_form( self::scan_label( $targets ), '', '', (bool) self::due( $targets ) ); ?>
		</section>
		<?php
	}

	/**
	 * The Coverage view: everything installed, what Sediment knows about each
	 * one and from where, and how to get further.
	 *
	 * @param array<int, array<string, mixed>>                $plugins   Described plugins.
	 * @param array<string, array<int, array<string, mixed>>> $others    From others().
	 * @param bool                                            $looked_up Whether any lookup has run.
	 * @param array<string, array<string, mixed>>             $targets   From Sediment_Scanner::targets().
	 * @return void
	 */
	private static function render_coverage( array $plugins, array $others, $looked_up, array $targets ) {
		$full    = Sediment_Engine::available();
		$kinds   = array(
			'plugin' => __( 'Plugin', 'sediment' ),
			'theme'  => __( 'Theme', 'sediment' ),
			'mu'     => __( 'Must-use', 'sediment' ),
			'dropin' => __( 'Drop-in', 'sediment' ),
		);
		$rows    = array_merge( $plugins, ...array_values( $others ) );
		$hosted  = self::wporg_files();
		$missing = array();
		$private = 0;
		$counts  = array(
			'site'  => 0,
			'index' => 0,
			'quick' => 0,
			'none'  => 0,
		);
		foreach ( $rows as $row ) {
			if ( 'found' === $row['state'] ) {
				++$counts[ $row['source'] ];
			} elseif ( isset( $row['quick']['left'] ) ) {
				++$counts['quick'];
			} else {
				++$counts['none'];
			}
			// Only plugins WordPress updates from wordpress.org can join the Index;
			// the names of premium and client plugins stay off the list to share.
			if ( 'missing' === $row['index'] && ( null === $hosted || isset( $hosted[ $row['file'] ] ) ) ) {
				$missing[] = $row['slug'];
			} elseif ( 'plugin' === $row['kind'] && null !== $hosted && ! isset( $hosted[ $row['file'] ] ) ) {
				++$private;
			}
		}
		?>
		<section class="sdm-panel" aria-labelledby="sdm-coverage-title">
			<header class="sdm-panel__head">
				<h2 id="sdm-coverage-title"><?php esc_html_e( 'What Sediment knows about this site', 'sediment' ); ?></h2>
				<p>
					<?php
					/* translators: 1: number read by a full scan, 2: number in the Index, 3: number read by a quick scan, 4: number not read at all. */
					echo esc_html( sprintf( __( '%1$s scanned on this site, %2$s from the Index, %3$s from a quick scan, %4$s not read yet.', 'sediment' ), number_format_i18n( $counts['site'] ), number_format_i18n( $counts['index'] ), number_format_i18n( $counts['quick'] ), number_format_i18n( $counts['none'] ) ) );
					?>
				</p>
			</header>

			<div class="sdm-coverage__actions">
				<?php
				if ( ! $looked_up ) {
					self::render_lookup_form( __( 'Look up my plugins', 'sediment' ) );
				}
				if ( $full ) {
					self::render_scan_form( self::scan_label( $targets ), 'coverage', '', (bool) self::due( $targets ) );
				} else {
					self::render_scan_form( $counts['quick'] ? __( 'Scan again', 'sediment' ) : __( 'Quick-scan the rest', 'sediment' ), 'coverage' );
				}
				?>
			</div>

			<table class="sdm-items sdm-items--compact sdm-coverage">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Name', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Known from', 'sediment' ); ?></th>
						<th scope="col" class="sdm-num"><?php esc_html_e( 'Left behind', 'sediment' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td>
								<?php if ( $row['slug'] ) : ?>
									<a href="<?php echo esc_url( self::url() . '#sdm-' . $row['slug'] ); ?>"><?php echo esc_html( $row['name'] ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $row['name'] ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $kinds[ $row['kind'] ] ); ?></td>
							<td><?php self::render_source( $row ); ?></td>
							<td class="sdm-num">
								<?php
								if ( 'found' === $row['state'] ) {
									echo esc_html( number_format_i18n( $row['left'] ) );
								} elseif ( ! empty( $row['quick']['left'] ) ) {
									/* translators: %s: a lower bound, from a quick scan. */
									echo esc_html( sprintf( __( 'at least %s', 'sediment' ), number_format_i18n( $row['quick']['left'] ) ) );
								} elseif ( isset( $row['quick']['left'] ) ) {
									esc_html_e( 'none named', 'sediment' );
								} else {
									echo '<span class="sdm-here--na">&ndash;</span>';
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</section>

		<div class="sdm-panels sdm-panels--three">
			<section class="sdm-panel" id="sdm-analyzer" aria-labelledby="sdm-analyzer-title">
				<?php if ( $full ) : ?>
				<h2 id="sdm-analyzer-title"><?php esc_html_e( 'What a scan can and cannot see', 'sediment' ); ?></h2>
				<p><?php esc_html_e( 'It parses every PHP file and follows constants, class properties, helper functions, sprintf() and the uninstall hook, then checks whether cleanup is switched off by a setting.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'A name put together only while the plugin runs cannot be read from its code. Those writes are counted and never guessed, so every figure is a floor.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'Libraries a plugin bundles are left out, and a file too large for this server\'s memory is skipped. A plugin with anything skipped gets no grade.', 'sediment' ); ?></p>
				<?php else : ?>
				<h2 id="sdm-analyzer-title"><?php esc_html_e( 'Why the full analyzer sees more', 'sediment' ); ?></h2>
				<p><?php esc_html_e( 'The full analyzer runs inside this plugin on PHP 8.1 or newer. This server cannot run it, so Sediment uses a quick scan here.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'The quick scan reads WordPress calls whose names are written out in the code, and credits only the removals in uninstall.php it can read the same way. It is quick, but it stops at the first constant, helper function or computed name.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'The Sediment analyzer parses every file, follows constants, class properties, helper functions, sprintf() and the uninstall hook, checks whether cleanup is switched off by a setting, and grades the result. On the plugins the project tests itself against, the quick scan names about six in ten of the things the analyzer finds.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'Run it on any plugin folder, on your own computer:', 'sediment' ); ?></p>
				<pre class="sdm-code"><code>php sediment.phar scan wp-content/plugins/your-plugin</code></pre>
				<p><a href="<?php echo esc_url( self::REPO . '/releases/latest' ); ?>"><?php esc_html_e( 'Download the analyzer', 'sediment' ); ?></a></p>
				<?php endif; ?>
			</section>

			<section class="sdm-panel" aria-labelledby="sdm-missing-title">
				<h2 id="sdm-missing-title"><?php esc_html_e( 'Not in the Index yet', 'sediment' ); ?></h2>
				<?php if ( $missing ) : ?>
					<p>
						<?php
						if ( null === $hosted ) {
							esc_html_e( 'These are not in the Index. WordPress has not checked for plugin updates yet, so Sediment cannot tell which of them come from wordpress.org: leave out premium and client plugins before you share the list.', 'sediment' );
						} else {
							esc_html_e( 'These come from wordpress.org but are not in the Index yet.', 'sediment' );
						}
						?>
						<?php esc_html_e( 'Soon you will be able to send their names from here so they are added in a coming run. Nothing is sent today.', 'sediment' ); ?>
					</p>
					<label class="screen-reader-text" for="sdm-missing-list"><?php esc_html_e( 'Plugins not in the Index', 'sediment' ); ?></label>
					<textarea id="sdm-missing-list" class="sdm-copy" readonly rows="<?php echo (int) min( 8, count( $missing ) ); ?>"><?php echo esc_textarea( implode( "\n", $missing ) ); ?></textarea>
					<p>
						<?php
						printf(
							/* translators: %s: link to open a request on GitHub. */
							esc_html__( 'Until then, you can paste the list into an %s. Requests there are public.', 'sediment' ),
							'<a href="' . esc_url( self::REPO . '/issues/new?template=index_request.md' ) . '">' . esc_html__( 'Index request on GitHub', 'sediment' ) . '</a>'
						);
						?>
					</p>
				<?php elseif ( $looked_up ) : ?>
					<p><?php esc_html_e( 'Every wordpress.org plugin on this site is in the Index.', 'sediment' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Look up your plugins first to see which ones the Index has.', 'sediment' ); ?></p>
				<?php endif; ?>
				<?php if ( $private && null !== $hosted ) : ?>
					<p class="sdm-panel__hint">
						<?php
						/* translators: %s: number of plugins. */
						echo esc_html( sprintf( _n( '%s plugin here is not on wordpress.org, so the Index can never include it. A scan on this site covers it.', '%s plugins here are not on wordpress.org, so the Index can never include them. A scan on this site covers them.', $private, 'sediment' ), number_format_i18n( $private ) ) );
						?>
					</p>
				<?php endif; ?>
			</section>

			<section class="sdm-panel" aria-labelledby="sdm-contribute-title">
				<h2 id="sdm-contribute-title"><?php esc_html_e( 'Help build it', 'sediment' ); ?></h2>
				<p><?php esc_html_e( 'Sediment is open source, and the Index is public domain. If it read a plugin wrong, or missed something it stores, a report with the source line is the most useful thing you can send.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'If you write PHP and want to teach the analyzer a new pattern, you are more than welcome.', 'sediment' ); ?></p>
				<ul class="sdm-links">
					<li><a href="<?php echo esc_url( self::REPO . '/issues/new?template=detection_gap.md' ); ?>"><?php esc_html_e( 'Report something it got wrong', 'sediment' ); ?></a></li>
					<li><a href="<?php echo esc_url( self::REPO . '/blob/main/CONTRIBUTING.md' ); ?>"><?php esc_html_e( 'How to contribute', 'sediment' ); ?></a></li>
					<li><a href="<?php echo esc_url( self::REPO ); ?>"><?php esc_html_e( 'The project on GitHub', 'sediment' ); ?></a></li>
				</ul>
			</section>
		</div>
		<?php
	}

	/**
	 * Where what the screen says about a plugin or theme comes from.
	 *
	 * @param array<string, mixed> $row A described plugin or theme.
	 * @return void
	 */
	private static function render_source( array $row ) {
		if ( 'site' === $row['source'] ) {
			$graded = '' !== $row['entry']['grade'] && empty( $row['entry']['skipped'] );
			/* translators: %s: letter grade. */
			echo '<span class="sdm-chip sdm-chip--index">' . esc_html( $graded ? sprintf( __( 'Scanned here, grade %s', 'sediment' ), $row['entry']['grade'] ) : __( 'Scanned here', 'sediment' ) ) . '</span>';
		} elseif ( 'found' === $row['state'] ) {
			/* translators: %s: letter grade. */
			echo '<span class="sdm-chip sdm-chip--index">' . esc_html( sprintf( __( 'Index, grade %s', 'sediment' ), $row['entry']['grade'] ) ) . '</span>';
		} elseif ( isset( $row['quick']['left'] ) ) {
			echo '<span class="sdm-chip sdm-chip--quick">' . esc_html__( 'Quick scan', 'sediment' ) . '</span>';
		} elseif ( 'pending' === $row['state'] ) {
			echo '<span class="sdm-chip">' . esc_html__( 'Not looked up', 'sediment' ) . '</span>';
		} elseif ( 'missing' === $row['state'] ) {
			echo '<span class="sdm-chip">' . esc_html__( 'Not in the Index', 'sediment' ) . '</span>';
		} else {
			echo '<span class="sdm-chip">' . esc_html__( 'Not scanned', 'sediment' ) . '</span>';
		}
	}

	/**
	 * One plugin.
	 *
	 * @param array<string, mixed> $plugin  A described plugin.
	 * @param int                  $deepest The largest footprint on the site.
	 * @return void
	 */
	private static function render_plugin( array $plugin, $deepest ) {
		$entry = $plugin['entry'];
		$found = 'found' === $plugin['state'];
		$quick = isset( $plugin['quick']['left'] ) ? $plugin['quick'] : null;
		?>
		<li class="sdm-plugin sdm-plugin--<?php echo esc_attr( $quick ? 'quick' : $plugin['state'] ); ?>"
			<?php echo $plugin['slug'] ? 'id="' . esc_attr( 'sdm-' . $plugin['slug'] ) . '"' : ''; ?>
			data-name="<?php echo esc_attr( strtolower( $plugin['name'] ) ); ?>"
			data-left="<?php echo esc_attr( $found ? $plugin['left'] : -1 ); ?>"
			data-autoload="<?php echo esc_attr( $plugin['autoload'] ); ?>"
			data-active="<?php echo $plugin['active'] ? '1' : '0'; ?>">
			<div class="sdm-plugin__grade">
				<?php if ( $found && ! empty( $entry['skipped'] ) ) : ?>
					<span class="sdm-grade sdm-grade--none" title="<?php esc_attr_e( 'Some files could not be read, so it is not graded', 'sediment' ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Incomplete scan, not graded', 'sediment' ); ?></span>
						<span aria-hidden="true">!</span>
					</span>
				<?php elseif ( $found && '' === $entry['grade'] ) : ?>
					<span class="sdm-grade sdm-grade--none" aria-hidden="true">&ndash;</span>
				<?php elseif ( $found ) : ?>
					<span class="sdm-grade sdm-grade--<?php echo esc_attr( strtolower( $entry['grade'] ) ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Grade', 'sediment' ); ?></span>
						<?php echo esc_html( $entry['grade'] ); ?>
					</span>
				<?php elseif ( $quick ) : ?>
					<span class="sdm-grade sdm-grade--quick" title="<?php esc_attr_e( 'Quick scan: not graded', 'sediment' ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Quick scan, not graded', 'sediment' ); ?></span>
						<span aria-hidden="true">&asymp;</span>
					</span>
				<?php else : ?>
					<span class="sdm-grade sdm-grade--none" aria-hidden="true"><?php echo esc_html( 'missing' === $plugin['state'] ? '?' : '–' ); ?></span>
				<?php endif; ?>
			</div>

			<div class="sdm-plugin__main">
				<h3 class="sdm-plugin__name">
					<?php echo esc_html( $plugin['name'] ); ?>
					<span class="sdm-plugin__version"><?php echo esc_html( $plugin['version'] ); ?></span>
					<?php if ( ! $plugin['active'] ) : ?>
						<span class="sdm-tag"><?php esc_html_e( 'Inactive', 'sediment' ); ?></span>
					<?php endif; ?>
				</h3>
				<?php
				if ( $found ) {
					self::render_bar( $plugin, $deepest );
					self::render_verdict( $plugin );
				} elseif ( $quick ) {
					self::render_bar( $quick, $deepest, true );
					self::render_quick_verdict( $plugin, $quick );
				} elseif ( isset( $plugin['quick']['status'] ) ) {
					echo '<p class="sdm-plugin__status">' . esc_html__( 'It could not be read on this site: its files are out of reach, or it needs more memory than PHP may use here. Nothing is known about it.', 'sediment' ) . '</p>';
				} else {
					echo '<p class="sdm-plugin__status">' . esc_html( self::status_text( $plugin['state'], $plugin['kind'] ) ) . '</p>';
				}
				?>
			</div>

			<?php if ( $found && $plugin['autoload'] ) : ?>
				<p class="sdm-plugin__weight" title="<?php esc_attr_e( 'Size of this plugin\'s options that WordPress loads on every request', 'sediment' ); ?>">
					<span class="sdm-plugin__weight-n"><?php echo esc_html( size_format( $plugin['autoload'], 1 ) ); ?></span>
					<?php esc_html_e( 'per request', 'sediment' ); ?>
				</p>
			<?php endif; ?>

			<?php
			$shown = $found ? $entry['items'] : ( $quick ? $quick['items'] : array() );
			if ( $shown || $plugin['likely'] ) :
				?>
				<details class="sdm-plugin__details">
					<summary>
						<?php
						if ( $shown ) {
							/* translators: %s: number of items the analysis found. */
							echo esc_html( sprintf( _n( 'Show %s item', 'Show all %s items', count( $shown ), 'sediment' ), number_format_i18n( count( $shown ) ) ) );
							if ( $plugin['likely'] ) {
								/* translators: %s: number of names that are likely the plugin's. */
								echo ' ' . esc_html( sprintf( __( 'and %s likely', 'sediment' ), number_format_i18n( count( $plugin['likely'] ) ) ) );
							}
						} else {
							/* translators: %s: number of names that are likely the plugin's. */
							echo esc_html( sprintf( __( 'Show %s likely', 'sediment' ), number_format_i18n( count( $plugin['likely'] ) ) ) );
						}
						?>
					</summary>
					<?php
					$presence = $found ? $plugin['presence'] : ( $quick ? $quick['presence'] : array() );
					self::render_chips( $shown, $presence, count( $plugin['likely'] ) );
					if ( $shown ) {
						self::render_items( $shown, $presence );
					}
					if ( $plugin['likely'] ) {
						self::render_likely( $plugin['likely'] );
					}
					?>
				</details>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Why a plugin or theme has no figures.
	 *
	 * @param string $state The plugin's lookup state.
	 * @param string $kind  plugin, mu, dropin or theme.
	 * @return string
	 */
	private static function status_text( $state, $kind = 'plugin' ) {
		if ( 'plugin' !== $kind ) {
			return __( 'Not scanned yet. The Index covers wordpress.org plugins only; a scan reads this one on your site.', 'sediment' );
		}
		if ( Sediment_Engine::available() ) {
			return __( 'Not scanned yet. Press the scan button to read it on your site.', 'sediment' );
		}
		switch ( $state ) {
			case 'missing':
				return __( 'Not in the Index. A quick scan can read it on your site instead.', 'sediment' );
			case 'error':
				return __( 'The Index could not be reached for this plugin. Try the lookup again later.', 'sediment' );
			case 'pending':
				return __( 'Not looked up yet. A long list is looked up over a few runs; press the button again to continue.', 'sediment' );
			default:
				return __( 'Not from wordpress.org, so the Index has nothing on it. A quick scan can read it on your site instead.', 'sediment' );
		}
	}

	/**
	 * What a quick scan found, in a sentence or two, and what it could not see.
	 *
	 * @param array<string, mixed> $plugin A described plugin or theme.
	 * @param array<string, mixed> $quick  Its quick scan, from quick().
	 * @return void
	 */
	private static function render_quick_verdict( array $plugin, array $quick ) {
		$total = $quick['left'] + $quick['removed'];
		if ( ! $total ) {
			$text = __( 'Nothing found that its code names outright.', 'sediment' );
		} elseif ( ! $quick['removed'] ) {
			/* translators: %s: number of things the quick scan named. */
			$text = sprintf( _n( 'Stores at least %s thing, and its uninstall.php removes none of it.', 'Stores at least %s things, and its uninstall.php removes none of them.', $total, 'sediment' ), number_format_i18n( $total ) );
			if ( empty( $quick['has_uninstall'] ) ) {
				/* translators: %s: number of things the quick scan named. */
				$text = sprintf( _n( 'Stores at least %s thing, and has no uninstall.php to remove it.', 'Stores at least %s things, and has no uninstall.php to remove them.', $total, 'sediment' ), number_format_i18n( $total ) );
			}
		} else {
			/* translators: 1: number of things the quick scan named, 2: how many of them uninstall.php removes. */
			$text = sprintf( _n( 'Stores at least %1$s thing; its uninstall.php removes %2$s.', 'Stores at least %1$s things; its uninstall.php removes %2$s of them.', $total, 'sediment' ), number_format_i18n( $total ), number_format_i18n( $quick['removed'] ) );
		}
		$present = 0;
		foreach ( $quick['presence'] as $here ) {
			$present += is_int( $here ) ? $here : (int) $here;
		}
		if ( $present ) {
			/* translators: %s: number of rows found in this site's database. */
			$text .= ' ' . sprintf( _n( '%s of its rows is in your database now.', '%s of its rows are in your database now.', $present, 'sediment' ), number_format_i18n( $present ) );
		}
		echo '<p class="sdm-plugin__verdict">' . esc_html( $text ) . '</p>';

		$notes = array();
		if ( ! empty( $quick['uninstall_hook'] ) ) {
			$notes[] = __( 'It also registers an uninstall hook, which a quick scan cannot follow, so it may remove more than this.', 'sediment' );
		}
		if ( ! empty( $quick['unnamed'] ) ) {
			/* translators: %s: number of writes whose names are built at run time. */
			$notes[] = sprintf( _n( '%s more write builds its name at run time, which only the full analyzer can follow.', '%s more writes build their names at run time, which only the full analyzer can follow.', $quick['unnamed'], 'sediment' ), number_format_i18n( $quick['unnamed'] ) );
		}
		if ( ! empty( $quick['truncated'] ) || ! empty( $quick['skipped'] ) ) {
			$notes[] = __( 'Some very large files or folders were left out of the scan.', 'sediment' );
		}
		if ( '' !== $plugin['parent'] ) {
			/* translators: %s: the parent theme's name. */
			$notes[] = sprintf( __( 'A child theme: what it inherits from %s shows under that theme.', 'sediment' ), $plugin['parent'] );
		}
		if ( isset( $quick['version'] ) && $quick['version'] !== $plugin['version'] ) {
			/* translators: 1: version scanned, 2: installed version. */
			$notes[] = sprintf( __( 'Scanned at version %1$s; you have %2$s. Scan again to refresh.', 'sediment' ), $quick['version'], $plugin['version'] );
		}
		foreach ( $notes as $note ) {
			echo '<p class="sdm-plugin__note">' . esc_html( $note ) . '</p>';
		}
	}

	/**
	 * The plugin's own core sample: what stays, by layer, then what is
	 * removed, drawn to one scale for every plugin on the site so the bars
	 * can be compared.
	 *
	 * @param array<string, mixed> $plugin  A described plugin, or a quick scan's tally.
	 * @param int                  $deepest The largest footprint on the site.
	 * @param bool                 $sketch  Drawn from a quick scan: a sketch, not a survey.
	 * @return void
	 */
	private static function render_bar( array $plugin, $deepest, $sketch = false ) {
		$total = $plugin['left'] + $plugin['removed'];
		if ( ! $total ) {
			return;
		}
		$labels = self::layer_labels();
		$width  = min( 100, max( 6, round( 100 * $total / $deepest, 1 ) ) );

		echo '<div class="sdm-bar' . ( $sketch ? ' sdm-bar--sketch' : '' ) . '" style="--sdm-width:' . esc_attr( $width ) . '%" aria-hidden="true">';
		foreach ( $labels as $layer => $label ) {
			if ( ! empty( $plugin['layers'][ $layer ] ) ) {
				$count = $plugin['layers'][ $layer ];
				printf(
					'<span class="sdm-bar__layer sdm-layer--%1$s" style="flex-grow:%2$d" title="%3$s"></span>',
					esc_attr( $layer ),
					(int) $count,
					esc_attr( $label . ': ' . number_format_i18n( $count ) )
				);
			}
		}
		if ( $plugin['removed'] ) {
			printf(
				'<span class="sdm-bar__layer sdm-layer--removed" style="flex-grow:%1$d" title="%2$s"></span>',
				(int) $plugin['removed'],
				esc_attr( __( 'Removed on uninstall', 'sediment' ) . ': ' . number_format_i18n( $plugin['removed'] ) )
			);
		}
		echo '</div>';
	}

	/**
	 * The plugin's footprint in a sentence or two.
	 *
	 * @param array<string, mixed> $plugin A described plugin.
	 * @return void
	 */
	private static function render_verdict( array $plugin ) {
		$entry = $plugin['entry'];
		$parts = array();

		if ( ! $entry['items'] ) {
			$parts[] = 'plugin' === $plugin['kind'] ? __( 'The analysis found nothing this plugin stores.', 'sediment' ) : __( 'The analysis found nothing it stores.', 'sediment' );
		} elseif ( 'plugin' !== $plugin['kind'] ) {
			/* translators: %s: number of things stored. */
			$parts[] = sprintf( _n( 'Stores %s thing. WordPress runs no cleanup when it is removed.', 'Stores %s things. WordPress runs no cleanup when it is removed.', $plugin['left'], 'sediment' ), number_format_i18n( $plugin['left'] ) );
		} elseif ( ! $plugin['left'] && ! empty( $entry['skipped'] ) ) {
			$parts[] = __( 'Removes everything the scan could name when you delete it.', 'sediment' );
		} elseif ( ! $plugin['left'] ) {
			$parts[] = __( 'Removes everything it stores when you delete it.', 'sediment' );
		} else {
			$parts[] = $plugin['removed']
				/* translators: 1: number of things left behind, 2: number removed. */
				? sprintf( _n( 'Leaves %1$s thing behind, removes %2$s.', 'Leaves %1$s things behind, removes %2$s.', $plugin['left'], 'sediment' ), number_format_i18n( $plugin['left'] ), number_format_i18n( $plugin['removed'] ) )
				/* translators: %s: number of things left behind. */
				: sprintf( _n( 'Leaves %s thing behind; it removes nothing.', 'Leaves all %s things behind; it removes nothing.', $plugin['left'], 'sediment' ), number_format_i18n( $plugin['left'] ) );
		}
		if ( $plugin['present'] ) {
			/* translators: %s: number of rows found in this site's database. */
			$parts[] = sprintf( _n( '%s of its rows is in your database now.', '%s of its rows are in your database now.', $plugin['present'], 'sediment' ), number_format_i18n( $plugin['present'] ) );
		}

		echo '<p class="sdm-plugin__verdict">' . esc_html( implode( ' ', $parts ) ) . '</p>';

		$notes = array();
		if ( '' !== $entry['condition_option'] ) {
			/* translators: %s: the option or constant that switches cleanup on. */
			$notes[] = sprintf( __( 'Cleanup runs only when %s is switched on.', 'sediment' ), $entry['condition_option'] );
		}
		if ( ! empty( $entry['skipped'] ) ) {
			/* translators: %s: number of files. */
			$notes[] = sprintf( _n( 'Incomplete: %s file could not be read in full, so expect more than this.', 'Incomplete: %s files could not be read in full, so expect more than this.', $entry['skipped'], 'sediment' ), number_format_i18n( $entry['skipped'] ) );
		}
		if ( ! empty( $entry['unresolved'] ) ) {
			/* translators: %s: number of writes. */
			$notes[] = sprintf( _n( '%s more write builds its name while the plugin runs, so its name is unknown.', '%s more writes build their names while the plugin runs, so those names are unknown.', $entry['unresolved'], 'sediment' ), number_format_i18n( $entry['unresolved'] ) );
		}
		if ( '' !== $plugin['parent'] ) {
			/* translators: %s: the parent theme's name. */
			$notes[] = sprintf( __( 'A child theme: what it inherits from %s shows under that theme.', 'sediment' ), $plugin['parent'] );
		}
		if ( 'site' === $plugin['source'] && $entry['version'] !== $plugin['version'] ) {
			/* translators: 1: version scanned, 2: installed version. */
			$notes[] = sprintf( __( 'Out of date: scanned at version %1$s; you have %2$s.', 'sediment' ), $entry['version'], $plugin['version'] );
			$stale   = true;
		} elseif ( '' !== $entry['version'] && $entry['version'] !== $plugin['version'] ) {
			/* translators: 1: version the Index describes, 2: installed version. */
			$notes[] = sprintf( __( 'Based on version %1$s; you have %2$s.', 'sediment' ), $entry['version'], $plugin['version'] );
		}
		if ( 'index' === $plugin['source'] && $entry['resolution_rate'] < 0.6 ) {
			/* translators: %d: percentage of write calls the analysis could name. */
			$notes[] = sprintf( __( 'Only %d%% of what it writes could be named, so expect more than this.', 'sediment' ), (int) round( $entry['resolution_rate'] * 100 ) );
		}
		foreach ( $notes as $note ) {
			echo '<p class="sdm-plugin__note">' . esc_html( $note ) . '</p>';
		}
		if ( ! empty( $stale ) && '' !== $plugin['file'] && Sediment_Engine::available() ) {
			self::render_scan_form( __( 'Scan it again', 'sediment' ), '', 'plugin:' . $plugin['file'] );
		}
	}

	/**
	 * Labels for artifact groups, one item at a time.
	 *
	 * @return array<string, string>
	 */
	private static function group_labels() {
		return array(
			'options'       => __( 'Option', 'sediment' ),
			'tables'        => __( 'Table', 'sediment' ),
			'cron'          => __( 'Cron event', 'sediment' ),
			'transients'    => __( 'Transient', 'sediment' ),
			'post_meta'     => __( 'Post meta', 'sediment' ),
			'user_meta'     => __( 'User meta', 'sediment' ),
			'term_meta'     => __( 'Term meta', 'sediment' ),
			'comment_meta'  => __( 'Comment meta', 'sediment' ),
			'roles'         => __( 'Role', 'sediment' ),
			'capabilities'  => __( 'Capability', 'sediment' ),
			'post_types'    => __( 'Post type', 'sediment' ),
			'taxonomies'    => __( 'Taxonomy', 'sediment' ),
			'directories'   => __( 'Directory', 'sediment' ),
			'rewrite_rules' => __( 'Rewrite rule', 'sediment' ),
			'actions'       => __( 'Scheduled action', 'sediment' ),
			'dropins'       => __( 'Drop-in', 'sediment' ),
			'muplugins'     => __( 'Must-use plugin', 'sediment' ),
		);
	}

	/**
	 * Buttons that narrow an item list down, for one too long to read through.
	 * Drawn hidden: the script that makes them work also shows them.
	 *
	 * @param array<int, array<string, mixed>> $items    Items with group, key and cleaned.
	 * @param array<string, int|bool>          $presence What is in the database now, by "group:key".
	 * @param int                              $likely   How many names are likely the plugin's.
	 * @return void
	 */
	private static function render_chips( array $items, array $presence, $likely ) {
		// A short list of one kind can be read as it is.
		if ( count( $items ) + $likely < 10 && ( ! $items || ! $likely ) ) {
			return;
		}
		$chips = array(
			''       => array( __( 'All', 'sediment' ), count( $items ) + $likely ),
			'stays'  => array( __( 'Stays on delete', 'sediment' ), count( array_filter( $items, array( __CLASS__, 'is_left' ) ) ) ),
			'here'   => array( __( 'In your database', 'sediment' ), count( array_filter( $presence ) ) + $likely ),
			'likely' => array( __( 'Likely', 'sediment' ), $likely ),
		);
		?>
		<div class="sdm-picks" data-sdm-picks hidden>
			<div class="sdm-picks__set" role="group" aria-label="<?php esc_attr_e( 'Show', 'sediment' ); ?>">
				<?php foreach ( $chips as $value => $chip ) : ?>
					<?php if ( '' === $value || ( $chip[1] && $items ) ) : // With only likely names, every filter would show the same list. ?>
						<button type="button" class="sdm-pick" data-sdm-show="<?php echo esc_attr( $value ); ?>" aria-pressed="<?php echo '' === $value ? 'true' : 'false'; ?>">
							<?php echo esc_html( $chip[0] ); ?> <span class="sdm-pick__n"><?php echo esc_html( number_format_i18n( $chip[1] ) ); ?></span>
						</button>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
			<label class="sdm-picks__search">
				<span class="screen-reader-text"><?php esc_html_e( 'Find a name in this list', 'sediment' ); ?></span>
				<input type="search" data-sdm-find placeholder="<?php esc_attr_e( 'Find a name', 'sediment' ); ?>" />
			</label>
			<p class="sdm-picks__none" role="status" data-sdm-none data-text="<?php esc_attr_e( 'Nothing here matches.', 'sediment' ); ?>"></p>
		</div>
		<?php
	}

	/**
	 * The item list, grouped by layer, stays first.
	 *
	 * @param array<int, array<string, mixed>> $items    Items with group, key and cleaned.
	 * @param array<string, int|bool>          $presence What is in the database now, by "group:key".
	 * @return void
	 */
	private static function render_items( array $items, array $presence ) {
		$labels = self::group_labels();
		usort(
			$items,
			static function ( $a, $b ) {
				return array( (int) $a['cleaned'], $a['group'], $a['key'] ) <=> array( (int) $b['cleaned'], $b['group'], $b['key'] );
			}
		);
		?>
		<table class="sdm-items sdm-items--stack">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'What', 'sediment' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Name', 'sediment' ); ?></th>
					<th scope="col"><?php esc_html_e( 'On delete', 'sediment' ); ?></th>
					<th scope="col"><?php esc_html_e( 'In your database', 'sediment' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $items as $item ) : ?>
				<?php
				$id   = $item['group'] . ':' . $item['key'];
				$here = isset( $presence[ $id ] ) ? $presence[ $id ] : null;
				?>
				<tr data-sdm-item="<?php echo esc_attr( trim( ( $item['cleaned'] ? '' : 'stays ' ) . ( $here ? 'here' : '' ) ) ); ?>">
					<td>
						<span class="sdm-swatch sdm-layer--<?php echo esc_attr( isset( self::LAYERS[ $item['group'] ] ) ? self::LAYERS[ $item['group'] ] : 'files' ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( isset( $labels[ $item['group'] ] ) ? $labels[ $item['group'] ] : $item['group'] ); ?>
					</td>
					<td>
						<code><?php echo esc_html( $item['key'] ); ?></code>
						<?php if ( isset( $item['at'] ) ) : ?>
							<span class="sdm-proof">
								<?php
								/* translators: %s: a file and line number. */
								echo esc_html( sprintf( 'pattern' === $item['confidence'] ? __( 'starts this way in %s', 'sediment' ) : __( 'proven in %s', 'sediment' ), $item['at'] ) );
								?>
							</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $item['cleaned'] ) : ?>
							<span class="sdm-fate sdm-fate--removed"><?php esc_html_e( 'Removed', 'sediment' ); ?></span>
						<?php else : ?>
							<span class="sdm-fate sdm-fate--stays"><?php esc_html_e( 'Stays', 'sediment' ); ?></span>
						<?php endif; ?>
					</td>
					<td class="sdm-here">
						<?php
						if ( is_int( $here ) ) {
							/* translators: %s: number of matching rows. */
							echo esc_html( sprintf( _n( '%s row', '%s rows', $here, 'sediment' ), number_format_i18n( $here ) ) );
						} elseif ( true === $here ) {
							echo '<span class="sdm-here--yes">' . esc_html__( 'Yes', 'sediment' ) . '</span>';
						} elseif ( false === $here ) {
							esc_html_e( 'No', 'sediment' );
						} else {
							echo '<span class="sdm-here--na" title="' . esc_attr__( 'Options, transients, tables, scheduled events and metadata are checked. Roles, types and files are not.', 'sediment' ) . '">&ndash;</span>';
						}
						?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The Database view: what loads on every request, and what is scheduled,
	 * with the plugin each belongs to where a lookup can tell.
	 *
	 * @param array<int, array<string, mixed>>                $plugins  Described plugins.
	 * @param array<string, array<int, array<string, mixed>>> $others   From others().
	 * @param array<string, mixed>                            $owners   From owners().
	 * @param bool                                            $known    Whether anything has been scanned or looked up.
	 * @param array{count: int, bytes: int}                   $autoload The site's autoload total.
	 * @return void
	 */
	private static function render_database( array $plugins, array $others, array $owners, $known, array $autoload ) {
		$owners = $owners ? $owners : Sediment_Site::owners( array() );
		$names  = array();
		$active = array();
		foreach ( array_merge( $plugins, ...array_values( $others ) ) as $plugin ) {
			$names[ $plugin['owner'] ]  = $plugin['name'];
			$active[ $plugin['owner'] ] = $plugin['active'];
		}
		?>
		<div class="sdm-panels">
			<?php
			self::render_autoload( $plugins, $owners, $names, $autoload, $known );
			self::render_schedule( $owners, $names, $active, $known );
			?>
		</div>
		<?php
	}

	/**
	 * What loads on every request: the total against Site Health's threshold,
	 * the share each looked-up plugin is responsible for, and the largest
	 * single options.
	 *
	 * @param array<int, array<string, mixed>> $plugins   Described plugins.
	 * @param array<string, mixed>             $owners    From Sediment_Site::owners().
	 * @param array<string, string>            $names     Plugin names by slug.
	 * @param array{count: int, bytes: int}    $autoload  The site's autoload total.
	 * @param bool                             $looked_up Whether any lookup has run.
	 * @return void
	 */
	private static function render_autoload( array $plugins, array $owners, array $names, array $autoload, $looked_up ) {
		$limit = Sediment_Site::AUTOLOAD_LIMIT;
		$scale = max( $autoload['bytes'], $limit ) * 1.15;
		$heavy = array_filter(
			$plugins,
			static function ( $plugin ) {
				return $plugin['autoload'] > 0;
			}
		);
		usort(
			$heavy,
			static function ( $a, $b ) {
				return $b['autoload'] - $a['autoload'];
			}
		);
		$heavy = array_slice( $heavy, 0, 8 );
		?>
		<section class="sdm-panel" aria-labelledby="sdm-autoload-title">
			<header class="sdm-panel__head">
				<h2 id="sdm-autoload-title"><?php esc_html_e( 'Loaded on every request', 'sediment' ); ?></h2>
				<p>
					<?php
					/* translators: 1: size such as "412 KB", 2: number of options. */
					echo esc_html( sprintf( _n( '%1$s in %2$s option that WordPress reads before it does anything else, on every page and every request.', '%1$s in %2$s options that WordPress reads before it does anything else, on every page and every request.', $autoload['count'], 'sediment' ), size_format( $autoload['bytes'], 1 ), number_format_i18n( $autoload['count'] ) ) );
					?>
				</p>
			</header>

			<div class="sdm-meter<?php echo $autoload['bytes'] > $limit ? ' sdm-meter--over' : ''; ?>" style="--sdm-fill:<?php echo esc_attr( round( 100 * $autoload['bytes'] / $scale, 2 ) ); ?>%;--sdm-mark:<?php echo esc_attr( round( 100 * $limit / $scale, 2 ) ); ?>%">
				<div class="sdm-meter__track" aria-hidden="true"><span class="sdm-meter__fill"></span><span class="sdm-meter__mark"></span></div>
				<p class="sdm-meter__note">
					<?php
					echo esc_html(
						$autoload['bytes'] > $limit
							/* translators: %s: size threshold such as "800 KB". */
							? sprintf( __( 'Over the %s at which Site Health starts to warn.', 'sediment' ), self::kb( $limit ) )
							/* translators: %s: size threshold such as "800 KB". */
							: sprintf( __( 'Under the %s at which Site Health starts to warn.', 'sediment' ), self::kb( $limit ) )
					);
					?>
				</p>
			</div>

			<div class="sdm-panel__cols">
				<div>
					<h3 class="sdm-panel__sub"><?php esc_html_e( 'By plugin', 'sediment' ); ?></h3>
					<?php if ( $heavy ) : ?>
						<ul class="sdm-shares">
							<?php foreach ( $heavy as $plugin ) : ?>
								<li style="--sdm-share:<?php echo esc_attr( round( 100 * $plugin['autoload'] / max( 1, $autoload['bytes'] ), 2 ) ); ?>%">
									<a href="<?php echo esc_url( self::url() . '#sdm-' . $plugin['slug'] ); ?>"><?php echo esc_html( $plugin['name'] ); ?></a>
									<span class="sdm-shares__bar" aria-hidden="true"></span>
									<span class="sdm-shares__n"><?php echo esc_html( size_format( $plugin['autoload'], 1 ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php elseif ( $looked_up ) : ?>
						<p class="sdm-panel__hint"><?php esc_html_e( 'None of the options your looked-up plugins store load on every request.', 'sediment' ); ?></p>
					<?php else : ?>
						<p class="sdm-panel__hint">
							<?php
							printf(
								/* translators: %s: link to the Plugins view. */
								esc_html__( '%s to see which plugin each of these belongs to.', 'sediment' ),
								'<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Look up your plugins', 'sediment' ) . '</a>'
							);
							?>
						</p>
					<?php endif; ?>
				</div>
				<div>
					<h3 class="sdm-panel__sub"><?php esc_html_e( 'Largest options', 'sediment' ); ?></h3>
					<table class="sdm-items sdm-items--compact">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Option', 'sediment' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Belongs to', 'sediment' ); ?></th>
								<th scope="col" class="sdm-num"><?php esc_html_e( 'Size', 'sediment' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( Sediment_Site::largest_autoloaded() as $option ) : ?>
								<tr>
									<td><code><?php echo esc_html( $option['name'] ); ?></code></td>
									<td><?php self::render_owner( Sediment_Site::owner( $owners, 'options', $option['name'] ), $names, false, Sediment_Site::is_core( 'options', $option['name'] ) ); ?></td>
									<td class="sdm-num"><?php echo esc_html( size_format( $option['bytes'], 1 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Every scheduled hook, the ones nothing listens for first.
	 *
	 * @param array<string, mixed> $owners    From Sediment_Site::owners().
	 * @param array<string, string> $names     Plugin names by slug.
	 * @param array<string, bool>   $active    Whether each installed plugin is active, by slug.
	 * @param bool                  $looked_up Whether any lookup has run.
	 * @return void
	 */
	private static function render_schedule( array $owners, array $names, array $active, $looked_up ) {
		$hooks = array_values( Sediment_Site::scheduled() );
		usort(
			$hooks,
			static function ( $a, $b ) {
				return array( (int) $a['listening'], $a['hook'] ) <=> array( (int) $b['listening'], $b['hook'] );
			}
		);
		$silent    = count( array_filter( $hooks, array( __CLASS__, 'is_silent' ) ) );
		$schedules = wp_get_schedules();
		?>
		<section class="sdm-panel" aria-labelledby="sdm-schedule-title">
			<header class="sdm-panel__head">
				<h2 id="sdm-schedule-title"><?php esc_html_e( 'Scheduled events', 'sediment' ); ?></h2>
				<p>
					<?php
					echo esc_html(
						$silent
							/* translators: 1: hooks nothing listens for, 2: all scheduled hooks. */
							? sprintf( _n( '%1$s of %2$s scheduled hooks has nothing on this site listening for it right now.', '%1$s of %2$s scheduled hooks have nothing on this site listening for them right now.', $silent, 'sediment' ), number_format_i18n( $silent ), number_format_i18n( count( $hooks ) ) )
							/* translators: %s: number of scheduled hooks. */
							: sprintf( _n( 'Something on this site listens for the %s scheduled hook.', 'Something on this site listens for every one of the %s scheduled hooks.', count( $hooks ), 'sediment' ), number_format_i18n( count( $hooks ) ) )
					);
					?>
				</p>
			</header>

			<?php if ( $silent ) : ?>
				<p class="sdm-panel__caveat"><?php esc_html_e( 'An event left by a deleted plugin wakes WordPress up on schedule with nothing to do. Some plugins attach their handler only while cron is running, though, so check the plugin an event belongs to before removing anything.', 'sediment' ); ?></p>
			<?php endif; ?>

			<table class="sdm-items sdm-items--compact">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Hook', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Belongs to', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Repeats', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Next run', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Listening', 'sediment' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $hooks as $hook ) : ?>
						<?php $claim = Sediment_Site::owner( $owners, 'cron', $hook['hook'] ); ?>
						<tr<?php echo $hook['listening'] ? '' : ' class="sdm-row--silent"'; ?>>
							<td><code><?php echo esc_html( $hook['hook'] ); ?></code></td>
							<td><?php self::render_owner( $claim, $names, null !== $claim && isset( $active[ $claim['id'] ] ) && ! $active[ $claim['id'] ], Sediment_Site::is_core( 'cron', $hook['hook'] ) ); ?></td>
							<td>
								<?php
								if ( '' === $hook['schedule'] ) {
									esc_html_e( 'Once', 'sediment' );
								} else {
									echo esc_html( isset( $schedules[ $hook['schedule'] ]['display'] ) ? $schedules[ $hook['schedule'] ]['display'] : $hook['schedule'] );
								}
								?>
							</td>
							<td class="sdm-num">
								<?php
								echo esc_html(
									$hook['next'] <= time()
										/* translators: %s: time span, e.g. "2 days". */
										? sprintf( __( '%s overdue', 'sediment' ), human_time_diff( $hook['next'] ) )
										/* translators: %s: time span, e.g. "2 days". */
										: sprintf( __( 'in %s', 'sediment' ), human_time_diff( $hook['next'] ) )
								);
								?>
							</td>
							<td>
								<?php if ( $hook['listening'] ) : ?>
									<span class="sdm-fate sdm-fate--removed"><?php esc_html_e( 'Yes', 'sediment' ); ?></span>
								<?php else : ?>
									<span class="sdm-fate sdm-fate--stays"><?php esc_html_e( 'Nothing', 'sediment' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( ! $looked_up ) : ?>
				<p class="sdm-panel__hint">
					<?php
					printf(
						/* translators: %s: link to the Plugins view. */
						esc_html__( '%s to see which plugin each event belongs to.', 'sediment' ),
						'<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Look up your plugins', 'sediment' ) . '</a>'
					);
					?>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * A threshold in decimal kilobytes, the way Site Health counts it
	 * (size_format() would call 800,000 bytes "781 KB").
	 *
	 * @param int $bytes Size in bytes.
	 * @return string
	 */
	private static function kb( $bytes ) {
		/* translators: %s: a number of kilobytes. */
		return sprintf( __( '%s KB', 'sediment' ), number_format_i18n( $bytes / 1000 ) );
	}

	/**
	 * Who stores what, as far as this site's scans and lookups can tell. Themes
	 * and must-use plugins count too: a name two of them could own is nobody's.
	 *
	 * @param array<int, array<string, mixed>>    $described Everything installed, from describe().
	 * @param array<string, array<string, mixed>> $cache     Looked-up Index entries by slug.
	 * @return array<string, mixed> From Sediment_Site::owners().
	 */
	private static function owners( array $described, array $cache ) {
		foreach ( $described as $plugin ) {
			if ( 'site' === $plugin['source'] ) {
				$cache[ $plugin['owner'] ] = $plugin['entry'];
			}
		}

		return Sediment_Site::owners( $cache );
	}

	/**
	 * The plugin a row belongs to, or WordPress, or that nobody knows.
	 *
	 * @param array<string, mixed>|null $claim    From Sediment_Site::owner().
	 * @param array<string, string>     $names    Names by owner.
	 * @param bool                      $inactive Whether the owner is installed but inactive.
	 * @param bool                      $core     Whether the row is WordPress's own.
	 * @return void
	 */
	private static function render_owner( $claim, array $names, $inactive = false, $core = false ) {
		if ( null === $claim ) {
			echo '<span class="sdm-owner-none">' . ( $core ? 'WordPress' : esc_html__( 'Not known', 'sediment' ) ) . '</span>';
			return;
		}
		$name = isset( $names[ $claim['id'] ] ) ? $names[ $claim['id'] ] : $claim['id'];
		if ( false === strpos( $claim['id'], ':' ) ) {
			echo '<a href="' . esc_url( self::url() . '#sdm-' . $claim['id'] ) . '">' . esc_html( $name ) . '</a>';
		} else {
			echo esc_html( $name ); // A theme or a single-file plugin, which has no anchor to link to.
		}
		if ( $inactive ) {
			echo ' <span class="sdm-tag">' . esc_html__( 'Inactive', 'sediment' ) . '</span>';
		}
		if ( '' !== $claim['likely'] ) {
			echo ' <span class="sdm-tag sdm-tag--likely">' . esc_html__( 'Likely', 'sediment' ) . '</span>';
			echo '<span class="sdm-proof">' . esc_html( self::reason( $claim ) ) . '</span>';
		}
	}

	/**
	 * What makes an owner likely, in words.
	 *
	 * @param array<string, mixed> $claim From Sediment_Site::owner().
	 * @return string
	 */
	private static function reason( array $claim ) {
		if ( 'setting' === $claim['likely'] ) {
			return __( 'registered as one of its settings', 'sediment' );
		}
		if ( 'prefix' === $claim['likely'] ) {
			/* translators: %s: the fixed start of a name. */
			return sprintf( __( 'its code builds names starting with %s', 'sediment' ), $claim['start'] );
		}

		/* translators: 1: the first words of a name, such as "acme shop", 2: a number of names. */
		return sprintf( __( 'shares "%1$s" with %2$s names in its code', 'sediment' ), trim( str_replace( '_', ' ', $claim['start'] ) ), number_format_i18n( $claim['count'] ) );
	}

	/**
	 * Names in the database that are likely a plugin's, apart from what its
	 * code proves and never counted with it.
	 *
	 * @param array<int, array<string, mixed>> $likely From Sediment_Site::likely().
	 * @return void
	 */
	private static function render_likely( array $likely ) {
		$labels = self::group_labels();
		?>
		<div class="sdm-likely">
			<h4><?php esc_html_e( 'Likely stored by it too', 'sediment' ); ?></h4>
			<p><?php esc_html_e( 'These are in your database, but no line of its code proves that it stores them, so this is an inference. They are left out of the counts and the grade. An add-on that borrows its name can end up here.', 'sediment' ); ?></p>
			<table class="sdm-items sdm-items--compact">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'What', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Name', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Why', 'sediment' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $likely as $row ) : ?>
					<tr data-sdm-item="likely here">
						<td><?php echo esc_html( isset( $labels[ $row['group'] ] ) ? $labels[ $row['group'] ] : $row['group'] ); ?></td>
						<td><code><?php echo esc_html( $row['key'] ); ?></code></td>
						<td><?php echo esc_html( self::reason( $row['claim'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * The Sediment mark: a drilled core, cut to show its layers, with one
	 * grain still settling. The same drawing as assets/icon.svg.
	 *
	 * @param string $class CSS class for the element.
	 * @param int    $size  Width and height in pixels.
	 * @return void
	 */
	private static function mark( $class, $size ) {
		?>
		<svg class="<?php echo esc_attr( $class ); ?>" viewBox="0 0 64 64" width="<?php echo (int) $size; ?>" height="<?php echo (int) $size; ?>" aria-hidden="true" focusable="false">
			<rect width="64" height="64" rx="14" fill="#1D1915"/>
			<path d="M20 21V18a12 12 0 0 1 24 0z" fill="#EDE4D3"/>
			<path d="M20 23.5l24-3V30l-24 3z" fill="#D4AE74"/>
			<path d="M20 35.5l24-3V41l-24 3z" fill="#B0703F"/>
			<path d="M20 46.5l24-3V46a12 12 0 0 1-24 0z" fill="#7A5238"/>
			<circle cx="51" cy="10" r="3.2" fill="#D4AE74"/>
		</svg>
		<?php
	}

	/**
	 * The larger drawing for the first visit: strata, and the core drilled
	 * out of them.
	 *
	 * @return void
	 */
	private static function strata() {
		?>
		<svg class="sdm-welcome__art" viewBox="0 0 240 200" aria-hidden="true" focusable="false">
			<rect width="240" height="200" rx="10" fill="#F4EEE2"/>
			<path d="M0 88c30-7 52 4 84-1s58-11 90-5 46 6 66 1v107a10 10 0 0 1-10 10H10a10 10 0 0 1-10-10z" fill="#E3CFA6"/>
			<path d="M0 112c26 4 50-6 80-3s47 8 79 3 52-5 81-1v79a10 10 0 0 1-10 10H10a10 10 0 0 1-10-10z" fill="#D4AE74"/>
			<path d="M0 134c34-4 58 5 92 2s44-7 78-4 44 3 70-1v59a10 10 0 0 1-10 10H10a10 10 0 0 1-10-10z" fill="#B0703F"/>
			<path d="M0 158c22 3 47-4 79-2s55 6 88 3 49-5 73-2v33a10 10 0 0 1-10 10H10a10 10 0 0 1-10-10z" fill="#5C4330"/>
			<path d="M0 181c30 1 62-3 95-2s54 2 84 1 41-1 61 0v9a10 10 0 0 1-10 10H10a10 10 0 0 1-10-10z" fill="#23201C"/>
			<rect x="178" y="84" width="22" height="116" rx="11" fill="#1D1915" opacity=".22"/>
			<g transform="translate(176 18)">
				<rect width="26" height="132" rx="13" fill="#1D1915"/>
				<path d="M3 30V16a10 10 0 0 1 20 0v12z" fill="#EDE4D3"/>
				<path d="M3 40l20-3v26L3 66z" fill="#D4AE74"/>
				<path d="M3 72l20-3v24L3 96z" fill="#B0703F"/>
				<path d="M3 102l20-3v17a10 10 0 0 1-20 0z" fill="#7A5238"/>
			</g>
			<circle cx="140" cy="30" r="4.5" fill="#B0703F"/>
		</svg>
		<?php
	}
}
