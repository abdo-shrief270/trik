<script setup lang="ts">
import { refusalFacts, type ContactFlag, type ContactProfile } from '../../contacts/utils/customers'
import { FLAG_PERMISSION, REASON_MAX, reasonError, teamFlag, trikFlags, type SafetyContact } from '../utils/customerSafety'

/**
 * "Flag this customer" and "Remove the flag?" (W62, W62-M; #79): a dialog from `md`, a bottom sheet on a phone.
 * It shows the flags Trik already worked out from the orders, takes the team's reason (required, 500 characters),
 * sends the request itself and answers the new profile. With the team's flag already on, it asks to remove it.
 *
 *   <CustomerFlagDialog v-model="flagging" :contact="customer" @done="(profile) => (customer = profile)" />
 *
 * `contact`: `{ id, name, phone?, blocked?, flags? }` (a `ContactProfile` fits). Emits `done` with the updated
 * `ContactProfile`. Renders nothing for a role without `contacts.contacts.update`. A failure stays in the dialog,
 * above the buttons, with the reason kept.
 */
const props = defineProps<{ contact: SafetyContact | null }>()
const emit = defineEmits<{ done: [profile: ContactProfile] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const formId = useId() // more than one of these can be in the document: the button must send its own form
const toast = useToast()
const { can } = usePermissions()
const actions = useCustomerSafety(() => props.contact?.id)

const allowed = computed(() => can(FLAG_PERMISSION))
const name = computed(() => props.contact?.name || t('contacts.noName'))
const removing = ref(false)
const reason = ref('')
const attempted = ref(false)
const field = ref<{ focus: () => void } | null>(null)
watch(open, async (v) => {
  if (!v) return
  removing.value = !!teamFlag(props.contact)
  reason.value = ''
  attempted.value = false
  actions.error.value = ''
  await nextTick()
  await nextTick()
  field.value?.focus()
})
const mine = computed(() => teamFlag(props.contact))
const others = computed(() => trikFlags(props.contact))
const reasonProblem = computed(() => {
  const problem = attempted.value ? reasonError('flag', reason.value) : null
  return problem === 'required' ? t('customers.flag.reasonRequired') : problem ? t('forms.tooLong') : undefined
})
const num = (n: number) => formatNumber(n, locale.value)
function facts(flag: ContactFlag): string {
  const f = refusalFacts(flag)
  return f ? t('customerSafety.flag.refusedOf', { refused: num(f.refused), finished: num(f.finished) }, f.finished) : ''
}

async function submit() {
  attempted.value = true
  if (reasonError('flag', reason.value)) return void field.value?.focus()
  const profile = await actions.flag(reason.value)
  if (!profile) return
  open.value = false
  emit('done', profile)
  toast.success(t('customers.flag.done'))
}
async function remove() {
  const profile = await actions.unflag()
  if (!profile) return
  open.value = false
  emit('done', profile)
  toast.success(t('customers.flag.undone'))
}
</script>

<template>
  <CustomerToolDialog v-if="allowed && contact" v-model="open" :title="removing ? t('customers.flag.removeTitle') : t('customers.flag.title', { name })" :dismissible="!actions.busy.value">
    <!-- remove the team's flag -->
    <div v-if="removing" class="space-y-3">
      <p class="text-muted">{{ t('customers.flag.removeBody') }}</p>
      <div v-if="mine" class="flex gap-2.5 rounded-card border border-line px-3 py-2.5">
        <UiIcon name="flag" :size="16" class="mt-0.5 shrink-0 text-warning" />
        <div class="min-w-0">
          <p class="font-semibold">{{ t('customers.flags.code.manual') }}</p>
          <p class="text-caption break-words text-muted" dir="auto">{{ mine.reason || t('customers.flags.manualNoReason') }}</p>
          <p v-if="mine.at" class="text-caption text-muted"><bdi>{{ formatDate(mine.at, locale, 'medium') }}</bdi></p>
        </div>
      </div>
      <UiAlert v-if="actions.error.value" tone="danger" live="assertive">{{ actions.error.value }}</UiAlert>
    </div>

    <!-- add a flag -->
    <form v-else :id="formId" class="space-y-3.5" novalidate @submit.prevent="submit">
      <p class="text-muted">{{ t('customers.flag.body') }}</p>
      <div v-if="others.length" class="rounded-card border border-line px-3 py-2.5">
        <p class="text-caption text-muted">{{ t('customerSafety.flag.already') }}</p>
        <ul class="mt-1.5 space-y-1.5">
          <li v-for="f in others" :key="f.code" class="flex items-start gap-2.5">
            <UiIcon name="alert" :size="16" class="mt-0.5 shrink-0 text-danger" />
            <span class="min-w-0 flex-1"><strong class="font-semibold">{{ t(`customers.flags.code.${f.code}`) }}</strong><template v-if="facts(f)"> · {{ facts(f) }}</template></span>
            <UiChip tone="mute" class="shrink-0">{{ t('customerSafety.flag.byTrik') }}</UiChip>
          </li>
        </ul>
      </div>
      <UiTextarea
        ref="field" v-model="reason" :label="t('customers.flag.reason')" :hint="t('customers.flag.reasonHint')"
        :error="reasonProblem" :maxlength="REASON_MAX" :rows="3" dir="auto" required :disabled="actions.busy.value"
      />
      <UiAlert v-if="actions.error.value" tone="danger" live="assertive">{{ actions.error.value }}</UiAlert>
    </form>

    <template #footer>
      <UiButton variant="ghost" :disabled="actions.busy.value" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="removing" class="max-md:flex-1" variant="danger" :loading="actions.busy.value" data-confirm @click="remove">{{ t('customers.flag.remove') }}</UiButton>
      <UiButton v-else class="max-md:flex-1" type="submit" :form="formId" :loading="actions.busy.value" data-confirm>{{ t('customers.flag.confirm') }}</UiButton>
    </template>
  </CustomerToolDialog>
</template>
