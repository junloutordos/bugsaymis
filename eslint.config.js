import js from '@eslint/js'
import vue from 'eslint-plugin-vue'
import globals from 'globals'

// Catches likely bugs, not style. Findings that existed when linting was added are listed in
// eslint-suppressions.json, so only new ones fail. After fixing some: npm run lint:prune
export default [
    { ignores: ['resources/js/ziggy.js', 'public/**', 'vendor/**'] },
    // Old eslint-disable comments were written for other rule sets; don't report them.
    { linterOptions: { reportUnusedDisableDirectives: 'off' } },
    js.configs.recommended,
    ...vue.configs['flat/essential'],
    {
        files: ['resources/js/**/*.{js,mjs,vue}'],
        languageOptions: {
            ecmaVersion: 'latest',
            sourceType: 'module',
            globals: { ...globals.browser, route: 'readonly', axios: 'readonly' },
        },
        rules: {
            // Page components are named after their route (Index, Show), which is fine here.
            'vue/multi-word-component-names': 'off',
            'no-empty': ['error', { allowEmptyCatch: true }],
        },
    },
    {
        files: ['resources/js/audio/*.js'],
        languageOptions: { globals: { ...globals.audioWorklet } },
    },
]
