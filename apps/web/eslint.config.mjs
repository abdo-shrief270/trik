import withNuxt from './.nuxt/eslint.config.mjs'

// Brand rule: Western digits in both languages. A plain Arabic locale ('ar-EG') in an Intl formatter prints
// Arabic-Indic digits, so the literal is banned: format through the shared formatters / intlLocale()
// ('ar-EG-u-nu-latn'). tests/unit/digits.spec.ts checks the same thing in templates and locale files.
const westernDigits = {
  'no-restricted-syntax': [
    'error',
    {
      selector: 'Literal[value=/^ar(-[A-Za-z]{2,4})*$/][value!="ar"]',
      message: "Plain Arabic locales print Arabic-Indic digits. Use the shared formatters or intlLocale() ('ar-EG-u-nu-latn').",
    },
    {
      selector: 'TemplateElement[value.raw=/^ar-[A-Za-z]{2,4}$/]',
      message: "Plain Arabic locales print Arabic-Indic digits. Use the shared formatters or intlLocale() ('ar-EG-u-nu-latn').",
    },
  ],
}

export default withNuxt(
  { rules: westernDigits },
  // nuxt.config.ts names the language for <html lang>, which is not a number format
  { files: ['nuxt.config.ts'], rules: { 'no-restricted-syntax': 'off' } },
  // the visual checks give the test browser an Egyptian locale on purpose: a formatter that forgets the shared
  // helpers then prints Arabic-Indic digits in the screenshots
  { files: ['tests/visual/**'], rules: { 'no-restricted-syntax': 'off' } },
)
