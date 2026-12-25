<?php
/**
 * Public front-end layer — what each SureCart subscription is for.
 *
 * A client can hold several subscriptions to different products, bought on
 * different dates (three hosting and four email, say), and SureCart records
 * nothing about which website or mailbox each one pays for. This file keeps
 * that on blueworx.io — a name per SureCart subscription id ("comsquash.club",
 * "Email: steve@…") — and does three things with it:
 *
 * 1. answers the `blueworx_subscription_name` filter, which Forge (running on
 *    this same site) asks for a subscription's name;
 * 2. reads the subscriptions from SureCart, for the admin screen
 *    (includes/admin/subscription-names.php) and for a client's own list;
 * 3. adds that list to the Labs customer dashboard's Plans and Billing panels,
 *    through the `blueworx_store_panel` filter.
 *
 * SureCart itself is not changed: the names live in one option here, and its
 * API is only ever read.
 *
 * A client only ever gets subscriptions whose SureCart customer id is one of
 * their own. That is checked on the rows that come back, not only asked of
 * SureCart, and a client with no customer id gets nothing — never "everything".
 *
 * @package BlueWorxSite
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BLUEWORX_SUBSCRIPTION_NAMES_OPTION = 'blueworx_subscription_names';

/**
 * The longest name kept, in characters.
 */
const BLUEWORX_SUBSCRIPTION_NAME_MAX = 120;

/**
 * Subscription statuses a client is shown: the ones still being paid for.
 *
 * @return string[]
 */
function blueworx_subscription_live_statuses() {
	return array( 'active', 'trialing', 'past_due' );
}

/**
 * Cleans a SureCart subscription id down to what an id can contain.
 *
 * @param mixed $id Whatever was given.
 * @return string '' when nothing usable is left.
 */
function blueworx_subscription_clean_id( $id ) {
	return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id );
}

/**
 * Cleans a name to plain text, one line, a sensible length.
 *
 * @param mixed $name Whatever was typed.
 * @return string
 */
function blueworx_subscription_clean_name( $name ) {
	$name = trim( sanitize_text_field( (string) $name ) );

	if ( function_exists( 'mb_substr' ) ) {
		return mb_substr( $name, 0, BLUEWORX_SUBSCRIPTION_NAME_MAX );
	}

	return substr( $name, 0, BLUEWORX_SUBSCRIPTION_NAME_MAX );
}

/**
 * Every saved name.
 *
 * @return array Subscription id => name.
 */
function blueworx_subscription_names() {
	$stored = get_option( BLUEWORX_SUBSCRIPTION_NAMES_OPTION, array() );

	return is_array( $stored ) ? $stored : array();
}

/**
 * Saves, changes or removes one subscription's name.
 *
 * @param string $id   SureCart subscription id.
 * @param string $name The name; empty removes it.
 * @return bool Whether the id was usable.
 */
function blueworx_subscription_set_name( $id, $name ) {
	$id = blueworx_subscription_clean_id( $id );

	if ( '' === $id ) {
		return false;
	}

	$names = blueworx_subscription_names();
	$name  = blueworx_subscription_clean_name( $name );

	if ( '' === $name ) {
		unset( $names[ $id ] );
	} else {
		$names[ $id ] = $name;
	}

	// Not autoloaded: it is only read on the dashboard and one admin screen.
	update_option( BLUEWORX_SUBSCRIPTION_NAMES_OPTION, $names, false );

	return true;
}

/**
 * Answers `blueworx_subscription_name` with the saved name.
 *
 * Forge asks, on this site, what a subscription is called:
 * apply_filters( 'blueworx_subscription_name', '', $surecart_subscription_id ).
 * An answer somebody else already gave is left alone.
 *
 * @param string $name Name so far; '' when nobody has answered.
 * @param string $id   SureCart subscription id.
 * @return string The name, or '' when there is none.
 */
function blueworx_subscription_name_filter( $name, $id = '' ) {
	if ( is_string( $name ) && '' !== $name ) {
		return $name;
	}

	$names = blueworx_subscription_names();
	$id    = blueworx_subscription_clean_id( $id );

	return ( '' !== $id && isset( $names[ $id ] ) && is_string( $names[ $id ] ) ) ? $names[ $id ] : '';
}
add_filter( 'blueworx_subscription_name', 'blueworx_subscription_name_filter', 10, 2 );

