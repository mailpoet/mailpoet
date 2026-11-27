import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { Settings } from 'settings/store/types';
import {
  checkboxField,
  choiceField,
  customField,
  indented,
  pageField,
  SettingsField,
  textField,
} from '../fields';
import {
  ConfirmationEmailControl,
  SignupConfirmationControl,
} from '../action-controls';
import { ExternalLink, OnOffBadge, WithLink, WithPreview } from '../parts';
import type { SettingsContext, SettingsSection, SummaryProps } from '../types';

export function listsField(
  id: string,
  label: string,
  context: SettingsContext,
  options: { description?: string; isVisible?: (s: Settings) => boolean } = {},
): SettingsField {
  return {
    id,
    label,
    type: 'array',
    elements: context.segments
      .filter((segment) => segment.type === 'default')
      .map((segment) => ({ value: segment.id, label: segment.name })),
    description: options.description,
    isVisible: options.isVisible,
    // Deleted lists stay in saved settings until the next save.
    isValid: { elements: false },
  };
}

function subscribeOnFields(
  event: 'on_comment' | 'on_register',
  label: string,
  description: string,
  context: SettingsContext,
): SettingsField[] {
  const isEnabled = (settings: Settings) =>
    settings.subscribe[event].enabled === '1';
  return [
    checkboxField(`subscribe.${event}.enabled`, label, {
      description,
      off: '0',
    }),
    textField(`subscribe.${event}.label`, __('Checkbox label', 'mailpoet'), {
      required: true,
      isVisible: isEnabled,
    }),
    listsField(
      `subscribe.${event}.segments`,
      __('Subscribe to', 'mailpoet'),
      context,
      { isVisible: isEnabled },
    ),
  ];
}

const CAPTCHA_KEYS = {
  recaptcha: ['recaptcha_site_token', 'recaptcha_secret_token'],
  'recaptcha-invisible': [
    'recaptcha_invisible_site_token',
    'recaptcha_invisible_secret_token',
  ],
  turnstile: ['turnstile_site_token', 'turnstile_secret_token'],
} as const;

function captchaKeyFields(): SettingsField[] {
  return Object.entries(CAPTCHA_KEYS).flatMap(([type, [site, secret]]) => {
    const isVisible = (settings: Settings) => settings.captcha.type === type;
    const signUp =
      type === 'turnstile' ? (
        <ExternalLink href="https://dash.cloudflare.com/?to=/:account/turnstile">
          {__('Get keys from Cloudflare', 'mailpoet')}
        </ExternalLink>
      ) : (
        <ExternalLink href="https://www.google.com/recaptcha/admin">
          {__('Get keys from Google', 'mailpoet')}
        </ExternalLink>
      );
    return [
      textField(`captcha.${site}`, __('Site key', 'mailpoet'), {
        required: true,
        isVisible,
        description: signUp,
      }),
      textField(`captcha.${secret}`, __('Secret key', 'mailpoet'), {
        required: true,
        isVisible,
      }),
    ];
  });
}

function SignupConfirmationBadge({ item }: SummaryProps) {
  return <OnOffBadge on={item.signup_confirmation.enabled === '1'} />;
}

function SpamProtectionBadge({ item }: SummaryProps) {
  return <OnOffBadge on={!!item.captcha.type} />;
}

