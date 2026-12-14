/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import { checkoutStore } from '@woocommerce/block-data';
import { registerCheckoutBlock } from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import { getBrowserTimeZone } from '../common/browser-time-zone';
import metadata from './block.json'; // eslint-disable-line import/no-duplicates -- ESLint detects these two as duplicates of each other
import { FrontendBlock } from './block'; // eslint-disable-line import/no-duplicates  -- ESLint detects these two as duplicates of each other

registerCheckoutBlock({
  metadata,
  component: FrontendBlock,
});

// This script loads with every Checkout block, also without the opt-in block inside it
const timeZone = getBrowserTimeZone();
if (getSetting('mailpoet_data').collectTimeZone && timeZone) {
  void dispatch(checkoutStore).setExtensionData('mailpoet', {
    time_zone: timeZone,
  });
}