/**
 * Turns whatever SureCart (or a filter) handed back into plain arrays.
 *
 * SureCart answers with objects, a model, or an array depending on the call.
 *
 * @param mixed $value Anything.
 * @return array
 */
function blueworx_subscription_to_array( $value ) {
	if ( is_array( $value ) ) {
		return $value;
	}

	$decoded = json_decode( (string) wp_json_encode( $value ), true );

	return is_array( $decoded ) ? $decoded : array();
}

/**
 * Asks SureCart for one page of subscriptions.
 *
 * Everybody's (the admin screen) goes through SureCart's own REST route, run
 * inside WordPress as the signed-in administrator: the same answer SureCart's
 * screens get, with its total. One client's goes through SureCart's
 * Subscription model, as the theme reads a client's subscriptions.
 *
 * @param string[]|null $customer_ids Only these customers' subscriptions; null for everybody's.
 * @param int           $page         Page number, from 1.
 * @param int           $per_page     Rows per page, up to 100.
 * @return array|WP_Error array( 'rows' => raw rows, 'total' => everything SureCart holds ), or an error.
 */
function blueworx_subscriptions_surecart_page( $customer_ids, $page, $per_page ) {
	$page     = max( 1, (int) $page );
	$per_page = max( 1, min( 100, (int) $per_page ) );
	$expand   = array( 'customer', 'price', 'price.product' );

	if ( null === $customer_ids ) {
		if ( ! function_exists( 'rest_do_request' ) || ! class_exists( 'WP_REST_Request' ) ) {
			return new WP_Error( 'blueworx_no_surecart', __( 'SureCart is not active on this site.', 'bluegroup-project-blueworx' ) );
		}

		$request = new WP_REST_Request( 'GET', '/surecart/v1/subscriptions' );
		$request->set_query_params(
			array(
				'per_page' => $per_page,
				'page'     => $page,
				'expand'   => $expand,
			)
		);

		$response = rest_do_request( $request );

		if ( $response->is_error() ) {
			$error = $response->as_error();

			return 'rest_no_route' === $error->get_error_code()
				? new WP_Error( 'blueworx_no_surecart', __( 'SureCart is not active on this site.', 'bluegroup-project-blueworx' ) )
				: new WP_Error( 'blueworx_surecart_failed', __( 'SureCart could not be reached.', 'bluegroup-project-blueworx' ) );
		}

		$rows    = array_values( array_filter( array_map( 'blueworx_subscription_to_array', (array) $response->get_data() ) ) );
		$headers = $response->get_headers();

		return array(
			'rows'  => $rows,
			'total' => isset( $headers['X-WP-Total'] ) ? (int) $headers['X-WP-Total'] : count( $rows ),
		);
	}

	if ( ! class_exists( '\SureCart\Models\Subscription' ) ) {
		return new WP_Error( 'blueworx_no_surecart', __( 'SureCart is not active on this site.', 'bluegroup-project-blueworx' ) );
	}

	try {
		$answer = \SureCart\Models\Subscription::where(
			array(
				'customer_ids' => array_values( $customer_ids ),
				'limit'        => $per_page,
				'page'         => $page,
			)
		)->with( $expand )->get();
	} catch ( Throwable $e ) {
		return new WP_Error( 'blueworx_surecart_failed', __( 'SureCart could not be reached.', 'bluegroup-project-blueworx' ) );
	}

	if ( is_wp_error( $answer ) ) {
		return $answer;
	}

	$rows = array_values( array_filter( array_map( 'blueworx_subscription_to_array', (array) $answer ) ) );

	// The model gives no total: a short page is the last one.
	return array(
		'rows'  => $rows,
		'total' => count( $rows ) < $per_page ? ( $page - 1 ) * $per_page + count( $rows ) : PHP_INT_MAX,
	);
}

/**
 * Reads one customer's subscriptions from SureCart, every page.
 *
 * Only for lists scoped to particular customers, which are short. The admin
 * screen, which is everybody's, reads a page at a time instead
 * (blueworx_subscriptions_fetch_page()).
 *
 * @param string[]|null $customer_ids Only these customers' subscriptions.
 * @return array|WP_Error Raw rows, or an error when SureCart cannot be asked.
 */
