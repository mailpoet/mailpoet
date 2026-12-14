const webpack = require('webpack');
const { WebpackManifestPlugin } = require('webpack-manifest-plugin');
const WebpackTerserPlugin = require('terser-webpack-plugin');
const WebpackCopyPlugin = require('copy-webpack-plugin');
const path = require('path');
const fs = require('fs');
const wpScriptConfig = require('@wordpress/scripts/config/webpack.config');
const DependencyExtractionWebpackPlugin = require('@wordpress/dependency-extraction-webpack-plugin');
const ForkTsCheckerWebpackPlugin = require('fork-ts-checker-webpack-plugin');

const globalPrefix = 'MailPoetLib';
const PRODUCTION_ENV = process.env.NODE_ENV === 'production';
const manifestSeed = {};

const stats = {
  preset: 'minimal',
  assets: false,
  modules: false,
  chunks: true,
};

// A custom plugin to copy a file without Webpack processing it in
// production mode. This is needed for the happiness-assistant-widget.js
// because it would occasionally fail to process in CI.
class DirectCopyPlugin {
  constructor(options) {
    this.options = options;
  }

  apply(compiler) {
    compiler.hooks.afterEmit.tapAsync(
      'DirectCopyPlugin',
      (_compilation, callback) => {
        const sourcePath = path.resolve(__dirname, this.options.from);
        const targetPath = path.resolve(__dirname, this.options.to);

        // Ensure target directory exists
        const targetDir = path.dirname(targetPath);
        if (!fs.existsSync(targetDir)) {
          fs.mkdirSync(targetDir, { recursive: true });
        }

        // Copy file directly
        fs.copyFileSync(sourcePath, targetPath);
        callback();
      },
    );
  }
}

// Base config
// Keep translator comments, which make-pot reads from the built files.
const keepTranslatorComments = /translators:/i;

