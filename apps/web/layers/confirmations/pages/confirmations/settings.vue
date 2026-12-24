<script setup lang="ts">
import { previewFromComponents } from '../../../settings/utils/whatsappTemplates'
import { approvedLanguages, missingIn, pickLanguage } from '../../../settings/utils/templateLanguage'
import { blockingTemplates, rulesFlow, rulesForm, templateGone, templateProblems, withCurrent, wrongLanguage, type ConfirmationSettings } from '../../utils/rules'

/**
 * S14, confirmation rules (PUT /confirmation/settings): the number and the approved template, reminders, the address
 * and change requests, the power-ups, and the automatic replies. Off until an approved template is saved (the API
 * enforces it too). The switch saves at once; everything else waits for "Save the rules". What a deposit asks for is
 * in Payments (S18).
 */
const { t, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn, enabled } = useFeatures()
useHead({ title: () => `${t('rules.title')} · ${t('brand.name')}` })
const readOnly = computed(() => !can('confirmation.settings.manage'))

const { data, status, error, refresh } = useAsyncData(
  () => `confirmation-settings:${session.workspaceId}`,
  async () => rulesForm((await call(useApi().GET('/confirmation/settings', { params: inWorkspace() }))).data),
  { watch: [() => session.workspaceId] },
)
const form = useSettingsDraft(() => data.value)
const draft = form.draft
const problem = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })

const { numbers, active, loaded } = useWhatsAppNumbers()
const { templates, options: templateOptions, numberId, known } = useApprovedTemplates(() => draft.value?.number_id)
const numberOptions = computed(() => numbers.value.map((n) => ({ value: n.id ?? '', label: [n.verified_name, n.display_phone_number].filter(Boolean).join(' · ') || (n.external_id ?? '') })))
const LANGUAGE: Record<string, string> = { ar: 'shipping.lang.ar', en: 'shipping.lang.en', en_US: 'shipping.lang.en', en_GB: 'shipping.lang.en' }
const languageName = (code: string) => (LANGUAGE[code] ? t(LANGUAGE[code]!) : code)
/** Two English codes would read the same: then the code is said too. */
const languageLabel = (code: string, among: readonly string[]) => (among.some((l) => l !== code && languageName(l) === languageName(code)) ? `${languageName(code)} (${code})` : languageName(code))
const withLanguage = (current: string | null | undefined, none: string, only?: string) => templateOptions(current, none, only).map((o) => {
  const all = approvedLanguages(templates.value, o.value)
  return all.length ? { ...o, label: `${o.label} · ${all.map((l) => languageLabel(l, all)).join(t('customers.listJoin'))}` } : o
})

// ---- the language: the confirmation, the reminder and the address request are all sent in the confirmation template's
const languages = computed(() => approvedLanguages(templates.value, draft.value?.template_name))
function chooseTemplate(name: string) {
  if (!draft.value) return
  draft.value.template_name = name || null
  const language = pickLanguage(approvedLanguages(templates.value, name), form.base.value?.template_language)
  if (language) draft.value.template_language = language
}
/** The number, the template and its language are as saved. */
const asSaved = computed(() => (['number_id', 'template_name', 'template_language'] as const).every((k) => form.base.value?.[k] === draft.value?.[k]))
/** Another number has its own templates: the same name may be approved there in another language. */
watch(templates, () => {
  const now = draft.value
  if (known.value && now && !asSaved.value && missingIn(templates.value, now.template_name, now.template_language)) chooseTemplate(now.template_name ?? '')
})
const outOfLanguage = computed(() => (known.value && draft.value ? templateProblems(draft.value, templates.value) : []))
const languageError = (field: 'reminder_template_name' | 'address_template_name') =>
  errors.value[field] ? errors.value[field] : outOfLanguage.value.includes(field) ? t('rulesPage.language.missing', { language: languageName(draft.value?.template_language ?? 'ar') }) : undefined
