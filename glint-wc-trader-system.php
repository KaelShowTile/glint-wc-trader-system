<?php
/**
 * Plugin Name: CHT Trader System
 * Description: Allow user register as trader and purchasing with trader price 
 * Version: 1.0.0
 * Author: Kael
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

// Define DB Table Name
global $wpdb;
define( 'GLINT_TRADER_TABLE', $wpdb->prefix . 'glint_wc_register_traders' );

/**
 * 1. ACTIVATION: Create Custom Database Table
 */
register_activation_hook( __FILE__, 'glint_trader_plugin_activate' );

function glint_trader_plugin_activate() {
	global $wpdb;
	$table_name = GLINT_TRADER_TABLE;
	$charset_collate = $wpdb->get_charset_collate();

	$sql = "CREATE TABLE $table_name (
		id bigint(20) NOT NULL AUTO_INCREMENT,
		user_id bigint(20) NOT NULL,
		company_name varchar(255) NOT NULL,
		company_abn varchar(50) NOT NULL,
		company_email varchar(100) NOT NULL,
		company_phone varchar(50) NOT NULL,
		company_address text NOT NULL,
		status varchar(20) DEFAULT 'pending',
		created_at datetime DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		UNIQUE KEY user_id (user_id)
	) $charset_collate;";

	require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
	dbDelta( $sql );
}

/**
 * 2. GLOBAL HELPER: Check if User is Trader
 */
function glint_is_trader( $user_id = 0 ) {
	if ( ! $user_id ) {
		$user_id = get_current_user_id();
	}
	if ( ! $user_id ) {
		return false;
	}

	// Static cache to prevent N+1 queries
	static $trader_cache = array();

	if ( isset( $trader_cache[ $user_id ] ) ) {
		return $trader_cache[ $user_id ];
	}

	global $wpdb;
	$table_name = GLINT_TRADER_TABLE;

	// Check if user exists in table AND is approved
	$status = $wpdb->get_var( $wpdb->prepare(
		"SELECT status FROM $table_name WHERE user_id = %d",
		$user_id
	) );

	$is_trader = ( 'approved' === $status );
	$trader_cache[ $user_id ] = $is_trader;

	return $is_trader;
}

/**
 * 3. ADMIN: Product "Trader Price" Field
 */
// Add Field to General Tab
add_action( 'woocommerce_product_options_pricing', 'glint_add_trader_price_field' );
function glint_add_trader_price_field() {
	woocommerce_wp_text_input( array(
		'id'          => '_trader_price',
		'label'       => __( 'Trader Price ($)', 'glint' ),
		'description' => __( 'Price for approved traders.', 'glint' ),
		'desc_tip'    => 'true',
		'data_type'   => 'price',
	));
}

// Save Field
add_action( 'woocommerce_process_product_meta', 'glint_save_trader_price_field' );
function glint_save_trader_price_field( $post_id ) {
	$trader_price = isset( $_POST['_trader_price'] ) ? wc_clean( $_POST['_trader_price'] ) : '';
	update_post_meta( $post_id, '_trader_price', $trader_price );
}

/**
 * 4. REGISTRATION FORM (Shortcode)
 * Usage: [glint_trader_registration]
 */
add_shortcode( 'glint_trader_registration', 'glint_render_registration_form' );