function blueworx_subscriptions_surecart_request( $customer_ids ) {
	$found = array();

	for ( $page = 1; $page <= 20; $page++ ) {
		$answer = blueworx_subscriptions_surecart_page( $customer_ids, $page, 100 );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$found = array_merge( $found, $answer['rows'] );

		if ( array() === $answer['rows'] || count( $found ) >= $answer['total'] ) {
			return $found;
		}
	}

	// Never show a list with some quietly missing: say it could not all be read.
	return new WP_Error( 'blueworx_subscriptions_too_many', __( 'There are too many subscriptions to show here.', 'bluegroup-project-blueworx' ) );
}

/**
 * A SureCart time as a Unix timestamp: its API gives seconds, but a model may
 * give a date string.
 *
 * @param mixed $value Seconds, a date string, or nothing.
 * @return int 0 when there is none.
 */
function blueworx_subscription_time( $value ) {
	if ( is_numeric( $value ) ) {
		return (int) $value;
	}

	$time = is_string( $value ) && '' !== $value ? strtotime( $value ) : false;

	return false === $time ? 0 : (int) $time;
}

/**
 * One raw SureCart subscription as the rest of this plugin reads it.
 *
 * @param mixed $raw A subscription from SureCart's API.
 * @return array|null null when it has no id.
 */
function blueworx_subscription_row( $raw ) {
	$raw = blueworx_subscription_to_array( $raw );
	$id  = blueworx_subscription_clean_id( isset( $raw['id'] ) ? $raw['id'] : '' );

	if ( '' === $id ) {
		return null;
	}

	// Unexpanded, SureCart gives the customer and price as bare ids.
	$customer = isset( $raw['customer'] ) && is_array( $raw['customer'] ) ? $raw['customer'] : array();
	$price    = isset( $raw['price'] ) && is_array( $raw['price'] ) ? $raw['price'] : array();
	$product  = isset( $price['product'] ) && is_array( $price['product'] ) ? $price['product'] : array();

	$customer_id = isset( $customer['id'] ) ? (string) $customer['id'] : ( isset( $raw['customer'] ) && is_string( $raw['customer'] ) ? $raw['customer'] : '' );

	// What the client actually pays each time: a pay-what-you-want amount if
	// they chose one, times how many they have (3 mailboxes at £5 is £15).
	$unit     = isset( $raw['ad_hoc_amount'] ) && is_numeric( $raw['ad_hoc_amount'] ) && (int) $raw['ad_hoc_amount'] > 0
		? (int) $raw['ad_hoc_amount']
		: ( isset( $price['amount'] ) ? (int) $price['amount'] : 0 );
	$quantity = isset( $raw['quantity'] ) && is_numeric( $raw['quantity'] ) ? max( 1, (int) $raw['quantity'] ) : 1;

	return array(
		'id'             => $id,
		'status'         => isset( $raw['status'] ) ? (string) $raw['status'] : '',
		'customer_id'    => $customer_id,
		'customer_name'  => isset( $customer['name'] ) ? trim( (string) $customer['name'] ) : '',
		'customer_email' => isset( $customer['email'] ) ? (string) $customer['email'] : '',
		'product'        => isset( $product['name'] ) ? (string) $product['name'] : '',
		'amount'         => $unit * $quantity,
		'quantity'       => $quantity,
		// A test purchase is shown, but always marked as one.
		'test'           => isset( $raw['live_mode'] ) && false === (bool) $raw['live_mode'],
		// Set to cancel: it ends at the period's end rather than renewing.
		'ends'           => ! empty( $raw['cancel_at_period_end'] ),
		'currency'       => isset( $price['currency'] ) ? strtoupper( (string) $price['currency'] ) : '',
		'interval'       => isset( $price['recurring_interval'] ) ? (string) $price['recurring_interval'] : '',
		'interval_count' => isset( $price['recurring_interval_count'] ) ? max( 1, (int) $price['recurring_interval_count'] ) : 1,
		'renews'         => blueworx_subscription_time( isset( $raw['current_period_end_at'] ) ? $raw['current_period_end_at'] : 0 ),
	);
}

