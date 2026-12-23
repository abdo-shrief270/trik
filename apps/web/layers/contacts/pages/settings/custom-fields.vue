<script setup lang="ts">
import { ATTRIBUTE_TYPES, ATTRIBUTES_MAX, attributeKey, attributePayload, attributeRows, moveRow, validateAttributes, type AttributeRow, type AttributeType } from '../../utils/customers'

/**
 * S25, customer fields (#73): the workspace's own fields on a customer's profile (text, number, date or a list
 * of choices), at most 50, in the order the profile shows them. The whole list is saved at once
 * (PUT /contacts/attributes, owners and admins). Removing a field hides its values; they are not deleted.
 */
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()

const { defs, failed, reload, set } = useContactAttributes()
useHead({ title: () => `${t('settingsNav.customFields')} · ${t('brand.name')}` })

const loading = ref(true)
const rows = ref<AttributeRow[]>([])
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
let seq = 0
const keyTouched = new Set<string>()

function reset() {
  rows.value = attributeRows(defs.value)
  attempted.value = false
  failure.value = ''
}
// The list is saved whole: the fields of the workspace just left must never be written over this one's.
const session = useSessionStore()
watch(() => session.workspaceId, async (ws) => {
  loading.value = true
  rows.value = []
  keyTouched.clear()
  await reload()
  if (ws !== session.workspaceId) return
  reset()
  loading.value = false
}, { immediate: true })

const dirty = computed(() => JSON.stringify(attributePayload(rows.value)) !== JSON.stringify(defs.value.map((d) => ({ key: d.key, label: d.label, type: d.type, options: d.type === 'select' ? d.options : [] }))))
// what the save bar counts: fields added, changed, removed, and a new order (once)
const changes = computed(() => {
  if (!dirty.value) return 0
  const now = attributePayload(rows.value)
  const was = new Map(defs.value.map((d) => [d.key, JSON.stringify([d.label, d.type, d.type === 'select' ? d.options : []])]))
  const edited = now.filter((n) => was.get(n.key) !== JSON.stringify([n.label, n.type, n.options])).length
  const removed = [...was.keys()].filter((k) => !now.some((n) => n.key === k)).length
  return Math.max(1, edited + removed)
})
const errors = computed(() => (attempted.value ? validateAttributes(rows.value) : {}))
const full = computed(() => rows.value.length >= ATTRIBUTES_MAX)
const typeOptions = computed(() => ATTRIBUTE_TYPES.map((v) => ({ value: v, label: t(`customers.fields.types.${v}`) })))

async function add() {
  if (full.value) return
  const id = `new-${++seq}`
  rows.value = [...rows.value, { id, key: '', label: '', type: 'text', options: '', saved: false }]
  await nextTick()
  document.querySelector<HTMLInputElement>(`[data-field-row="${id}"] input`)?.focus()
}
/** A new field's key follows its label until the key is typed by hand. */
function onLabel(row: AttributeRow) {
  if (row.saved || keyTouched.has(row.id)) return
  row.key = row.label.trim() ? attributeKey(row.label, rows.value.filter((r) => r.id !== row.id).map((r) => r.key)) : ''
}
async function remove(row: AttributeRow) {
  if (row.saved && !(await confirm({ title: t('customers.fields.removeTitle', { name: row.label }), body: t('customers.fields.removeBody'), confirmLabel: t('customers.fields.remove'), tone: 'danger' }))) return
  rows.value = rows.value.filter((r) => r.id !== row.id)
}
async function move(index: number, by: -1 | 1) {
  const id = rows.value[index]?.id
  rows.value = moveRow(rows.value, index, by)
  await nextTick()
  // keep the keyboard on the row that moved (its other arrow when this one reached the edge)
  const buttons = [...document.querySelectorAll<HTMLButtonElement>(`[data-field-row="${id}"] [data-move]:not([disabled])`)]
  ;(buttons.find((b) => b.dataset.move === String(by)) ?? buttons[0])?.focus()
}

