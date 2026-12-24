<?php
/**
 * Admin — name each SureCart subscription.
 *
 * One screen, under Settings, listing every SureCart subscription with the
 * client, product, price and renewal date, and a "What it's for" name for each:
 * "comsquash.club", "Email: steve@…". A client with seven subscriptions gets
 * seven names. The names are kept on this site (see
 * includes/public/subscriptions.php); SureCart is only ever read.
 *
 * Built from the BlueWorx admin design system. Loaded only in wp-admin, from
 * the main plugin file.
 *
 * @package BlueWorxSite
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once BLUEWORX_SITE_PATH . 'assets/blueworx-admin-design.php';

const BLUEWORX_SUBSCRIPTION_NAMES_SLUG   = 'blueworx-subscription-names';
const BLUEWORX_SUBSCRIPTION_NAMES_ACTION = 'blueworx_save_subscription_names';

/**
 * Adds the screen under Settings.
 *
 * @return void
 */
function blueworx_subscription_names_add_page() {
	add_options_page(
		__( 'Subscription names', 'bluegroup-project-blueworx' ),
		__( 'Subscription names', 'bluegroup-project-blueworx' ),
		'manage_options',
		BLUEWORX_SUBSCRIPTION_NAMES_SLUG,
		'blueworx_subscription_names_render'
	);
}
add_action( 'admin_menu', 'blueworx_subscription_names_add_page' );

/**
 * Loads the design system on this screen, and only this screen.
 *
 * @param string $hook The admin page's hook suffix.
 * @return void
 */
function blueworx_subscription_names_assets( $hook ) {
	if ( 'settings_page_' . BLUEWORX_SUBSCRIPTION_NAMES_SLUG !== $hook ) {
		return;
	}

	blueworx_admin_design_enqueue();
	blueworx_admin_design_enqueue_icons();

	// A full-bleed screen drops WordPress's own gutter, as the design system's
	// readme says to, for this screen only.
	wp_add_inline_style(
		'blueworx-admin-design',
		'.wrap.bw-wrap{margin:0}body.settings_page_' . BLUEWORX_SUBSCRIPTION_NAMES_SLUG . ' #wpcontent{padding-left:0}body.settings_page_' . BLUEWORX_SUBSCRIPTION_NAMES_SLUG . ' #wpbody-content{padding-bottom:0}body.settings_page_' . BLUEWORX_SUBSCRIPTION_NAMES_SLUG . ' #wpfooter{display:none}'
	);
}
add_action( 'admin_enqueue_scripts', 'blueworx_subscription_names_assets' );

/**
 * Saves the names on the screen.
 *
 * Only subscriptions that were on the screen are touched, so a name for a
 * subscription SureCart did not answer for this time is never lost. Emptying a
 * box removes that name.
 *
 * @return void
 */
function blueworx_subscription_names_save() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to change subscription names.', 'bluegroup-project-blueworx' ), '', array( 'response' => 403 ) );
	}

	check_admin_referer( BLUEWORX_SUBSCRIPTION_NAMES_ACTION );

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked just above.
	$submitted = isset( $_POST['names'] ) && is_array( $_POST['names'] ) ? wp_unslash( $_POST['names'] ) : array();

	foreach ( $submitted as $id => $name ) {
		if ( is_string( $name ) ) {
			blueworx_subscription_set_name( (string) $id, $name );
		}
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
	$paged = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'  => BLUEWORX_SUBSCRIPTION_NAMES_SLUG,
				'paged' => $paged,
				'saved' => 1,
			),
			admin_url( 'options-general.php' )
		)
	);
	exit;
}
add_action( 'admin_post_' . BLUEWORX_SUBSCRIPTION_NAMES_ACTION, 'blueworx_subscription_names_save' );

/**
 * A status as words: "past_due" becomes "Past due".
 *
 * @param string $status SureCart's status.
 * @return string
 */
function blueworx_subscription_status_label( $status ) {
	return ucfirst( str_replace( '_', ' ', $status ) );
}

/**
 * The badge tone for a status.
 *
 * @param string $status SureCart's status.
 * @return string A design system badge tone.
 */
function blueworx_subscription_status_tone( $status ) {
	if ( in_array( $status, array( 'active', 'trialing' ), true ) ) {
		return 'success';
	}

	return in_array( $status, array( 'past_due', 'incomplete', 'canceling' ), true ) ? 'warning' : 'neutral';
}

/**
 * How many subscriptions are editable on one page of the screen.
 *
 * Every row is a form field, and PHP drops fields past max_input_vars (1,000
 * by default), so a page must stay well under it or a save loses its nonce.
 *
 * @return int
 */
function blueworx_subscription_names_per_page() {
	/**
	 * Filters how many subscriptions the screen shows per page.
	 *
	 * @param int $per_page Default 50.
	 */
	return max( 1, min( 200, (int) apply_filters( 'blueworx_subscription_names_per_page', 50 ) ) );
}

/**
 * Renders the screen.
 *
 * @return void
 */
