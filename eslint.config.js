// npm run lint reads this. Development only.
//
// ESLint's recommended rules, and from the WordPress plugin only its i18n rules: the full WordPress preset would
// reformat every line to Prettier's style, which this code does not use.
'use strict';

const js = require('@eslint/js');
const globals = require('globals');
const wordpress = require('@wordpress/eslint-plugin');

module.exports = [
  { ignores: ['vendor/**', 'node_modules/**', 'test-results/**', 'playwright-report/**', '.auth/**', '.superpowers/**'] },
  js.configs.recommended,
  {
    files: ['assets/js/**/*.js'],
    languageOptions: { ecmaVersion: 2022, sourceType: 'script', globals: { ...globals.browser, wp: 'readonly' } },
    plugins: { '@wordpress': wordpress },
    rules: {
      '@wordpress/i18n-text-domain': ['error', { allowedTextDomain: 'burnish' }],
      '@wordpress/i18n-translator-comments': 'error',
      '@wordpress/i18n-no-variables': 'error',
      '@wordpress/i18n-no-flanking-whitespace': 'error',
    },
  },
  {
    files: ['tests/**/*.js', 'eslint.config.js', 'playwright.config.js'],
    languageOptions: { ecmaVersion: 'latest', sourceType: 'commonjs', globals: { ...globals.node, ...globals.browser } },
  },
];
