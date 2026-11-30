import { __ } from '@wordpress/i18n';
import { Edit } from './edit';
import { Icon } from './icon';
import { StepType } from '../../../../editor/store';

const keywords = [
  // translators: noun, used as a search keyword for the "Cart abandoned" trigger
  __('cart', 'mailpoet'),
  // translators: adjective, used as a search keyword for the "Cart abandoned" trigger
  __('abandoned', 'mailpoet'),
  // translators: verb, used as a search keyword for the "Cart abandoned" trigger
  __('abandon', 'mailpoet'),
  // translators: noun, used as a search keyword for the "Cart abandoned" trigger
  __('abandonment', 'mailpoet'),
  // translators: used as a search keyword for the "Cart abandoned" trigger
  __('abandoned cart', 'mailpoet'),
  // translators: used as a search keyword for the "Cart abandoned" trigger
  __('abandon cart', 'mailpoet'),
];
export const step: StepType = {
  key: 'woocommerce:abandoned-cart',
  group: 'triggers',
  // translators: automation trigger title
  title: () => __('Cart abandoned', 'mailpoet'),
  description: () =>
    __(
      'Starts when a shopper leaves your site with items in their cart without checking out.',
      'mailpoet',
    ),
  subtitle: (): JSX.Element | string => __('Trigger', 'mailpoet'),
  keywords,
  icon: () => <Icon />,
  edit: () => <Edit />,
  foreground: '#2271b1',
  background: '#f0f6fc',
  createStep: (stepData) => stepData,
} as const;
