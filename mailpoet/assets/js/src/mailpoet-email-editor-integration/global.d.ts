interface Window {
  WooCommerceEmailEditor: {
    current_post_type: string;
    current_post_id: string;
    active_post_lock?: string;
    current_wp_user_email: string;
    editor_settings: {
      [key: string]: string | boolean | number | object;
    };
    editor_theme: string;
    user_theme_post_id: string;
    urls: {
      listings: string;
      send: string;
      back: string;
    };
  };
  mailpoet_is_automation_newsletter: boolean;
  mailpoet_tracking_consent_ask_all?: boolean;
  mailpoet_ai_text_generation_available?: boolean;
}