function glint_render_registration_form() {
	if ( is_user_logged_in() ) {
		return '<p>' . __( 'You are already logged in.', 'glint' ) . '</p>';
	}

	ob_start();
	
	// Process Form Submission
	if ( isset( $_POST['glint_trader_register'] ) && wp_verify_nonce( $_POST['glint_trader_nonce'], 'glint_register_action' ) ) {
		glint_process_registration();
	}
	?>
	<form method="post" class="glint-trader-form">
		<h3><?php _e( 'Trader Registration', 'glint' ); ?></h3>
		
		<!-- Standard WP User Fields -->
		<p>
			<label><?php _e( 'Email Address', 'glint' ); ?> <span class="required">*</span></label>
			<input type="email" name="email" required />
		</p>
		<p>
			<label><?php _e( 'Password', 'glint' ); ?> <span class="required">*</span></label>
			<input type="password" name="password" required />
		</p>

		<!-- Custom Trader Fields -->
		<p>
			<label><?php _e( 'Company Name', 'glint' ); ?> <span class="required">*</span></label>
			<input type="text" name="company_name" required />
		</p>
		<p>
			<label><?php _e( 'Company ABN', 'glint' ); ?> <span class="required">*</span></label>
			<input type="text" name="company_abn" required />
		</p>
		<p>
			<label><?php _e( 'Company Phone', 'glint' ); ?> <span class="required">*</span></label>
			<input type="text" name="company_phone" required />
		</p>
		<p>
			<label><?php _e( 'Company Address', 'glint' ); ?> <span class="required">*</span></label>
			<textarea name="company_address" required></textarea>
		</p>

		<?php wp_nonce_field( 'glint_register_action', 'glint_trader_nonce' ); ?>
		<button type="submit" name="glint_trader_register" class="button"><?php _e( 'Register as Trader', 'glint' ); ?></button>
	</form>
	<?php
	return ob_get_clean();
}

function glint_process_registration() {
	global $wpdb;
	
	$email    = sanitize_email( $_POST['email'] );
	$password = sanitize_text_field( $_POST['password'] );
	
	// 1. Create WordPress User (Role: Customer)
	$user_id = wp_create_user( $email, $password, $email );

	if ( is_wp_error( $user_id ) ) {
		echo '<div class="woocommerce-error">' . $user_id->get_error_message() . '</div>';
		return;
	}

	// Set role to customer
	$user = new WP_User( $user_id );
	$user->set_role( 'customer' );

	// 2. Save to Custom Table
	$table_name = GLINT_TRADER_TABLE;
	$wpdb->insert( 
		$table_name, 
		array( 
			'user_id'         => $user_id,
			'company_name'    => sanitize_text_field( $_POST['company_name'] ),
			'company_abn'     => sanitize_text_field( $_POST['company_abn'] ),
			'company_email'   => $email,
			'company_phone'   => sanitize_text_field( $_POST['company_phone'] ),
			'company_address' => sanitize_textarea_field( $_POST['company_address'] ),
			'status'          => 'pending' // Default status
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
	);

	echo '<div class="woocommerce-message">' . __( 'Registration successful! Your trader account is pending approval.', 'glint' ) . '</div>';
}

/**
 * 5. FRONTEND: Render Trader Add to Cart Button
 * Call this function in your templates: glint_render_trader_button( $product_id );
 */
function glint_render_trader_button( $product_id ) {
	$product = wc_get_product( $product_id );
	if ( ! $product || ! $product->is_type( 'simple' ) ) {
		return;
	}

	// Only show if user is trader
	if ( ! glint_is_trader() ) {
		return;
	}

	// Only show if trader price is set
	$trader_price = get_post_meta( $product_id, '_trader_price', true );
	if ( ! $trader_price ) {
		return;
	}

	// Enqueue JS (Inline for simplicity in this plugin file)
	add_action( 'wp_footer', 'glint_trader_ajax_script' );

	$nonce = wp_create_nonce( 'glint_trader_atc' );
	?>
	<div class="glint-trader-atc-wrapper">
		<p class="price trader-price"><?php echo wc_price( $trader_price ); ?> <small>(Trader Price)</small></p>
		<button type="button" 
				class="button alt glint_trader_add_to_cart_btn" 
				data-product_id="<?php echo esc_attr( $product_id ); ?>" 
				data-nonce="<?php echo esc_attr( $nonce ); ?>">
			<?php _e( 'Add to Cart (Trader)', 'glint' ); ?>
		</button>
		<span class="glint-msg" style="display:none; margin-left:10px;"></span>
	</div>
	<?php
}

/**
 * 6. AJAX: Handle Add to Cart
 */
add_action( 'wp_ajax_glint_trader_add_to_cart', 'glint_ajax_trader_add_to_cart' );
add_action( 'wp_ajax_nopriv_glint_trader_add_to_cart', 'glint_ajax_trader_add_to_cart' );

function glint_ajax_trader_add_to_cart() {
	// Only strictly require the nonce if it's sent via the plugin's own shortcode button.
	if ( isset( $_POST['nonce'] ) ) {
		check_ajax_referer( 'glint_trader_atc', 'nonce' );
	}

	if ( ! glint_is_trader() ) {
		wp_send_json_error( 'Unauthorized' );
	}

	$product_id = absint( $_POST['product_id'] );
	$quantity   = empty( $_POST['quantity'] ) ? 1 : wc_stock_amount( wp_unslash( $_POST['quantity'] ) );
	$variation_id = isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
	$trader_price = get_post_meta( $product_id, '_trader_price', true );

	if ( ! $trader_price ) {
		// Fallback to regular price logic if needed, or error
		$product = wc_get_product( $product_id );
		$trader_price = $product->get_price();
	}

	// Add to cart with custom data
	$cart_item_data = array(
		'glint_trader_price' => $trader_price
	);

	$cart_item_key = WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, array(), $cart_item_data );

	if ( $cart_item_key ) {
		wp_send_json_success( 'Added to cart' );
	} else {
		wp_send_json_error( 'Failed to add to cart' );
	}
}

