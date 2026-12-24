<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { api, ApiError, type Settings, type SettingsValues } from '../api'
import { duration, say, t, type Word } from '../i18n'
import Line from '../parts/Line.vue'
import Trouble from '../parts/Trouble.vue'
import Waiting from '../parts/Waiting.vue'
import WhatsAppExample from '../parts/WhatsAppExample.vue'

/** SH5: the few settings that matter; the rest stays in Trik. The rules are the app's own, checked by the server. */
defineProps<{ shop: string }>()

const FIELDS = ['enabled', 'template', 'language', 'remind_after', 'needs_call_after', 'quiet_hours', 'tag_when_confirmed', 'cancel_in_store'] as const
const HOURS = ['20:00', '21:00', '22:00', '23:00', '00:00'].flatMap((from) => ['07:00', '08:00', '09:00', '10:00', '11:00'].map((to) => ({ from, to })))

const loaded = ref<Settings | null>(null)
const failed = ref(false)
const form = reactive({} as SettingsValues)
const notice = ref<Word | null>(null)
const wrong = ref<string[]>([])
const busy = ref(false)

function show(settings: Settings) {
  loaded.value = settings
  for (const field of FIELDS) (form as unknown as Record<string, unknown>)[field] = structuredClone(settings[field])
}
async function load() {
  failed.value = false
  try {
    show(await api.settings())
  } catch {
    failed.value = true
  }
}
onMounted(load)

const same = (a: unknown, b: unknown) => JSON.stringify(a) === JSON.stringify(b)
const change = computed<Partial<SettingsValues>>(() => (loaded.value ? Object.fromEntries(FIELDS.filter((f) => !same(form[f], loaded.value![f])).map((f) => [f, form[f]])) : {}))
const dirty = computed(() => Object.keys(change.value).length > 0)
// Shopify's own bar while something isn't saved: leaving the page asks first
watch(dirty, (is) => void (is ? shopify.saveBar.show('trik-save') : shopify.saveBar.hide('trik-save')))
onBeforeUnmount(() => void shopify.saveBar.hide('trik-save'))

const checked = (e: Event) => (e.currentTarget as HTMLInputElement).checked
const value = (e: Event) => (e.currentTarget as HTMLInputElement).value

const template = computed({
  get: () => (form.template ? `${form.template}|${form.language}` : ''),
  set: (v) => {
    const [name, language] = v.split('|')
    form.template = name || null
    if (language) form.language = language
  },
})
const templates = computed(() => {
  const list = (loaded.value?.options.templates ?? []).map((o) => ({ key: `${o.name}|${o.language}`, label: say(o.label) }))
  return template.value && !list.some((o) => o.key === template.value) ? [{ key: template.value, label: form.template ?? '' }, ...list] : list
})
const quiet = computed({
  get: () => (form.quiet_hours ? `${form.quiet_hours.from}-${form.quiet_hours.to}` : ''),
  set: (v) => {
    const [from, to] = v.split('-')
    form.quiet_hours = from && to ? { from, to } : null
  },
})
const hours = computed(() => {
  const list = HOURS.map((h) => `${h.from}-${h.to}`)
  return quiet.value && !list.includes(quiet.value) ? [quiet.value, ...list] : list
})

async function save() {
  if (!loaded.value || !dirty.value || busy.value) return
  notice.value = null
  wrong.value = []
  busy.value = true
  try {
    show(await api.saveSettings(loaded.value.revision, change.value))
    shopify.toast.show(t('saved'))
  } catch (e) {
    if (e instanceof ApiError && e.status === 409 && e.problem.current) {
      show(e.problem.current as Settings) // never over somebody else's change: theirs is shown, and said
      notice.value = 'changedElsewhere'
    } else if (e instanceof ApiError && e.status === 422) {
      wrong.value = FIELDS.filter((f) => e.field(f))
      notice.value = e.field('enabled') || (e.field('template') && !form.template) ? 'needsTemplateFirst' : 'notSaved'
    } else notice.value = e instanceof ApiError && e.status === 429 ? 'tooMany' : 'notSaved'
  } finally {
    busy.value = false
  }
}
function discard() {
  if (loaded.value) show(loaded.value)
  notice.value = null
  wrong.value = []
}
const error = (field: string) => (wrong.value.includes(field) ? t('notSaved') : '')
</script>

