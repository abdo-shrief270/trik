import js from '@eslint/js'
import vue from 'eslint-plugin-vue'
import globals from 'globals'
import ts from 'typescript-eslint'

// Brand rule: Western digits in both languages (as in apps/web): a plain Arabic locale prints Arabic-Indic digits.
const westernDigits = { selector: 'Literal[value=/^ar(-[A-Za-z]{2,4})*$/][value!="ar"]', message: "Use locale() in src/i18n.ts ('ar-EG-u-nu-latn')." }

export default ts.config(
  { ignores: ['dist/', 'test-results/', 'extensions/*/dist/'] },
  js.configs.recommended,
  ...ts.configs.recommended,
  ...vue.configs['flat/essential'],
  {
    languageOptions: { globals: { ...globals.browser, shopify: 'readonly' } },
    rules: { 'no-restricted-syntax': ['error', westernDigits], 'no-undef': 'off' },
  },
  {
    files: ['**/*.vue'],
    languageOptions: { parserOptions: { parser: ts.parser } },
    rules: {
      'vue/multi-word-component-names': 'off',
      'vue/no-deprecated-slot-attribute': 'off', // `slot` here is the web component's own attribute
    },
  },
  { files: ['**/*.d.ts'], rules: { 'no-shadow-restricted-names': 'off' } }, // Shopify CLI's own form
  { files: ['tests/**'], rules: { 'no-restricted-syntax': 'off' } },
)
