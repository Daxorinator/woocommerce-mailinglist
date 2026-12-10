<?php
/**
 * @group woocommerce
 */
class SourceWooCommerceTest extends MLP_TestCase {

	public function set_up() {
		parent::set_up();
		$this->require_woocommerce();
	}

	public function test_all_customers_excludes_cancelled_orders_and_can_include_registered_accounts() {
		$product = $this->make_simple_product();
		$this->make_order( 'Alice@Example.com', 'Alice', $product, 'completed' );
		$this->make_order( 'bob@example.com', 'Bob', $product, 'processing' );
		$this->make_order( 'carol@example.com', 'Carol', $product, 'cancelled' );
		wp_insert_user(
			array(
				'user_login' => 'eve',
				'user_email' => 'eve@example.com',
				'user_pass'  => 'x',
				'role'       => 'customer',
			)
		);

		$with    = $this->make_product_list(
			array(
				'wc_mode'            => 'all_customers',
				'include_registered' => 1,
			)
		);
		$without = $this->make_product_list( array( 'wc_mode' => 'all_customers' ) );

		$this->assertSame( 'alice@example.com,bob@example.com,eve@example.com', $this->refresh( $with ) );
		$this->assertSame( 'alice@example.com,bob@example.com', $this->refresh( $without ) );
	}

