<script setup lang="ts">
import { grouped, keyBody, keyForm, newKeyBody, validateKey, type ApiKey, type KeyErrors } from '../utils/developers'

/** S28's end panel for an API key: its name, what it may do, and its limits. A scope this person may not grant is off. */
export interface Scope { scope?: string; needs_permission?: string; allowed?: boolean }
const props = defineProps<{ apiKey: ApiKey | null; scopes: Scope[] }>()
const emit = defineEmits<{ close: []; saved: [key: ApiKey]; replace: [key: ApiKey]; revoke: [key: ApiKey]; dirty: [boolean] }>()
const { t, te } = useI18n()
const when = useWhen()
const { timeZone } = useWorkspaceSettings()
const form = ref(keyForm(props.apiKey, timeZone.value))
const original = JSON.stringify(form.value)
const dirty = computed(() => JSON.stringify(form.value) !== original)
watch(dirty, (v) => emit('dirty', v))
const errors = ref<KeyErrors>({})
const over = computed(() => props.apiKey?.status === 'revoked' || props.apiKey?.status === 'expired')
const groups = computed(() => grouped(props.scopes.map((s) => s.scope ?? '')))
const allowed = (scope: string) => !!props.scopes.find((s) => s.scope === scope)?.allowed
const words = (scope: string) => { const k = `developers.scopes.${scope.replace(/[:.]/g, '_')}`; return te(k) ? t(k) : scope }
const toggle = (scope: string, on: boolean) => { form.value.scopes = on ? [...form.value.scopes, scope].sort() : form.value.scopes.filter((s) => s !== scope) }
const { busy, run, message } = useSettingsAction()
const problem = ref('')
const once = inWorkspaceOnce()
async function save() {
  errors.value = validateKey(form.value)
  problem.value = ''
  if (Object.keys(errors.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    const res = props.apiKey
      ? await call(useApi().PATCH('/developer/keys/{key}', { params: { ...inWorkspace(), path: { key: props.apiKey.id } }, body: keyBody(form.value) }))
      : await call(useApi().POST('/developer/keys', { params: once, body: newKeyBody(form.value, timeZone.value) }))
    emit('dirty', false)
    emit('saved', res.data)
  }, t(props.apiKey ? 'settingsUi.saved' : 'developers.keyMade'), (e) => {
    if (e instanceof ApiError && e.problem.errors?.ip_allowlist) errors.value = { ips: true }
    else problem.value = e instanceof ApiError && te(`developers.errors.${e.code}`) ? t(`developers.errors.${e.code}`) : message(e)
    return true
  })
}
const facts = computed(() => (props.apiKey ? [
  { label: t('developers.key'), value: `${props.apiKey.prefix}…`, ltr: true },
  { label: t('developers.mode'), value: t(`developers.modes.${props.apiKey.mode}`) },
  { label: t('developers.made'), value: when(props.apiKey.created_at) },
  { label: t('developers.lastUsed'), value: props.apiKey.last_used_at ? when(props.apiKey.last_used_at) : t('quickPage.never') },
  { label: t('developers.ends'), value: props.apiKey.expires_at ? when(props.apiKey.expires_at, true) : null },
] : []))
</script>

<template>
  <UiEndPanel :title="apiKey?.name ?? t('developers.newKey')" @close="emit('close')">
    <template v-if="apiKey" #subtitle><bdi dir="ltr">{{ apiKey.prefix }}…</bdi></template>
    <UiAlert v-if="apiKey?.status === 'rotating'" tone="warning">{{ t('developers.rotatingHint', { when: when(apiKey.expires_at, true) }) }}</UiAlert>
    <SettingsCard v-if="apiKey" :level="3" padded><SettingsFacts :facts="facts" /></SettingsCard>
    <SettingsCard :title="t('developers.key')" :level="3" padded>
      <form id="key-form" novalidate @submit.prevent="save">
        <fieldset :disabled="over" class="flex flex-col gap-3">
          <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
          <UiInput v-model="form.name" :label="t('developers.name')" :hint="t('developers.nameHint')" maxlength="80" dir="auto" required :error="errors.name ? t('errors.fields.required') : undefined" />
          <div v-if="!apiKey"><p class="mb-1.5 text-caption font-medium">{{ t('developers.mode') }}</p><UiSegmented v-model="form.mode" :label="t('developers.mode')" :options="(['live', 'test'] as const).map((m) => ({ value: m, label: t(`developers.modes.${m}`) }))" /><p class="mt-1.5 text-caption text-muted">{{ t(`developers.modeHint.${form.mode}`) }}</p></div>
          <UiDateField v-if="!apiKey" v-model="form.expires" :label="t('developers.ends')" :hint="t('discounts.endsHint')" :min="todayIn(timeZone)" />
        </fieldset>
      </form>
    </SettingsCard>
    <SettingsCard :title="t('developers.may')" :description="t('developers.mayHint')" :level="3" padded>
      <p v-if="errors.scopes" class="mb-2 text-caption text-danger" role="alert">{{ t('developers.pickScope') }}</p>
      <fieldset v-for="g in groups" :key="g.group" class="mt-3 first-of-type:mt-0" :disabled="over">
        <legend class="mb-1.5 text-caption font-semibold text-muted">{{ te(`developers.groups.${g.group}`) ? t(`developers.groups.${g.group}`) : g.group }}</legend>
        <ul class="flex flex-col gap-2"><li v-for="s in g.names" :key="s"><UiCheckbox :model-value="form.scopes.includes(s)" :label="words(s)" :description="allowed(s) ? s : t('developers.notYours')" :disabled="over || (!allowed(s) && !form.scopes.includes(s))" @update:model-value="toggle(s, $event)" /></li></ul>
      </fieldset>
    </SettingsCard>
    <SettingsCard :title="t('developers.limits')" :level="3" padded>
      <fieldset :disabled="over" class="flex flex-col gap-3">
        <div class="grid grid-cols-2 items-start gap-3">
          <UiInput v-model="form.perMinute" :label="t('developers.perMinute')" placeholder="120" inputmode="numeric" dir="ltr" :error="errors.perMinute ? t('developers.errors.perMinute') : undefined" />
          <UiInput v-model="form.perMonth" :label="t('developers.perMonth')" :placeholder="t('discounts.noLimit')" inputmode="numeric" dir="ltr" :error="errors.perMonth ? t('discounts.errors.count') : undefined" />
        </div>
        <UiTextarea v-model="form.ips" :label="t('developers.ips')" :hint="t('developers.ipsHint')" :rows="2" dir="ltr" :error="errors.ips ? t('developers.errors.ips') : undefined" />
      </fieldset>
    </SettingsCard>
    <template #footer>
      <UiButton v-if="!over" size="sm" type="submit" form="key-form" :disabled="!!apiKey && !dirty" :loading="busy === 'save'">{{ t(apiKey ? 'developers.saveKey' : 'developers.make') }}</UiButton>
      <UiButton v-if="!apiKey" size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="apiKey?.status === 'active'" size="sm" variant="secondary" @click="emit('replace', apiKey)">{{ t('developers.replace') }}</UiButton>
      <UiButton v-if="apiKey && apiKey.status !== 'revoked'" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('revoke', apiKey)">{{ t('developers.revoke') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