const baseConfig = {
  stats,
  ignoreWarnings: [
    (warnings) => {
      // Todo: remove this if statement per MAILPOET-4544
      if (
        warnings &&
        [
          'AssetsOverSizeLimitWarning',
          'EntrypointsOverSizeLimitWarning',
          'NoAsyncChunksWarning',
        ].includes(warnings.name)
      ) {
        return true;
      }

      // only show warnings when watching
      if (process.env.WEBPACK_WATCH || process.argv.includes('--watch')) {
        return false;
      }

      if (warnings) {
        console.warn(warnings);
        process.emitWarning(warnings); // emit for listeners
        process.exit(1);
      }

      return false;
    },
  ],
  mode: PRODUCTION_ENV ? 'production' : 'development',
  devtool: PRODUCTION_ENV ? undefined : 'eval-source-map',
  cache: true,
  bail: PRODUCTION_ENV,
  context: __dirname,
  watchOptions: {
    aggregateTimeout: 300,
    poll: true,
  },
  optimization: {
    minimizer: [
      new WebpackTerserPlugin({
        terserOptions: {
          // Keep i18n function names so `wp i18n make-pot` still finds the strings.
          mangle: { reserved: ['__', '_n', '_nx', '_x'] },
          format: { comments: keepTranslatorComments },
        },
        parallel: false,
      }),
    ],
    // Disable chunk splitting — MailPoet bundles all vendor code and serves it
    // from a fixed path that doesn't match the page URL, so dynamically loaded
    // chunks (e.g. @wordpress/latex-to-mathml) would 404.
    splitChunks: false,
  },
  output: {
    publicPath: '', // This is needed to have correct names in WebpackManifestPlugin
    path: path.join(__dirname, 'assets/dist/js'),
    filename: '[name].js',
    chunkFilename: '[name].chunk.js',
  },
  resolve: {
    modules: ['node_modules', 'assets/js/src'],
    fallback: {
      fs: false,
      path: false, // path is used in css module, but we don't use the functionality which requires it
    },
    extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'],
    alias: {
      handlebars: 'handlebars/dist/handlebars.js',
      'backbone.marionette': 'backbone.marionette/lib/backbone.marionette',
      'backbone.supermodel$':
        'backbone.supermodel/build/backbone.supermodel.js',
      'sticky-kit': 'vendor/jquery.sticky-kit.js',
      interact$: 'interact.js/interact.js',
      spectrum$: 'spectrum-colorpicker/spectrum.js',
      'wp-js-hooks': path.resolve(__dirname, 'assets/js/src/hooks.js'),
      blob$: 'blob-tmp/Blob.js',
      chai: 'chai/index.js',
      papaparse: 'papaparse/papaparse.min.js',
      html2canvas: 'html2canvas/dist/html2canvas.js',
      asyncqueue: 'vendor/jquery.asyncqueue.js',
      // Deep import blocked by @wordpress/core-data exports field (used by @woocommerce/data)
      '@wordpress/core-data/build/locks/actions': path.resolve(
        __dirname,
        'node_modules/@wordpress/core-data/build/locks/actions.cjs',
      ),
      '@woocommerce/settings': path.resolve(
        __dirname,
        'assets/js/src/mock-woocommerce-settings.ts',
      ),
      '@automattic/tour-kit': path.resolve(
        __dirname,
        'assets/js/src/mock-empty-module.js',
      ),
    },
  },
  plugins: [
    // Merge async chunks back into their parent to prevent 404s from
    // dynamically loaded modules (e.g. @wordpress/latex-to-mathml)
    new webpack.optimize.LimitChunkCountPlugin({ maxChunks: 1 }),
    ...(PRODUCTION_ENV ? [] : [new ForkTsCheckerWebpackPlugin()]),
  ],
  module: {
    noParse: /node_modules\/lodash\/lodash\.js/,
    rules: [
      // Disable fullySpecified for .mjs files in node_modules (ESM compat)
      {
        test: /\.m?js$/,
        resolve: {
          fullySpecified: false,
        },
      },
      // Rename translator comments in third-party code so the minifier drops
      // them. make-pot would attach them to the next MailPoet string.
      {
        test: /\.[cm]?js$/,
        include: /node_modules/,
        loader: 'string-replace-loader',
        options: {
          search: 'translators:',
          replace: 'vendor note:',
          flags: 'gi',
        },
      },
      // react-datepicker optionally requires date-fns-tz by a computed name,
      // which webpack cannot resolve statically.
      {
        test: /react-datepicker[\\/]dist[\\/]index\.es\.js$/,
        parser: { commonjs: false },
      },
      {
        test: /\.(j|t)sx?$/,
        exclude: /(node_modules|src\/vendor)/,
        loader: 'babel-loader',
        resolve: {
          fullySpecified: false,
        },
      },
      {
        include: path.resolve(
          __dirname,
          'assets/js/src/webpack-admin-expose.js',
        ),
        loader: 'expose-loader',
        options: { exposes: globalPrefix },
      },
      {
        include: require.resolve('underscore'),
        loader: 'expose-loader',
        options: {
          exposes: '_',
        },
      },
      {
        include: /Blob.js$/,
        loader: 'exports-loader',
        options: {
          exports: 'default window.Blob',
        },
      },
      {
        test: /backbone.supermodel/,
        loader: 'exports-loader',
        options: {
          exports: 'default Backbone.SuperModel',
        },
      },
      {
        include: require.resolve('velocity-animate'),
        loader: 'imports-loader',
        options: {
          imports: {
            name: 'jQuery',
            moduleName: 'jquery',
          },
        },
      },
      {
        test: /node_modules\/tinymce/,
        loader: 'string-replace-loader',
        options: {
          // prefix TinyMCE to avoid conflicts with other plugins
          multiple: [
            {
              search: 'window\\.tinymce',
              replace: 'window.mailpoetTinymce',
              flags: 'g',
            },
            {
              search: 'window\\.tinyMCE',
              replace: 'window.mailpoetTinyMCE',
              flags: 'g',
            },
            {
              search: 'tinymce\\.util',
              replace: 'window.mailpoetTinymce.util',
              flags: 'g',
            },
            {
              search: "resolve\\('tinymce",
              replace: "resolve('mailpoetTinymce",
              flags: 'g',
            },
            {
              search: 'tinymce.Resource',
              replace: 'mailpoetTinymce.Resource',
              flags: 'g',
            },
          ],
        },
      },
    ],
  },
};

// React from WordPress, mapped like @wordpress/dependency-extraction-webpack-plugin
// does. The PHP that registers these bundles lists the matching script
// handles: react, react-dom, react-jsx-runtime.
const wordPressReactExternals = {
  react: 'React',
  'react-dom': 'ReactDOM',
  'react-dom/client': 'ReactDOM',
  'react/jsx-runtime': 'ReactJSXRuntime',
};

