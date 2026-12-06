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
		add_filter( 'plugin_action_links_' . plugin_basename( SEDIMENT_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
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
	 * On the Plugins screen, under each plugin already looked up, a line
	 * saying what deleting it would leave: the moment someone needs to know.
	 *
	 * @param string[] $meta        Existing row meta.
	 * @param string   $plugin_file Plugin path relative to the plugins directory.
	 * @return string[]
	 */
	public static function row_meta( $meta, $plugin_file ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $meta;
		}
		$slug  = Sediment_Index::slug_of( $plugin_file );
		$cache = null !== $slug ? Sediment_Index::cached() : array();
		if ( null === $slug || ! isset( $cache[ $slug ]['status'] ) || 'found' !== $cache[ $slug ]['status'] ) {
			return $meta;
		}

		$left = count( array_filter( $cache[ $slug ]['items'], array( __CLASS__, 'is_left' ) ) );
		$text = $left
			/* translators: %s: number of things left in the database. */
			? sprintf( _n( 'Leaves %s thing behind when deleted', 'Leaves %s things behind when deleted', $left, 'sediment' ), number_format_i18n( $left ) )
			: __( 'Leaves nothing behind that Sediment can name', 'sediment' );

		$meta[] = '<a href="' . esc_url( self::url() . '#sdm-' . $slug ) . '">' . esc_html( $text ) . '</a>';

		return $meta;
	}

	/**
	 * Add Sediment's check to Site Health once the site has been looked up.
	 *
	 * @param array<string, mixed> $tests Site Health tests.
	 * @return array<string, mixed>
	 */
	public static function health_tests( $tests ) {
		if ( Sediment_Index::cached() ) {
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
	 * Everything the screen shows about one installed plugin.
	 *
	 * @param string                    $file  Plugin path relative to the plugins directory.
	 * @param array<string, string>     $data  Plugin header data.
	 * @param array<string, mixed>|null $entry The cached Index entry, if any.
	 * @return array<string, mixed>
	 */
	private static function describe( $file, array $data, $entry ) {
		$plugin = array(
			'slug'     => Sediment_Index::slug_of( $file ),
			'name'     => isset( $data['Name'] ) ? (string) $data['Name'] : $file,
			'version'  => isset( $data['Version'] ) ? (string) $data['Version'] : '',
			'active'   => is_plugin_active( $file ),
			'state'    => 'unmatched',
			'entry'    => $entry,
			'left'     => 0,
			'removed'  => 0,
			'present'  => 0,
			'autoload' => 0,
			'layers'   => array(),
			'presence' => array(),
		);
		if ( null === $plugin['slug'] ) {
			return $plugin;
		}
		if ( null === $entry ) {
			$plugin['state'] = 'pending';
			return $plugin;
		}
		$plugin['state'] = $entry['status'];
		if ( 'found' !== $entry['status'] ) {
			return $plugin;
		}

		foreach ( $entry['items'] as $item ) {
			if ( self::is_left( $item ) ) {
				$layer                      = isset( self::LAYERS[ $item['group'] ] ) ? self::LAYERS[ $item['group'] ] : 'files';
				$plugin['layers'][ $layer ] = ( isset( $plugin['layers'][ $layer ] ) ? $plugin['layers'][ $layer ] : 0 ) + 1;
				++$plugin['left'];
			} else {
				++$plugin['removed'];
			}
		}

		$autoload           = 0;
		$plugin['presence'] = Sediment_Index::presence( $entry['items'], $autoload );
		$plugin['autoload'] = $autoload;
		foreach ( $plugin['presence'] as $here ) {
			$plugin['present'] += is_int( $here ) ? $here : (int) $here;
		}

		return $plugin;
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
		$view = isset( $_GET['view'] ) && 'database' === sanitize_key( wp_unslash( $_GET['view'] ) ) ? 'database' : 'plugins';

		$cache   = Sediment_Index::cached();
		$plugins = array();
		foreach ( self::installed() as $file => $data ) {
			$slug      = Sediment_Index::slug_of( $file );
			$plugins[] = self::describe( $file, $data, null !== $slug && isset( $cache[ $slug ] ) ? $cache[ $slug ] : null );
		}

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
			if ( isset( $plugin['entry']['checked'] ) ) {
				$totals['checked'] = max( $totals['checked'], (int) $plugin['entry']['checked'] );
			}
		}
		?>
		<div class="wrap sdm">
			<?php self::render_hero( $totals, (bool) $cache ); ?>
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
			</nav>

			<?php
			if ( 'database' === $view ) {
				self::render_database( $plugins, $cache, $totals['autoload'] );
			} elseif ( ! $cache ) {
				self::render_welcome();
			} else {
				self::render_list( $plugins, $totals['deepest'] );
			}
			?>

			<footer class="sdm-foot">
				<?php self::mark( 'sdm-foot__mark', 24 ); ?>
				<p>
					<?php
					printf(
						/* translators: 1: link to the Sediment Index, 2: link to how grades work. */
						esc_html__( 'Data from the %1$s, an open dataset made by reading each plugin\'s source code. Counts are a floor: a plugin may store more than the analysis could name. %2$s', 'sediment' ),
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
	 * @param bool                 $looked_up Whether any lookup has run.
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
				<?php if ( $looked_up ) : ?>
					<div class="sdm-hero__action">
						<?php self::render_lookup_form( __( 'Look up again', 'sediment' ), 'sdm-lookup--hero' ); ?>
						<?php if ( $totals['checked'] ) : ?>
							<p class="sdm-hero__when">
								<?php
								/* translators: %s: time since the last lookup, e.g. "3 hours". */
								echo esc_html( sprintf( __( 'Last looked up %s ago', 'sediment' ), human_time_diff( $totals['checked'] ) ) );
								?>
							</p>
						<?php endif; ?>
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
						<dt><?php esc_html_e( 'Plugins in the Index', 'sediment' ); ?></dt>
						<dd>
							<?php
							/* translators: 1: plugins found in the Index, 2: plugins installed. */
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
		if ( ! isset( $_GET['looked-up'] ) ) {
			return;
		}
		$done      = absint( wp_unslash( $_GET['looked-up'] ) );
		$remaining = isset( $_GET['remaining'] ) ? absint( wp_unslash( $_GET['remaining'] ) ) : 0;
		// phpcs:enable

		if ( $remaining ) {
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
			<button type="submit" class="button button-primary sdm-lookup__button"><?php echo esc_html( $label ); ?></button>
			<p class="sdm-lookup__privacy">
				<?php esc_html_e( 'Sends each plugin\'s folder name to raw.githubusercontent.com, where the Index is published. Nothing else leaves your site, and nothing is sent until you click.', 'sediment' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the privacy disclosure names the host; nothing is loaded from it. ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Before the first lookup.
	 *
	 * @return void
	 */
	private static function render_welcome() {
		?>
		<section class="sdm-welcome">
			<?php self::strata(); ?>
			<div class="sdm-welcome__body">
				<h2><?php esc_html_e( 'What will your plugins leave behind?', 'sediment' ); ?></h2>
				<p><?php esc_html_e( 'Most plugins store settings, tables, scheduled tasks and metadata as they run. Far fewer remove them when you delete the plugin, so they build up for years: autoloaded on every page, firing cron hooks that no longer exist, filling tables nobody reads.', 'sediment' ); ?></p>
				<p><?php esc_html_e( 'Look up your installed plugins to see, for each one, what it stores, what it cleans up, and what is sitting in this database right now.', 'sediment' ); ?></p>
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
	 * One plugin.
	 *
	 * @param array<string, mixed> $plugin  A described plugin.
	 * @param int                  $deepest The largest footprint on the site.
	 * @return void
	 */
	private static function render_plugin( array $plugin, $deepest ) {
		$entry = $plugin['entry'];
		$found = 'found' === $plugin['state'];
		?>
		<li class="sdm-plugin sdm-plugin--<?php echo esc_attr( $plugin['state'] ); ?>"
			<?php echo $plugin['slug'] ? 'id="' . esc_attr( 'sdm-' . $plugin['slug'] ) . '"' : ''; ?>
			data-name="<?php echo esc_attr( strtolower( $plugin['name'] ) ); ?>"
			data-left="<?php echo esc_attr( $found ? $plugin['left'] : -1 ); ?>"
			data-autoload="<?php echo esc_attr( $plugin['autoload'] ); ?>"
			data-active="<?php echo $plugin['active'] ? '1' : '0'; ?>">
			<div class="sdm-plugin__grade">
				<?php if ( $found ) : ?>
					<span class="sdm-grade sdm-grade--<?php echo esc_attr( strtolower( $entry['grade'] ) ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Grade', 'sediment' ); ?></span>
						<?php echo esc_html( $entry['grade'] ); ?>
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
				} else {
					echo '<p class="sdm-plugin__status">' . esc_html( self::status_text( $plugin['state'] ) ) . '</p>';
				}
				?>
			</div>

			<?php if ( $found && $plugin['autoload'] ) : ?>
				<p class="sdm-plugin__weight" title="<?php esc_attr_e( 'Size of this plugin\'s options that WordPress loads on every request', 'sediment' ); ?>">
					<span class="sdm-plugin__weight-n"><?php echo esc_html( size_format( $plugin['autoload'], 1 ) ); ?></span>
					<?php esc_html_e( 'per request', 'sediment' ); ?>
				</p>
			<?php endif; ?>

			<?php if ( $found && $entry['items'] ) : ?>
				<details class="sdm-plugin__details">
					<summary>
						<?php
						/* translators: %s: number of items the analysis found. */
						echo esc_html( sprintf( _n( 'Show %s item', 'Show all %s items', count( $entry['items'] ), 'sediment' ), number_format_i18n( count( $entry['items'] ) ) ) );
						?>
					</summary>
					<?php self::render_items( $plugin ); ?>
				</details>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * Why a plugin has no figures.
	 *
	 * @param string $state The plugin's lookup state.
	 * @return string
	 */
	private static function status_text( $state ) {
		switch ( $state ) {
			case 'missing':
				return __( 'Not in the Index. Premium, custom and less widely used plugins are not covered, so this says nothing either way about what it leaves behind.', 'sediment' );
			case 'error':
				return __( 'The Index could not be reached for this plugin. Try the lookup again later.', 'sediment' );
			case 'pending':
				return __( 'Not looked up yet. A long list is looked up over a few runs; press the button again to continue.', 'sediment' );
			default:
				return __( 'This plugin cannot be matched to a wordpress.org slug, so the Index has nothing on it.', 'sediment' );
		}
	}

	/**
	 * The plugin's own core sample: what stays, by layer, then what is
	 * removed, drawn to one scale for every plugin on the site so the bars
	 * can be compared.
	 *
	 * @param array<string, mixed> $plugin  A described plugin.
	 * @param int                  $deepest The largest footprint on the site.
	 * @return void
	 */
	private static function render_bar( array $plugin, $deepest ) {
		$total = $plugin['left'] + $plugin['removed'];
		if ( ! $total ) {
			return;
		}
		$labels = self::layer_labels();
		$width  = max( 6, round( 100 * $total / $deepest, 1 ) );

		echo '<div class="sdm-bar" style="--sdm-width:' . esc_attr( $width ) . '%" aria-hidden="true">';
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
			$parts[] = __( 'The analysis found nothing this plugin stores.', 'sediment' );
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
		if ( '' !== $entry['version'] && $entry['version'] !== $plugin['version'] ) {
			/* translators: 1: version the Index describes, 2: installed version. */
			$notes[] = sprintf( __( 'Based on version %1$s; you have %2$s.', 'sediment' ), $entry['version'], $plugin['version'] );
		}
		if ( $entry['resolution_rate'] < 0.6 ) {
			/* translators: %d: percentage of write calls the analysis could name. */
			$notes[] = sprintf( __( 'Only %d%% of what it writes could be named, so expect more than this.', 'sediment' ), (int) round( $entry['resolution_rate'] * 100 ) );
		}
		foreach ( $notes as $note ) {
			echo '<p class="sdm-plugin__note">' . esc_html( $note ) . '</p>';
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
	 * The item list, grouped by layer, stays first.
	 *
	 * @param array<string, mixed> $plugin A described plugin.
	 * @return void
	 */
	private static function render_items( array $plugin ) {
		$labels = self::group_labels();
		$items  = $plugin['entry']['items'];
		usort(
			$items,
			static function ( $a, $b ) {
				return array( (int) $a['cleaned'], $a['group'], $a['key'] ) <=> array( (int) $b['cleaned'], $b['group'], $b['key'] );
			}
		);
		?>
		<table class="sdm-items">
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
				$here = isset( $plugin['presence'][ $id ] ) ? $plugin['presence'][ $id ] : null;
				?>
				<tr>
					<td>
						<span class="sdm-swatch sdm-layer--<?php echo esc_attr( isset( self::LAYERS[ $item['group'] ] ) ? self::LAYERS[ $item['group'] ] : 'files' ); ?>" aria-hidden="true"></span>
						<?php echo esc_html( isset( $labels[ $item['group'] ] ) ? $labels[ $item['group'] ] : $item['group'] ); ?>
					</td>
					<td><code><?php echo esc_html( $item['key'] ); ?></code></td>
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
	 * @param array<int, array<string, mixed>>    $plugins  Described plugins.
	 * @param array<string, array<string, mixed>> $cache    Looked-up Index entries by slug.
	 * @param array{count: int, bytes: int}       $autoload The site's autoload total.
	 * @return void
	 */
	private static function render_database( array $plugins, array $cache, array $autoload ) {
		$owners = Sediment_Site::owners( $cache );
		$names  = array();
		$active = array();
		foreach ( $plugins as $plugin ) {
			if ( null !== $plugin['slug'] ) {
				$names[ $plugin['slug'] ]  = $plugin['name'];
				$active[ $plugin['slug'] ] = $plugin['active'];
			}
		}
		?>
		<div class="sdm-panels">
			<?php
			self::render_autoload( $plugins, $owners, $names, $autoload, (bool) $cache );
			self::render_schedule( $owners, $names, $active, (bool) $cache );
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
									<td><?php self::render_owner( Sediment_Site::owner( $owners, 'options', $option['name'] ), $names ); ?></td>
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
						<?php $slug = Sediment_Site::owner( $owners, 'cron', $hook['hook'] ); ?>
						<tr<?php echo $hook['listening'] ? '' : ' class="sdm-row--silent"'; ?>>
							<td><code><?php echo esc_html( $hook['hook'] ); ?></code></td>
							<td><?php self::render_owner( $slug, $names, null !== $slug && isset( $active[ $slug ] ) && ! $active[ $slug ] ); ?></td>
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
	 * The plugin a row belongs to, or a dash.
	 *
	 * @param string|null           $slug     The owner's slug.
	 * @param array<string, string> $names    Plugin names by slug.
	 * @param bool                  $inactive Whether the owner is installed but inactive.
	 * @return void
	 */
	private static function render_owner( $slug, array $names, $inactive = false ) {
		if ( null === $slug ) {
			echo '<span class="sdm-here--na">&ndash;</span>';
			return;
		}
		echo '<a href="' . esc_url( self::url() . '#sdm-' . $slug ) . '">' . esc_html( isset( $names[ $slug ] ) ? $names[ $slug ] : $slug ) . '</a>';
		if ( $inactive ) {
			echo ' <span class="sdm-tag">' . esc_html__( 'Inactive', 'sediment' ) . '</span>';
		}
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
