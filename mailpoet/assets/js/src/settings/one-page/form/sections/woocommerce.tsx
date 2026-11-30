import { __ } from '@wordpress/i18n';
import type { Settings } from 'settings/store/types';
import {
  checkboxField,
  choiceField,
  customField,
  indented,
  textField,
} from '../fields';
import { WooCommerceEmailControl } from '../action-controls';
import { OnOffBadge } from '../parts';
import type { SettingsSection, SummaryProps } from '../types';
import { listsField } from './signup';

function WooCommerceEmailsBadge({ item }: SummaryProps) {
  return <OnOffBadge on={item.woocommerce.use_mailpoet_editor === '1'} />;
}

function CheckoutBadge({ item }: SummaryProps) {
  return (
    <OnOffBadge
      on={item.woocommerce.optin_on_checkout.enabled === '1'}
      onLabel={__('Opt-in on', 'mailpoet')}
      offLabel={__('Opt-in off', 'mailpoet')}
    />
  );
}

export function woocommerceSection(): SettingsSection {
  const optinEnabled = (settings: Settings) =>
    settings.woocommerce.optin_on_checkout.enabled === '1';
  return {
    id: 'woocommerce',
    label: __('WooCommerce', 'mailpoet'),
    cards: [
      {
        id: 'woocommerce-emails',
        label: __('WooCommerce emails', 'mailpoet'),
        description: __(
          'Style your store’s order emails with the MailPoet editor.',
          'mailpoet',
        ),
        Status: WooCommerceEmailsBadge,
        fields: [
          checkboxField(
            'woocommerce.use_mailpoet_editor',
            __('Customize WooCommerce emails with MailPoet', 'mailpoet'),
            {
              description: __(
                'Use the MailPoet editor for the template of order emails (processing, completed, and more).',
                'mailpoet',
              ),
            },
          ),
          customField(
            'woocommerce-email-template',
            __('Email template', 'mailpoet'),
            WooCommerceEmailControl,
            {
              isVisible: (settings) =>
                settings.woocommerce.use_mailpoet_editor === '1',
            },
          ),
        ],
        children: [
          'woocommerce.use_mailpoet_editor',
          indented('woocommerce-email', ['woocommerce-email-template']),
        ],
      },
      {
        id: 'checkout',
        label: __('Checkout', 'mailpoet'),
        description: __(
          'Let customers subscribe when they check out.',
          'mailpoet',
        ),
        Status: CheckoutBadge,
        fields: [
          checkboxField(
            'woocommerce.optin_on_checkout.enabled',
            __('Opt-in on checkout', 'mailpoet'),
            {
              description: __(
                'Customers can subscribe to the “WooCommerce Customers” list with a checkbox at checkout.',
                'mailpoet',
              ),
            },
          ),
          listsField(
            'woocommerce.optin_on_checkout.segments',
            __('Also subscribe to', 'mailpoet'),
            {
              description: __(
                'Leave empty to subscribe only to “WooCommerce Customers”.',
                'mailpoet',
              ),
              isVisible: optinEnabled,
            },
          ),
          textField(
            'woocommerce.optin_on_checkout.message',
            __('Checkbox message', 'mailpoet'),
            {
              required: true,
              isVisible: optinEnabled,
              // Saving trims spaces, so spaces alone would save an empty message.
              validate: (settings) =>
                settings.woocommerce.optin_on_checkout.message.trim()
                  ? null
                  : __('Enter the checkbox message.', 'mailpoet'),
            },
          ),
          choiceField(
            'woocommerce.optin_on_checkout.position',
            __('Checkbox position', 'mailpoet'),
            [
              {
                value: 'after_billing_info',
                label: __('After billing info', 'mailpoet'),
              },
              {
                value: 'after_order_notes',
                label: __('After order notes', 'mailpoet'),
              },
              {
                value: 'after_terms_and_conditions',
                label: __('After terms and conditions', 'mailpoet'),
              },
              {
                value: 'before_payment_methods',
                label: __('Before payment methods', 'mailpoet'),
              },
              {
                value: 'before_terms_and_conditions',
                label: __('Before terms and conditions', 'mailpoet'),
              },
            ],
            { control: 'select', isVisible: optinEnabled },
          ),
          checkboxField(
            'mailpoet_subscribe_old_woocommerce_customers.enabled',
            __('Subscribe past WooCommerce customers', 'mailpoet'),
            {
              description: __(
                'Subscribes all past customers. Turn this on only if they agreed to receive marketing emails from you.',
                'mailpoet',
              ),
            },
          ),
        ],
        children: [
          'woocommerce.optin_on_checkout.enabled',
          indented('checkout-optin', [
            'woocommerce.optin_on_checkout.segments',
            'woocommerce.optin_on_checkout.message',
            'woocommerce.optin_on_checkout.position',
          ]),
          'mailpoet_subscribe_old_woocommerce_customers.enabled',
        ],
      },
    ],
  };
}
