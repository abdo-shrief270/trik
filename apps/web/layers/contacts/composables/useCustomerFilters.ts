import type { CustomerFilterChip } from '../utils/customers'

/** The words on a customers filter chip (the list's applied filters, the export dialog, a past export's line). */
export function useCustomerFilterLabel() {
  const { t } = useI18n()
  const { tags } = useInboxTags()
  return (chip: CustomerFilterChip): string => {
    switch (chip.id) {
      case 'blocked': return t('customers.filter.blocked')
      case 'tier': return t('customers.filter.tierIs', { tier: t(`customers.tier.${chip.value}`) })
      case 'flag': return t(`customers.filter.flagIs.${chip.value}`)
      case 'marketing':
      case 'utility': return t('customers.filter.consentIs', { purpose: t(`consent.purpose.${chip.id}`), status: t(`consent.status.${chip.value}`) })
      case 'tag': return t('customers.filter.tagIs', { tag: tags.value.find((x) => x.id === chip.value)?.name ?? t('customers.filter.tag') })
      case 'q': return t('customers.export.nameFilter', { name: chip.value })
      default: return t('customers.export.phoneFilter', { phone: chip.value })
    }
  }
}
