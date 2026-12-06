<?php
/**
 * The Tools screen and the notes on the Plugins screen.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Plugin Leftovers: every installed plugin with what the Index says it
 * leaves behind, and which of those rows are in this database right now.
 */
class Sediment_Admin {

	const PAGE       = 'sediment';
	const CAPABILITY = 'activate_plugins';
	const ACTION     = 'sediment_lookup';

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
	}

	/**
	 * Add the Tools screen.
	 *
	 * @return void
	 */
	public static function menu() {
		self::$hook = (string) add_management_page(
			__( 'Plugin Leftovers', 'sediment' ),
			__( 'Plugin Leftovers', 'sediment' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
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
		$links[] = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'View leftovers', 'sediment' ) . '</a>';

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
	 * The screen's address.
	 *
	 * @return string
	 */
	private static function url() {
		return admin_url( 'tools.php?page=' . self::PAGE );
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
	 * Everything the screen shows about one installed plugin.
	 *
	 * @param string                    $file  Plugin path relative to the plugins directory.
	 * @param array<string, string>     $data  Plugin header data.
	 * @param array<string, mixed>|null $entry The cached Index entry, if any.
	 * @return array<string, mixed>
	 */
	private static function describe( $file, array $data, $entry ) {
		$plugin = array(
			'slug'      => Sediment_Index::slug_of( $file ),
			'name'      => isset( $data['Name'] ) ? (string) $data['Name'] : $file,
			'version'   => isset( $data['Version'] ) ? (string) $data['Version'] : '',
			'active'    => is_plugin_active( $file ),
			'state'     => 'unmatched',
			'entry'     => $entry,
			'left'      => 0,
			'removed'   => 0,
			'present'   => 0,
			'layers'    => array(),
			'presence'  => array(),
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
				$layer                        = isset( self::LAYERS[ $item['group'] ] ) ? self::LAYERS[ $item['group'] ] : 'files';
				$plugin['layers'][ $layer ]   = ( isset( $plugin['layers'][ $layer ] ) ? $plugin['layers'][ $layer ] : 0 ) + 1;
				++$plugin['left'];
			} else {
				++$plugin['removed'];
			}
		}

		$plugin['presence'] = Sediment_Index::presence( $entry['items'] );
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
		);
		foreach ( $plugins as $plugin ) {
			$totals['left']    += $plugin['left'];
			$totals['removed'] += $plugin['removed'];
			$totals['present'] += $plugin['present'];
			foreach ( $plugin['layers'] as $layer => $count ) {
				$totals['layers'][ $layer ] = ( isset( $totals['layers'][ $layer ] ) ? $totals['layers'][ $layer ] : 0 ) + $count;
			}
			$totals['deepest']  = max( $totals['deepest'], $plugin['left'] + $plugin['removed'] );
			if ( isset( $totals[ $plugin['state'] ] ) ) {
				++$totals[ $plugin['state'] ];
			}
			if ( isset( $plugin['entry']['checked'] ) ) {
				$totals['checked'] = max( $totals['checked'], (int) $plugin['entry']['checked'] );
			}
		}
		?>
		<div class="wrap sdm">
			<header class="sdm-head">
				<?php self::mark( 'sdm-head__mark' ); ?>
				<div class="sdm-head__text">
					<h1><?php esc_html_e( 'Plugin Leftovers', 'sediment' ); ?></h1>
					<p><?php esc_html_e( 'Deleting a plugin removes its files. This is what it leaves in your database.', 'sediment' ); ?></p>
				</div>
			</header>
			<hr class="wp-header-end" />

			<?php self::render_notice(); ?>

			<?php if ( ! $cache ) : ?>
				<?php self::render_welcome(); ?>
			<?php else : ?>
				<?php self::render_summary( $totals ); ?>
				<?php self::render_list( $plugins, $totals['deepest'] ); ?>
			<?php endif; ?>

			<footer class="sdm-foot">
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
	 * @return void
	 */
	private static function render_lookup_form( $label ) {
		?>
		<form class="sdm-lookup" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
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
	 * The figures for the whole site, and the legend for the layer bars.
	 *
	 * @param array<string, int> $totals Sums over every plugin.
	 * @return void
	 */
	private static function render_summary( array $totals ) {
		?>
		<section class="sdm-summary" aria-label="<?php esc_attr_e( 'Summary', 'sediment' ); ?>">
			<?php self::render_core( $totals ); ?>
			<dl class="sdm-figures">
				<div class="sdm-figure sdm-figure--left">
					<dt><?php esc_html_e( 'Left behind', 'sediment' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $totals['left'] ) ); ?></dd>
				</div>
				<div class="sdm-figure sdm-figure--removed">
					<dt><?php esc_html_e( 'Cleaned up', 'sediment' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $totals['removed'] ) ); ?></dd>
				</div>
				<div class="sdm-figure">
					<dt><?php esc_html_e( 'Rows in your database now', 'sediment' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $totals['present'] ) ); ?></dd>
				</div>
				<div class="sdm-figure sdm-figure--quiet">
					<dt><?php esc_html_e( 'Plugins in the Index', 'sediment' ); ?></dt>
					<dd>
						<?php
						/* translators: 1: plugins found in the Index, 2: plugins installed. */
						echo esc_html( sprintf( __( '%1$s of %2$s', 'sediment' ), number_format_i18n( $totals['found'] ), number_format_i18n( $totals['plugins'] ) ) );
						?>
					</dd>
				</div>
			</dl>

			<div class="sdm-summary__side">
				<?php self::render_lookup_form( __( 'Look up again', 'sediment' ) ); ?>
				<?php if ( $totals['checked'] ) : ?>
					<p class="sdm-summary__when">
						<?php
						/* translators: %s: time since the last lookup, e.g. "3 hours". */
						echo esc_html( sprintf( __( 'Last looked up %s ago.', 'sediment' ), human_time_diff( $totals['checked'] ) ) );
						?>
					</p>
				<?php endif; ?>
			</div>

			<ul class="sdm-legend" aria-label="<?php esc_attr_e( 'Legend', 'sediment' ); ?>">
				<?php foreach ( self::layer_labels() as $layer => $label ) : ?>
					<li><span class="sdm-swatch sdm-layer--<?php echo esc_attr( $layer ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></li>
				<?php endforeach; ?>
				<li><span class="sdm-swatch sdm-layer--removed" aria-hidden="true"></span><?php esc_html_e( 'Removed on uninstall', 'sediment' ); ?></li>
			</ul>
		</section>
		<?php
	}

	/**
	 * The whole site's leftovers as one drilled core: what stays, by layer,
	 * oldest-looking at the bottom. Decorative; the figures beside it carry
	 * the same information as text.
	 *
	 * @param array<string, mixed> $totals Sums over every plugin.
	 * @return void
	 */
	private static function render_core( array $totals ) {
		?>
		<figure class="sdm-core" aria-hidden="true">
			<div class="sdm-core__column">
				<?php
				// Bottom to top: the heavy, dark layers settle lowest.
				foreach ( array( 'tables', 'meta', 'structure', 'schedule', 'files', 'options', 'transients' ) as $layer ) {
					if ( ! empty( $totals['layers'][ $layer ] ) ) {
						printf( '<span class="sdm-layer--%1$s" style="flex-grow:%2$d"></span>', esc_attr( $layer ), (int) $totals['layers'][ $layer ] );
					}
				}
				?>
			</div>
			<figcaption><?php esc_html_e( 'Core sample', 'sediment' ); ?></figcaption>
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
	 * The core sample: what stays, by layer, then what is removed, drawn to
	 * one scale for every plugin on the site so the bars can be compared.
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
	 * The item list, grouped by layer, stays first.
	 *
	 * @param array<string, mixed> $plugin A described plugin.
	 * @return void
	 */
	private static function render_items( array $plugin ) {
		$entry  = $plugin['entry'];
		$labels = array(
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

		$items = $entry['items'];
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
							echo '<span class="sdm-here--na" title="' . esc_attr__( 'Only options and tables are checked.', 'sediment' ) . '">&ndash;</span>';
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
	 * The Sediment mark: strata, with one grain still settling.
	 *
	 * @param string $class CSS class for the element.
	 * @return void
	 */
	private static function mark( $class ) {
		?>
		<svg class="<?php echo esc_attr( $class ); ?>" viewBox="0 0 64 64" width="40" height="40" aria-hidden="true" focusable="false">
			<rect width="64" height="64" fill="#EDE4D3"/>
			<path d="M0 27c9-3 16 1 25-1s19-5 39-1v39H0z" fill="#D4AE74"/>
			<path d="M0 38c12 2 21-3 33-1s20 3 31 0v27H0z" fill="#B0703F"/>
			<path d="M0 49c10-2 19 2 30 1s22-4 34-1v16H0z" fill="#5C4330"/>
			<path d="M0 58c14 1 26-2 40-1s17 1 24 0v7H0z" fill="#23201C"/>
			<circle cx="44" cy="13" r="3.5" fill="#5C4330"/>
		</svg>
		<?php
	}

	/**
	 * The larger strata drawing for the first visit.
	 *
	 * @return void
	 */
	private static function strata() {
		?>
		<svg class="sdm-welcome__art" viewBox="0 0 240 200" aria-hidden="true" focusable="false">
			<rect width="240" height="200" fill="#F4EEE2"/>
			<circle cx="152" cy="34" r="5" fill="#5C4330"/>
			<circle cx="118" cy="58" r="3.5" fill="#B0703F"/>
			<circle cx="176" cy="66" r="2.5" fill="#9C8A70"/>
			<path d="M0 88c30-7 52 4 84-1s58-11 90-5 46 6 66 1v117H0z" fill="#E3CFA6"/>
			<path d="M0 112c26 4 50-6 80-3s47 8 79 3 52-5 81-1v89H0z" fill="#D4AE74"/>
			<path d="M0 134c34-4 58 5 92 2s44-7 78-4 44 3 70-1v69H0z" fill="#B0703F"/>
			<path d="M0 158c22 3 47-4 79-2s55 6 88 3 49-5 73-2v43H0z" fill="#5C4330"/>
			<path d="M0 181c30 1 62-3 95-2s54 2 84 1 41-1 61 0v20H0z" fill="#23201C"/>
			<g fill="#F4EEE2" opacity=".55">
				<circle cx="38" cy="122" r="1.6"/><circle cx="140" cy="146" r="1.4"/><circle cx="196" cy="125" r="1.8"/>
				<circle cx="70" cy="168" r="1.3"/><circle cx="212" cy="170" r="1.5"/><circle cx="108" cy="99" r="1.2"/>
			</g>
		</svg>
		<?php
	}
}
