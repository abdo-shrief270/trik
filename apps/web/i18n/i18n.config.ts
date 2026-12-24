import { arabicPlural } from '../layers/ui/utils/arabicPlural'

export default defineI18nConfig(() => ({ pluralRules: { ar: arabicPlural } }))
