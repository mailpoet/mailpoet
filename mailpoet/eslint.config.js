const es5Config = require('@mailpoet/eslint-config/eslint-es5.config');
const es6Config = require('@mailpoet/eslint-config/eslint-es6.config');
const esTsConfig = require('@mailpoet/eslint-config/eslint-ts.config');
const globals = require('@mailpoet/eslint-config/globals');

// Free MailPoet must not install, activate or update plugins (WordPress.org guideline 8, see AGENTS.md).
// From JS that means WordPress's plugins REST route or the wp.updates script.
const noPluginInstalls = {
  meta: { type: 'problem', schema: [] },
  create(context) {
    const report = (node) =>
      context.report({
        node,
        message:
          'Free MailPoet must not install, activate or update plugins (WordPress.org guideline 8, see AGENTS.md).',
      });
    const checkText = (node, text) => {
      if (typeof text === 'string' && text.includes('wp/v2/plugins')) {
        report(node);
      }
    };
    return {
      Literal: (node) => checkText(node, node.value),
      TemplateElement: (node) => checkText(node, node.value.cooked),
      MemberExpression: (node) => {
        const object =
          node.object.type === 'MemberExpression'
            ? node.object.property
            : node.object;
        if (object.name === 'wp' && node.property.name === 'updates') {
          report(node);
        }
      },
    };
  },
};

module.exports = [
  {
    ignores: [
      'assets/js/src/vendor/**',
      // Generated from node_modules by tasks/npm_post_install.sh
      'assets/js/src/newsletter-editor/behaviors/tinymce-icons.js',
      'tests/javascript-newsletter-editor/testBundles/**',
    ],
  },
  ...es5Config.map((config) => ({
    ...config,
    files: [
      'assets/js/src/**/*.js',
      'tests/javascript-newsletter-editor/**/*.js',
    ],
  })),
  ...es6Config.map((config) => ({
    ...config,
    files: ['assets/js/src/**/*.jsx', 'tests/javascript/**/*.js'],
  })),
  ...esTsConfig.map((config) => ({
    ...config,
    files: ['assets/js/src/**/*.{ts,tsx}'],
  })),
  ...esTsConfig.map((config) => ({
    ...config,
    files: ['tests/javascript/**/*.ts'],
    languageOptions: {
      ...config.languageOptions,
      globals: {
        ...config.languageOptions?.globals,
        ...globals.mocha,
      },
    },
  })),

  // ES5 config overrides
  {
    files: ['tests/javascript-newsletter-editor/**/*.js'],
    languageOptions: {
      globals: {
        ...globals.mocha,
      },
    },
    rules: {
      'func-names': 0,
    },
  },

  // ES6 config overrides
  {
    files: ['assets/js/src/**/*.jsx', 'tests/javascript/**/*.js'],
    rules: {
      'no-script-url': 0,
      'react/destructuring-assignment': 0, // that would be too many changes to fix this one
      'prefer-destructuring': 0, // that would be too many changes to fix this one
      'jsx-a11y/label-has-for': [
        2,
        {
          required: { some: ['nesting', 'id'] }, // some of our labels are hidden and we cannot nest those
        },
      ],
      'jsx-a11y/anchor-is-valid': 0, // cannot fix this one, it would break wordpress themes
      'jsx-a11y/label-has-associated-control': [
        2,
        {
          either: 'either', // control has to be either nested or associated via htmlFor
        },
      ],
    },
  },

  {
    files: ['assets/js/src/**/*.{js,jsx,ts,tsx}'],
    plugins: {
      mailpoet: { rules: { 'no-plugin-installs': noPluginInstalls } },
    },
    rules: { 'mailpoet/no-plugin-installs': 'error' },
  },

  // TS config overrides
  {
    files: ['assets/js/src/**/*.{ts,tsx}'],
    rules: {
      'react/no-unstable-nested-components': ['error', { allowAsProps: true }],
      'react/jsx-no-useless-fragment': ['error', { allowExpressions: true }],
    },
  },
];
