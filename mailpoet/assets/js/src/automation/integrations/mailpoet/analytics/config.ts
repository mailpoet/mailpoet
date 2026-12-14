import { getLocale } from '../../../../locale';

declare global {
  interface Window {
    mailpoet_automation_analytics_api: {
      root: string;
      nonce: string;
    };
  }
}

export const api = window.mailpoet_automation_api;

// export locale to use with Intl APIs
export const locale = getLocale();
