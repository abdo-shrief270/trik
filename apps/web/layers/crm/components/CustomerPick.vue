<script setup lang="ts">
import type { components } from '~/types/api'
import { customerSearch } from '../../contacts/utils/customers'

/** Choose one customer by name or number (a deal's, a task's). `v-model` is `{ id, name, phone }` or null. */
type Customer = components['schemas']['CrmCustomer']
withDefaults(defineProps<{ label: string; error?: string; hideLabel?: boolean }>(), { error: undefined })
const model = defineModel<Customer | null>({ default: null })
const { t } = useI18n()
const { can } = usePermissions()
const q = ref('')
const found = ref<Customer[]>([])
const state = ref<'idle' | 'loading' | 'ready' | 'failed'>('idle')
const active = ref(0)
const listId = useId()
const input = ref<HTMLInputElement | null>(null)
let run = 0
let timer: ReturnType<typeof setTimeout> | undefined
const name = (c: Customer) => c.name || (c.phone ? formatPhone(c.phone) : '') || t('contacts.noName')

async function look() {
  const s = customerSearch(q.value, can('contacts.pii.view'))
  const mine = ++run
  if (s.state !== 'ready') { found.value = []; state.value = 'idle'; return }
  state.value = 'loading'
  try {
    const res = await call(useApi().GET('/contacts', { params: { ...inWorkspace(), query: { per_page: 6, ...(s.kind === 'name' ? { q: s.q } : { phone: s.phone }) } } }))
    if (mine !== run) return
    found.value = (res.data ?? []).map((c) => ({ id: c.id, name: c.name ?? null, phone: c.phone }))
    active.value = 0
    state.value = 'ready'
  } catch {
    if (mine === run) state.value = 'failed'
  }
}
watch(q, () => { clearTimeout(timer); timer = setTimeout(look, 300) })
onBeforeUnmount(() => clearTimeout(timer))
function choose(c: Customer | undefined) {
  if (!c) return
  model.value = c
  q.value = ''
  found.value = []
  state.value = 'idle'
}
async function change() {
  model.value = null
  await nextTick()
  input.value?.focus()
}
function onKey(e: KeyboardEvent) {
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    if (!found.value.length) return
    e.preventDefault()
    active.value = (active.value + (e.key === 'ArrowDown' ? 1 : found.value.length - 1)) % found.value.length
  } else if (e.key === 'Enter' && found.value.length) {
    e.preventDefault()
    choose(found.value[active.value])
  } else if (e.key === 'Escape' && q.value) {
    e.preventDefault()
    e.stopPropagation()
    q.value = ''
  }
}
</script>

<template>
  <UiField :label="label" :error="error" :hide-label="hideLabel">
    <template #default="{ id, describedBy, invalid }">
      <div v-if="model" class="flex min-h-9 items-center gap-2 rounded-control border border-line-strong ps-2 pe-1 max-md:min-h-11">
        <UiAvatar :id="model.id" :name="name(model)" size="xs" />
        <span class="min-w-0 flex-1 truncate"><bdi>{{ name(model) }}</bdi></span>
        <UiButton :id="id" icon="x" size="sm" variant="ghost" :label="t('crm.pick.change', { name: name(model) })" @click="change" />
      </div>
      <div v-else class="relative">
        <input :id="id" ref="input" v-model="q" type="text" role="combobox" autocomplete="off" aria-autocomplete="list" :aria-expanded="found.length > 0" :aria-controls="listId" :aria-activedescendant="found.length ? `${listId}-${active}` : undefined" :aria-describedby="describedBy" :aria-invalid="invalid" :placeholder="t(can('contacts.pii.view') ? 'customers.search.placeholderAny' : 'customers.search.placeholderName')" class="h-9 w-full rounded-control border bg-surface px-2.5 outline-none placeholder:text-muted focus:border-indigo focus:shadow-focus max-md:h-11 max-md:text-base" :class="error ? 'border-danger' : 'border-line-strong'" @keydown="onKey">
        <div v-if="state !== 'idle'" class="absolute inset-x-0 top-full z-menu mt-1 rounded-card border border-line bg-surface-raised p-1.5 shadow-2">
          <ul :id="listId" role="listbox" :aria-label="label">
            <li v-for="(c, i) in found" :id="`${listId}-${i}`" :key="c.id" role="option" :aria-selected="i === active" class="flex min-h-9 cursor-pointer items-center gap-2 rounded-control px-2 max-md:min-h-11" :class="i === active ? 'bg-surface-hover' : ''" @pointermove="active = i" @mousedown.prevent @click="choose(c)">
              <UiAvatar :id="c.id" :name="name(c)" size="xs" /><span class="min-w-0 flex-1 truncate"><bdi>{{ name(c) }}</bdi></span><bdi v-if="c.name" dir="ltr" class="text-caption text-muted">{{ formatPhone(c.phone) }}</bdi>
            </li>
          </ul>
          <p v-if="!found.length" class="px-2 py-1.5 text-caption text-muted" role="status">{{ t(state === 'loading' ? 'ui.loading' : state === 'failed' ? 'errors.generic' : 'crm.pick.none') }}</p>
        </div>
      </div>
    </template>
  </UiField>
</template>
