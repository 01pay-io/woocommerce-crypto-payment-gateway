( function () {
  const reg = window.wc && window.wc.wcBlocksRegistry;
  const el = window.wp && window.wp.element;
  const settings = window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting ? window.wc.wcSettings.getSetting( 'onepay_data', {} ) : {};
  if ( ! reg || ! el ) return;
  const h = el.createElement;
  const content = h( 'div', { className: 'onepay-method' }, settings.description || '' );
  const label = h( 'span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
    settings.icon ? h( 'img', { src: settings.icon, alt: '', width: 24, height: 24 } ) : null, settings.title || 'Crypto' );
  reg.registerPaymentMethod( {
    name: 'onepay', paymentMethodId: 'onepay', label, ariaLabel: settings.title || 'Crypto',
    content, edit: content, canMakePayment: () => true, supports: { features: [ 'products' ] },
  } );
} )();
