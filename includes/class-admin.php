<?php
/**
 * Tools → Housekeeper screen.
 *
 * @package WP_Housekeeper
 */

namespace WP_Housekeeper;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen: switch rules on/off, preview, run now, see the last run.
 */
class Admin {

	const PAGE           = 'wp-housekeeper';
	const PREVIEW_OPTION = 'wp_housekeeper_preview';

	/**
	 * Seconds the preview may take in the browser; larger sites should use WP-CLI.
	 */
	const PREVIEW_BUDGET = 15;

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( is_multisite() ) {
			add_action( 'admin_notices', array( __CLASS__, 'multisite_notice' ) );
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_wp_housekeeper_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_wp_housekeeper_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_wp_housekeeper_run', array( __CLASS__, 'handle_run' ) );
		add_action( 'admin_notices', array( __CLASS__, 'review_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Adds the Tools submenu.
	 */
	public static function menu() {
		add_management_page(
			__( 'Housekeeper', 'wp-housekeeper' ),
			__( 'Housekeeper', 'wp-housekeeper' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'wp-housekeeper' ) . '</a>' );
		return $links;
	}

	/**
	 * URL of the screen.
	 *
	 * @param array $args Extra query args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * On the Plugins screen, until the rules have been reviewed once.
	 */
	public static function review_notice() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'manage_options' ) || Plugin::is_configured() ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'WP Housekeeper deletes nothing until you have reviewed and saved its settings.', 'wp-housekeeper' ),
			esc_url( self::url() ),
			esc_html__( 'Review the rules and member roles, and preview what they would remove.', 'wp-housekeeper' )
		);
	}

	/**
	 * Multisite isn't supported.
	 */
	public static function multisite_notice() {
		if ( current_user_can( 'manage_network_plugins' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'WP Housekeeper supports single-site installs only and does nothing on multisite.', 'wp-housekeeper' ) . '</p></div>';
		}
	}

	/**
	 * Checks capability and nonce for a form post.
	 *
	 * @param string $action Nonce action.
	 */
	private static function verify( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wp-housekeeper' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Saves the rule switches.
	 */
	public static function handle_save() {
		self::verify( 'wp_housekeeper_save' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- nonce checked in verify(); only the keys are used, compared with registered rule IDs.
		$posted  = isset( $_POST['rules'] ) ? (array) wp_unslash( $_POST['rules'] ) : array();
		$enabled = array();
		foreach ( Rules::all() as $id => $rule ) {
			if ( $rule->is_available() ) { // Unavailable rules have a disabled checkbox: keep their setting.
				$enabled[ $id ] = isset( $posted[ $id ] );
			}
		}
		Rules::save_enabled( $enabled );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in verify(); role names are then checked against registered roles.
		$roles = isset( $_POST['member_roles'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['member_roles'] ) ) : array();
		Rules::save_member_roles( $roles );
		wp_safe_redirect( self::url( array( 'message' => 'saved' ) ) );
		exit;
	}

	/**
	 * Dry run of every available rule.
	 */
	public static function handle_preview() {
		self::verify( 'wp_housekeeper_preview' );
		$rules = array_filter(
			Rules::all(),
			function ( $rule ) {
				return $rule->is_available();
			}
		);
		$state = Runner::run( Runner::new_state( $rules, true, 'admin' ), self::PREVIEW_BUDGET );
		update_option( self::PREVIEW_OPTION, $state, false );
		wp_safe_redirect( self::url( array( 'message' => 'previewed' ) ) );
		exit;
	}

	/**
	 * Runs (or continues) the cleanup now.
	 */
	public static function handle_run() {
		self::verify( 'wp_housekeeper_run' );
		$state = Plugin::scheduled_run( 'admin' );
		if ( false === $state ) {
			$message = 'configure';
		} elseif ( null === $state ) {
			$message = 'locked';
		} elseif ( ! empty( $state['error'] ) ) {
			$message = 'error';
		} else {
			$message = $state['complete'] ? 'ran' : 'continuing';
		}
		delete_option( self::PREVIEW_OPTION );
		wp_safe_redirect( self::url( array( 'message' => $message ) ) );
		exit;
	}

	/**
	 * Renders the screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		Plugin::ensure_scheduled();

		$rules    = Rules::all();
		$preview  = get_option( self::PREVIEW_OPTION );
		$last     = get_option( Plugin::LAST_RUN_OPTION );
		$current  = get_option( Plugin::STATE_OPTION );
		$next     = wp_next_scheduled( Plugin::DAILY_HOOK );
		$messages = array(
			'saved'      => __( 'Settings saved.', 'wp-housekeeper' ),
			'previewed'  => __( 'Preview done: nothing was deleted.', 'wp-housekeeper' ),
			'ran'        => __( 'Cleanup finished.', 'wp-housekeeper' ),
			'continuing' => __( 'Cleanup started. It continues in the background, a batch every minute, until done.', 'wp-housekeeper' ),
			'locked'     => __( 'A cleanup is already running. Try again in a minute.', 'wp-housekeeper' ),
			'configure'  => __( 'Save the settings once before running: nothing is deleted until then.', 'wp-housekeeper' ),
			'error'      => __( 'The cleanup hit a database error and stopped. It retries in a minute; rows deleted so far stay deleted.', 'wp-housekeeper' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$message = isset( $_GET['message'] ) ? sanitize_key( $_GET['message'] ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Housekeeper', 'wp-housekeeper' ); ?></h1>

			<?php if ( isset( $messages[ $message ] ) ) : ?>
				<div class="notice notice-<?php echo in_array( $message, array( 'locked', 'configure', 'error' ), true ) ? 'warning' : 'success'; ?> is-dismissible"><p><?php echo esc_html( $messages[ $message ] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! Plugin::is_configured() ) : ?>
				<div class="notice notice-info inline"><p><strong><?php esc_html_e( 'Nothing is deleted until you save these settings once.', 'wp-housekeeper' ); ?></strong> <?php esc_html_e( 'Check the rules and member roles, use Preview to see what each rule would remove, then Save.', 'wp-housekeeper' ); ?></p></div>
			<?php endif; ?>

			<p><?php esc_html_e( 'Removes database rows that only repeat WordPress defaults or can never be used again. Each rule says what it removes and why that is safe. Take a backup before the first run on a large site.', 'wp-housekeeper' ); ?></p>

			<p>
				<?php
				if ( $next ) {
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Next scheduled run: %s.', 'wp-housekeeper' ), self::date( $next ) ) );
				}
				if ( is_array( $current ) ) {
					echo ' <strong>' . esc_html__( 'A run is in progress and continues every minute.', 'wp-housekeeper' ) . '</strong>';
				}
				?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wp_housekeeper_save">
				<?php wp_nonce_field( 'wp_housekeeper_save' ); ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th style="width:3em"><?php esc_html_e( 'On', 'wp-housekeeper' ); ?></th>
							<th><?php esc_html_e( 'Rule', 'wp-housekeeper' ); ?></th>
							<th style="width:9em"><?php esc_html_e( 'Preview', 'wp-housekeeper' ); ?></th>
							<th style="width:9em"><?php esc_html_e( 'Last run', 'wp-housekeeper' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $rules as $id => $rule ) : ?>
						<?php $available = $rule->is_available(); ?>
						<tr>
							<td>
								<input type="checkbox" name="rules[<?php echo esc_attr( $id ); ?>]" value="1" id="rule-<?php echo esc_attr( $id ); ?>"
									<?php checked( Rules::is_enabled( $rule ) ); ?> <?php disabled( ! $available ); ?>>
							</td>
							<td>
								<label for="rule-<?php echo esc_attr( $id ); ?>"><strong><?php echo esc_html( $rule->label ); ?></strong></label>
								<code style="margin-left:.5em"><?php echo esc_html( $id ); ?></code>
								<p class="description"><?php echo esc_html( $rule->description ); ?></p>
								<?php if ( ! $available && $rule->unavailable_reason() ) : ?>
									<p class="description"><em><?php echo esc_html( $rule->unavailable_reason() ); ?></em></p>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( self::count_cell( $preview, $id, 'matched' ) ); ?></td>
							<td><?php echo esc_html( self::count_cell( $last, $id, 'deleted' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>

				<h2><?php esc_html_e( 'Member roles', 'wp-housekeeper' ); ?></h2>
				<p class="description"><?php esc_html_e( 'The user-settings and visual-editor rules only touch users whose roles are all ticked here. Leave staff roles (anyone who works in wp-admin) unticked: some plugins read these settings on admin screens with their own idea of the default.', 'wp-housekeeper' ); ?></p>
				<fieldset style="margin-top:.5em">
					<?php
					$member_roles = Rules::member_roles();
					$counts       = count_users();
					foreach ( wp_roles()->get_names() as $role => $name ) :
						$users = isset( $counts['avail_roles'][ $role ] ) ? (int) $counts['avail_roles'][ $role ] : 0;
						?>
						<label style="display:inline-block;margin:0 1.5em .5em 0">
							<input type="checkbox" name="member_roles[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $member_roles, true ) ); ?>>
							<?php echo esc_html( translate_user_role( $name ) ); ?>
							<span class="description">(<?php echo esc_html( number_format_i18n( $users ) ); ?>)</span>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<?php submit_button( __( 'Save', 'wp-housekeeper' ) ); ?>
			</form>

			<p>
				<?php
				if ( is_array( $preview ) ) {
					echo esc_html(
						sprintf(
							/* translators: %s: date and time */
							__( 'Preview from %s: rows each rule would remove now (switched-off rules included).', 'wp-housekeeper' ),
							self::date( $preview['started'] )
						)
					) . ' ';
					if ( empty( $preview['complete'] ) ) {
						echo '<strong>' . esc_html__( 'The preview ran out of time, so these counts are partial. Run "wp housekeeper run --dry-run" for full counts.', 'wp-housekeeper' ) . '</strong> ';
					}
				}
				if ( is_array( $last ) ) {
					echo esc_html(
						sprintf(
							/* translators: 1: date and time, 2: who started it */
							__( 'Last run finished %1$s (%2$s).', 'wp-housekeeper' ),
							self::date( $last['finished'] ),
							$last['source']
						)
					);
				}
				?>
			</p>

			<div style="display:flex;gap:.5em;flex-wrap:wrap">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wp_housekeeper_preview">
					<?php wp_nonce_field( 'wp_housekeeper_preview' ); ?>
					<?php submit_button( __( 'Preview (nothing is deleted)', 'wp-housekeeper' ), 'secondary', 'submit', false ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wp_housekeeper_run">
					<?php wp_nonce_field( 'wp_housekeeper_run' ); ?>
					<?php submit_button( __( 'Run now', 'wp-housekeeper' ), 'primary', 'submit', false ); ?>
				</form>
			</div>
			<p class="description"><?php esc_html_e( '"Run now" applies the switched-on rules. Save your changes first.', 'wp-housekeeper' ); ?></p>
		</div>
		<?php
	}

	/**
	 * A count from a stored state, or a dash.
	 *
	 * @param mixed  $state State or false.
	 * @param string $id    Rule ID.
	 * @param string $field matched|deleted.
	 * @return string
	 */
	private static function count_cell( $state, $id, $field ) {
		if ( ! is_array( $state ) || ! isset( $state['rules'][ $id ][ $field ] ) ) {
			return '—';
		}
		return number_format_i18n( $state['rules'][ $id ][ $field ] );
	}

	/**
	 * Formats a timestamp in the site's format.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private static function date( $timestamp ) {
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}
}