// JS for the button
function glint_trader_ajax_script() {
	?>
	<script type="text/javascript">
	jQuery(document).ready(function($) {
		$('.glint_trader_add_to_cart_btn').on('click', function(e) {
			e.preventDefault();
			var $btn = $(this);
			var $msg = $btn.next('.glint-msg');
			
			$btn.addClass('loading');

			$.ajax({
				url: '<?php echo admin_url( 'admin-ajax.php' ); ?>',
				type: 'POST',
				data: {
					action: 'glint_trader_add_to_cart',
					product_id: $btn.data('product_id'),
					nonce: $btn.data('nonce')
				},
				success: function(res) {
					$btn.removeClass('loading');
					if(res.success) {
						$msg.text('Added!').css('color', 'green').show().fadeOut(3000);
						$(document.body).trigger('wc_fragment_refresh');
					} else {
						alert(res.data);
					}
				}
			});
		});
	});
	</script>
	<?php
}

/**
 * 7. CART & CHECKOUT: Apply Price
 */
// Apply price in cart
add_action( 'woocommerce_before_calculate_totals', 'glint_apply_trader_price_cart', 10, 1 );
function glint_apply_trader_price_cart( $cart ) {
	if ( is_admin() && ! defined( 'DOING_AJAX' ) ) return;

	foreach ( $cart->get_cart() as $cart_item ) {
		if ( isset( $cart_item['glint_trader_price'] ) ) {
			$cart_item['data']->set_price( $cart_item['glint_trader_price'] );
		}
	}
}

// Ensure price persists in mini-cart when loaded from session
add_filter( 'woocommerce_get_cart_item_from_session', 'glint_apply_trader_price_session', 10, 3 );
function glint_apply_trader_price_session( $cart_item, $values, $key ) {
	if ( isset( $values['glint_trader_price'] ) ) {
		$cart_item['data']->set_price( $values['glint_trader_price'] );
	}
	return $cart_item;
}

// Save metadata to Order Item
add_action( 'woocommerce_checkout_create_order_line_item', 'glint_save_order_item_meta', 10, 4 );
function glint_save_order_item_meta( $item, $cart_item_key, $values, $order ) {
	if ( isset( $values['glint_trader_price'] ) ) {
		$item->add_meta_data( '_is_trader_price', 'yes' );
		$item->add_meta_data( 'Pricing Type', 'Trader' );
	}
}

// Display "Trader Price" label in Cart/Checkout (Optional UX)
add_filter( 'woocommerce_get_item_data', 'glint_display_cart_item_data', 10, 2 );
function glint_display_cart_item_data( $item_data, $cart_item ) {
	if ( isset( $cart_item['glint_trader_price'] ) ) {
		$item_data[] = array(
			'key'     => 'Pricing',
			'value'   => 'Trader Special',
			'display' => '',
		);
	}
	return $item_data;
}

/**
 * 8. ADMIN: Manage Traders (Approve/Reject)
 */
add_action( 'admin_menu', 'glint_register_trader_menu' );
function glint_register_trader_menu() {
	add_menu_page(
		'Trader Requests',
		'Traders',
		'manage_options',
		'glint-traders',
		'glint_render_trader_admin_page',
		'dashicons-groups',
		56
	);
}

