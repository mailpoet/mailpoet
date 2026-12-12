export type Settings = {
  sender: {
    name: string;
    address: string;
  };
  reply_to: {
    name: string;
    address: string;
  };
  bounce: {
    address: string;
  };
  subscribe: {
    on_comment: {
      enabled: '1' | '0';
      label: string;
      segments: string[];
    };
    on_register: {
      enabled: '1' | '0';
      label: string;
      segments: string[];
    };
  };
  reEngagement: {
    page: string;
  };
  subscription: {
    manage_subscription_page_style: 'classic' | 'modern';
    pages: {
      manage: string;
      unsubscribe: string;
      confirmation: string;
      captcha: string;
      confirm_unsubscribe: string;
    };
    unsubscribe_survey: {
      enabled: '1' | '0';
      allow_other_text: '1' | '0';
    };
    segments: string[];
  };
  stats_notifications: {
    enabled: '0' | '1';
    automated: '0' | '1';
    address: string;
  };
  subscriber_email_notification: {
    enabled: '' | '1';
    address: string;
  };
  cron_trigger: {
    method: 'WordPress' | 'Action Scheduler' | 'Linux Cron' | 'Disabled';
  };
  tracking: {
    level: 'full' | 'basic' | 'partial';
    opens: 'merged' | 'separated';
    // Always present once settings are loaded (normalize-settings fills the
    // default); optional only so callers that write level/opens need not
    // re-supply it. The default lives in SettingsController::getAllDefaults().
    consent?: {
      subscriber_choice: 'track_all' | 'ask_new' | 'ask_all';
    };
  };
  '3rd_party_libs': {
    enabled: '' | '1';
  };
  send_transactional_emails: '' | '1';
  allow_sending_in_non_production: '' | '1';
  deactivate_subscriber_after_inactive_days: '' | '90' | '180' | '365' | '540';
  delete_unconfirmed_subscribers_after_days: '' | '30';
  sending_status_retention_days: '' | '30' | '60' | '90' | '180';
  sending_queue_body_retention_days: '' | '7' | '30' | '90' | '365';
  analytics: {
    enabled: '' | '1';
  };
  sharing: {
    default_visibility: 'public' | 'private';
  };
  collect_subscriber_timezones: {
    enabled: '' | '1';
  };
  captcha: {
    type: 'built-in' | 'recaptcha' | 'recaptcha-invisible' | 'turnstile' | '';
    recaptcha_site_token: string;
    recaptcha_secret_token: string;
    recaptcha_invisible_site_token: string;
    recaptcha_invisible_secret_token: string;
    turnstile_site_token: string;
    turnstile_secret_token: string;
    on_register_forms: {
      enabled: '' | '1';
    };
  };
  logging: 'everything' | 'errors' | 'nothing';
  mss_super_sending: {
    enabled: '' | '1';
  };
  mta_group: 'mailpoet' | 'website' | 'smtp';
  mta: {
    method: 'MailPoet' | 'AmazonSES' | 'SendGrid' | 'PHPMail' | 'SMTP';
    frequency: {
      emails: string;
      interval: string;
    };
    mailpoet_api_key: string;
    host: string;
    port: string;
    region: string;
    access_key: string;
    secret_key: string;
    api_key: string;
    login: string;
    password: string;
    encryption: string;
    authentication: '1' | '-1';
    mailpoet_api_key_state: {
      state:
        | 'valid'
        | 'invalid'
        | 'expiring'
        | 'already_used'
        | 'check_error'
        | 'valid_underprivileged';
      data: Record<string, unknown> & {
        subscriber_limit: number;
        email_volume_limit: number;
        emails_sent: number;
        public_id: string;
        support_tier: string;
        site_active_subscriber_limit: number;
        is_approved: boolean;
        expire_at?: string;
      };
      code: number;
      access_restriction: AccessRestriction | null;
    };
  };
  mailpoet_smtp_provider: 'server' | 'manual' | 'AmazonSES' | 'SendGrid';
  smtp_provider: 'server' | 'manual' | 'AmazonSES' | 'SendGrid';
  web_host: string;
  mailpoet_sending_frequency: 'auto' | 'manual';
  signup_confirmation: {
    enabled: '1' | '';
    subject: string;
    body: string;
    use_mailpoet_editor: '1' | '';
    transactional_email_id: string;
  };
  woocommerce: {
    use_mailpoet_editor: '1' | '';
    transactional_email_id: string;
    optin_on_checkout: {
      enabled: '1' | '';
      segments: string[];
      message: string;
      position?: string;
    };
    accept_cookie_revenue_tracking: {
      set: '1' | '';
    };
  };
  mailpoet_subscribe_old_woocommerce_customers: {
    enabled: '1' | '';
  };
  premium: {
    premium_key: string;
    premium_key_state: {
      state: 'valid' | 'invalid' | 'expiring' | 'already_used' | 'check_error';
      data: Record<string, unknown>;
      access_restriction: AccessRestriction | null;
    };
  };
  authorized_emails_addresses_check: null | {
    invalid_sender_address?: string;
    invalid_senders_in_newsletters?: Array<{
      subject: string;
      sender_address: string;
      newsletter_id: number | string;
    }>;
  };
  woocommerce_import_screen_displayed: '1' | '';
  welcome_wizard_current_step?: string;
};
type Segment = {
  id: string;
  name: string;
  subscribers: string;
  type: 'default' | 'wp_users' | 'woocommerce_users' | 'dynamic';
};
type Page = {
  id: number;
  title: string;
  url: {
    unsubscribe: string;
    manage: string;
    confirm: string;
  };
};
type Hosts = {
  web: {
    [key: string]: {
      name: string;
      emails: number;
      interval: number;
    };
  };
  smtp: {
    AmazonSES: {
      emails: number;
      interval: number;
      regions: {
        [key: string]: string;
      };
    };
    SendGrid: {
      emails: number;
      interval: number;
    };
  };
};