<template>
  <Trouble v-if="failed" @retry="load" />
  <Waiting v-else-if="!loaded" />
  <s-page v-else :heading="t('confirmation')">
    <s-button slot="primary-action" variant="primary" :disabled="!dirty" :loading="busy" @click="save">{{ t('save') }}</s-button>
    <ui-save-bar id="trik-save"><button variant="primary" @click="save">{{ t('save') }}</button><button @click="discard">{{ t('discard') }}</button></ui-save-bar>
    <s-banner v-if="notice" tone="warning">{{ t(notice) }}</s-banner>

    <s-section :heading="t('message')">
      <Line :label="t('confirmCod')">
        <s-switch :label="t('confirmCod')" labelAccessibilityVisibility="exclusive" :checked="form.enabled" @change="form.enabled = checked($event)" />
      </Line>
      <s-divider />
      <Line :label="t('template')" :note="loaded.options.templates === null ? t('templatesDown') : templates.length ? undefined : t('noTemplates')">
        <s-select v-if="templates.length" :label="t('template')" labelAccessibilityVisibility="exclusive" :placeholder="t('pickTemplate')" :value="template" :error="error('template')" @change="template = value($event)">
          <s-option v-for="o in templates" :key="o.key" :value="o.key">{{ o.label }}</s-option>
        </s-select>
      </Line>
      <s-divider />
      <Line :label="t('remindAfter')">
        <s-select :label="t('remindAfter')" labelAccessibilityVisibility="exclusive" :value="String(form.remind_after ?? '')" :error="error('remind_after')" @change="form.remind_after = value($event) ? Number(value($event)) : null">
          <s-option value="">{{ t('noReminder') }}</s-option>
          <s-option v-for="m in loaded.options.remind_after" :key="m" :value="String(m)">{{ duration(m) }}</s-option>
        </s-select>
      </Line>
      <s-divider />
      <Line :label="t('moveAfter')">
        <s-select :label="t('moveAfter')" labelAccessibilityVisibility="exclusive" :value="String(form.needs_call_after)" :error="error('needs_call_after')" @change="form.needs_call_after = Number(value($event))">
          <s-option v-for="m in loaded.options.needs_call_after" :key="m" :value="String(m)">{{ duration(m) }}</s-option>
        </s-select>
      </Line>
      <s-divider />
      <Line :label="t('quietHours')" :note="loaded.options.quiet_hours ? undefined : t('quietElsewhere')">
        <s-select :label="t('quietHours')" labelAccessibilityVisibility="exclusive" :value="quiet" :error="error('quiet_hours')" @change="quiet = value($event)">
          <s-option value="">{{ t('quietOff') }}</s-option>
          <s-option v-for="h in hours" :key="h" :value="h">{{ h.replace('-', ' – ') }}</s-option>
        </s-select>
      </Line>
    </s-section>

    <s-section v-if="form.tag_when_confirmed !== null || form.cancel_in_store !== null" :heading="t('tellStore')">
      <Line v-if="form.tag_when_confirmed !== null" :label="t('tag')">
        <s-switch :label="t('tag')" labelAccessibilityVisibility="exclusive" :checked="form.tag_when_confirmed" @change="form.tag_when_confirmed = checked($event)" />
      </Line>
      <s-divider v-if="form.tag_when_confirmed !== null && form.cancel_in_store !== null" />
      <Line v-if="form.cancel_in_store !== null" :label="t('cancelHere')" :note="form.cancel_in_store ? undefined : t('cancelOff')">
        <s-switch :label="t('cancelHere')" labelAccessibilityVisibility="exclusive" :checked="form.cancel_in_store" @change="form.cancel_in_store = checked($event)" />
      </Line>
    </s-section>

    <s-section slot="aside" :heading="t('preview')"><WhatsAppExample :shop="shop" /></s-section>
  </s-page>
</template>
