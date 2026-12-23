<script setup lang="ts">
import type { components } from '~/types/api'
import type { SettingsColumn } from '../../utils/phoneTable'
import { BUTTON_COLOURS, GREETING_MAX, buttonBody, buttonErrors, buttonForm, buttonPreview, type ButtonColour, type ButtonLanguage, type ButtonPosition } from '../../utils/chatLinks'
import { widgetBody, widgetErrors, widgetForm, WIDGET_LIMITS, type ChannelAccount, type WidgetForm } from '../../utils/social'

/**
 * S12, chat on the seller's own site: the chat widgets (the `webchat` feature) and the plain WhatsApp button (#139),
 * with a preview of both. One save bar for whatever was changed.
 */
type ChatLink = components['schemas']['ChatLink']
type WebsiteButton = components['schemas']['WebsiteButton']
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const confirm = useConfirm()
const { can } = usePermissions()
const { enabled, view } = useFeatures()
const { busy, run } = useSettingsAction()
useHead({ title: () => `${t('settingsNav.widget')} · ${t('brand.name')}` })
const webchat = computed(() => enabled('webchat') && can('channels.accounts.view'))
const mayWidgets = computed(() => can('channels.accounts.manage'))
const mayButton = computed(() => can('channels.links.manage'))

// ---- the chat links both of them open
const { data: links } = useAsyncData(() => `chat-link-options:${session.workspaceId}`, async (): Promise<ChatLink[]> => {
  try { return (await call(useApi().GET('/chat-links', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ?? [] } catch { return [] }
}, { default: () => [] })
const linkOptions = (kept: string) => links.value.filter((l) => l.active || l.id === kept).map((l) => ({ value: l.id, label: l.name }))

// ---- widgets
const { data: widgets, status, error, refresh } = useAsyncData(() => `web-widgets:${session.workspaceId}:${webchat.value}`, async () => (webchat.value ? (await call(useApi().GET('/channels/accounts', { params: { ...inWorkspace(), query: { kind: 'webchat' } } }))).data.filter((a) => a.status !== 'disconnected') : []), { default: () => [] as ChannelAccount[] })
const current = ref<ChannelAccount | null | undefined>(undefined) // undefined: none, null: a new one
const wForm = ref<WidgetForm | null>(null)
const wSaved = ref('')
const wTried = ref(false)
// before the list below: a form of the workspace just left must never be saved into this one
watch(() => session.workspaceId, () => { current.value = undefined; wForm.value = null; wTried.value = false })
function edit(a: ChannelAccount | null) {
  current.value = a
  wForm.value = widgetForm(a)
  wSaved.value = JSON.stringify(wForm.value)
  wTried.value = false
}
watch(widgets, (list) => {
  if (wForm.value && JSON.stringify(wForm.value) !== wSaved.value) return // never over what is being typed
  const same = current.value?.id ? list.find((w) => w.id === current.value!.id) : undefined
  if (same ?? list[0]) edit((same ?? list[0])!)
  else if (current.value) { current.value = undefined; wForm.value = null }
}, { immediate: true })
const wDirty = computed(() => {
  if (!wForm.value) return 0
  const was = JSON.parse(wSaved.value) as WidgetForm
  return countChanges({ ...was }, { ...wForm.value })
})
const wErrors = computed(() => (wTried.value && wForm.value ? widgetErrors(wForm.value) : {}))
async function pick(a: ChannelAccount | null) {
  if (a?.id === current.value?.id && current.value !== undefined && a !== null) return
  if (wDirty.value && !(await confirm({ title: t('settingsUi.leave.title'), body: t('settingsUi.leave.body'), confirmLabel: t('settingsUi.leave.confirm'), cancelLabel: t('settingsUi.leave.stay'), tone: 'danger' }))) return
  edit(a)
  await nextTick()
  document.getElementById('widget-form')?.scrollIntoView({ block: 'nearest' })
}
async function toggle(a: ChannelAccount, on: boolean) {
  await run(`on-${a.id}`, async () => {
    const res = await call(useApi().PATCH('/channels/web-widgets/{account}', { params: { ...inWorkspace(), path: { account: a.id! } }, body: { enabled: on } }))
    widgets.value = widgets.value.map((w) => (w.id === a.id ? res.data : w))
    // the open form keeps its other edits
    if (current.value?.id === a.id && wForm.value) {
      wForm.value.enabled = on
      wSaved.value = JSON.stringify({ ...(JSON.parse(wSaved.value) as WidgetForm), enabled: on })
    }
  }, t('settingsUi.saved'))
}
async function remove(a: ChannelAccount) {
  if (!(await confirm({ title: t('settingsUi.widget.deleteTitle', { name: a.name ?? '' }), body: t('settingsUi.widget.deleteBody'), confirmLabel: t('settingsUi.delete'), tone: 'danger' }))) return
  if (await run(a.id!, () => call(useApi().DELETE('/channels/accounts/{account}', { params: { ...inWorkspace(), path: { account: a.id! } } })), t('settingsUi.widget.deleted'))) {
    if (current.value?.id === a.id) { current.value = undefined; wForm.value = null }
    await refresh()
  }
}
const columns = computed<SettingsColumn[]>(() => [
  { id: 'widget', label: t('settingsUi.widget.widget'), primary: true },
  { id: 'sites', label: t('settingsUi.widget.sites') },
  { id: 'link', label: t('settingsUi.widget.continue') },
  { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
  ...(mayWidgets.value ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px' }] : []),
])
const linkName = (id: string | null | undefined) => links.value.find((l) => l.id === id)?.name ?? null

// ---- the WhatsApp button
const { data: button, error: buttonError, refresh: refreshButton } = useAsyncData(() => `website-button:${session.workspaceId}`, async (): Promise<WebsiteButton> => (await call(useApi().GET('/website-button', { params: inWorkspace() }))).data)
const bForm = useSettingsDraft(() => (button.value ? { ...buttonForm(button.value) } : null))
const b = bForm.draft
// the first time, the link most sellers mean is already chosen (and still has to be saved)
const suggested = computed(() => links.value.find((l) => l.active && l.source === 'website')?.id ?? links.value.find((l) => l.active)?.id ?? '')
const bTried = ref(false)
const bErrors = computed(() => (b.value ? buttonErrors(b.value) : {}))
const positions = computed(() => (['right', 'left'] as ButtonPosition[]).map((p) => ({ value: p, label: t(`chatLinks.button.positions.${p}`), disabled: !mayButton.value })))
const colours = computed(() => (Object.keys(BUTTON_COLOURS) as ButtonColour[]).map((c) => ({ value: c, label: t(`chatLinks.button.colours.${c}`), disabled: !mayButton.value })))
const languages = computed(() => (['auto', 'ar', 'en'] as ButtonLanguage[]).map((l) => ({ value: l, label: t(`chatLinks.button.languages.${l}`) })))

// ---- both
const dirty = computed(() => wDirty.value + bForm.changes.value)
function discard() {
  if (current.value === null && !widgets.value.length) { current.value = undefined; wForm.value = null }
  else if (current.value !== undefined) edit(current.value ?? widgets.value[0] ?? null)
  bForm.reset()
  bTried.value = wTried.value = false
}
async function save() {
  const w = wForm.value
  wTried.value = wDirty.value > 0
  bTried.value = bForm.dirty.value
  if ((wDirty.value && w && Object.keys(widgetErrors(w)).length) || (bForm.dirty.value && Object.keys(bErrors.value).length)) {
    await nextTick()
    return void focusFirstInvalid()
  }
  await run('save', async () => {
    if (wDirty.value && w) {
      const body = widgetBody(w)
      const res = current.value?.id
        ? await call(useApi().PATCH('/channels/web-widgets/{account}', { params: { ...inWorkspace(), path: { account: current.value.id } }, body: onlyChanges(widgetBody(JSON.parse(wSaved.value) as WidgetForm), body) }))
        : await call(useApi().POST('/channels/web-widgets', { params: inWorkspace(), body }))
      edit(res.data)
      await refresh()
    }
    if (bForm.dirty.value && b.value) {
      button.value = (await call(useApi().PUT('/website-button', { params: inWorkspace(), body: buttonBody(b.value) }))).data
      bForm.commit({ ...buttonForm(button.value) })
    }
  }, t('settingsUi.saved'), (e) => (e instanceof ApiError && e.code === 'webchat-widget-limit' ? t('settingsUi.widget.limit', { n: formatNumber(WIDGET_LIMITS.widgets, locale.value) }) : e instanceof ApiError && e.status === 422 ? t('settingsUi.widget.invalid') : undefined))
}
async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.success(t('settingsUi.secret.copied')) } catch { toast.error(t('settingsUi.secret.copyFailed')) }
}

// ---- preview
const pageLang = ref<string>(locale.value === 'en' ? 'en' : 'ar')
const bPreview = computed(() => (b.value ? buttonPreview(b.value, pageLang.value as 'ar' | 'en') : null))
const chatShown = computed(() => webchat.value && !!wForm.value?.enabled)
const chatGreeting = computed(() => (pageLang.value === 'ar' ? wForm.value?.greetingAr || wForm.value?.greetingEn : wForm.value?.greetingEn || wForm.value?.greetingAr) ?? '')
const notes = computed(() => [1, 2, 3].map((n) => t(`settingsUi.widget.note${n}`)))
</script>

<template>
  <SettingsFrame :subtitle="t('settingsUi.widget.sub')" permission="channels.links.view" :dirty="mayWidgets || mayButton ? dirty : undefined" :saving="busy === 'save'" @save="save" @discard="discard">
    <UiProblemState v-if="view('webchat') === 'locked' || view('webchat') === 'coming_soon'" :kind="view('webchat') === 'locked' ? 'locked' : 'soon'" :title="t('settingsUi.widget.widgets')" />
    <template v-if="webchat">
      <SettingsCard :title="t('settingsUi.widget.widgets')" :description="t('settingsUi.widget.widgetsSub')">
        <template v-if="mayWidgets && widgets.length < WIDGET_LIMITS.widgets" #actions><UiButton size="sm" variant="secondary" data-new-widget @click="pick(null)"><UiIcon name="plus" :size="14" />{{ t('settingsUi.widget.new') }}</UiButton></template>
        <SettingsTable :caption="t('settingsUi.widget.widgets')" :columns="columns" :rows="widgets" :stack-below="560" clickable :current="current?.id" :loading="status === 'pending' && !widgets.length" :skeleton-rows="1" :error="!!error" @row-click="pick($event)">
          <template #cell-widget="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" @click="pick(row)"><bdi>{{ row.name }}</bdi></button></template>
          <template #cell-sites="{ row }"><span class="block max-w-52 truncate" dir="ltr">{{ row.webchat?.allowed_origins?.[0] ?? '—' }}</span><span v-if="(row.webchat?.allowed_origins?.length ?? 0) > 1" class="block text-caption text-muted">{{ t('settingsUi.widget.moreSites', { n: formatNumber(row.webchat!.allowed_origins!.length - 1, locale) }) }}</span></template>
          <template #cell-link="{ row }"><bdi v-if="linkName(row.webchat?.chat_link_id)">{{ linkName(row.webchat?.chat_link_id) }}</bdi><span v-else class="text-muted">{{ t('settingsUi.none') }}</span></template>
          <template #cell-on="{ row }"><UiSwitch :model-value="!!row.webchat?.enabled" :label="t('settingsUi.widget.showOne', { name: row.name ?? '' })" hide-label :disabled="!mayWidgets" :loading="busy === `on-${row.id}`" @update:model-value="toggle(row, $event)" /></template>
          <template #cell-actions="{ row }"><UiButton icon="trash" size="sm" variant="ghost" :label="`${t('settingsUi.delete')}: ${row.name}`" :loading="busy === row.id" @click="remove(row)" /></template>
          <template #empty><UiEmptyState compact icon="chat" :title="t('settingsUi.widget.none')" :body="t('settingsUi.widget.noneBody')" /></template>
          <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
        </SettingsTable>
        <template v-if="widgets.length" #footer>{{ t('settingsUi.widget.count', { n: formatNumber(widgets.length, locale), max: formatNumber(WIDGET_LIMITS.widgets, locale) }) }}</template>
      </SettingsCard>

      <SettingsCard v-if="wForm && current !== undefined" id="widget-form" :title="current?.name ?? t('settingsUi.widget.new')" :description="t('settingsUi.widget.settings')">
        <SettingsRow :label="t('settingsUi.widget.name')" :hint="t('settingsUi.widget.nameHint')"><UiInput v-model="wForm.name" dir="auto" :label="t('settingsUi.widget.name')" hide-label :maxlength="WIDGET_LIMITS.name" :disabled="!mayWidgets" :error="wErrors.name ? t(`forms.${wErrors.name}`) : undefined" /></SettingsRow>
        <SettingsRow :label="t('settingsUi.widget.sites')" :hint="t('settingsUi.widget.sitesHint')">
          <div class="flex w-full flex-col items-start gap-2">
            <div v-for="(_, i) in wForm.sites" :key="i" class="flex w-full items-start gap-1">
              <UiInput v-model="wForm.sites[i]!" class="min-w-0 flex-1" type="url" dir="ltr" placeholder="https://yourshop.com" :label="t('settingsUi.widget.site', { n: formatNumber(i + 1, locale) })" hide-label :disabled="!mayWidgets" :error="wErrors.sites?.[i] ? t('settingsUi.widget.siteInvalid') : wErrors.none && i === 0 ? t('forms.required') : undefined" />
              <UiButton v-if="mayWidgets && wForm.sites.length > 1" icon="x" variant="ghost" :label="t('settingsUi.widget.removeSite', { n: formatNumber(i + 1, locale) })" @click="wForm.sites.splice(i, 1)" />
            </div>
            <UiButton v-if="mayWidgets && wForm.sites.length < WIDGET_LIMITS.sites" size="sm" variant="secondary" @click="wForm.sites.push('')"><UiIcon name="plus" :size="14" />{{ t('settingsUi.widget.addSite') }}</UiButton>
          </div>
        </SettingsRow>
        <SettingsRow :label="t('settingsUi.widget.continue')" :hint="t('settingsUi.widget.continueHint')"><UiSelect v-model="wForm.link" :label="t('settingsUi.widget.continue')" hide-label :options="[{ value: '', label: t('settingsUi.none') }, ...linkOptions(wForm.link)]" :disabled="!mayWidgets" /></SettingsRow>
        <SettingsRow :label="t('settingsUi.widget.greetingAr')" :hint="t('settingsUi.optionalUpTo', { n: formatNumber(WIDGET_LIMITS.greeting, locale) })"><UiInput v-model="wForm.greetingAr" dir="rtl" :label="t('settingsUi.widget.greetingAr')" hide-label :maxlength="WIDGET_LIMITS.greeting" :disabled="!mayWidgets" /></SettingsRow>
        <SettingsRow :label="t('settingsUi.widget.greetingEn')"><UiInput v-model="wForm.greetingEn" dir="ltr" :label="t('settingsUi.widget.greetingEn')" hide-label :maxlength="WIDGET_LIMITS.greeting" :disabled="!mayWidgets" /></SettingsRow>
        <SettingsRow v-if="current === null" :label="t('settingsUi.widget.show')" :hint="t('settingsUi.widget.showHint')" inline><UiSwitch v-model="wForm.enabled" :label="t('settingsUi.widget.show')" hide-label :disabled="!mayWidgets" /></SettingsRow>
        <SettingsRow v-if="current?.webchat?.key" :label="t('settingsUi.widget.key')" :hint="t('settingsUi.widget.keyHint')">
          <span class="flex min-w-0 items-center gap-1 md:justify-end"><code class="min-w-0 truncate text-caption" dir="ltr">{{ current.webchat.key }}</code><UiButton icon="copy" size="sm" variant="ghost" :label="t('settingsUi.widget.copyKey')" @click="copy(current.webchat.key!)" /></span>
        </SettingsRow>
      </SettingsCard>
    </template>

    <UiErrorState v-if="buttonError" :message="t('errors.generic')" @retry="refreshButton()" />
    <SettingsCard v-else id="button" :title="t('chatLinks.button.title')" :description="t('chatLinks.button.sub')">
      <div v-if="!b" class="p-4"><UiSkeletonRows shape="lines" :rows="5" /></div>
      <UiEmptyState v-else-if="!links.length" compact icon="link" :title="t('chatLinks.button.needLinkTitle')" :body="t('chatLinks.button.needLinkBody')"><UiButton v-if="mayButton" size="sm" to="/settings/chat-links">{{ t('chatLinks.new') }}</UiButton></UiEmptyState>
      <template v-else>
        <SettingsRow :label="t('chatLinks.button.enabled')" :hint="t('chatLinks.button.enabledHint')" inline><UiSwitch v-model="b.enabled" :label="t('chatLinks.button.enabled')" hide-label :disabled="!mayButton" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.link')" :hint="t('settingsUi.widget.linkHint')">
          <template v-if="!b.chatLinkId && suggested && mayButton" #label-end><button type="button" class="relative text-caption font-normal text-indigo hit-44" @click="b.chatLinkId = suggested">{{ t('settingsUi.widget.use', { name: linkName(suggested) ?? '' }) }}</button></template>
          <UiSelect v-model="b.chatLinkId" :label="t('chatLinks.button.link')" hide-label :options="linkOptions(b.chatLinkId)" :placeholder="t('chatLinks.button.linkPlaceholder')" :disabled="!mayButton" :error="bTried && bErrors.link ? t('chatLinks.button.linkRequired') : undefined" />
        </SettingsRow>
        <SettingsRow :label="t('chatLinks.button.position')"><UiSegmented v-model="b.position" :label="t('chatLinks.button.position')" :options="positions" class="max-md:[&>*]:flex-1" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.colour')"><UiSegmented v-model="b.colour" :label="t('chatLinks.button.colour')" :options="colours" class="max-md:[&>*]:flex-1" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.greetingAr')" :hint="t('settingsUi.optionalUpTo', { n: formatNumber(GREETING_MAX, locale) })"><UiInput v-model="b.greetingAr" dir="rtl" :label="t('chatLinks.button.greetingAr')" hide-label :placeholder="t('chatLinks.button.greetingArPlaceholder')" :maxlength="GREETING_MAX" :disabled="!mayButton" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.greetingEn')"><UiInput v-model="b.greetingEn" dir="ltr" :label="t('chatLinks.button.greetingEn')" hide-label :placeholder="t('chatLinks.button.greetingEnPlaceholder')" :maxlength="GREETING_MAX" :disabled="!mayButton" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.language')"><UiSelect v-model="b.language" :label="t('chatLinks.button.language')" hide-label :options="languages" :disabled="!mayButton" /></SettingsRow>
        <SettingsRow :label="t('chatLinks.button.install')" :hint="button?.snippet ? t('chatLinks.button.installSub') : t('chatLinks.button.installFirst')" stack>
          <div v-if="button?.snippet" class="flex w-full flex-col items-start gap-2">
            <pre class="w-full overflow-x-auto rounded-control border border-line bg-surface-sunken px-3 py-2 text-caption" dir="ltr" tabindex="0" :aria-label="t('chatLinks.button.install')" data-snippet><code>{{ button.snippet }}</code></pre>
            <UiButton variant="secondary" size="sm" @click="copy(button.snippet!)"><UiIcon name="copy" :size="14" />{{ t('chatLinks.button.copy') }}</UiButton>
            <p class="text-caption text-muted">{{ t('chatLinks.button.installHint') }}</p>
          </div>
        </SettingsRow>
      </template>
    </SettingsCard>

    <template #aside>
      <SettingsCard v-if="b" :title="t('chatLinks.button.preview')" padded>
        <UiSegmented v-model="pageLang" class="mb-3" size="sm" :label="t('chatLinks.button.previewPage')" :options="[{ value: 'ar', label: t('chatLinks.button.languages.ar') }, { value: 'en', label: t('chatLinks.button.languages.en') }]" />
        <!-- a sketch of a shop page: the chat window, or the button where its script puts it. Always light, as a site is. -->
        <div class="relative h-72 overflow-hidden rounded-card border border-line bg-surface-sunken" :dir="pageLang === 'ar' ? 'rtl' : 'ltr'" aria-hidden="true" data-button-preview data-theme="light">
          <div class="space-y-2 p-3"><div class="h-2.5 w-2/3 rounded-chip bg-ink/10" /><div class="h-2.5 w-1/2 rounded-chip bg-ink/10" /><div class="mt-3 h-14 w-full rounded-chip bg-ink/5" /></div>
          <div v-if="chatShown" class="absolute end-3 bottom-3 w-44 overflow-hidden rounded-card border border-line bg-surface text-caption text-ink shadow-2">
            <p class="truncate bg-indigo px-2.5 py-1.5 font-medium text-white">{{ session.workspace?.name }}</p>
            <div class="p-2.5"><p v-if="chatGreeting" class="w-fit rounded-control bg-surface-sunken px-2 py-1 break-words">{{ chatGreeting }}</p></div>
            <p class="border-t border-line px-2.5 py-1.5 text-muted">{{ pageLang === 'ar' ? 'اكتب رسالة' : 'Write a message' }}</p>
            <p v-if="wForm?.link" class="border-t border-line px-2.5 py-1.5 text-success">{{ pageLang === 'ar' ? 'كمّل على WhatsApp' : 'Continue on WhatsApp' }}</p>
          </div>
          <div v-if="b.enabled && bPreview && !(chatShown && (bPreview.side === 'right') === (pageLang === 'en'))" class="absolute bottom-3 flex max-w-32 flex-col gap-2" :class="bPreview.side === 'left' ? 'left-3 items-start' : 'right-3 items-end'">
            <p v-if="bPreview.greeting" class="rounded-card bg-surface px-2.5 py-1.5 text-caption text-ink shadow-2" :dir="bPreview.lang === 'ar' ? 'rtl' : 'ltr'" data-preview-greeting>{{ bPreview.greeting }}</p>
            <span class="flex size-10 items-center justify-center rounded-pill shadow-2" :class="b.colour === 'light' ? 'border border-line' : ''" :style="{ background: bPreview.background }">
              <svg viewBox="0 0 24 24" class="size-5.5" :fill="bPreview.icon"><path d="M12 2C6.48 2 2 6.03 2 11c0 2.4 1.05 4.58 2.77 6.2L4 22l4.93-1.6c.98.29 2.01.45 3.07.45 5.52 0 10-4.03 10-9.05S17.52 2 12 2z" /></svg>
            </span>
          </div>
        </div>
        <p v-if="chatShown && b.enabled" class="mt-2 text-caption text-muted">{{ t('settingsUi.widget.oneOrOther') }}</p>
      </SettingsCard>
      <SettingsNotes :title="t('settingsUi.howItWorks')" :items="webchat ? notes : [t('settingsUi.widget.note4')]" :href="helpUrl('website-button', locale)" />
    </template>
  </SettingsFrame>
</template>
