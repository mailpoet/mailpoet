import { ReactElement } from 'react';
import { get } from 'lodash';
import { __ } from '@wordpress/i18n';
import { isEmail } from 'common/functions/is-email';
import type { Field, FormField, Option } from '@wordpress/dataviews';
import type { Settings } from 'settings/store/types';

export type SettingsField = Field<Settings>;
export type SettingsFormField = FormField | string;

type Description = string | ReactElement;

type CommonOptions = {
  description?: Description;
  isVisible?: (settings: Settings) => boolean;
  isDisabled?: (settings: Settings) => boolean;
};

// Turns a dotted setting id into the partial settings object DataForm
// reports as a change, for example 'a.b' and 1 into { a: { b: 1 } }.
export function partialSettings(
  id: string,
  value: unknown,
): Record<string, unknown> {
  return id
    .split('.')
    .reduceRight<unknown>(
      (partial, key) => ({ [key]: partial }),
      value,
    ) as Record<string, unknown>;
}

function common(options: CommonOptions): Partial<SettingsField> {
  return {
    description: options.description,
    isVisible: options.isVisible,
    isDisabled: options.isDisabled
      ? ({ item }) => options.isDisabled(item)
      : undefined,
  };
}

// MailPoet stores most switches as strings, so each switch says which
// values mean on and off.
export function checkboxField(
  id: string,
  label: string,
  options: CommonOptions & { on?: string; off?: string } = {},
): SettingsField {
  const { on = '1', off = '' } = options;
  return {
    ...common(options),
    id,
    label,
    type: 'boolean',
    Edit: 'checkbox',
    getValue: ({ item }) => get(item, id) === on,
    setValue: ({ value }) => partialSettings(id, value ? on : off),
  };
}

export function choiceField(
  id: string,
  label: string,
  elements: Option[],
  options: CommonOptions & { control?: 'radio' | 'select' } = {},
): SettingsField {
  return {
    ...common(options),
    id,
    label,
    type: 'text',
    elements,
    // A saved value can be missing from the options, for example a deleted
    // page. That must not block saving the other settings.
    isValid: { elements: false },
    Edit: options.control ?? 'radio',
    // Radio and select options have no empty value of their own, so an
    // empty setting needs an explicit '' option.
    getValue: ({ item }) => (get(item, id) as unknown) ?? '',
  };
}

export function textField(
  id: string,
  label: string,
  options: CommonOptions & {
    type?: 'text' | 'email' | 'password' | 'integer';
    placeholder?: string;
    required?: boolean;
    textarea?: boolean;
    lowercase?: boolean;
    // Returns an error message, or null when the value is fine.
    validate?: (settings: Settings) => string | null;
  } = {},
): SettingsField {
  return {
    ...common(options),
    id,
    label,
    type: options.type ?? 'text',
    placeholder: options.placeholder,
    Edit: options.textarea ? { control: 'textarea', rows: 10 } : undefined,
    isValid: {
      required: options.required,
      // Email fields use MailPoet's email rule, like the rest of MailPoet.
      custom:
        options.type === 'email' || options.validate || options.required
          ? (item: Settings) => {
              const value = get(item, id) as string;
              // Saving trims text, so spaces alone would save an empty value.
              if (
                options.required &&
                typeof value === 'string' &&
                value !== '' &&
                !value.trim()
              ) {
                return __('This field can’t contain only spaces.', 'mailpoet');
              }
              if (options.type === 'email' && value && !isEmail(value)) {
                return __('Enter a valid email address.', 'mailpoet');
              }
              return options.validate?.(item) ?? null;
            }
          : undefined,
    },
    getValue: ({ item }) => (get(item, id) as unknown) ?? '',
    setValue: ({ value }) =>
      partialSettings(
        id,
        options.lowercase && typeof value === 'string'
          ? value.toLowerCase()
          : value,
      ),
  };
}

// A field that only shows something, such as a card description or a
// summary in a card header.
export function displayField(
  id: string,
  render: SettingsField['render'],
): SettingsField {
  return { id, label: id, readOnly: true, render };
}

// A field with its own control, for settings DataForm has no control for.
export function customField(
  id: string,
  label: string,
  Edit: SettingsField['Edit'],
  options: CommonOptions = {},
): SettingsField {
  return { ...common(options), id, label, Edit };
}

// Fields that belong to the field above them, shown indented under it.
export function indented(id: string, children: SettingsFormField[]): FormField {
  return { id, layout: { type: 'regular' }, children };
}

export function group(
  id: string,
  label: string,
  children: SettingsFormField[],
): FormField {
  return { id, label, layout: { type: 'regular' }, children };
}

export function row(id: string, children: SettingsFormField[]): FormField {
  return { id, layout: { type: 'row', alignment: 'start' }, children };
}

export function pageField(
  id: string,
  label: string,
  pages: { id: number; title: string }[],
  options: CommonOptions = {},
): SettingsField {
  return {
    ...choiceField(
      id,
      label,
      pages.map((page) => ({ value: `${page.id}`, label: page.title })),
      { ...options, control: 'select' },
    ),
    getValue: ({ item }) => `${get(item, id) ?? ''}`,
  };
}