export function signupSection(context: SettingsContext): SettingsSection {
  const confirmationEnabled = (settings: Settings) =>
    settings.signup_confirmation.enabled === '1';
  const usesTextEmail = (settings: Settings) =>
    confirmationEnabled(settings) &&
    settings.signup_confirmation.use_mailpoet_editor !== '1';
  const captchaOptions = [
    ...(context.isBuiltInCaptchaSupported
      ? [
          {
            value: 'built-in',
            label: __('Built-in CAPTCHA (default)', 'mailpoet'),
          },
        ]
      : []),
    {
      value: 'recaptcha',
      label: __('Google reCAPTCHA v2 Checkbox', 'mailpoet'),
    },
    {
      value: 'recaptcha-invisible',
      label: __('Google reCAPTCHA v2 Invisible', 'mailpoet'),
    },
    { value: 'turnstile', label: __('Cloudflare Turnstile', 'mailpoet') },
    {
      value: '',
      label: __('None – I use another spam protection', 'mailpoet'),
    },
  ];

  return {
    id: 'signup',
    label: __('Sign-up & forms', 'mailpoet'),
    cards: [
      {
        id: 'signup-checkboxes',
        label: __('Sign-up checkboxes', 'mailpoet'),
        description: __(
          'Let people subscribe from forms your site already has.',
          'mailpoet',
        ),
        fields: [
          ...subscribeOnFields(
            'on_comment',
            __('Subscribe in comments', 'mailpoet'),
            __(
              'Visitors that comment on a post can subscribe via a checkbox. Only works with the native WordPress comment form.',
              'mailpoet',
            ),
            context,
          ),
          ...subscribeOnFields(
            'on_register',
            __('Subscribe in registration form', 'mailpoet'),
            __(
              'People who register as a WordPress user can also subscribe to a MailPoet list.',
              'mailpoet',
            ),
            context,
          ),
        ],
        children: [
          'subscribe.on_comment.enabled',
          indented('subscribe-on-comment', [
            'subscribe.on_comment.label',
            'subscribe.on_comment.segments',
          ]),
          'subscribe.on_register.enabled',
          indented('subscribe-on-register', [
            'subscribe.on_register.label',
            'subscribe.on_register.segments',
          ]),
        ],
      },
      {
        id: 'signup-confirmation',
        label: __('Sign-up confirmation', 'mailpoet'),
        description: __('Ask new subscribers to confirm by email.', 'mailpoet'),
        Status: SignupConfirmationBadge,
        fields: [
          customField(
            'signup_confirmation.enabled',
            __('Enable sign-up confirmation', 'mailpoet'),
            SignupConfirmationControl,
          ),
          checkboxField(
            'signup_confirmation.use_mailpoet_editor',
            __(
              'Design the confirmation email in the visual editor',
              'mailpoet',
            ),
            { isVisible: confirmationEnabled },
          ),
          customField(
            'signup-confirmation-email',
            __('Confirmation email', 'mailpoet'),
            ConfirmationEmailControl,
            {
              isVisible: (settings) =>
                confirmationEnabled(settings) && !usesTextEmail(settings),
            },
          ),
          textField(
            'signup_confirmation.subject',
            __('Email subject', 'mailpoet'),
            {
              isVisible: usesTextEmail,
            },
          ),
          textField(
            'signup_confirmation.body',
            __('Email content', 'mailpoet'),
            {
              textarea: true,
              isVisible: usesTextEmail,
            },
          ),
          pageField(
            'subscription.pages.confirmation',
            __('Confirmation page', 'mailpoet'),
            context.pages,
            {
              isVisible: confirmationEnabled,
              description: (
                <WithPreview
                  text={__(
                    'Where subscribers land after clicking the confirmation link.',
                    'mailpoet',
                  )}
                  id="subscription.pages.confirmation"
                  preview="confirm"
                />
              ),
            },
          ),
        ],
        children: [
          'signup_confirmation.enabled',
          indented('signup-confirmation-details', [
            'signup_confirmation.use_mailpoet_editor',
            'signup-confirmation-email',
            'signup_confirmation.subject',
            'signup_confirmation.body',
            'subscription.pages.confirmation',
          ]),
        ],
      },
      {
        id: 'spam-protection',
        label: __('Spam protection', 'mailpoet'),
        description: (
          <WithLink
            text={__(
              'Unprotected forms are often abused by bots and can hurt your deliverability.',
              'mailpoet',
            )}
            href="https://kb.mailpoet.com/article/182-add-a-captcha-to-subscription-forms"
          />
        ),
        Status: SpamProtectionBadge,
        fields: [
          choiceField(
            'captcha.type',
            __('Form protection', 'mailpoet'),
            captchaOptions,
            {
              control: 'select',
            },
          ),
          pageField(
            'subscription.pages.captcha',
            __('Built-in CAPTCHA page', 'mailpoet'),
            context.pages,
            {
              isVisible: (settings) => settings.captcha.type === 'built-in',
              description: (
                <WithPreview
                  text={createInterpolateElement(
                    __(
                      'Shown when someone needs to prove they’re not a robot. The page must contain the <code>[mailpoet_page]</code> shortcode.',
                      'mailpoet',
                    ),
                    { code: <code /> },
                  )}
                  id="subscription.pages.captcha"
                  preview="captcha"
                />
              ),
            },
          ),
          ...captchaKeyFields(),
          checkboxField(
            'captcha.on_register_forms.enabled',
            __('Protect registration forms', 'mailpoet'),
            {
              description: context.hasWooCommerce
                ? __(
                    'Add the CAPTCHA to WordPress and WooCommerce registration pages.',
                    'mailpoet',
                  )
                : __(
                    'Add the CAPTCHA to the WordPress registration page.',
                    'mailpoet',
                  ),
              isVisible: (settings) => !!settings.captcha.type,
            },
          ),
        ],
        children: [
          'captcha.type',
          indented('captcha-details', [
            'subscription.pages.captcha',
            ...Object.values(CAPTCHA_KEYS).flatMap(([site, secret]) => [
              `captcha.${site}`,
              `captcha.${secret}`,
            ]),
          ]),
          'captcha.on_register_forms.enabled',
        ],
      },
    ],
  };
}