/**
 * Subscriptions from SureCart, tidied.
 *
 * `blueworx_subscriptions_raw` lets something else answer with rows shaped as
 * SureCart's API shapes them (a different data source, or a test); returning
 * null leaves it to SureCart.
 *
 * With $customer_ids given, a row for any other customer is dropped here even
 * if the source returned it.
 *
 * @param string[]|null $customer_ids Only these customers'; null for everybody's.
 * @return array[]|WP_Error Rows from blueworx_subscription_row().
 */
function blueworx_subscriptions_fetch( $customer_ids = null ) {
	/**
	 * Supplies raw subscriptions instead of asking SureCart.
	 *
	 * @param array[]|WP_Error|null $raw          Rows as SureCart's API gives them, or null.
	 * @param string[]|null         $customer_ids Customers asked about; null for all.
	 */
	$raw = apply_filters( 'blueworx_subscriptions_raw', null, $customer_ids );

	if ( null === $raw ) {
		$raw = blueworx_subscriptions_surecart_request( $customer_ids );
	}

	if ( is_wp_error( $raw ) ) {
		return $raw;
	}

	$rows = array();

	foreach ( (array) $raw as $item ) {
		$row = blueworx_subscription_row( $item );

		if ( null === $row ) {
			continue;
		}

		if ( null !== $customer_ids && ! in_array( $row['customer_id'], $customer_ids, true ) ) {
			continue;
		}

		$rows[] = $row;
	}

	return $rows;
}

/**
 * One page of every subscription, for the admin screen.
 *
 * Asks SureCart for just that page, so a store of any size opens the screen
 * quickly and every subscription can be reached. A source answering
 * `blueworx_subscriptions_raw` gives the whole list, which is sorted by client
 * and cut into pages here.
 *
 * @param int $page     Page number, from 1.
 * @param int $per_page Rows per page.
 * @return array|WP_Error array( 'rows' => rows, 'total' => int ), or an error.
 */
function blueworx_subscriptions_fetch_page( $page, $per_page ) {
	$page = max( 1, (int) $page );
	// SureCart gives at most 100 a page; asking for more would skip rows between pages.
	$per_page = max( 1, min( 100, (int) $per_page ) );

	/** This filter is documented in blueworx_subscriptions_fetch(). */
	$raw = apply_filters( 'blueworx_subscriptions_raw', null, null );

	if ( null === $raw ) {
		$answer = blueworx_subscriptions_surecart_page( null, $page, $per_page );

		if ( is_wp_error( $answer ) ) {
			return $answer;
		}

		$rows = array_values( array_filter( array_map( 'blueworx_subscription_row', $answer['rows'] ) ) );

		return array(
			'rows'  => $rows,
			'total' => $answer['total'],
		);
	}

	if ( is_wp_error( $raw ) ) {
		return $raw;
	}

	$rows = array_values( array_filter( array_map( 'blueworx_subscription_row', (array) $raw ) ) );

	usort(
		$rows,
		static function ( $a, $b ) {
			$by_client = strcasecmp( $a['customer_name'] . $a['customer_email'], $b['customer_name'] . $b['customer_email'] );

			return 0 !== $by_client ? $by_client : $a['renews'] <=> $b['renews'];
		}
	);

	return array(
		'rows'  => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
		'total' => count( $rows ),
	);
}

/**
 * The SureCart customer ids that belong to a WordPress user.
 *
 * @param int $user_id WordPress user id.
 * @return string[] Empty for somebody who has never bought anything.
 */
function blueworx_subscriptions_customer_ids( $user_id ) {
	$ids = array();

	if ( $user_id > 0 && class_exists( '\SureCart\Models\User' ) ) {
		try {
			$user = \SureCart\Models\User::find( $user_id );

			if ( $user && ! is_wp_error( $user ) && method_exists( $user, 'customerId' ) ) {
				foreach ( array( 'live', 'test' ) as $mode ) {
					$customer = $user->customerId( $mode );

					if ( is_string( $customer ) && '' !== $customer ) {
						$ids[] = $customer;
					}
				}
			}
		} catch ( \Throwable $e ) {
			$ids = array();
		}
	}

	/**
	 * The SureCart customer ids a WordPress user owns.
	 *
	 * @param string[] $ids     Ids found through SureCart.
	 * @param int      $user_id WordPress user id.
	 */
	$ids = apply_filters( 'blueworx_subscriptions_customer_ids', $ids, $user_id );

	return array_values( array_unique( array_filter( (array) $ids, 'is_string' ) ) );
}