// Admin config
const adminConfig = {
  name: 'admin',
  entry: {
    vendor: 'webpack-vendor-index.jsx',
    mailpoet: 'webpack-mailpoet-index.jsx',
    admin_vendor: ['prop-types', 'lodash', 'webpack-admin-expose.js'], // libraries shared between free and premium plugin
    admin: 'webpack-admin-index.tsx',
    automation: 'automation/automation.tsx',
    automation_editor: 'automation/editor/index.tsx',
    automation_analytics:
      'automation/integrations/mailpoet/analytics/index.tsx',
    automation_templates: 'automation/templates/index.tsx',
    newsletter_editor: 'newsletter-editor/webpack-index.jsx',
    settings: 'settings/index.tsx',
    tags: 'subscribers/tags/index.tsx',
    email_templates: 'email-templates/index.tsx',
    custom_fields: 'subscribers/custom-fields/index.tsx',
  },
  plugins: [
    ...baseConfig.plugins,
    new webpack.IgnorePlugin({
      resourceRegExp: /^@wordpress\/vips\/worker$/,
    }),
    // Nothing switches moment’s locale, so skip its ~200 KB of bundled locales.
    new webpack.IgnorePlugin({
      resourceRegExp: /^\.\/locale$/,
      contextRegExp: /moment$/,
    }),

    new WebpackCopyPlugin({
      // Mark copied files as minimized so webpack's default CSS minimizer
      // ships them as their packages built them instead of re-minifying.
      patterns: [
        {
          from: 'node_modules/tinymce/skins/ui/oxide',
          to: 'skins/ui/oxide',
          // TinyMCE switches to the .min.css files when any part of the page
          // script URL contains ".min" (e.g. a domain like mindvalley.com),
          // so both CSS variants ship. The .js files are never loaded and the
          // .ts files are only type definitions.
          globOptions: { ignore: ['**/*.js', '**/*.ts'] },
          info: { minimized: true },
        },
        {
          from: 'node_modules/@woocommerce/email-editor/build-style',
          to: 'email-editor/style',
          info: { minimized: true },
        },
      ],
    }),
    new DirectCopyPlugin({
      from: 'assets/js/src/vendor/happiness-assistant-widget.js',
      to: 'assets/dist/js/haw.js',
    }),
  ],
  optimization: {
    // Webpack's default minifier settings, plus translator comments.
    minimizer: [
      new WebpackTerserPlugin({
        terserOptions: {
          compress: { passes: 2 },
          format: { comments: keepTranslatorComments },
        },
      }),
    ],
    runtimeChunk: 'single',
    splitChunks: {
      cacheGroups: {
        commons: {
          name: 'commons',
          chunks: 'initial',
          minChunks: 2,
        },
      },
    },
  },
  externals: [
    {
      jquery: 'jQuery',
      ...wordPressReactExternals,
      '@wordpress/components': ['wp', 'components'],
    },
    // Our code unlocks private APIs of core's components, so it needs core's
    // private-apis. Bundled packages keep their own copy, because core's
    // allowlist rejects some of them (e.g. @wordpress/notices).
    ({ context, request }, callback) => {
      if (
        request === '@wordpress/private-apis' &&
        !context.includes(`${path.sep}node_modules${path.sep}`)
      ) {
        return callback(null, ['wp', 'privateApis'], 'window');
      }
      return callback();
    },
  ],
};

function requestToFormEditorExternal(request) {
  if (request.startsWith('@wordpress/') && request.split('/').length > 2) {
    return false;
  }
  // DependencyExtractionWebpackPlugin has native handling for @wordpress/*
  // packages, for that handling to kick in, we must not return anything from
  // function.
  return;
}

const formEditorConfig = {
  name: 'form_editor',
  entry: {
    form_editor: 'form-editor/form-editor.jsx',
  },
  plugins: [
    ...baseConfig.plugins,
    new DependencyExtractionWebpackPlugin({
      outputFormat: 'json',
      requestToExternal: requestToFormEditorExternal,
    }),
  ],
};