async function save() {
  attempted.value = true
  failure.value = ''
  if (saving.value) return
  if (Object.keys(validateAttributes(rows.value)).length) {
    await nextTick()
    return void focusFirstInvalid(document.getElementById('fields-form') ?? document)
  }
  saving.value = true
  try {
    const saved = (await call(useApi().PUT('/contacts/attributes', { params: inWorkspace(), body: { attributes: attributePayload(rows.value) } }))).data ?? []
    set(saved)
    keyTouched.clear()
    reset()
    toast.success(t('customers.fields.saved'))
  } catch (e) {
    failure.value = e instanceof ApiError && e.status === 422 ? t('customers.fields.invalid') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
const fieldError = (row: AttributeRow, field: 'label' | 'key' | 'options') => { const e = errors.value[row.id]?.[field]; return e ? t(`customers.fields.errors.${e}`) : undefined }
/** What the profile would show for a field: a first choice, or an example of its kind. */
const sample = (row: AttributeRow) => (row.type === 'select' ? row.options.split('\n').map((o) => o.trim()).find(Boolean) ?? '—' : row.type === 'date' ? formatDate('1995-05-14', locale.value, 'short') : row.type === 'number' ? formatNumber(39, locale.value) : t('fieldsPage.sampleText'))
const setType = (row: AttributeRow, v: string) => { row.type = v as AttributeType }
</script>

<template>
  <SettingsFrame :title="t('settingsNav.customFields')" :subtitle="t('fieldsPage.sub')" permission="contacts.attributes.manage" :dirty="loading || failed ? undefined : changes" :saving="saving" @save="save" @discard="reset">
    <UiSkeleton v-if="loading" class="h-72" />
    <UiEmptyState v-else-if="failed && failed.status === 404" icon="user" :title="t('customers.unavailable.title')" :body="t('customers.unavailable.body')" />
    <UiErrorState v-else-if="failed" :message="t(problemMessageKey(failed.problem))" :request-id="failed.problem.requestId" support-to="/support" @retry="reload().then(reset)" />
    <UiEmptyState v-else-if="!rows.length" variant="first-run" icon="rules" :title="t('customers.fields.emptyTitle')" :body="t('customers.fields.emptyBody')" :learn-more-href="helpUrl('customer-fields', locale)">
      <UiButton data-add-field @click="add"><UiIcon name="plus" :size="16" />{{ t('customers.fields.new') }}</UiButton>
    </UiEmptyState>
    <template v-else>
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
      <SettingsCard :title="t('fieldsPage.fields')" :description="t('fieldsPage.fieldsSub')">
        <form id="fields-form" novalidate @submit.prevent="save">
          <UiListMotion tag="ol" class="divide-y divide-line-soft" :keys="rows.map((r) => r.id)">
            <li v-for="(row, i) in rows" :key="row.id" class="flex items-start gap-3 px-4 py-3" :data-field-row="row.id">
              <div class="grid min-w-0 flex-1 gap-3 md:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)]">
                <UiInput v-model="row.label" :label="t('customers.fields.label')" :placeholder="t('customers.fields.labelPlaceholder')" :error="fieldError(row, 'label')" dir="auto" maxlength="80" required autocomplete="off" @update:model-value="onLabel(row)" />
                <UiSelect :model-value="row.type" :label="t('customers.fields.type')" :options="typeOptions" @update:model-value="setType(row, $event)" />
                <UiInput v-if="!row.saved" v-model="row.key" :label="t('customers.fields.key')" :error="fieldError(row, 'key')" dir="ltr" maxlength="40" autocomplete="off" required @update:model-value="keyTouched.add(row.id)" />
                <div v-else class="min-w-0"><p class="mb-1.5 text-caption font-medium">{{ t('customers.fields.key') }}</p><code dir="ltr" class="block truncate text-caption leading-9 text-muted">{{ row.key }}</code></div>
                <UiTextarea v-if="row.type === 'select'" v-model="row.options" class="md:col-span-3" :label="t('customers.fields.options')" :hint="t('customers.fields.optionsHint')" :error="fieldError(row, 'options')" :rows="3" dir="auto" required />
              </div>
              <div class="flex shrink-0 items-center pt-6 max-md:flex-col">
                <UiButton icon="arrowUp" variant="ghost" size="sm" data-move="-1" :disabled="i === 0" :label="t('customers.fields.moveUp', { name: row.label || t('customers.fields.unnamed') })" @click="move(i, -1)" />
                <UiButton icon="arrowDown" variant="ghost" size="sm" data-move="1" :disabled="i === rows.length - 1" :label="t('customers.fields.moveDown', { name: row.label || t('customers.fields.unnamed') })" @click="move(i, 1)" />
                <UiButton icon="trash" variant="ghost" size="sm" :label="t('customers.fields.removeOne', { name: row.label || t('customers.fields.unnamed') })" @click="remove(row)" />
              </div>
            </li>
          </UiListMotion>
        </form>
        <template #footer>
          <div class="flex flex-wrap items-center gap-x-3 gap-y-2"><UiButton size="sm" variant="secondary" :disabled="full" data-add-field @click="add"><UiIcon name="plus" :size="14" />{{ t('customers.fields.new') }}</UiButton><span class="min-w-0 flex-1 basis-60">{{ full ? t('customers.fields.full', { max: formatNumber(ATTRIBUTES_MAX, locale) }) : t('fieldsPage.count', { n: formatNumber(rows.length, locale), max: formatNumber(ATTRIBUTES_MAX, locale) }) }}</span></div>
        </template>
      </SettingsCard>
    </template>
    <template v-if="rows.length" #aside>
      <SettingsCard :title="t('fieldsPage.profile')" :description="t('fieldsPage.profileSub')" padded>
        <dl class="divide-y divide-line-soft text-caption">
          <div v-for="row in rows" :key="row.id" class="flex items-baseline justify-between gap-4 py-1.5"><dt class="min-w-0 truncate text-muted"><bdi>{{ row.label || t('customers.fields.unnamed') }}</bdi></dt><dd class="min-w-0 truncate font-medium"><bdi>{{ sample(row) }}</bdi></dd></div>
        </dl>
      </SettingsCard>
      <SettingsNotes :title="t('riskPage.how')" :items="[t('fieldsPage.how1'), t('fieldsPage.how2'), t('fieldsPage.how3')]" :href="helpUrl('customer-fields', locale)" />
    </template>
  </SettingsFrame>
</template>