/**
 * A signed-in client's own subscriptions that are still live, soonest renewal first.
 *
 * @param int $user_id WordPress user id.
 * @return array[] Rows from blueworx_subscription_row(); empty when there are none or SureCart cannot be reached.
 */
function blueworx_subscriptions_for_user( $user_id ) {
	static $cache = array();

	$user_id = (int) $user_id;

	if ( isset( $cache[ $user_id ] ) ) {
		return $cache[ $user_id ];
	}

	$cache[ $user_id ] = array();
	$customer_ids      = blueworx_subscriptions_customer_ids( $user_id );

	// No customer id means no subscriptions. It must never fall through to
	// "ask for everybody's".
	if ( array() === $customer_ids ) {
		return $cache[ $user_id ];
	}

	$rows = blueworx_subscriptions_fetch( $customer_ids );

	if ( is_wp_error( $rows ) ) {
		return $cache[ $user_id ];
	}

	$rows = array_values(
		array_filter(
			$rows,
			static function ( $row ) {
				return in_array( $row['status'], blueworx_subscription_live_statuses(), true );
			}
		)
	);

	usort(
		$rows,
		static function ( $a, $b ) {
			return $a['renews'] <=> $b['renews'];
		}
	);

	$cache[ $user_id ] = $rows;

	return $rows;
}

/**
 * How many decimal places a currency has: 0 for yen, 3 for dinar, otherwise 2.
 *
 * SureCart, like Stripe, gives amounts in the currency's smallest unit.
 *
 * @param string $currency ISO code.
 * @return int
 */
function blueworx_subscription_currency_digits( $currency ) {
	$currency = strtoupper( (string) $currency );

	if ( in_array( $currency, array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' ), true ) ) {
		return 0;
	}

	return in_array( $currency, array( 'BHD', 'JOD', 'KWD', 'OMR', 'TND' ), true ) ? 3 : 2;
}

/**
 * An amount in minor units as money: "£240.00".
 *
 * @param int    $amount   Minor units.
 * @param string $currency ISO code.
 * @return string
 */
function blueworx_subscription_money( $amount, $currency ) {
	$symbols = array(
		'GBP' => '£',
		'USD' => '$',
		'EUR' => '€',
	);

	$figure = number_format( $amount / pow( 10, blueworx_subscription_currency_digits( $currency ) ), blueworx_subscription_currency_digits( $currency ), '.', ',' );

	return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] . $figure : trim( $currency . ' ' . $figure );
}

/**
 * How often a price bills: "yearly", "monthly", "every 3 months".
 *
 * @param string $unit  day, week, month or year.
 * @param int    $count How many of the unit.
 * @return string '' for a one-off.
 */
function blueworx_subscription_interval( $unit, $count ) {
	if ( $count <= 1 ) {
		$single = array(
			'day'   => __( 'daily', 'bluegroup-project-blueworx' ),
			'week'  => __( 'weekly', 'bluegroup-project-blueworx' ),
			'month' => __( 'monthly', 'bluegroup-project-blueworx' ),
			'year'  => __( 'yearly', 'bluegroup-project-blueworx' ),
		);

		return isset( $single[ $unit ] ) ? $single[ $unit ] : '';
	}

	$plural = array(
		'day'   => __( 'every %d days', 'bluegroup-project-blueworx' ),
		'week'  => __( 'every %d weeks', 'bluegroup-project-blueworx' ),
		'month' => __( 'every %d months', 'bluegroup-project-blueworx' ),
		'year'  => __( 'every %d years', 'bluegroup-project-blueworx' ),
	);

	return isset( $plural[ $unit ] ) ? sprintf( $plural[ $unit ], $count ) : '';
}

/**
 * A row's price as one line: "£240.00 yearly".
 *
 * @param array $row From blueworx_subscription_row().
 * @return string
 */
function blueworx_subscription_price_line( $row ) {
	return trim( blueworx_subscription_money( $row['amount'], $row['currency'] ) . ' ' . blueworx_subscription_interval( $row['interval'], $row['interval_count'] ) );
}