function glint_render_trader_admin_page() {
	global $wpdb;
	$table_name = GLINT_TRADER_TABLE;

	// Handle Actions
	if ( isset( $_GET['action'], $_GET['id'] ) && check_admin_referer( 'glint_trader_action' ) ) {
		$id = absint( $_GET['id'] );
		$action = sanitize_text_field( $_GET['action'] );
		
		if ( 'approve' === $action ) {
			$wpdb->update( $table_name, array( 'status' => 'approved' ), array( 'id' => $id ) );
			echo '<div class="updated"><p>Trader Approved.</p></div>';
		} elseif ( 'reject' === $action ) {
			$wpdb->update( $table_name, array( 'status' => 'rejected' ), array( 'id' => $id ) );
			echo '<div class="updated"><p>Trader Rejected.</p></div>';
		} elseif ( 'delete' === $action ) {
			$wpdb->delete( $table_name, array( 'id' => $id ) );
			echo '<div class="updated"><p>Trader Deleted.</p></div>';
		}
	}

	// Pagination
	$per_page = 10;
	$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
	$offset   = ( $paged - 1 ) * $per_page;

	$total_items = $wpdb->get_var( "SELECT COUNT(id) FROM $table_name" );
	$total_pages = ceil( $total_items / $per_page );

	// Fetch Data with Pagination
	$results = $wpdb->get_results( $wpdb->prepare(
		"SELECT * FROM $table_name ORDER BY created_at DESC LIMIT %d OFFSET %d",
		$per_page, $offset
	) );

	?>
	<div class="wrap">
		<h1>Trader Management</h1>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th>ID</th>
					<th>User Email</th>
					<th>Company</th>
					<th>ABN</th>
					<th>Status</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! empty( $results ) ) : ?>
					<?php foreach ( $results as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row->id ); ?></td>
							<td><?php echo esc_html( $row->company_email ); ?></td>
							<td><?php echo esc_html( $row->company_name ); ?></td>
							<td><?php echo esc_html( $row->company_abn ); ?></td>
							<td>
								<?php 
								$color = 'orange';
								if ( 'approved' === $row->status ) $color = 'green';
								if ( 'rejected' === $row->status ) $color = 'red';
								echo '<span style="color:' . $color . '; font-weight:bold;">' . ucfirst( $row->status ) . '</span>';
								?>
							</td>
							<td>
								<?php if ( 'pending' === $row->status || 'rejected' === $row->status ) : ?>
									<a href="<?php echo wp_nonce_url( admin_url( 'admin.php?page=glint-traders&action=approve&id=' . $row->id ), 'glint_trader_action' ); ?>" class="button button-primary">Approve</a>
								<?php endif; ?>
								
								<?php if ( 'pending' === $row->status || 'approved' === $row->status ) : ?>
									<a href="<?php echo wp_nonce_url( admin_url( 'admin.php?page=glint-traders&action=reject&id=' . $row->id ), 'glint_trader_action' ); ?>" class="button">Reject</a>
								<?php endif; ?>
								
								<a href="<?php echo wp_nonce_url( admin_url( 'admin.php?page=glint-traders&action=delete&id=' . $row->id ), 'glint_trader_action' ); ?>" class="button" onclick="return confirm('Are you sure you want to delete this trader?');" style="color: #b32d2e;">Delete</a>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php else : ?>
					<tr><td colspan="6">No trader requests found.</td></tr>
				<?php endif; ?>
			</tbody>
		</table>
		<?php
		// Output pagination
		$page_links = paginate_links( array(
			'base'      => add_query_arg( 'paged', '%#%', remove_query_arg( array( 'action', 'id', '_wpnonce' ) ) ),
			'format'    => '',
			'prev_text' => __( '&laquo; Previous', 'glint' ),
			'next_text' => __( 'Next &raquo;', 'glint' ),
			'total'     => $total_pages,
			'current'   => $paged
		) );

		if ( $page_links ) {
			echo '<div class="tablenav"><div class="tablenav-pages" style="margin: 1em 0;">' . $page_links . '</div></div>';
		}
		?>
	</div>
	<?php
}