// Public config
const publicConfig = {
  name: 'public',
  entry: {
    // The bundle ships under a .min.js name so optimizer plugins skip
    // re-minifying it. SiteGround Speed Optimizer in particular pipes
    // non-.min.js scripts through the host's tdewolff/minify binary on
    // SiteGround servers, which reorders var declaration lists and breaks
    // this bundle at load time, killing subscription forms.
    'public.min': 'webpack-public-index.jsx',
    // Kept only for backward compatibility: HTML embed snippets generated
    // by the legacy form editor hardcode dist/js/public.js on third-party
    // sites. Such snippets can no longer be generated since MailPoet 3.45.0
    // (Feb 2020), when the legacy form editor was removed, but old copies
    // may still be live. This file is now a small loader that pulls in
    // public.min.js for those snippets. Nothing in the plugin loads it.
    public: 'public-loader.ts',
    'subscriber-time-zone.min': 'subscriber-time-zone.ts',
  },
  plugins: [
    ...baseConfig.plugins,

    // replace MailPoet definition with a smaller version for public
    new webpack.NormalModuleReplacementPlugin(
      /mailpoet\.ts/,
      './mailpoet-public.ts',
    ),
  ],
  externals: {
    jquery: 'jQuery',
  },
};

// Newsletter Editor Tests Config
const testConfig = {
  name: 'test',
  mode: PRODUCTION_ENV ? 'production' : 'development', // Add mode directly to testConfig
  entry: {
    vendor: 'webpack-vendor-index.jsx',
    testNewsletterEditor: [
      'webpack-mailpoet-index.jsx',
      'newsletter-editor/webpack-index.jsx',

      'components/config.spec.js',
      'components/content.spec.js',
      'components/heading.spec.js',
      'components/history.spec.js',
      'components/save.spec.js',
      'components/sidebar.spec.js',
      'components/styles.spec.js',
      'components/communication.spec.js',

      'blocks/automated-latest-content-layout.spec.js',
      'blocks/button.spec.js',
      'blocks/container.spec.js',
      'blocks/coupon.spec.js',
      'blocks/divider.spec.js',
      'blocks/dynamic-products.spec.js',
      'blocks/footer.spec.js',
      'blocks/header.spec.js',
      'blocks/image.spec.js',
      'blocks/posts.spec.js',
      'blocks/products.spec.js',
      'blocks/social.spec.js',
      'blocks/spacer.spec.js',
      'blocks/text.spec.js',

      'tinymce/mailpoet-shortcodes.spec.js',
    ],
  },
  module: {
    ...baseConfig.module,
    rules: [
      {
        test: /\.(j|t)sx?$/,
        exclude: /(node_modules|src\/vendor)/,
        loader: 'babel-loader',
        resolve: { fullySpecified: false },
        options: {
          presets: [['@babel/preset-env', { modules: 'commonjs' }]],
        },
      },
      ...baseConfig.module.rules,
    ],
  },
  output: {
    path: path.join(
      __dirname,
      'tests/javascript-newsletter-editor/testBundles',
    ),
    filename: '[name].js',
  },
  plugins: [
    // replace MailPoet definition with a smaller version for public
    new webpack.NormalModuleReplacementPlugin(
      /mailpoet\.js/,
      './mailpoet-tests.js',
    ),
    // Tests are compiled to CommonJS, so webpack would pick the CJS build of
    // @ariakit/react. It loads React through a require shim that webpack
    // can't resolve, so resolve @ariakit packages to their ESM builds.
    {
      apply: (compiler) => {
        compiler.hooks.normalModuleFactory.tap('AriakitEsm', (factory) => {
          factory.hooks.beforeResolve.tap('AriakitEsm', (data) => {
            if (data.request.startsWith('@ariakit/')) {
              data.dependencyType = 'esm';
            }
          });
        });
      },
    },
  ],
  resolve: {
    modules: [
      'node_modules',
      'assets/js/src',
      'tests/javascript-newsletter-editor/newsletter-editor',
    ],
    extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'],
    alias: {
      handlebars: 'handlebars/dist/handlebars.js',
      'sticky-kit': 'vendor/jquery.sticky-kit.js',
      'backbone.marionette': 'backbone.marionette/lib/backbone.marionette',
      'backbone.supermodel$':
        'backbone.supermodel/build/backbone.supermodel.js',
      blob$: 'blob-tmp/Blob.js',
      'wp-js-hooks': path.resolve(__dirname, 'assets/js/src/hooks.js'),
    },
    fallback: {
      fs: false,
    },
  },
  externals: {
    jquery: 'jQuery',
    interact: 'interact',
    spectrum: 'spectrum',
  },
};