/** What is saved can't be sent. Said while the template, its language and the number are as saved: an edit already settles it. */
const savedWrong = computed(() => (known.value && draft.value && asSaved.value ? wrongLanguage(draft.value, templates.value) : null))
/** What is saved is approved in no language any more: nothing to switch to, another template has to be chosen. */
const savedGone = computed(() => known.value && !!draft.value && asSaved.value && templateGone(draft.value, templates.value))
const blocking = computed(() => (known.value && draft.value && form.base.value ? blockingTemplates(draft.value, form.base.value, templates.value) : []))
const fixLanguage = (language: string) => run('language', () => put({ template_language: language }), t('rulesPage.language.fixed', { language: languageName(language) }), explain)
const minutes = (m: number) => (m < 60 || m % 60 ? t(`rules.minutes.${pluralForm(m, locale.value)}`, { n: m }) : t(`rules.hours.${pluralForm(m / 60, locale.value)}`, { n: m / 60 }))
const minuteOptions = (current: number | undefined) => withCurrent([15, 30, 60, 120, 240, 720, 1440], current).map((m) => ({ value: String(m), label: minutes(m) }))

const errors = ref<Record<string, string>>({})
const refused = useRefusedTemplates()
// another template or another language: what was refused about the last one isn't true of this one
const TEMPLATES = ['template_name', 'template_language', 'reminder_template_name', 'address_template_name'] as const
watch(() => TEMPLATES.map((k) => draft.value?.[k]), (now, was) => {
  const other = TEMPLATES.filter((_, i) => now[1] !== was[1] || now[i] !== was[i]) as string[] // [1]: the language, which all of them share
  if (other.length) errors.value = Object.fromEntries(Object.entries(errors.value).filter(([k]) => !other.includes(k)))
})
function explain(e: unknown): string | undefined {
  const wrong = refused(e)
  if (wrong) {
    errors.value = wrong
    void nextTick(() => focusFirstInvalid(document))
    return t('rulesPage.fix')
  }
  if (!(e instanceof ApiError) || !e.problem.errors) return undefined
  errors.value = Object.fromEntries(Object.entries(e.problem.errors).map(([k, v]) => [k, serverFieldKey(v[0]) ? t(serverFieldKey(v[0])!) : (v[0] ?? '')]))
  void nextTick(() => focusFirstInvalid(document))
  return t('rulesPage.fix')
}
const { busy, run } = useSettingsAction()
async function save() {
  if (!draft.value) return
  errors.value = {}
  const untitled = draft.value.upsell.offers?.findIndex((o) => !o.title.trim()) ?? -1
  if (untitled >= 0) errors.value[`upsell.offers.${untitled}.title`] = t('rulesPage.offerTitle')
  if (draft.value.enabled && !draft.value.template_name) errors.value.template_name = t('rules.needTemplate')
  const unpriced = draft.value.upsell.offers?.some((o) => Number.isNaN(o.price)) // not an amount: the field says so
  if (Object.keys(errors.value).length || blocking.value.length || unpriced) {
    toast.error(t('rulesPage.fix'))
    return void nextTick(() => focusFirstInvalid(document))
  }
  await run('save', async () => { await put(form.patch()); form.commit(data.value!) }, t('rules.saved'), explain)
}
async function put(body: Partial<ConfirmationSettings>) {
  const res = await call(useApi().PUT('/confirmation/settings', { params: inWorkspace(), body: body as ConfirmationSettings }))
  data.value = rulesForm(res.data)
}
/** The switch alone, at once: an edit of the rest stays a draft. */
async function toggle(on: boolean) {
  await run('enabled', async () => {
    if (draft.value) draft.value.enabled = form.base.value?.enabled // the switch is not one of the edits
    await put({ enabled: on })
  }, t(on ? 'rulesPage.on' : 'rulesPage.offDone'), explain)
}
const savedTemplate = computed(() => !!form.base.value?.template_name)

