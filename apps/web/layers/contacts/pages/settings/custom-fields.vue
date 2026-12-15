<script setup lang="ts">
import { ATTRIBUTE_TYPES, ATTRIBUTES_MAX, attributeKey, attributePayload, attributeRows, moveRow, validateAttributes, type AttributeRow, type AttributeType } from '../../utils/customers'

/**
 * Settings › Custom fields (#73): the workspace's own fields on a customer's profile (text, number, date or a list
 * of choices), at most 50, in the order the profile shows them. The whole list is saved at once
 * (PUT /contacts/attributes, owners and admins). Removing a field hides its values; they are not deleted.
 */
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { can, loaded: permsLoaded } = usePermissions()
const { defs, failed, reload, set } = useContactAttributes()
useHead({ title: () => `${t('settingsNav.customFields')} · ${t('brand.name')}` })

const canManage = computed(() => can('contacts.attributes.manage'))
const loading = ref(true)
const rows = ref<AttributeRow[]>([])
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
let seq = 0

function reset() {
  rows.value = attributeRows(defs.value)
  attempted.value = false
  failure.value = ''
}
onMounted(async () => {
  await reload()
  reset()
  loading.value = false
})

const dirty = computed(() => JSON.stringify(attributePayload(rows.value)) !== JSON.stringify(defs.value.map((d) => ({ key: d.key, label: d.label, type: d.type, options: d.type === 'select' ? d.options : [] }))))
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
const keyTouched = new Set<string>()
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
const setType = (row: AttributeRow, v: string) => { row.type = v as AttributeType }
</script>

<template>
  <SettingsFrame>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h2 class="flex items-center gap-1 text-h2 font-bold">{{ t('customers.fields.pageTitle') }}<UiHelp :title="t('customers.fields.pageTitle')" :text="t('customers.fields.help')" :href="helpUrl('customer-fields', locale)" /></h2>
        <p class="mt-1 text-body text-muted">{{ t('customers.fields.pageSub') }}</p>
      </div>
      <UiButton v-if="canManage && !loading && !failed && rows.length" variant="secondary" :disabled="full" data-add-field @click="add"><UiIcon name="plus" :size="16" />{{ t('customers.fields.new') }}</UiButton>
    </header>

    <UiCard v-if="permsLoaded && !canManage" class="mt-6">
      <UiEmptyState icon="eyeOff" :title="t('customers.fields.noAccessTitle')" :body="t('customers.fields.noAccessBody')" />
    </UiCard>
    <UiSkeleton v-else-if="loading" class="mt-6 h-40 w-full !rounded-card" />
    <UiCard v-else-if="failed" class="mt-6">
      <UiEmptyState v-if="failed.status === 404" icon="user" :title="t('customers.unavailable.title')" :body="t('customers.unavailable.body')" />
      <UiErrorState v-else :message="t(problemMessageKey(failed.problem))" :request-id="failed.problem.requestId" support-to="/support" @retry="reload().then(reset)" />
    </UiCard>
    <UiCard v-else-if="!rows.length" class="mt-6">
      <UiEmptyState variant="first-run" icon="rules" :title="t('customers.fields.emptyTitle')" :body="t('customers.fields.emptyBody')" :learn-more-href="helpUrl('customer-fields', locale)">
        <UiButton data-add-field @click="add"><UiIcon name="plus" :size="16" />{{ t('customers.fields.new') }}</UiButton>
        <UiButton v-if="dirty" variant="secondary" :loading="saving" @click="save">{{ t('customers.fields.save') }}</UiButton>
      </UiEmptyState>
    </UiCard>

    <form v-else id="fields-form" class="mt-6" novalidate @submit.prevent="save">
      <p class="text-caption text-muted">{{ t('customers.fields.countOf', { n: formatNumber(rows.length, locale), max: formatNumber(ATTRIBUTES_MAX, locale) }) }}</p>
      <ol class="mt-2 space-y-3">
        <li v-for="(row, i) in rows" :key="row.id" class="rounded-card border border-line bg-surface p-4" :data-field-row="row.id">
          <div class="flex items-start gap-3">
            <div class="grid min-w-0 flex-1 gap-3 sm:grid-cols-2">
              <UiInput v-model="row.label" :label="t('customers.fields.label')" :placeholder="t('customers.fields.labelPlaceholder')" :error="fieldError(row, 'label')" dir="auto" maxlength="80" required autocomplete="off" @update:model-value="onLabel(row)" />
              <UiSelect :model-value="row.type" :label="t('customers.fields.type')" :options="typeOptions" @update:model-value="setType(row, $event)" />
              <div v-if="row.type === 'select'" class="sm:col-span-2">
                <UiTextarea v-model="row.options" :label="t('customers.fields.options')" :hint="t('customers.fields.optionsHint')" :error="fieldError(row, 'options')" :rows="4" dir="auto" required />
              </div>
              <div v-if="!row.saved" class="sm:col-span-2">
                <UiInput v-model="row.key" :label="t('customers.fields.key')" :hint="t('customers.fields.keyHint')" :error="fieldError(row, 'key')" dir="ltr" maxlength="40" autocomplete="off" required @update:model-value="keyTouched.add(row.id)" />
              </div>
              <p v-else class="text-caption text-muted sm:col-span-2">{{ t('customers.fields.keyIs') }} <code dir="ltr" class="rounded bg-surface-sunken px-1.5 py-0.5 font-mono">{{ row.key }}</code></p>
            </div>
            <div class="flex shrink-0 flex-col items-center pt-6">
              <UiButton icon="arrowUp" variant="ghost" size="sm" data-move="-1" :disabled="i === 0" :label="t('customers.fields.moveUp', { name: row.label || t('customers.fields.unnamed') })" @click="move(i, -1)" />
              <UiButton icon="arrowDown" variant="ghost" size="sm" data-move="1" :disabled="i === rows.length - 1" :label="t('customers.fields.moveDown', { name: row.label || t('customers.fields.unnamed') })" @click="move(i, 1)" />
              <UiButton icon="trash" variant="ghost" size="sm" :label="t('customers.fields.removeOne', { name: row.label || t('customers.fields.unnamed') })" @click="remove(row)" />
            </div>
          </div>
        </li>
      </ol>
      <p v-if="full" class="mt-3 text-caption text-muted">{{ t('customers.fields.full', { max: formatNumber(ATTRIBUTES_MAX, locale) }) }}</p>
      <UiAlert v-if="failure" tone="danger" class="mt-4" live="assertive">{{ failure }}</UiAlert>
      <div class="mt-5 flex flex-wrap items-center gap-3">
        <UiButton type="submit" :loading="saving" :disabled="!dirty">{{ t('customers.fields.save') }}</UiButton>
        <UiButton v-if="dirty" variant="ghost" :disabled="saving" @click="reset">{{ t('customers.fields.discard') }}</UiButton>
        <span v-if="dirty" class="text-caption text-muted">{{ t('customers.fields.unsaved') }}</span>
      </div>
    </form>
  </SettingsFrame>
</template>
