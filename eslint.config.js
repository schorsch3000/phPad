// Static analysis for the JavaScript: the browser code in frontend/src, plus the Node scripts and tests.
import js from '@eslint/js';
import globals from 'globals';

export default [
    {
        ignores: [
            'htdocs/assets/',
            'connector/internal/ydoc/yjs.js',
            'node_modules/',
            'vendor/',
            'dev/run/',
            'test-results/',
            'playwright-report/',
            '.az/',
        ],
    },
    js.configs.recommended,
    {
        files: ['frontend/src/**/*.js'],
        languageOptions: { globals: globals.browser },
    },
    {
        files: ['frontend/build.mjs', 'connector/js/build.mjs', 'dev/**/*.mjs', 'tests/e2e/**/*.js', '*.config.js'],
        languageOptions: { globals: globals.node },
    },
    {
        files: ['tests/e2e/**/*.js'],
        // page.evaluate() callbacks run in the browser
        languageOptions: { globals: { ...globals.node, ...globals.browser } },
    },
    {
        rules: {
            'no-unused-vars': ['error', { argsIgnorePattern: '^_', caughtErrors: 'none' }],
        },
    },
];