// ---- beside the page: the message, the path of an order, and how it went
const preview = computed(() => {
  const named = templates.value.filter((x) => x.name === draft.value?.template_name)
  const tpl = named.find((x) => x.language === draft.value?.template_language) ?? named[0]
  return tpl ? previewFromComponents(tpl.components, tpl.language ?? 'ar') : null
})
const fromName = computed(() => numberOptions.value.find((o) => o.value === numberId.value)?.label ?? '')
const flow = computed(() => (draft.value ? rulesFlow(draft.value, { risk: optIn('risk_actions') && optIn('risk'), checks: optIn('order_checks') }) : []))
const flowText = (s: (typeof flow.value)[number]): [string, string] => {
  const n = { from: s.from, to: s.to, minutes: minutes(draft.value?.reminder_after_minutes ?? 120), wait: minutes(draft.value?.escalate_after_minutes ?? 120), count: draft.value?.max_reminders ?? 1 }
  if (s.id === 'arrives') return [t('rulesPage.flow.arrives'), t('rulesPage.flow.arrivesSub')]
  if (s.id === 'message') return [s.to === undefined ? t('rulesPage.flow.every') : t('rulesPage.flow.under', { to: s.to }), t('rulesPage.flow.message')]
  if (s.id === 'reminder') {
    const quiet = optIn('confirmation_ladder') ? draft.value?.ladder.quiet_hours?.split('-') : null
    return [t('rulesPage.flow.noAnswer', n), t('rulesPage.flow.reminders', { n: n.count }, n.count) + (quiet ? t('rulesPage.flow.notBetween', { from: quiet[0], to: quiet[1] }) : '')]
  }
  if (s.id === 'escalate') return [t('rulesPage.flow.still', n), t('rulesPage.flow.needsCall')]
  return [s.to === undefined ? t('rulesPage.flow.from', n) : t('rulesPage.flow.between', n), t(`rulesPage.flow.${s.id}`)]
}
const DOT = { info: 'bg-indigo', warn: 'bg-warning', bad: 'bg-danger', muted: 'bg-line-strong' }

const { data: report } = useAsyncData(
  () => `confirmation-report:${session.workspaceId}`,
  async () => {
    if (!can('analytics.reports.view')) return null
    try { return (await call(useApi().GET('/analytics/confirmation', { params: inWorkspace() }))).data ?? null } catch { return null }
  },
  { watch: [() => session.workspaceId, () => can('analytics.reports.view')] },
)
const facts = computed(() => {
  const r = report.value
  if (!r?.totals.placed) return []
  const alone = r.by_channel.whatsapp ?? 0
  return [
    { label: t('rulesPage.report.placed'), value: formatNumber(r.totals.placed, locale.value) },
    { label: t('rulesPage.report.confirmed'), value: r.confirmation_rate == null ? null : formatPercent(r.confirmation_rate, locale.value, 0) },
    { label: t('rulesPage.report.alone'), value: r.totals.confirmed ? formatPercent(alone / r.totals.confirmed, locale.value, 0) : null },
    { label: t('rulesPage.report.cancelled'), value: r.cancellation_rate == null ? null : formatPercent(r.cancellation_rate, locale.value, 0) },
  ]
})
const sections = computed(() => [
  { id: 'message', label: t('rulesPage.tabs.message') }, { id: 'no-answer', label: t('rulesPage.tabs.noAnswer') }, { id: 'address', label: t('rulesPage.tabs.address') },
  ...(optIn('risk_actions') && optIn('risk') ? [{ id: 'risk', label: t('rulesPage.tabs.risk') }] : []),
  ...(optIn('order_checks') ? [{ id: 'checks', label: t('rulesPage.tabs.checks') }] : []),
  { id: optIn('upsell') ? 'after' : 'replies', label: t('rulesPage.tabs.after') },
])
const ready = computed(() => !!draft.value && loaded.value && numbers.value.length > 0)
</script>

