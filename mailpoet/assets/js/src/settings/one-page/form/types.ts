import { ComponentType, ReactNode } from 'react';
import type { Settings, State } from 'settings/store/types';
import type { CardId } from '../navigation';
import type { SettingsField, SettingsFormField } from './fields';

// What the cards need to know about the site besides its settings.
export type SettingsContext = {
  hasWooCommerce: boolean;
  hasMembersPlugin: boolean;
  environmentType: string;
  isBuiltInCaptchaSupported: boolean;
  pages: State['pages'];
  segments: State['segments'];
  paths: State['paths'];
  hosts: State['hosts'];
  webHosts: Record<string, { name: string; emails: number; interval: number }>;
  // Whether the saved task scheduler is Disabled, which only some sites use.
  isCronDisabled: boolean;
};

export type SummaryProps = { item: Settings };

export type SettingsCard = {
  id: CardId;
  label: string;
  description: ReactNode;
  // A badge that stays in the header while the card is open.
  Status?: ComponentType<SummaryProps>;
  // A value that shows in the header only while the card is closed.
  Value?: ComponentType<SummaryProps>;
  fields: SettingsField[];
  children: SettingsFormField[] | ((settings: Settings) => SettingsFormField[]);
};

export type SettingsSection = {
  id: string;
  label: string;
  cards: SettingsCard[];
};
