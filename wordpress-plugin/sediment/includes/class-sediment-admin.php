<?php
/**
 * The Tools screen.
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
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_lookup' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/sediment.php' ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the Tools screen.
	 *
	 * @return void
	 */
	public static function menu() {
		add_management_page(
			__( 'Plugin Leftovers', 'sediment' ),
			__( 'Plugin Leftovers', 'sediment' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * A link to the screen from the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'View leftovers', 'sediment' ) . '</a>';

		return $links;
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
		Sediment_Index::lookup( array_unique( $slugs ) );

		wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE ) );
		exit;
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
	 * Draw the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$cache = Sediment_Index::cached();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Plugin Leftovers', 'sediment' ); ?></h1>
			<p><?php esc_html_e( 'What each installed plugin writes to your database, and whether it removes it when you delete the plugin. The data comes from the Sediment Index, a static analysis of the most popular plugins on wordpress.org. Every number is a floor: a plugin may write more than the analysis could name.', 'sediment' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<p>
					<?php submit_button( $cache ? __( 'Look up again', 'sediment' ) : __( 'Look up my plugins', 'sediment' ), 'primary', 'submit', false ); ?>
					<span class="description">
						<?php esc_html_e( 'This sends the slug of each installed plugin to raw.githubusercontent.com (GitHub), where the Index is published. Nothing else about your site is sent, and nothing is sent until you click.', 'sediment' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- the privacy disclosure names the host; nothing is loaded from it. ?>
					</span>
				</p>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Plugin', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Grade', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Left behind on delete', 'sediment' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Details', 'sediment' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php
				foreach ( self::installed() as $file => $data ) {
					$slug = Sediment_Index::slug_of( $file );
					self::render_row( $data, null !== $slug && isset( $cache[ $slug ] ) ? $cache[ $slug ] : null, null !== $slug );
				}
				?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * One plugin's row.
	 *
	 * @param array<string, string>     $data      Plugin header data.
	 * @param array<string, mixed>|null $entry     The cached Index entry, if looked up.
	 * @param bool                      $matchable Whether the plugin has a slug to look up.
	 * @return void
	 */
	private static function render_row( array $data, $entry, $matchable ) {
		$installed = isset( $data['Version'] ) ? (string) $data['Version'] : '';
		echo '<tr><td><strong>' . esc_html( $data['Name'] ) . '</strong><br /><span class="description">' . esc_html( $installed ) . '</span></td>';

		if ( ! $matchable ) {
			echo '<td>&mdash;</td><td colspan="2">' . esc_html__( 'This plugin cannot be matched to a wordpress.org slug, so the Index has nothing on it.', 'sediment' ) . '</td></tr>';
			return;
		}
		if ( null === $entry ) {
			echo '<td>&mdash;</td><td colspan="2">' . esc_html__( 'Not looked up yet. Use the button above; a long list is looked up over a few clicks.', 'sediment' ) . '</td></tr>';
			return;
		}
		if ( 'missing' === $entry['status'] ) {
			echo '<td>&mdash;</td><td colspan="2">' . esc_html__( 'Not in the Index. Premium, custom, and less widely used plugins are not covered, so this says nothing about what the plugin leaves behind.', 'sediment' ) . '</td></tr>';
			return;
		}
		if ( 'found' !== $entry['status'] ) {
			echo '<td>&mdash;</td><td colspan="2">' . esc_html__( 'The Index could not be reached. Try again later.', 'sediment' ) . '</td></tr>';
			return;
		}

		$left    = array_values( array_filter( $entry['items'], array( __CLASS__, 'is_left' ) ) );
		$removed = count( $entry['items'] ) - count( $left );

		echo '<td><strong>' . esc_html( $entry['grade'] ) . '</strong></td><td>';
		if ( ! $entry['items'] ) {
			echo esc_html__( 'The analysis found nothing it could name.', 'sediment' );
		} else {
			/* translators: 1: number of items left behind, 2: number removed on uninstall. */
			echo esc_html( sprintf( __( '%1$d left, %2$d removed on uninstall', 'sediment' ), count( $left ), $removed ) );
		}
		if ( '' !== $entry['condition_option'] ) {
			/* translators: %s: the option or constant that switches cleanup on. */
			echo '<br /><span class="description">' . esc_html( sprintf( __( 'Cleanup runs only when %s is set.', 'sediment' ), $entry['condition_option'] ) ) . '</span>';
		}
		if ( '' !== $entry['version'] && $entry['version'] !== $installed ) {
			/* translators: 1: version the Index describes, 2: installed version. */
			echo '<br /><span class="description">' . esc_html( sprintf( __( 'The Index describes version %1$s; you have %2$s.', 'sediment' ), $entry['version'], $installed ) ) . '</span>';
		}
		echo '</td><td>';
		if ( $entry['items'] ) {
			self::render_items( $entry );
		}
		echo '</td></tr>';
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
	 * The item list, folded away until asked for.
	 *
	 * @param array<string, mixed> $entry The cached Index entry.
	 * @return void
	 */
	private static function render_items( array $entry ) {
		$presence = Sediment_Index::presence( $entry['items'] );
		$labels   = array(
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

		echo '<details><summary>' . esc_html__( 'Show', 'sediment' ) . '</summary><table class="widefat"><thead><tr>';
		echo '<th>' . esc_html__( 'Type', 'sediment' ) . '</th><th>' . esc_html__( 'Name', 'sediment' ) . '</th>';
		echo '<th>' . esc_html__( 'Removed on uninstall', 'sediment' ) . '</th><th>' . esc_html__( 'In your database now', 'sediment' ) . '</th></tr></thead><tbody>';

		foreach ( $entry['items'] as $item ) {
			$id    = $item['group'] . ':' . $item['key'];
			$label = isset( $labels[ $item['group'] ] ) ? $labels[ $item['group'] ] : $item['group'];
			$here  = '&mdash;';
			if ( isset( $presence[ $id ] ) ) {
				if ( is_int( $presence[ $id ] ) ) {
					/* translators: %d: number of matching rows. */
					$here = esc_html( sprintf( _n( '%d row', '%d rows', $presence[ $id ], 'sediment' ), $presence[ $id ] ) );
				} else {
					$here = $presence[ $id ] ? esc_html__( 'Yes', 'sediment' ) : esc_html__( 'No', 'sediment' );
				}
			}

			echo '<tr><td>' . esc_html( $label ) . '</td><td><code>' . esc_html( $item['key'] ) . '</code></td>';
			echo '<td>' . ( $item['cleaned'] ? esc_html__( 'Yes', 'sediment' ) : esc_html__( 'No', 'sediment' ) ) . '</td>';
			echo '<td>' . $here . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}

		echo '</tbody></table>';
		/* translators: %d: percentage of the plugin's write calls the analysis could name. */
		echo '<p class="description">' . esc_html( sprintf( __( 'The analysis named %d%% of the places this plugin writes data.', 'sediment' ), (int) round( $entry['resolution_rate'] * 100 ) ) ) . '</p>';
		echo '</details>';
	}
}