<template>
  <SettingsFrame
    :title="t('rules.title')" :subtitle="t('rulesPage.sub')" permission="confirmation.settings.view" :dirty="ready && !readOnly ? form.changes.value : undefined" :saving="busy === 'save'"
    :save-label="t('rules.save')" @save="save" @discard="form.reset(); errors = {}"
  >
    <template v-if="ready" #tabs><SettingsJump :label="t('rules.title')" :sections="sections" /></template>
    <template v-if="error">
      <UiEmptyState v-if="problem?.status === 404" icon="confirm" :title="t('shipping.unavailable.title')" :body="t('rulesPage.unavailable')" />
      <UiErrorState v-else :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" :retrying="status === 'pending'" @retry="refresh()" />
    </template>
    <template v-else-if="!draft || !loaded"><UiSkeleton class="h-20" /><UiSkeleton class="h-64" /><UiSkeleton class="h-64" /></template>
    <UiEmptyState v-else-if="!numbers.length" variant="first-run" icon="call" :title="t('rules.noNumber.title')" :body="t('rules.noNumber.body')">
      <UiButton to="/settings/whatsapp">{{ t('settingsNav.whatsapp') }}</UiButton>
    </UiEmptyState>
    <template v-else>
      <UiAlert v-if="readOnly" tone="info">{{ t('rules.readOnly') }}</UiAlert>
      <UiAlert v-if="savedWrong" tone="danger" data-wrong-language>
        {{ t('rulesPage.language.wrong', { template: `\u2066${draft.template_name}\u2069`, saved: languageName(draft.template_language ?? 'ar') }) }}
        <template v-if="!readOnly" #action><UiButton size="sm" :loading="busy === 'language'" @click="fixLanguage(savedWrong)">{{ t('rulesPage.language.fix', { language: languageName(savedWrong) }) }}</UiButton></template>
      </UiAlert>
      <UiAlert v-if="savedGone" tone="danger" data-template-gone>{{ t('rulesPage.language.gone', { template: `\u2066${draft.template_name}\u2069` }) }}<template #action><UiButton size="sm" variant="secondary" to="/settings/whatsapp?tab=templates">{{ t('rulesPage.language.openTemplates') }}</UiButton></template></UiAlert>
      <SettingsCard>
        <SettingsRow :label="t('rules.enabled')" :hint="savedTemplate ? t('rules.enabledSub') : t('rulesPage.saveTemplateFirst')" inline>
          <span class="text-caption text-muted max-md:hidden">{{ t('settingsUi.savedAtOnce') }}</span>
          <UiSwitch :model-value="!!draft.enabled" :label="t('rules.enabled')" hide-label :loading="busy === 'enabled'" :disabled="readOnly || (!savedTemplate && !draft.enabled)" @update:model-value="toggle" />
        </SettingsRow>
      </SettingsCard>

      <SettingsCard id="message" :title="t('rules.message')">
        <SettingsRow :label="t('rules.number')" :hint="active.length ? undefined : t('rulesPage.noActive')">
          <UiSelect :model-value="numberId ?? ''" class="w-full" :label="t('rules.number')" hide-label :options="numberOptions" :error="errors.number_id" :disabled="readOnly" @update:model-value="draft.number_id = $event || null" />
        </SettingsRow>
        <SettingsRow :label="t('rules.template')" :hint="t('rules.templateHint')">
          <template #label-end><UiHelp :title="t('help.templateStatus.title')" :text="t('help.templateStatus.body')" :href="helpUrl('template-status', locale)" /></template>
          <UiSelect :model-value="draft.template_name ?? ''" class="w-full" :label="t('rules.template')" hide-label :options="withLanguage(draft.template_name, t('rules.chooseTemplate'))" :error="errors.template_name" :disabled="readOnly" @update:model-value="chooseTemplate" />
        </SettingsRow>
        <SettingsRow v-if="languages.length > 1" :label="t('rulesPage.language.label')" :hint="t('rulesPage.language.hint')">
          <UiSelect :model-value="draft.template_language ?? 'ar'" class="w-full" :label="t('rulesPage.language.label')" hide-label :options="languages.map((l) => ({ value: l, label: languageLabel(l, languages) }))" :error="errors.template_language" :disabled="readOnly" @update:model-value="draft.template_language = $event" />
        </SettingsRow>
        <template v-if="!templates.length" #footer>{{ t('rules.noTemplates') }} <NuxtLink to="/settings/whatsapp?tab=templates" class="text-indigo hover:underline">{{ t('settingsNav.whatsapp') }}</NuxtLink></template>
      </SettingsCard>

      <SettingsCard id="no-answer" :title="t('rules.ladder')">
        <SettingsRow :label="t('rules.reminderAfter')">
          <UiSelect :model-value="String(draft.reminder_after_minutes)" class="w-full" :label="t('rules.reminderAfter')" hide-label :options="minuteOptions(draft.reminder_after_minutes)" :disabled="readOnly || !draft.max_reminders" @update:model-value="draft.reminder_after_minutes = Number($event)" />
        </SettingsRow>
        <SettingsRow :label="t('rules.maxReminders')">
          <UiSelect :model-value="String(draft.max_reminders)" class="w-full" :label="t('rules.maxReminders')" hide-label :options="withCurrent([0, 1, 2, 3, 4, 5], draft.max_reminders).map((n) => ({ value: String(n), label: String(n) }))" :disabled="readOnly" @update:model-value="draft.max_reminders = Number($event)" />
        </SettingsRow>
        <SettingsRow :label="t('rules.reminderTemplate')">
          <UiSelect :model-value="draft.reminder_template_name ?? ''" class="w-full" :label="t('rules.reminderTemplate')" hide-label :options="withLanguage(draft.reminder_template_name, t('rules.sameTemplate'), draft.template_language)" :error="languageError('reminder_template_name')" :disabled="readOnly || !draft.max_reminders" @update:model-value="draft.reminder_template_name = $event || null" />
        </SettingsRow>
        <SettingsRow :label="t('rules.escalateAfter')" :hint="t('rules.escalateHint')">
          <UiSelect :model-value="String(draft.escalate_after_minutes)" class="w-full" :label="t('rules.escalateAfter')" hide-label :options="minuteOptions(draft.escalate_after_minutes)" :disabled="readOnly" @update:model-value="draft.escalate_after_minutes = Number($event)" />
        </SettingsRow>
        <ConfirmationPowerupsSettings v-model="draft" part="ladder" :read-only="readOnly" :errors="errors" />
      </SettingsCard>

      <SettingsCard id="address" :title="t('rulesPage.addressTitle')" :description="t('rulesPage.addressSub')">
        <SettingsRow :label="t('rules.address.capture')" :hint="t('rulesPage.addressHint')" inline>
          <template #label-end><UiHelp :title="t('rules.address.title')" :text="t('rules.address.help')" :href="helpUrl('address-capture', locale)" /></template>
          <UiSwitch v-model="draft.address_capture" :label="t('rules.address.capture')" hide-label :disabled="readOnly" />
        </SettingsRow>
        <SettingsRow :label="t('rules.address.template')" :hint="t('rules.address.templateHint')">
          <UiSelect :model-value="draft.address_template_name ?? ''" class="w-full" :label="t('rules.address.template')" hide-label :options="withLanguage(draft.address_template_name, t('rules.address.noTemplate'), draft.template_language)" :error="languageError('address_template_name')" :disabled="readOnly" @update:model-value="draft.address_template_name = $event || null" />
        </SettingsRow>
        <SettingsRow :label="t('rules.change.options')" :hint="t('rules.change.optionsHint')" inline>
          <template #label-end><UiHelp :title="t('rules.change.title')" :text="t('rules.change.help')" :href="helpUrl('change-requests', locale)" /></template>
          <UiSwitch v-model="draft.change_options" :label="t('rules.change.options')" hide-label :disabled="readOnly" />
        </SettingsRow>
      </SettingsCard>

      <ConfirmationPowerupsSettings v-model="draft" :read-only="readOnly" :errors="errors" />

      <SettingsCard id="replies" :title="t('rules.replies')" :description="t('rules.repliesSub')">
        <SettingsRow v-for="k in ['confirmed_reply', 'cancelled_reply', 'change_reply'] as const" :key="k" :label="t(`rules.${k}`)" stack>
          <UiTextarea :model-value="draft[k] ?? ''" class="w-full" :label="t(`rules.${k}`)" hide-label :rows="2" :maxlength="1024" dir="auto" :error="errors[k]" :disabled="readOnly" @update:model-value="draft[k] = $event || null" />
        </SettingsRow>
      </SettingsCard>
    </template>

    <template v-if="ready" #aside>
      <SettingsCard :title="t('rulesPage.preview')" padded>
        <template v-if="preview">
          <WaTemplatePreview :preview="preview" compact />
          <p class="mt-2.5 text-caption text-muted"><bdi dir="ltr">{{ draft?.template_name }}</bdi> · <bdi>{{ fromName }}</bdi></p>
        </template>
        <p v-else class="text-caption text-muted">{{ t('rules.needTemplate') }}</p>
      </SettingsCard>
      <SettingsCard :title="t('rulesPage.flow.title')" padded>
        <ol class="flex flex-col gap-2.5" data-rules-flow>
          <li v-for="s in flow" :key="s.id" class="flex gap-2.5 text-caption">
            <span class="mt-1.5 size-1.5 shrink-0 rounded-pill" :class="DOT[s.tone]" aria-hidden="true" />
            <span class="min-w-0"><span class="block font-medium">{{ flowText(s)[0] }}</span><span class="text-muted">{{ flowText(s)[1] }}</span></span>
          </li>
        </ol>
      </SettingsCard>
      <SettingsCard v-if="facts.length" :title="t('rulesPage.report.title')" padded>
        <SettingsFacts :facts="facts" />
        <NuxtLink v-if="enabled('reports')" to="/reports/confirmation" class="mt-2.5 inline-block text-caption text-indigo hover:underline">{{ t('rulesPage.report.open') }}</NuxtLink>
      </SettingsCard>
    </template>
  </SettingsFrame>
</template>