// Form preview config
const formPreviewConfig = {
  name: 'form_preview',
  entry: {
    form_preview: 'form-editor/form-preview.ts',
  },
  externals: {
    jquery: 'jQuery',
  },
};

// Block config
const postEditorBlock = {
  name: 'post_editor_block',
  entry: {
    post_editor_block: 'post-editor-block/blocks.jsx',
  },
  externals: wordPressReactExternals,
};

// Marketing Optin config
function requestToExternal(request) {
  const wcDepMap = {
    '@woocommerce/settings': ['wc', 'wcSettings'],
    '@woocommerce/blocks-checkout': ['wc', 'blocksCheckout'],
    '@woocommerce/block-data': ['wc', 'wcBlocksData'],
  };
  if (wcDepMap[request]) {
    return wcDepMap[request];
  }
  // DependencyExtractionWebpackPlugin has native handling for @wordpress/*
  // packages, for that handling to kick in, we must not return anything from
  // function.
  return;
}

function requestToHandle(request) {
  const wcHandleMap = {
    '@woocommerce/settings': 'wc-settings',
    '@woocommerce/blocks-checkout': 'wc-blocks-checkout',
    '@woocommerce/block-data': 'wc-blocks-data-store',
  };
  if (wcHandleMap[request]) {
    return wcHandleMap[request];
  }
  // DependencyExtractionWebpackPlugin has native handling for @wordpress/*
  // packages, for that handling to kick in, we must not return anything from
  // function.
  return;
}
const marketingOptinBlock = Object.assign({}, wpScriptConfig, {
  stats,
  name: 'marketing_optin_block',
  entry: {
    'marketing-optin-block': '/assets/js/src/marketing-optin-block/index.tsx',
    'marketing-optin-block-frontend':
      '/assets/js/src/marketing-optin-block/frontend.ts',
  },
  output: {
    filename: '[name].js',
    path: path.join(__dirname, 'assets/dist/js/marketing-optin-block'),
  },
  module: Object.assign({}, wpScriptConfig.module, {
    rules: [
      ...wpScriptConfig.module.rules,
      {
        test: /\.(t|j)sx?$/,
        exclude: /node_modules/,
        use: {
          loader: 'babel-loader?cacheDirectory',
          options: {
            presets: ['@wordpress/babel-preset-default'],
          },
        },
      },
    ],
  }),
  resolve: {
    extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'],
  },
  // use only needed plugins from wpScriptConfig and add the custom ones
  plugins: [
    ...wpScriptConfig.plugins.filter(
      (plugin) =>
        plugin.constructor.pluginName === 'mini-css-extract-plugin' ||
        plugin.constructor.name === 'CleanWebpackPlugin',
    ),
    new DependencyExtractionWebpackPlugin({
      injectPolyfill: true,
      requestToExternal,
      requestToHandle,
    }),
    new WebpackCopyPlugin({
      patterns: [
        {
          from: 'assets/js/src/marketing-optin-block/block.json',
          to: 'block.json',
        },
      ],
    }),
  ],
});

