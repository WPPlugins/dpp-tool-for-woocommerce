/**
 * Editor side of the "DPP-Tool passport" block. Plain script, no build step:
 * the block is rendered by PHP (Frontend::render_block) on the front end.
 */
( function ( blocks, element, blockEditor, components, i18n, serverSideRender ) {
	var el = element.createElement;
	var __ = i18n.__;

	blocks.registerBlockType( 'dpp-tool/passport', {
		edit: function ( props ) {
			var attributes = props.attributes;
			return el(
				'div',
				blockEditor.useBlockProps(),
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Passport', 'dpp-tool-for-woocommerce' ) },
						el( components.ToggleControl, {
							label: __( 'Show the QR code', 'dpp-tool-for-woocommerce' ),
							checked: !! attributes.showQr,
							onChange: function ( value ) {
								props.setAttributes( { showQr: value } );
							},
						} ),
						el( components.TextControl, {
							label: __( 'Product ID (empty: the current product)', 'dpp-tool-for-woocommerce' ),
							type: 'number',
							value: attributes.productId || '',
							onChange: function ( value ) {
								props.setAttributes( { productId: parseInt( value, 10 ) || 0 } );
							},
						} )
					)
				),
				attributes.productId
					? el( serverSideRender, { block: 'dpp-tool/passport', attributes: attributes } )
					: el(
							'p',
							{ className: 'dpptool-passport-placeholder' },
							__( 'Digital product passport: shown on products that have one, when display is turned on in WooCommerce > DPP-Tool.', 'dpp-tool-for-woocommerce' )
					  )
			);
		},
		save: function () {
			return null;
		},
	} );
} )(
	window.wp.blocks,
	window.wp.element,
	window.wp.blockEditor,
	window.wp.components,
	window.wp.i18n,
	window.wp.serverSideRender
);