	public function test_purchasers_of_a_simple_product_ignore_refund_records_and_unlisted_statuses() {
		$product = $this->make_simple_product();
		$order   = $this->make_order( 'alice@example.com', 'Alice', $product, 'completed' );
		$this->make_order( 'carol@example.com', 'Carol', $product, 'cancelled' );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 1,
			)
		);

		$default = $this->make_product_list(
			array(
				'wc_mode'    => 'purchased_product',
				'product_id' => $product->get_id(),
			)
		);
		$custom  = $this->make_product_list(
			array(
				'wc_mode'        => 'purchased_product',
				'product_id'     => $product->get_id(),
				'order_statuses' => array( 'completed', 'cancelled' ),
			)
		);

		$this->assertSame( 'alice@example.com', $this->refresh( $default ) );
		$this->assertSame( 'alice@example.com,carol@example.com', $this->refresh( $custom ) );
	}

	public function test_purchasers_of_a_variable_product_cover_all_variations_or_just_one() {
		list( $parent, $variations ) = $this->make_variable_product();
		$this->make_order( 'bob@example.com', 'Bob', $variations[0], 'processing' );
		$this->make_order( 'dave@example.com', 'Dave', $variations[1], 'completed' );

		$whole = $this->make_product_list(
			array(
				'wc_mode'    => 'purchased_product',
				'product_id' => $parent->get_id(),
			)
		);
		$one   = $this->make_product_list(
			array(
				'wc_mode'    => 'purchased_product',
				'product_id' => $variations[0]->get_id(),
			)
		);

		$this->assertSame( 'bob@example.com,dave@example.com', $this->refresh( $whole ) );
		$this->assertSame( 'bob@example.com', $this->refresh( $one ) );
	}

	public function test_purchasers_of_several_products_and_variations() {
		list( $parent, $variations ) = $this->make_variable_product();
		$simple                      = $this->make_simple_product();
		$this->make_order( 'bob@example.com', 'Bob', $variations[0], 'processing' );
		$this->make_order( 'dave@example.com', 'Dave', $variations[1], 'completed' );
		$this->make_order( 'alice@example.com', 'Alice', $simple, 'completed' );

		$list = $this->make_product_list(
			array(
				'wc_mode'     => 'purchased_product',
				'product_ids' => array( $variations[0]->get_id(), $simple->get_id() ),
			)
		);

		$this->assertSame( 'alice@example.com,bob@example.com', $this->refresh( $list ) );
	}

	public function test_subscriber_list_mixes_subscriptions_and_normal_products() {
		$sub    = $this->make_simple_product( 'Subscription' );
		$normal = $this->make_simple_product( 'T-shirt' );
		$other  = $this->make_simple_product( 'Other' );

		$alice = $this->make_order( 'alice@example.com', 'Alice', $sub, 'completed' );
		$this->make_order( 'bob@example.com', 'Bob', $normal, 'completed' );
		$this->make_order( 'carol@example.com', 'Carol', $other, 'completed' );
		$dave = $this->make_order( 'dave@example.com', 'Dave', $sub, 'completed' );

		$GLOBALS['mlp_test_subscription_products'] = array( $sub->get_id() );
		$GLOBALS['mlp_test_subscriptions']         = array(
			array(
				'status'       => 'active',
				'product_id'   => $sub->get_id(),
				'variation_id' => 0,
				'order'        => $alice,
			),
			array(
				'status'       => 'cancelled',
				'product_id'   => $sub->get_id(),
				'variation_id' => 0,
				'order'        => $dave,
			),
		);

		$list = $this->make_product_list(
			array(
				'wc_mode'     => 'active_subscribers',
				'product_ids' => array( $sub->get_id(), $normal->get_id() ),
			)
		);

		$this->assertSame( 'alice@example.com,bob@example.com', $this->refresh( $list ) );
	}

	public function test_a_purchased_product_list_requires_a_product() {
		$this->assertWPError( MLP_Lists::save( 0, 'x', 'product', array( 'wc_mode' => 'purchased_product' ) ) );
	}

	public function test_subscribers_by_product_variation_or_any_subscription() {
		list( $parent, $variations ) = $this->make_variable_product();
		$simple                      = $this->make_simple_product();

		$bob   = $this->make_order( 'bob@example.com', 'Bob', $variations[0], 'processing' );
		$dave  = $this->make_order( 'dave@example.com', 'Dave', $variations[1], 'completed' );
		$carol = $this->make_order( 'carol@example.com', 'Carol', $variations[1], 'completed' );
		$alice = $this->make_order( 'alice@example.com', 'Alice', $simple, 'completed' );

		$GLOBALS['mlp_test_subscription_products'] = array( $parent->get_id(), $simple->get_id() );
		$GLOBALS['mlp_test_subscriptions']         = array(
			array(
				'status'       => 'active',
				'product_id'   => $parent->get_id(),
				'variation_id' => $variations[0]->get_id(),
				'order'        => $bob,
			),
			array(
				'status'       => 'active',
				'product_id'   => $parent->get_id(),
				'variation_id' => $variations[1]->get_id(),
				'order'        => $dave,
			),
			array(
				'status'       => 'cancelled',
				'product_id'   => $parent->get_id(),
				'variation_id' => $variations[1]->get_id(),
				'order'        => $carol,
			),
			array(
				'status'       => 'active',
				'product_id'   => $simple->get_id(),
				'variation_id' => 0,
				'order'        => $alice,
			),
		);

		$product   = $this->make_product_list(
			array(
				'wc_mode'    => 'active_subscribers',
				'product_id' => $parent->get_id(),
			)
		);
		$variation = $this->make_product_list(
			array(
				'wc_mode'    => 'active_subscribers',
				'product_id' => $variations[0]->get_id(),
			)
		);
		$any       = $this->make_product_list( array( 'wc_mode' => 'active_subscribers' ) );

		$this->assertSame( 'bob@example.com,dave@example.com', $this->refresh( $product ) );
		$this->assertSame( 'bob@example.com', $this->refresh( $variation ) );
		$this->assertSame( 'alice@example.com,bob@example.com,dave@example.com', $this->refresh( $any ) );
	}

	public function test_refresh_drops_customers_who_no_longer_match() {
		$product = $this->make_simple_product();
		$order   = $this->make_order( 'dave@example.com', 'Dave', $product, 'completed' );
		$this->make_order( 'bob@example.com', 'Bob', $product, 'completed' );
		$list_id = $this->make_product_list(
			array(
				'wc_mode'    => 'purchased_product',
				'product_id' => $product->get_id(),
			)
		);
		$this->assertSame( 'bob@example.com,dave@example.com', $this->refresh( $list_id ) );

		$order->set_status( 'cancelled' );
		$order->save();
		MLP_Refresher::refresh_all();

		$this->assertSame( 'bob@example.com', $this->emails( $list_id ) );
	}

	/**
	 * Tags every line of an order (standing in for a subscription) with a storewide plan.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $plan_id Plan ID.
	 * @return WC_Order
	 */
	private function put_on_plan( $order, $plan_id ) {
		foreach ( $order->get_items() as $item ) {
			$item->update_meta_data( '_wcsatt_scheme', $plan_id );
			$item->save();
		}
		return wc_get_order( $order->get_id() );
	}

	private function set_weekly_plans() {
		update_option(
			'wcsatt_subscribe_to_cart_schemes',
			array(
				array(
					'id'                             => 'sun-plan',
					'subscription_period'            => 'week',
					'subscription_period_interval'   => 1,
					'subscription_payment_sync_date' => array( 'day' => 7 ),
				),
				array(
					'id'                             => 'wed-plan',
					'subscription_period'            => 'week',
					'subscription_period_interval'   => 1,
					'subscription_payment_sync_date' => 3,
				),
			)
		);
	}

	public function test_subscribers_by_storewide_plan_follow_the_next_payment_day() {
		$this->set_weekly_plans();
		$product = $this->make_simple_product( 'Milk' );

		// 2026-12-13 is a Sunday, 2026-12-16 a Wednesday.
		$alice = $this->put_on_plan( $this->make_order( 'alice@example.com', 'Alice', $product, 'completed' ), 'sun-plan' );
		$bob   = $this->put_on_plan( $this->make_order( 'bob@example.com', 'Bob', $product, 'completed' ), 'sun-plan' );
		$carol = $this->put_on_plan( $this->make_order( 'carol@example.com', 'Carol', $product, 'completed' ), 'wed-plan' );
		$dave  = $this->make_order( 'dave@example.com', 'Dave', $product, 'completed' );
		$erin  = $this->put_on_plan( $this->make_order( 'erin@example.com', 'Erin', $product, 'completed' ), 'sun-plan' );

		// A normal product sold on storewide plans, not a subscription product type.
		$GLOBALS['mlp_test_plan_products'] = array( $product->get_id() );
		$GLOBALS['mlp_test_subscriptions'] = array(
			// On the Sunday plan and renewing Sunday.
			array(
				'status'       => 'active',
				'product_id'   => $product->get_id(),
				'variation_id' => 0,
				'order'        => $alice,
				'next_payment' => '2026-12-13 03:00:00',
			),
			// Signed up on Sunday; an admin moved the next payment to Wednesday.
			array(
				'status'       => 'active',
				'product_id'   => $product->get_id(),
				'variation_id' => 0,
				'order'        => $bob,
				'next_payment' => '2026-12-16 03:00:00',
			),
			// No next payment: the line's plan decides.
			array(
				'status'       => 'pending-cancel',
				'product_id'   => $product->get_id(),
				'variation_id' => 0,
				'order'        => $carol,
			),
			// Renews Sunday but is not on a storewide plan.
			array(
				'status'       => 'active',
				'product_id'   => $product->get_id(),
				'variation_id' => 0,
				'order'        => $dave,
				'next_payment' => '2026-12-13 03:00:00',
			),
			// Renewal day on neither plan: the line's plan decides.
			array(
				'status'       => 'active',
				'product_id'   => $product->get_id(),
				'variation_id' => 0,
				'order'        => $erin,
				'next_payment' => '2026-12-15 03:00:00',
			),
		);

		$statuses = array( 'active', 'pending-cancel' );
		$sunday   = $this->make_product_list(
			array(
				'wc_mode'               => 'active_subscribers',
				'product_ids'           => array( $product->get_id() ),
				'subscription_statuses' => $statuses,
				'storewide_plan'        => 'sun-plan',
			)
		);
		$wednesday = $this->make_product_list(
			array(
				'wc_mode'               => 'active_subscribers',
				'subscription_statuses' => $statuses,
				'storewide_plan'        => 'wed-plan',
			)
		);
		$any       = $this->make_product_list(
			array(
				'wc_mode'               => 'active_subscribers',
				'subscription_statuses' => $statuses,
			)
		);

		$this->assertSame( 'alice@example.com,erin@example.com', $this->refresh( $sunday ) );
		$this->assertSame( 'bob@example.com,carol@example.com', $this->refresh( $wednesday ) );
		$this->assertSame( 'alice@example.com,bob@example.com,carol@example.com,dave@example.com,erin@example.com', $this->refresh( $any ) );

		// A plan that has since been deleted matches nobody rather than everybody.
		update_option( 'wcsatt_subscribe_to_cart_schemes', array() );
		$this->assertSame( '', $this->refresh( $sunday ) );
	}

	public function test_storewide_plan_is_kept_only_for_subscriber_lists_and_named_in_the_description() {
		$this->set_weekly_plans();

		$subscribers = MLP_Lists::sanitize_config(
			MLP_Lists::TYPE_PRODUCT,
			array(
				'wc_mode'        => 'active_subscribers',
				'storewide_plan' => 'wed-plan"><script>',
			)
		);
		$purchasers  = MLP_Lists::sanitize_config(
			MLP_Lists::TYPE_PRODUCT,
			array(
				'wc_mode'        => 'purchased_product',
				'storewide_plan' => 'wed-plan',
			)
		);

		$this->assertSame( 'wed-planscript', $subscribers['storewide_plan'] );
		$this->assertSame( '', $purchasers['storewide_plan'] );

		$plans = MLP_Source_WooCommerce::storewide_plans();
		$this->assertSame( array( 'sun-plan', 'wed-plan' ), array_keys( $plans ) );
		$this->assertStringContainsString( 'Sunday', $plans['sun-plan']['label'] );
		$this->assertStringContainsString( 'Wednesday', $plans['wed-plan']['label'] );
		$this->assertStringContainsString(
			'Wednesday',
			MLP_Source_WooCommerce::describe(
				array(
					'wc_mode'        => 'active_subscribers',
					'storewide_plan' => 'wed-plan',
				)
			)
		);
	}
}