const emailEditorBlocks = Object.assign({}, wpScriptConfig, {
  name: 'email-editor-blocks',
  entry: {
    'powered-by-mailpoet-block':
      '/assets/js/src/mailpoet-custom-email-editor-blocks/powered-by-mailpoet/block.tsx',
    'latest-posts-block':
      '/assets/js/src/mailpoet-custom-email-editor-blocks/latest-posts/index.tsx',
  },
  output: {
    filename: '[name].js',
    path: path.join(__dirname, 'assets/dist/js/email-editor-blocks'),
  },
  module: Object.assign({}, wpScriptConfig.module, {
    rules: [
      ...wpScriptConfig.module.rules,
      {
        test: /\.(t|j)sx?$/,
        exclude: /node_modules/,
        use: {
          loader: 'babel-loader?cacheDirectory',
          options: {
            presets: ['@wordpress/babel-preset-default'],
          },
        },
      },
    ],
  }),
  resolve: {
    alias: {
      mailpoet: path.resolve(__dirname, 'assets/js/src/mailpoet.ts'),
    },
    extensions: ['.js', '.jsx', '.ts', '.tsx', '.mjs'],
  },
  // use only needed plugins from wpScriptConfig and add the custom ones
  plugins: [
    ...wpScriptConfig.plugins.filter(
      (plugin) =>
        plugin.constructor.pluginName === 'mini-css-extract-plugin' ||
        plugin.constructor.name === 'CleanWebpackPlugin',
    ),
    new DependencyExtractionWebpackPlugin({
      injectPolyfill: true,
      requestToExternal,
      requestToHandle,
    }),
    new WebpackCopyPlugin({
      patterns: [
        {
          from: 'assets/js/src/mailpoet-custom-email-editor-blocks/powered-by-mailpoet/block.json',
          to: 'powered-by-mailpoet/block.json',
        },
        {
          from: 'assets/js/src/mailpoet-custom-email-editor-blocks/latest-posts/block.json',
          to: 'latest-posts/block.json',
        },
        {
          from: 'assets/js/src/mailpoet-custom-email-editor-blocks/latest-posts/post-template/block.json',
          to: 'latest-posts-template/block.json',
        },
        {
          from: 'assets/js/src/mailpoet-custom-email-editor-blocks/latest-posts/post-content/block.json',
          to: 'latest-posts-post-content/block.json',
        },
      ],
    }),
  ],
});

const emailEditorIntegration = Object.assign({}, wpScriptConfig, {
  name: 'email_editor_integration',
  entry: {
    email_editor_integration: 'mailpoet-email-editor-integration/index.ts',
  },
  output: {
    filename: '[name].js',
    path: path.join(__dirname, 'assets/dist/js/email_editor_integration'),
  },
  resolve: {
    ...wpScriptConfig.resolve,
    modules: ['node_modules', 'assets/js/src'],
    alias: {
      ...(wpScriptConfig.resolve.alias || {}),
      // `require()` resolves the package to its CommonJS build, which bundles
      // a second copy of its dependencies next to the ES module imports. The
      // exports map blocks deep imports, so point at the file; `$` keeps the
      // match exact.
      '@woocommerce/email-editor$': path.resolve(
        __dirname,
        'node_modules/@woocommerce/email-editor/build-module/index.js',
      ),
    },
  },
  plugins: [
    ...wpScriptConfig.plugins,
    // Substitute the `__i18n_text_domain__` identifier used by the
    // @woocommerce/email-editor package so its translation strings extract
    // and translate under the MailPoet text domain instead of `woocommerce`.
    //
    // `DefinePlugin` does a literal source-code substitution: every
    // occurrence of the key in the bundled source is replaced by the
    // value's JS source text verbatim. `JSON.stringify('mailpoet')`
    // returns the seven-character string `"mailpoet"` (quotes included),
    // which becomes a string literal in the output. Passing `'mailpoet'`
    // directly would inject the bare identifier `mailpoet`, which
    // webpack would then try to resolve as a variable reference.
    new webpack.DefinePlugin({
      __i18n_text_domain__: JSON.stringify('mailpoet'),
    }),
    ...(PRODUCTION_ENV ? [] : [new ForkTsCheckerWebpackPlugin()]),
  ],
});

const configs = [
  publicConfig,
  adminConfig,
  formEditorConfig,
  formPreviewConfig,
  postEditorBlock,
  marketingOptinBlock,
  emailEditorBlocks,
  emailEditorIntegration,
];

module.exports = (env) => {
  // Include tests build only if requested
  if (env && env.BUILD_TESTS === 'build') {
    configs.push(testConfig);
  }

  // If only the test build is requested
  if (env && env.BUILD_ONLY_TESTS === 'true') {
    return [testConfig];
  }

  return configs.map((conf) => {
    const config = Object.assign({}, conf);
    if (
      config.name === 'marketing_optin_block' ||
      config.name === 'email_editor' ||
      config.name === 'email_editor_integration'
    ) {
      return config;
    }
    if (config.name !== 'test') {
      config.plugins = config.plugins || [];
      config.plugins.push(
        new WebpackManifestPlugin({
          // create single manifest file for all Webpack configs
          seed: manifestSeed,
        }),
      );
    }
    return Object.assign({}, baseConfig, config);
  });
};
