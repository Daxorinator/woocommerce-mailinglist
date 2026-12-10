<?php
defined( 'ABSPATH' ) || exit;

/**
 * Email source: WooCommerce customers, purchasers of a product, or subscribers
 * to a subscription product / variation (WooCommerce Subscriptions).
 */
class MLP_Source_WooCommerce {

	public static function is_available() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' );
	}

	public static function subscriptions_available() {
		return function_exists( 'wcs_get_subscriptions' );
	}

	public static function modes() {
		return array(
			'all_customers'      => __( 'All customers', 'mailinglist-plugin' ),
			'purchased_product'  => __( 'All customers who have purchased any of the selected products', 'mailinglist-plugin' ),
			'active_subscribers' => __( 'All subscribers to the selected subscription products (normal products selected are matched by purchasers)', 'mailinglist-plugin' ),
		);
	}

	/**
	 * Order statuses, keyed without the "wc-" prefix.
	 *
	 * @return array
	 */
	public static function order_statuses() {
		$statuses = array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$slug              = 0 === strpos( $key, 'wc-' ) ? substr( $key, 3 ) : $key;
				$statuses[ $slug ] = $label;
			}
		}
		if ( ! $statuses ) {
			$statuses = array(
				'processing' => __( 'Processing', 'mailinglist-plugin' ),
				'completed'  => __( 'Completed', 'mailinglist-plugin' ),
			);
		}
		return $statuses;
	}

	public static function subscription_statuses() {
		return array(
			'active'         => __( 'Active', 'mailinglist-plugin' ),
			'pending-cancel' => __( 'Pending cancellation', 'mailinglist-plugin' ),
			'on-hold'        => __( 'On hold', 'mailinglist-plugin' ),
		);
	}

	/**
	 * Display name for a product or variation ID.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string
	 */
	public static function product_name( $product_id ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( ! $product ) {
			/* translators: %d: product ID */
			return sprintf( __( 'Product #%d (deleted)', 'mailinglist-plugin' ), $product_id );
		}
		return wp_strip_all_tags( $product->get_formatted_name() );
	}

	private static function is_variation( $product_id ) {
		return 'product_variation' === get_post_type( $product_id );
	}

	/**
	 * Whether a product or variation is sold on subscription: a WooCommerce
	 * Subscriptions product type, or a normal product with subscription plans
	 * (its own or storewide ones).
	 *
	 * @param int $product_id Product or variation ID.
	 * @return bool
	 */
	private static function is_subscription_product( $product_id ) {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( $product && class_exists( 'WCS_ATT_Product_Schemes' ) && WCS_ATT_Product_Schemes::has_subscription_schemes( $product ) ) {
			return true;
		}
		if ( class_exists( 'WC_Subscriptions_Product' ) ) {
			return (bool) WC_Subscriptions_Product::is_subscription( $product_id );
		}
		return $product && $product->is_type( array( 'subscription', 'variable-subscription', 'subscription_variation' ) );
	}

	/**
	 * Selected product / variation IDs, accepting the legacy single product_id.
	 *
	 * @param array $config Source configuration.
	 * @return int[]
	 */
	public static function product_ids( $config ) {
		$ids = array();
		if ( isset( $config['product_ids'] ) ) {
			$ids = is_array( $config['product_ids'] ) ? $config['product_ids'] : preg_split( '/[\s,]+/', (string) $config['product_ids'] );
		} elseif ( ! empty( $config['product_id'] ) ) {
			$ids = array( $config['product_id'] );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
	}

	/**
	 * @param int[] $product_ids Product IDs.
	 * @return string
	 */
	private static function product_names( $product_ids ) {
		return implode( ', ', array_map( array( __CLASS__, 'product_name' ), $product_ids ) );
	}

	/**
	 * Storewide plans (WooCommerce Subscriptions -> Settings -> Subscriptions), keyed by plan ID.
	 *
	 * Read straight from the option WooCommerce Subscriptions keeps them in, so no
	 * Subscriptions classes are needed.
	 *
	 * @return array<string, array{period: string, interval: int, sync: int|array{day: int, month: int}, label: string}>
	 */
	public static function storewide_plans() {
		$raw   = get_option( 'wcsatt_subscribe_to_cart_schemes', array() );
		$plans = array();
		if ( ! is_array( $raw ) ) {
			return $plans;
		}
		foreach ( $raw as $data ) {
			if ( ! is_array( $data ) || ! isset( $data['id'] ) || '' === (string) $data['id'] ) {
				continue;
			}
			$period   = isset( $data['subscription_period'] ) ? (string) $data['subscription_period'] : '';
			$interval = isset( $data['subscription_period_interval'] ) ? max( 1, absint( $data['subscription_period_interval'] ) ) : 1;
			$sync     = 0;
			if ( isset( $data['subscription_payment_sync_date'] ) ) {
				$raw_sync = $data['subscription_payment_sync_date'];
				if ( is_array( $raw_sync ) ) {
					if ( ! empty( $raw_sync['day'] ) && ! empty( $raw_sync['month'] ) ) {
						$sync = array(
							'day'   => absint( $raw_sync['day'] ),
							'month' => absint( $raw_sync['month'] ),
						);
					}
				} else {
					$sync = absint( $raw_sync );
				}
			}
			$plan                          = array(
				'period'   => $period,
				'interval' => $interval,
				'sync'     => 'day' === $period ? 0 : $sync,
			);
			$plan['label']                 = self::plan_label( (string) $data['id'], $plan );
			$plans[ (string) $data['id'] ] = $plan;
		}
		return $plans;
	}

	/**
	 * Human-readable plan name, e.g. "Every week, renewing Sunday (plan 8858293a)".
	 *
	 * @param string $id   Plan ID.
	 * @param array  $plan Plan from storewide_plans().
	 * @return string
	 */
	private static function plan_label( $id, $plan ) {
		global $wp_locale;

		if ( function_exists( 'wcs_get_subscription_period_strings' ) && '' !== $plan['period'] ) {
			$every = wcs_get_subscription_period_strings( $plan['interval'], $plan['period'] );
			/* translators: %s: billing period, e.g. "week" or "2 weeks" */
			$every = sprintf( __( 'Every %s', 'mailinglist-plugin' ), is_string( $every ) ? $every : $plan['period'] );
		} else {
			/* translators: 1: interval, 2: billing period */
			$every = sprintf( __( 'Every %1$d %2$s', 'mailinglist-plugin' ), $plan['interval'], $plan['period'] );
		}

		$sync = $plan['sync'];
		$on   = '';
		if ( 'week' === $plan['period'] && is_int( $sync ) && $sync >= 1 && $sync <= 7 ) {
			$on = $wp_locale ? $wp_locale->get_weekday( $sync % 7 ) : gmdate( 'l', strtotime( 'Sunday +' . $sync . ' days' ) );
		} elseif ( 'month' === $plan['period'] && is_int( $sync ) && $sync > 0 ) {
			/* translators: %d: day of the month */
			$on = sprintf( __( 'day %d', 'mailinglist-plugin' ), $sync );
		} elseif ( 'year' === $plan['period'] && is_array( $sync ) ) {
			$on = date_i18n( 'j F', gmmktime( 0, 0, 0, $sync['month'], $sync['day'], 2001 ) );
		}
		if ( '' !== $on ) {
			/* translators: 1: "Every week", 2: renewal day */
			$every = sprintf( __( '%1$s, renewing %2$s', 'mailinglist-plugin' ), $every, $on );
		}

		/* translators: 1: plan description, 2: start of the plan ID */
		return sprintf( __( '%1$s (plan %2$s)', 'mailinglist-plugin' ), $every, substr( $id, 0, 8 ) );
	}

	/**
	 * Display name of a storewide plan ID, also when the plan has been deleted.
	 *
	 * @param string $plan_id Plan ID.
	 * @return string
	 */
	public static function storewide_plan_name( $plan_id ) {
		$plans = self::storewide_plans();
		if ( isset( $plans[ $plan_id ] ) ) {
			return $plans[ $plan_id ]['label'];
		}
		/* translators: %s: plan ID */
		return sprintf( __( 'Plan %s (deleted)', 'mailinglist-plugin' ), $plan_id );
	}

	/**
	 * Storewide plan ID a list is restricted to, or '' for any plan.
	 *
	 * @param array $config Source configuration.
	 * @return string
	 */
	public static function storewide_plan_from( $config ) {
		return isset( $config['storewide_plan'] ) ? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $config['storewide_plan'] ) : '';
	}

	/**
	 * Storewide plan a subscription is on, or null when none of its lines are on one.
	 *
	 * Admins move a customer between plans that differ only in their renewal day by
	 * moving the next payment date, which leaves the lines' plan meta behind. So the
	 * next payment date decides between plans of the same period; the lines' plan
	 * meta (_wcsatt_scheme) is used when there is no next payment, or when it falls
	 * on no plan's renewal day.
	 *
	 * @param object $subscription WC_Subscription.
	 * @param array  $plans        From storewide_plans().
	 * @return string|null Plan ID.
	 */
	public static function subscription_plan( $subscription, $plans ) {
		$line_plans = array();
		foreach ( (array) $subscription->get_items() as $item ) {
			$key = (string) $item->get_meta( '_wcsatt_scheme' );
			if ( isset( $plans[ $key ] ) ) {
				$line_plans[] = $key;
			}
		}
		if ( ! $line_plans ) {
			return null;
		}

		$next = $subscription->get_date( 'next_payment', 'site' );
		$time = $next ? strtotime( $next . ' UTC' ) : false;
		if ( $time ) {
			$matches = array();
			foreach ( $plans as $id => $plan ) {
				foreach ( $line_plans as $line_plan ) {
					$family = $plans[ $line_plan ];
					if ( $plan['period'] === $family['period'] && $plan['interval'] === $family['interval'] && self::renews_on( $plan, $time ) ) {
						$matches[] = (string) $id;
						break;
					}
				}
			}
			if ( $matches ) {
				$preferred = array_values( array_intersect( $matches, $line_plans ) );
				return $preferred ? $preferred[0] : $matches[0];
			}
		}

		return $line_plans[0];
	}

	/**
	 * Whether a plan's renewal day is the given date.
	 *
	 * @param array $plan Plan from storewide_plans().
	 * @param int   $time Timestamp whose UTC fields are the site-local date.
	 * @return bool
	 */
	private static function renews_on( $plan, $time ) {
		$sync = $plan['sync'];
		if ( 'week' === $plan['period'] && is_int( $sync ) && $sync > 0 ) {
			return (int) gmdate( 'N', $time ) === $sync;
		}
		if ( 'month' === $plan['period'] && is_int( $sync ) && $sync > 0 ) {
			$day  = (int) gmdate( 'j', $time );
			$last = (int) gmdate( 't', $time );
			return $day === $sync || ( $sync > $last && $day === $last );
		}
		if ( 'year' === $plan['period'] && is_array( $sync ) ) {
			return (int) gmdate( 'n', $time ) === $sync['month'] && (int) gmdate( 'j', $time ) === $sync['day'];
		}
		return false;
	}

	public static function describe( $config ) {
		$mode        = isset( $config['wc_mode'] ) ? $config['wc_mode'] : 'all_customers';
		$product_ids = self::product_ids( $config );

		if ( 'purchased_product' === $mode ) {
			/* translators: %s: product name(s) */
			return sprintf( __( 'WooCommerce: customers who purchased %s', 'mailinglist-plugin' ), self::product_names( $product_ids ) );
		}
		if ( 'active_subscribers' === $mode ) {
			if ( ! $product_ids ) {
				$text = __( 'WooCommerce: subscribers to any subscription product', 'mailinglist-plugin' );
			} else {
				/* translators: %s: product name(s) */
				$text = sprintf( __( 'WooCommerce: subscribers to / purchasers of %s', 'mailinglist-plugin' ), self::product_names( $product_ids ) );
			}
			$plan_id = self::storewide_plan_from( $config );
			if ( '' !== $plan_id ) {
				/* translators: 1: source description, 2: storewide plan name */
				$text = sprintf( __( '%1$s, on storewide plan: %2$s', 'mailinglist-plugin' ), $text, self::storewide_plan_name( $plan_id ) );
			}
			return $text;
		}
		return __( 'WooCommerce: all customers', 'mailinglist-plugin' );
	}

	/**
	 * @param array    $config Source configuration.
	 * @param callable $emit   function( $email, $name, $source_ref ).
	 * @return true|WP_Error
	 */
	public static function fetch( $config, $emit ) {
		if ( ! self::is_available() ) {
			return new WP_Error( 'mlp_no_wc', __( 'WooCommerce is not active.', 'mailinglist-plugin' ) );
		}

		$mode = isset( $config['wc_mode'] ) ? $config['wc_mode'] : 'all_customers';

		if ( 'purchased_product' === $mode ) {
			return self::fetch_purchasers( $config, $emit );
		}
		if ( 'active_subscribers' === $mode ) {
			return self::fetch_subscribers( $config, $emit );
		}
		return self::fetch_all_customers( $config, $emit );
	}

	/**
	 * Emit the billing contact of an order or subscription.
	 *
	 * @param WC_Order $order Order or subscription.
	 * @param callable $emit  Emit callback.
	 * @param string   $ref   Source reference.
	 */
	private static function emit_order( $order, $emit, $ref ) {
		$email = mlp_normalize_email( $order->get_billing_email() );
		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		if ( ! $email && $order->get_customer_id() ) {
			$user = get_userdata( $order->get_customer_id() );
			if ( $user ) {
				$email = mlp_normalize_email( $user->user_email );
				$name  = $name ? $name : $user->display_name;
			}
		}
		if ( $email ) {
			call_user_func( $emit, $email, $name, $ref );
		}
	}

	private static function order_statuses_from( $config ) {
		$statuses = isset( $config['order_statuses'] ) && is_array( $config['order_statuses'] ) ? $config['order_statuses'] : array();
		return $statuses ? $statuses : array( 'processing', 'completed' );
	}

	private static function fetch_all_customers( $config, $emit ) {
		$statuses = self::order_statuses_from( $config );
		$per_page = 200;
		$page     = 1;

		do {
			$ids = wc_get_orders(
				array(
					'type'    => 'shop_order',
					'status'  => $statuses,
					'limit'   => $per_page,
					'paged'   => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
				)
			);
			foreach ( (array) $ids as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( $order && 'shop_order' === $order->get_type() ) {
					self::emit_order( $order, $emit, 'order:' . $order_id );
				}
			}
			++$page;
			$fetched = count( (array) $ids );
		} while ( $fetched === $per_page );

		if ( ! empty( $config['include_registered'] ) ) {
			$page = 1;
			do {
				$users = get_users(
					array(
						'role'    => 'customer',
						'number'  => 500,
						'paged'   => $page,
						'orderby' => 'ID',
						'fields'  => array( 'ID', 'user_email', 'display_name' ),
					)
				);
				foreach ( $users as $user ) {
					$email = mlp_normalize_email( $user->user_email );
					if ( $email ) {
						call_user_func( $emit, $email, $user->display_name, 'user:' . $user->ID );
					}
				}
				++$page;
				$fetched = count( $users );
			} while ( 500 === $fetched );
		}

		return true;
	}

	/**
	 * Customers with an order containing any of the products. Choosing a variable
	 * product matches every variation; choosing a variation matches only that variation.
	 */
	private static function fetch_purchasers( $config, $emit ) {
		$product_ids = self::product_ids( $config );
		if ( ! $product_ids ) {
			return new WP_Error( 'mlp_no_product', __( 'No product is selected for this list.', 'mailinglist-plugin' ) );
		}

		self::fetch_purchasers_of( $product_ids, self::order_statuses_from( $config ), $emit );
		return true;
	}

	/**
	 * @param int[]    $product_ids Product / variation IDs.
	 * @param string[] $statuses    Order statuses.
	 * @param callable $emit        Emit callback.
	 */
	private static function fetch_purchasers_of( $product_ids, $statuses, $emit ) {
		global $wpdb;

		$parents    = array();
		$variations = array();
		foreach ( $product_ids as $product_id ) {
			if ( self::is_variation( $product_id ) ) {
				$variations[] = $product_id;
			} else {
				$parents[] = $product_id;
			}
		}

		// Each line item stores its product and variation under separate meta keys.
		$clauses = array();
		$values  = array();
		if ( $parents ) {
			$clauses[] = "( oim.meta_key = '_product_id' AND oim.meta_value IN (" . implode( ',', array_fill( 0, count( $parents ), '%s' ) ) . ') )';
			$values    = array_merge( $values, array_map( 'strval', $parents ) );
		}
		if ( $variations ) {
			$clauses[] = "( oim.meta_key = '_variation_id' AND oim.meta_value IN (" . implode( ',', array_fill( 0, count( $variations ), '%s' ) ) . ') )';
			$values    = array_merge( $values, array_map( 'strval', $variations ) );
		}

		$last_id  = 0;
		$per_page = 500;

		// The order item tables are shared by legacy and HPOS order storage.
		do {
			$order_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT oi.order_id
					FROM {$wpdb->prefix}woocommerce_order_items oi
					INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim ON oi.order_item_id = oim.order_item_id
					WHERE oi.order_item_type = 'line_item' AND (" . implode( ' OR ', $clauses ) . ') AND oi.order_id > %d
					ORDER BY oi.order_id ASC LIMIT %d',
					array_merge( $values, array( $last_id, $per_page ) )
				)
			);

			foreach ( (array) $order_ids as $order_id ) {
				$last_id = (int) $order_id;
				$order   = wc_get_order( $order_id );
				// Skips refunds and subscriptions, which also carry line items.
				if ( $order && 'shop_order' === $order->get_type() && $order->has_status( $statuses ) ) {
					self::emit_order( $order, $emit, 'order:' . $order_id );
				}
			}
			$fetched = count( (array) $order_ids );
		} while ( $fetched === $per_page );
	}

	private static function fetch_subscribers( $config, $emit ) {
		$product_ids = self::product_ids( $config );
		$statuses    = isset( $config['subscription_statuses'] ) && is_array( $config['subscription_statuses'] ) && $config['subscription_statuses']
			? $config['subscription_statuses']
			: array( 'active' );

		// Normal (non-subscription) products are matched by purchasers and need no
		// WooCommerce Subscriptions. Everything else is looked up via subscriptions.
		$purchased = array();
		$targets   = array();
		foreach ( $product_ids as $product_id ) {
			if ( self::is_subscription_product( $product_id ) || ! self::product_exists( $product_id ) ) {
				$targets[] = $product_id;
			} else {
				$purchased[] = $product_id;
			}
		}
		if ( ! $product_ids ) {
			$targets = array( 0 ); // Any subscription product.
		}

		if ( $purchased ) {
			self::fetch_purchasers_of( $purchased, self::order_statuses_from( $config ), $emit );
		}

		if ( $targets ) {
			if ( ! self::subscriptions_available() ) {
				return new WP_Error( 'mlp_no_wcs', __( 'WooCommerce Subscriptions is not active.', 'mailinglist-plugin' ) );
			}
			$plan_id = self::storewide_plan_from( $config );
			foreach ( $targets as $product_id ) {
				self::fetch_subscribers_of( $product_id, $statuses, 100, $emit, $plan_id );
			}
		}

		return true;
	}

	private static function product_exists( $product_id ) {
		return function_exists( 'wc_get_product' ) && (bool) wc_get_product( $product_id );
	}

	/**
	 * @param int      $product_id Product / variation ID, or 0 for any.
	 * @param string[] $statuses   Subscription statuses.
	 * @param int      $per_page   Page size.
	 * @param callable $emit       Emit callback.
	 * @param string   $plan_id    Only subscriptions on this storewide plan; '' for any.
	 */
	private static function fetch_subscribers_of( $product_id, $statuses, $per_page, $emit, $plan_id = '' ) {
		$plans = '' === $plan_id ? array() : self::storewide_plans();
		foreach ( $statuses as $status ) {
			$offset = 0;
			do {
				$args = array(
					'subscriptions_per_page' => $per_page,
					'offset'                 => $offset,
					'subscription_status'    => $status,
					'orderby'                => 'start_date',
					'order'                  => 'ASC',
				);
				if ( $product_id ) {
					$args[ self::is_variation( $product_id ) ? 'variation_id' : 'product_id' ] = $product_id;
				}

				$subscriptions = (array) wcs_get_subscriptions( $args );
				foreach ( $subscriptions as $subscription ) {
					if ( ! is_object( $subscription ) || ! $subscription->has_status( $status ) ) {
						continue;
					}
					// A deleted plan matches nobody, rather than everybody.
					if ( '' !== $plan_id && ( ! isset( $plans[ $plan_id ] ) || self::subscription_plan( $subscription, $plans ) !== $plan_id ) ) {
						continue;
					}
					self::emit_order( $subscription, $emit, 'subscription:' . $subscription->get_id() );
				}
				$offset += $per_page;
				$fetched = count( $subscriptions );
			} while ( $fetched === $per_page );
		}
	}
}
