import { getLocale } from '../locale';

declare global {
  interface Window {
    mailpoet_automation_api: {
      root: string;
      nonce: string;
    };
    mailpoet_automation_count: number;
    mailpoet_legacy_automation_count: number;
  }
}

export const api = window.mailpoet_automation_api;
export const automationCount = window.mailpoet_automation_count;
export const legacyAutomationCount = window.mailpoet_legacy_automation_count;

// export locale to use with Intl APIs
export const locale = getLocale();
