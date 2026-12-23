<script setup lang="ts">
import type { SelectOption } from '../../ui/utils/select'
import { isolate } from '../../inbox/utils/bidi'
import type { Collection, Product } from '../utils/products'

/** Collections (#213): named groups of up to 30 products, sent in a chat as one list. The list, then one to add or change. */
const props = defineProps<{ collections: Collection[]; mayManage: boolean; start: string | null }>()
const emit = defineEmits<{ changed: [] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const explain = useProductError()
const id = useId()
const editing = ref<Collection | 'new' | null>(null)
const name = ref('')
const description = ref('')
const picked = ref<string[]>([])
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const MAX = 30

// the names of the products already in it, then what the search finds
const options = ref<SelectOption[]>([])
const searching = ref(false)
const names = useNamed<Product>(async (product) => (await call(useApi().GET('/catalog/products/{product}', { params: { ...inWorkspace(), path: { product } } }))).data)
let run = 0
let timer: ReturnType<typeof setTimeout> | undefined
async function search(q: string) {
  const mine = ++run
  searching.value = true
  try {
    const res = await call(useApi().GET('/catalog/products', { params: { ...inWorkspace(), query: { status: 'active', per_page: 20, ...(q.trim() ? { q: q.trim() } : {}) } } }))
    if (mine === run) options.value = (res.data ?? []).map((p) => ({ value: p.id, label: p.title }))
  } catch {
    if (mine === run) options.value = []
  } finally {
    if (mine === run) searching.value = false
  }
}
const later = (q: string) => { clearTimeout(timer); timer = setTimeout(() => void search(q), 300) }
onBeforeUnmount(() => clearTimeout(timer))
const all = computed<SelectOption[]>(() => [...options.value, ...picked.value.filter((p) => !options.value.some((o) => o.value === p)).map((value) => ({ value, label: names.found.get(value)?.title ?? '…' }))])
const ready = ref(false)
async function edit(c: Collection | 'new') {
  editing.value = c
  name.value = c === 'new' ? '' : c.name
  description.value = c === 'new' ? '' : c.description ?? ''
  picked.value = c === 'new' ? [] : [...c.product_ids]
  attempted.value = false
  failure.value = ''
  ready.value = false
  await Promise.all([names.ask(picked.value), search('')])
  ready.value = true
}
watch(open, (v) => {
  if (!v) return
  editing.value = null
  const c = props.start === 'new' ? 'new' : props.collections.find((x) => x.id === props.start)
  if (c && props.mayManage) void edit(c)
}, { immediate: true })
const nameError = computed(() => (!attempted.value ? undefined : !name.value.trim() ? t('forms.required') : undefined))
const tooMany = computed(() => picked.value.length > MAX)
async function save() {
  attempted.value = true
  failure.value = ''
  if (nameError.value || tooMany.value || saving.value) return
  const c = editing.value
  const body = { name: name.value.trim(), description: description.value.trim() || null, product_ids: picked.value }
  saving.value = true
  try {
    if (c && c !== 'new') await call(useApi().PATCH('/catalog/collections/{collection}', { params: { ...inWorkspace(), path: { collection: c.id } }, body }))
    else await call(useApi().POST('/catalog/collections', { params: inWorkspaceOnce(), body }))
    toast.success(t('products.collections.saved'))
    editing.value = null
    emit('changed')
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
async function remove(c: Collection) {
  if (!(await confirm({ title: t('products.collections.removeTitle', { name: isolate(c.name) }), body: t('products.collections.removeBody'), confirmLabel: t('products.collections.remove'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/catalog/collections/{collection}', { params: { ...inWorkspace(), path: { collection: c.id } } }))
    toast.success(t('products.collections.removed'))
    emit('changed')
  } catch (e) {
    toast.error(explain(e))
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t(editing === 'new' ? 'products.collections.new' : editing ? 'products.collections.edit' : 'products.collections.title')" :dismissible="!saving">
    <form v-if="editing" :id="id" class="min-h-80 space-y-4" novalidate @submit.prevent="save">
      <UiInput v-model="name" required :label="t('products.collections.name')" :error="nameError" dir="auto" maxlength="60" autocomplete="off" />
      <UiInput v-model="description" :label="t('products.collections.description')" dir="auto" maxlength="500" autocomplete="off" />
      <UiSkeleton v-if="!ready" class="h-9 w-full" />
      <UiMultiSelect v-else v-model="picked" remote :loading="searching" :label="t('products.collections.products')" :hint="t('products.collections.hint', { max: MAX })" :error="tooMany ? t('products.collections.tooMany', { max: MAX }) : undefined" :options="all" :placeholder="t('products.search')" @search="later" />
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template v-else>
      <p class="text-muted">{{ t('products.collections.body') }}</p>
      <p v-if="!collections.length" class="mt-3">{{ t('products.collections.none') }}</p>
      <ul v-else class="mt-2 divide-y divide-line-soft">
        <li v-for="c in collections" :key="c.id" class="flex min-h-11 items-center gap-2 py-1.5">
          <span class="min-w-0 flex-1"><span class="block truncate font-medium"><bdi>{{ c.name }}</bdi></span><span class="text-caption text-muted">{{ t(`products.collections.count.${pluralForm(c.product_ids.length, locale)}`, { n: formatNumber(c.product_ids.length, locale) }) }}</span></span>
          <template v-if="mayManage"><UiButton icon="edit" variant="ghost" :label="t('products.collections.editOf', { name: c.name })" @click="edit(c)" /><UiButton icon="trash" variant="ghost" :label="t('products.collections.removeOf', { name: c.name })" @click="remove(c)" /></template>
        </li>
      </ul>
    </template>
    <template #footer>
      <template v-if="editing"><UiButton variant="ghost" :disabled="saving" @click="editing = null">{{ t('ui.back') }}</UiButton><UiButton type="submit" :form="id" :loading="saving">{{ t('ui.save') }}</UiButton></template>
      <template v-else><UiButton variant="ghost" @click="open = false">{{ t('ui.close') }}</UiButton><UiButton v-if="mayManage" :disabled="collections.length >= 200" @click="edit('new')"><UiIcon name="plus" :size="16" />{{ t('products.collections.new') }}</UiButton></template>
    </template>
  </UiModal>
</template>
