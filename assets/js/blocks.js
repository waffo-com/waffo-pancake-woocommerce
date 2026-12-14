/* Registers Waffo Pancake as a payment method in the WooCommerce Checkout block. */
( function () {
	const settings = window.wc.wcSettings.getSetting( 'waffo_pancake_data', {} );
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const title = decodeEntities( settings.title || 'Waffo Pancake' );
	const description = decodeEntities( settings.description || '' );
	const Content = function () {
		const message = window.wp.data.useSelect( ( select ) => {
			const cart = select( 'wc/store/cart' ).getCartData();
			return cart.extensions?.waffo_pancake?.message;
		}, [] );
		return createElement( 'div', { role: 'status' }, message || description );
	};

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'waffo_pancake',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content: createElement( Content ),
		edit: createElement( 'div', null, description ),
		canMakePayment: function () {
			return true;
		},
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