function blueworx_subscription_names_render() {
	// The menu entry is already gated on this capability, but the callback is
	// reachable by URL.
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to change subscription names.', 'bluegroup-project-blueworx' ), '', array( 'response' => 403 ) );
	}

	$rows = blueworx_subscriptions_fetch( null );
	$error = is_wp_error( $rows ) ? $rows : null;
	$rows  = is_wp_error( $rows ) ? array() : $rows;

	usort(
		$rows,
		static function ( $a, $b ) {
			$by_client = strcasecmp( $a['customer_name'] . $a['customer_email'], $b['customer_name'] . $b['customer_email'] );

			return 0 !== $by_client ? $by_client : $a['renews'] <=> $b['renews'];
		}
	);

	$total     = count( $rows );
	$per_page  = blueworx_subscription_names_per_page();
	$pages     = max( 1, (int) ceil( $total / $per_page ) );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which page to show.
	$paged     = isset( $_GET['paged'] ) ? min( $pages, max( 1, absint( $_GET['paged'] ) ) ) : 1;
	$rows      = array_slice( $rows, ( $paged - 1 ) * $per_page, $per_page );
	$truncated = blueworx_subscriptions_truncated();
	$base      = add_query_arg( 'page', BLUEWORX_SUBSCRIPTION_NAMES_SLUG, admin_url( 'options-general.php' ) );

	$names = blueworx_subscription_names();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A flag that only shows a message.
	$saved = isset( $_GET['saved'] ) && '1' === $_GET['saved'];
	?>
	<div class="wrap bw-wrap">
	<div class="bw-admin bw-page">
		<header class="bw-pagehead">
			<div class="bw-pagehead__titles">
				<p class="bw-pagehead__eyebrow"><?php echo esc_html__( 'BlueWorx', 'bluegroup-project-blueworx' ); ?></p>
				<h1 class="bw-pagehead__h1"><?php echo esc_html__( 'Subscription names', 'bluegroup-project-blueworx' ); ?></h1>
				<p class="bw-pagehead__lede"><?php echo esc_html__( 'Say what each SureCart subscription is for, such as a website or an email account. Clients see the name on their dashboard.', 'bluegroup-project-blueworx' ); ?></p>
			</div>
		</header>
		<form class="bw-page__body" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php /* First, so they survive PHP's max_input_vars cut-off however many names follow. */ ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( BLUEWORX_SUBSCRIPTION_NAMES_ACTION ); ?>" />
			<?php wp_nonce_field( BLUEWORX_SUBSCRIPTION_NAMES_ACTION ); ?>
			<input type="hidden" name="paged" value="<?php echo esc_attr( (string) $paged ); ?>" />
			<div class="bw-panels">
				<?php if ( $saved ) : ?>
					<div class="bw-notice bw-notice--success" role="status">
						<i class="bw-icon bw-notice__icon" data-lucide="circle-check"></i>
						<div class="bw-notice__body">
							<p class="bw-notice__title"><?php echo esc_html__( 'Names saved', 'bluegroup-project-blueworx' ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( $error ) : ?>
					<div class="bw-notice bw-notice--danger" role="alert">
						<i class="bw-icon bw-notice__icon" data-lucide="circle-alert"></i>
						<div class="bw-notice__body">
							<p class="bw-notice__title"><?php echo esc_html__( 'Subscriptions could not be loaded', 'bluegroup-project-blueworx' ); ?></p>
							<p class="bw-notice__text"><?php echo esc_html( $error->get_error_message() ); ?></p>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( $truncated ) : ?>
					<div class="bw-notice bw-notice--warning" role="status">
						<i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i>
						<div class="bw-notice__body">
							<p class="bw-notice__title"><?php echo esc_html__( 'This list is not complete', 'bluegroup-project-blueworx' ); ?></p>
							<p class="bw-notice__text">
								<?php
								/* translators: %s: how many subscriptions were read. */
								echo esc_html( sprintf( __( 'SureCart has more subscriptions than the %s read here. The oldest are missing.', 'bluegroup-project-blueworx' ), number_format_i18n( BLUEWORX_SUBSCRIPTIONS_MAX_PAGES * 100 ) ) );
								?>
							</p>
						</div>
					</div>
				<?php endif; ?>
				<section class="bw-card bw-card--flush">
					<div class="bw-card__head">
						<div class="bw-card__titles">
							<p class="bw-card__eyebrow"><?php echo esc_html__( 'SureCart', 'bluegroup-project-blueworx' ); ?></p>
							<h2 class="bw-card__title"><?php echo esc_html__( 'Subscriptions', 'bluegroup-project-blueworx' ); ?></h2>
						</div>
					</div>
					<div class="bw-card__body">
						<?php if ( array() === $rows ) : ?>
							<div class="bw-empty">
								<i class="bw-icon bw-icon--28 bw-empty__icon" data-lucide="archive"></i>
								<h3 class="bw-empty__title"><?php echo esc_html__( 'No subscriptions yet', 'bluegroup-project-blueworx' ); ?></h3>
								<p class="bw-empty__text"><?php echo esc_html__( 'Subscriptions appear here once SureCart has some.', 'bluegroup-project-blueworx' ); ?></p>
							</div>
						<?php else : ?>
							<table class="bw-table">
								<thead>
									<tr>
										<th><?php echo esc_html__( 'Client', 'bluegroup-project-blueworx' ); ?></th>
										<th><?php echo esc_html__( 'Product', 'bluegroup-project-blueworx' ); ?></th>
										<th><?php echo esc_html__( 'Price', 'bluegroup-project-blueworx' ); ?></th>
										<th><?php echo esc_html__( 'Renews', 'bluegroup-project-blueworx' ); ?></th>
										<th><?php echo esc_html__( 'Status', 'bluegroup-project-blueworx' ); ?></th>
										<th><?php echo esc_html__( "What it's for", 'bluegroup-project-blueworx' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $rows as $row ) : ?>
										<?php
										$field   = 'blueworx-sub-name-' . $row['id'];
										$name    = isset( $names[ $row['id'] ] ) && is_string( $names[ $row['id'] ] ) ? $names[ $row['id'] ] : '';
										$renewal = blueworx_subscription_renewal_date( $row );
										?>
										<tr data-subscription="<?php echo esc_attr( $row['id'] ); ?>">
											<td>
												<span class="bw-table__primary"><?php echo esc_html( '' !== $row['customer_name'] ? $row['customer_name'] : $row['customer_email'] ); ?></span>
												<?php if ( '' !== $row['customer_name'] && '' !== $row['customer_email'] ) : ?>
													<span class="bw-table__sub"><?php echo esc_html( $row['customer_email'] ); ?></span>
												<?php endif; ?>
											</td>
											<td><?php echo esc_html( $row['product'] ); ?></td>
											<td class="bw-table__num"><?php echo esc_html( blueworx_subscription_price_line( $row ) ); ?></td>
											<td><?php echo esc_html( '' !== $renewal ? $renewal : '—' ); ?></td>
											<td>
												<span class="bw-badge bw-badge--<?php echo esc_attr( blueworx_subscription_status_tone( $row['status'] ) ); ?>"><?php echo esc_html( blueworx_subscription_status_label( $row['status'] ) ); ?></span>
											</td>
											<td>
												<label class="screen-reader-text" for="<?php echo esc_attr( $field ); ?>">
													<?php
													/* translators: %s: the subscription's product. */
													echo esc_html( sprintf( __( 'What %s is for', 'bluegroup-project-blueworx' ), $row['product'] ) );
													?>
												</label>
												<input class="bw-input" type="text" id="<?php echo esc_attr( $field ); ?>" name="names[<?php echo esc_attr( $row['id'] ); ?>]" value="<?php echo esc_attr( $name ); ?>" maxlength="<?php echo esc_attr( (string) BLUEWORX_SUBSCRIPTION_NAME_MAX ); ?>" placeholder="<?php echo esc_attr__( 'comsquash.club', 'bluegroup-project-blueworx' ); ?>" />
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</div>
					<?php if ( $pages > 1 ) : ?>
						<div class="bw-card__foot">
							<nav class="bw-pager" aria-label="<?php echo esc_attr__( 'Subscription pages', 'bluegroup-project-blueworx' ); ?>">
								<span class="bw-pager__count">
									<?php
									/* translators: %s: number of subscriptions. */
									echo esc_html( sprintf( _n( '%s subscription', '%s subscriptions', $total, 'bluegroup-project-blueworx' ), number_format_i18n( $total ) ) );
									?>
								</span>
								<div class="bw-pager__btns">
									<?php if ( $paged > 1 ) : ?>
										<a class="bw-pager__btn" rel="prev" href="<?php echo esc_url( add_query_arg( 'paged', $paged - 1, $base ) ); ?>"><?php echo esc_html__( 'Previous', 'bluegroup-project-blueworx' ); ?></a>
									<?php endif; ?>
									<span class="bw-pager__of">
										<?php
										/* translators: 1: current page, 2: number of pages. */
										echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'bluegroup-project-blueworx' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) );
										?>
									</span>
									<?php if ( $paged < $pages ) : ?>
										<a class="bw-pager__btn" rel="next" href="<?php echo esc_url( add_query_arg( 'paged', $paged + 1, $base ) ); ?>"><?php echo esc_html__( 'Next', 'bluegroup-project-blueworx' ); ?></a>
									<?php endif; ?>
								</div>
							</nav>
							<p class="bw-card__note"><?php echo esc_html__( 'Save before you change page: names typed on this page are not kept otherwise.', 'bluegroup-project-blueworx' ); ?></p>
						</div>
					<?php endif; ?>
				</section>
			</div>
			<?php if ( array() !== $rows ) : ?>
				<div class="bw-savebar">
					<p class="bw-savebar__hint"><?php echo esc_html__( 'Leave a name empty to take it away. SureCart is not changed.', 'bluegroup-project-blueworx' ); ?></p>
					<button type="submit" class="bw-btn bw-btn--primary"><?php echo esc_html__( 'Save names', 'bluegroup-project-blueworx' ); ?></button>
				</div>
			<?php endif; ?>
		</form>
	</div>
	</div>
	<?php
}