/**
 * A row's renewal date in the site's own date format, or '' when unknown.
 *
 * @param array $row From blueworx_subscription_row().
 * @return string
 */
function blueworx_subscription_renewal_date( $row ) {
	return $row['renews'] > 0 ? (string) wp_date( get_option( 'date_format' ), $row['renews'] ) : '';
}

/**
 * The panel a client reads: each of their subscriptions, named.
 *
 * Everything printed is escaped here. Unnamed subscriptions show the product
 * alone.
 *
 * @param array[] $rows From blueworx_subscriptions_for_user().
 * @return string
 */
function blueworx_subscriptions_panel_html( $rows ) {
	ob_start();
	?>
	<section class="blueworx-subs">
		<h3 class="blueworx-subs__title"><?php echo esc_html__( 'What each subscription is for', 'bluegroup-project-blueworx' ); ?></h3>
		<ul class="blueworx-subs__list">
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$name    = blueworx_subscription_name_filter( '', $row['id'] );
				$renewal = blueworx_subscription_renewal_date( $row );
				?>
				<li class="blueworx-subs__item" data-subscription="<?php echo esc_attr( $row['id'] ); ?>">
					<?php if ( '' !== $name ) : ?>
						<p class="blueworx-subs__name"><?php echo esc_html( $name ); ?></p>
					<?php endif; ?>
					<p class="blueworx-subs__product">
						<?php echo esc_html( $row['product'] ); ?>
						<?php if ( ! empty( $row['test'] ) ) : ?>
							<span class="blueworx-subs__test"><?php echo esc_html__( 'Test', 'bluegroup-project-blueworx' ); ?></span>
						<?php endif; ?>
					</p>
					<p class="blueworx-subs__price"><?php echo esc_html( blueworx_subscription_price_line( $row ) ); ?></p>
					<?php if ( '' !== $renewal ) : ?>
						<p class="blueworx-subs__renews">
							<?php
							if ( ! empty( $row['ends'] ) ) {
								/* translators: %s: the date a subscription set to cancel ends. */
								echo esc_html( sprintf( __( 'Ends %s', 'bluegroup-project-blueworx' ), $renewal ) );
							} else {
								/* translators: %s: the date the subscription next renews. */
								echo esc_html( sprintf( __( 'Renews %s', 'bluegroup-project-blueworx' ), $renewal ) );
							}
							?>
						</p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
	</section>
	<?php
	return (string) ob_get_clean();
}

/**
 * Puts the client's named subscriptions at the top of the Labs dashboard's
 * Plans panel, and of Billing, the phone's one money screen.
 *
 * Their own subscriptions only: the list is read for the signed-in user and
 * nobody else. Nothing is added for a signed-out visitor, a client with no
 * subscriptions, or when SureCart cannot be reached.
 *
 * @param string $html The panel as Labs drew it.
 * @param string $key  The panel's view key.
 * @return string
 */
function blueworx_subscriptions_panel( $html, $key = '' ) {
	if ( ! in_array( $key, array( 'plans', 'billing' ), true ) || ! is_user_logged_in() ) {
		return $html;
	}

	$rows = blueworx_subscriptions_for_user( get_current_user_id() );

	if ( array() === $rows ) {
		return $html;
	}

	return blueworx_subscriptions_panel_html( $rows ) . $html;
}
add_filter( 'blueworx_store_panel', 'blueworx_subscriptions_panel', 10, 2 );

/**
 * Loads the list's styles on the Labs dashboard, for a signed-in client.
 *
 * @return void
 */
function blueworx_subscriptions_enqueue_assets() {
	if ( ! is_user_logged_in() || ! function_exists( 'blueworx_sales_is_dashboard_request' ) || ! blueworx_sales_is_dashboard_request() ) {
		return;
	}

	wp_enqueue_style(
		'blueworx-subscriptions',
		BLUEWORX_SITE_URL . 'assets/css/subscriptions.css',
		array(),
		blueworx_site_asset_version( 'assets/css/subscriptions.css' )
	);
}
add_action( 'wp_enqueue_scripts', 'blueworx_subscriptions_enqueue_assets' );