export enum PremiumStatus {
  INVALID,
  VALID_PREMIUM_PLUGIN_NOT_INSTALLED,
  VALID_PREMIUM_PLUGIN_NOT_ACTIVE,
  VALID_PREMIUM_PLUGIN_ACTIVE,
  VALID_UNDERPRIVILEGED,
  VALID_PREMIUM_PLUGIN_OUT_OF_DATE,
}

export enum MssStatus {
  INVALID,
  VALID_MSS_NOT_ACTIVE,
  VALID_MSS_ACTIVE,
  VALID_UNDERPRIVILEGED,
}

export enum PremiumInstallationStatus {
  INSTALL_INSTALLING,
  INSTALL_ACTIVATING,
  INSTALL_DONE,
  INSTALL_INSTALLING_ERROR,
  INSTALL_ACTIVATING_ERROR,
  ACTIVATE_ACTIVATING,
  ACTIVATE_DONE,
  ACTIVATE_ERROR,
}

export type AccessRestriction =
  | 'email_volume_limit_reached'
  | 'subscribers_limit_reached'
  | 'insufficient_privileges'; // Default restriction in case the plan associated with the key doesn't support the feature (MSS or Premium)

export type KeyActivationState = {
  key: string;
  isKeyValid: boolean;
  premiumStatus: PremiumStatus;
  premiumAccessRestriction: AccessRestriction;
  premiumMessage: string;
  mssStatus: MssStatus;
  mssMessage: string;
  mssAccessRestriction: AccessRestriction;
  premiumInstallationStatus: PremiumInstallationStatus;
  fromAddressModalCanBeShown: boolean;
  inProgress: boolean;
  congratulatoryMssEmailSentTo: string | null;
  code?: number;
  activationUrl?: string;
};

export type ReEngagement = {
  showNotice: boolean;
  action?: string;
};

export enum TestEmailState {
  SENDING,
  NONE,
  SUCCESS,
  FAILURE,
}

export type State = {
  data: Settings;
  originalData: Settings;
  segments: Segment[];
  pages: Page[];
  paths: {
    root: string;
    plugin: string;
  };
  flags: {
    woocommerce: boolean;
    membersPlugin: boolean;
    environmentType: string;
    builtInCaptcha: boolean;
    newUser: boolean;
    error: boolean;
    errorSources?: Record<string, boolean>;
  };
  save: {
    inProgress: boolean;
    error: string[];
    hasUnsavedChanges: boolean;
  };
  testEmail: {
    state: TestEmailState;
    error: string[];
  };
  keyActivation: KeyActivationState;
  hosts: Hosts;
  reEngagement: ReEngagement;
};

export type SettingsWindow = {
  mailpoet_pages: Page[];
  mailpoet_paths: {
    root: string;
    plugin: string;
  };
  mailpoet_segments: Segment[];
  mailpoet_hosts: Hosts;
  mailpoet_settings: Record<string, unknown>;
  mailpoet_is_new_user: string;
  mailpoet_woocommerce_active: string;
  mailpoet_members_plugin_active: string;
  mailpoet_environment_type: string;
  mailpoet_built_in_captcha_supported: boolean;
  mailpoet_mss_key_valid: string;
  mailpoet_premium_key_valid: string;
  mailpoet_premium_plugin_installed: string;
  mailpoet_premium_plugin_activation_url: string;
};

export type Action =
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  | { type: 'SET_SETTING'; value: any; path: string[] }
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  | { type: 'SET_SETTINGS'; value: any }
  | { type: 'SET_ERROR_FLAG'; value: boolean; source: string }
  | { type: 'SAVE_STARTED' }
  | { type: 'SAVE_DONE' }
  | { type: 'FULL_SAVE_DONE' }
  | { type: 'MARK_SETTINGS_SAVED'; paths: string[][] }
  | { type: 'PARTIAL_SAVE_DONE'; values: { path: string[]; value: unknown }[] }
  | { type: 'SAVE_FAILED'; error: string[] }
  | { type: 'UPDATE_KEY_ACTIVATION_STATE'; fields: Partial<KeyActivationState> }
  | { type: 'SET_RE_ENGAGEMENT_NOTICE'; value: ReEngagement }
  | { type: 'START_TEST_EMAIL_SENDING' }
  | { type: 'TEST_EMAIL_SUCCESS' }
  | { type: 'TEST_EMAIL_FAILED'; error: string[] };

// What saveSettings returns.
export type SaveResult = Extract<
  Action,
  { type: 'FULL_SAVE_DONE' | 'SAVE_FAILED' }
>;

// What actions return that report only a failure, such as recalculating
// subscriber scores or opening the email editor.
export type SaveFailed = Extract<Action, { type: 'SAVE_FAILED' }> | null;
