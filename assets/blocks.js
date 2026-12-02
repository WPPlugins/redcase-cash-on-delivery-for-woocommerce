/**
 * Checkout block: sends each payment method change to the cart, so the cash on delivery fee is
 * added or removed and the totals refresh. No build step: plain script on WooCommerce's globals.
 */
( function () {
	const data = window.wp && window.wp.data;
	const checkout = window.wc && window.wc.blocksCheckout;
	const store = window.wc && window.wc.wcBlocksData && window.wc.wcBlocksData.PAYMENT_STORE_KEY;
	if ( ! data || ! checkout || ! checkout.extensionCartUpdate || ! store ) {
		return;
	}
	let last = null;
	data.subscribe( function () {
		const payment = data.select( store );
		const active = payment && payment.getActivePaymentMethod();
		if ( ! active || active === last ) {
			return;
		}
		last = active;
		checkout.extensionCartUpdate( { namespace: 'redcase-cod', data: { payment_method: active } } );
	}, store );
} )();
