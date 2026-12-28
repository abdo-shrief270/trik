<script setup lang="ts">
/**
 * "Save this view": a name, what is saved with it, and whether the team gets it too; under it the views there are, to open, change or
 * delete. Changing one is the same window: its name, who sees it, and whether it takes over what the list shows now. The API says what
 * this person may do with each view (`can_change`, `can_delete`); a refusal is said in the window, which stays as it was filled in.
 *
 *   <ViewsDialog v-model="open" list="orders" :now="{ filters }" :keeps="words" :describe="describe" :active="activeView" :opened="changedView" @apply="open" />
 */
const props = defineProps<{
  list: ViewList
  /** What a view would keep of the list on screen, as the API takes it. */
  now: { filters: ListView['filters']; sort?: ListView['sort'] }
  /** The same in words, a chip for each. */
  keeps: string[]
  /** What is searched for, where a view doesn't keep it (orders): said, so that nobody misses it later. */
  notKept?: string | null
  /** What a saved view keeps, in words. */
  describe: (v: ListView) => string[]
  /** Whether a view asks for the list on screen. */
  active: string | null
  /** The view that was opened, when its filters were changed since. */
  opened?: ListView | null
}>()
const emit = defineEmits<{ apply: [ListView] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { views, reload, create, update, remove, sharedWords } = useListViews(props.list)

const formId = useId()
const name = ref('')
const shared = ref(false)
/** Changing a view: it takes the filters on screen. */
const replace = ref(false)
const editing = ref<ListView | null>(null)
const busy = ref(false)
const error = ref<{ key: string | null; text: string } | null>(null)
/** The refusal is about the name: said at its box. */
const ofName = computed(() => ['views.errors.view-exists', 'views.errors.name'].includes(error.value?.key ?? ''))
const field = ref<{ focus: () => void } | null>(null)
watch(open, (v) => { if (v) start() })
function start(view: ListView | null = null) {
  editing.value = view
  name.value = view?.name ?? ''
  shared.value = view?.shared ?? false
  replace.value = false
  error.value = null
}
async function edit(view: ListView) {
  start(view)
  await nextTick()
  field.value?.focus()
}
// a teammate deleted it while it was open here: the window says so, and the name that was typed stays, to save it as a new one
watch(views, (list) => {
  if (!editing.value || busy.value || list.some((v) => v.id === editing.value?.id)) return
  const typed = name.value
  start()
  name.value = typed
  error.value = { key: null, text: t('views.errors.gone') }
})

const mine = computed(() => views.value.filter((v) => v.mine).length)
const full = computed(() => !editing.value && mine.value >= VIEWS_MAX)
/** The filters it will have: a search among them is never shared (it may be a customer's name or number). */
const search = computed(() => {
  const f = editing.value && !replace.value ? editing.value.filters : props.now.filters
  return 'q' in f && typeof f.q === 'string' && f.q ? f.q : null
})
const sharing = computed({ get: () => shared.value && !search.value, set: (v) => (shared.value = v) })
const differs = computed(() => !!editing.value && editing.value.id !== props.active)
const valid = computed(() => !!plainViewName(name.value) && [...plainViewName(name.value)].length <= VIEW_NAME_MAX && !full.value)

function failed(e: unknown) {
  const problem = e instanceof ApiError ? e.problem : toProblem(0, null)
  const key = viewErrorKey(problem)
  error.value = { key, text: t(key ?? problemMessageKey(problem)) }
  if (staleViews(problem)) void reload()
}
async function run(work: () => Promise<unknown>) {
  if (busy.value) return false
  busy.value = true
  error.value = null
  try {
    await work()
    return true
  } catch (e) {
    failed(e)
    return false
  } finally {
    busy.value = false
  }
}
async function submit() {
  if (!valid.value) return
  const [title, view] = [plainViewName(name.value), editing.value]
  if (!view) {
    if (!(await run(() => create({ name: title, ...props.now, shared: sharing.value })))) return
    toast.success(t(sharing.value ? 'views.savedShared' : 'views.saved', { name: title }))
    open.value = false
    return
  }
  const change = {
    ...(title !== view.name ? { name: title } : {}),
    ...(sharing.value !== view.shared ? { shared: sharing.value } : {}),
    ...(replace.value ? props.now : {}),
  }
  if (Object.keys(change).length && !(await run(() => update(view.id, change)))) return
  start()
}
/** The view that was opened takes the filters it was changed to. */
async function updateOpened() {
  const view = props.opened
  if (!view || !(await run(() => update(view.id, props.now)))) return
  toast.success(t('views.updated', { name: view.name }))
  open.value = false
}
async function drop(view: ListView) {
  if (!(await confirm({ title: t('views.deleteTitle', { name: view.name }), body: t(view.shared ? 'views.deleteShared' : 'views.deleteMine'), confirmLabel: t('views.deleteYes'), tone: 'danger' }))) return
  await run(() => remove(view.id))
}
function apply(view: ListView) {
  emit('apply', view)
  open.value = false
}
const under = (v: ListView) => (!v.usable ? t('views.unusable') : v.mine ? (v.shared ? t('views.withTeam') : '') : v.author_left ? t('views.authorLeft') : sharedWords(v))
</script>

<template>
  <UiModal v-model="open" :title="t(editing ? 'views.editTitle' : 'views.saveTitle')">
    <form :id="formId" class="flex flex-col gap-4" data-view-form @submit.prevent="submit">
      <UiAlert v-if="opened?.can_change && !editing" :title="t('views.changed', { name: opened.name })" data-view-changed>
        {{ t(opened.shared ? 'views.changedShared' : 'views.changedMine') }}
        <template #action><UiButton size="sm" variant="secondary" :disabled="busy" @click="updateOpened">{{ t('views.updateIt') }}</UiButton></template>
      </UiAlert>
      <UiInput ref="field" v-model="name" dir="auto" :maxlength="VIEW_NAME_MAX" :label="t('views.name')" :placeholder="t(`views.placeholder.${list}`)" :error="ofName ? error?.text : undefined" :hint="full ? t('views.full') : undefined" :disabled="full" />
      <div data-view-keeps>
        <p class="pb-1.5 text-caption font-semibold">{{ t('views.keeps') }}</p>
        <ul class="flex flex-wrap gap-1.5"><li v-for="(k, i) in editing && !replace ? describe(editing) : keeps" :key="i" class="max-w-full"><UiChip tone="info" class="max-w-full"><bdi class="truncate">{{ k }}</bdi></UiChip></li></ul>
        <p v-if="!editing && notKept" class="mt-1.5 text-caption text-muted">{{ t('views.noSearch') }}</p>
        <div v-if="differs" class="mt-3"><UiCheckbox v-model="replace" :label="t('views.replace')" :description="keeps.join(locale === 'ar' ? '، ' : ', ')" /></div>
      </div>
      <UiSwitch v-model="sharing" :label="t('views.share')" :description="t(search ? 'views.shareSearch' : 'views.shareHint', { q: search ?? '' })" :disabled="!!search || full" data-view-share />
      <p v-if="editing?.author_left" class="text-caption text-muted">{{ t('views.takeOver') }}</p>
      <UiAlert v-if="error && !ofName" tone="danger" live="assertive" data-view-error>{{ error.text }}</UiAlert>
    </form>
    <section v-if="views.length && !editing" class="mt-4 border-t border-line pt-3">
      <h3 class="mb-1 flex items-center gap-1 text-caption font-medium text-muted">
        {{ t('views.title') }}<span>· {{ t('views.count', { n: formatNumber(mine, locale), max: formatNumber(VIEWS_MAX, locale) }) }}</span><UiHelp :title="t('help.views.title')" :text="t('help.views.body')" />
      </h3>
      <ul>
        <li v-for="v in views" :key="v.id" class="flex items-center gap-0.5" data-view-row>
          <button type="button" class="flex min-h-9 min-w-0 flex-1 items-center gap-2 rounded-control px-1.5 py-1 text-start max-md:min-h-11" :class="v.usable ? 'hover:bg-surface-hover' : 'cursor-not-allowed text-muted'" :aria-pressed="active === v.id" :disabled="!v.usable" data-view @click="apply(v)">
            <UiIcon :name="!v.usable ? 'lock' : v.shared ? 'users' : 'star'" :size="15" class="shrink-0" />
            <span class="min-w-0">
              <bdi class="block w-fit max-w-full truncate" :class="active === v.id ? 'font-semibold text-indigo' : ''">{{ v.name }}</bdi>
              <span v-if="under(v)" class="block text-caption text-muted" :class="v.usable ? 'truncate' : ''">{{ under(v) }}</span>
            </span>
          </button>
          <UiButton v-if="v.can_change" icon="edit" variant="ghost" size="sm" :label="t('views.edit', { name: v.name })" data-view-edit @click="edit(v)" />
          <UiButton v-if="v.can_delete" icon="trash" variant="ghost" size="sm" :label="t('views.delete', { name: v.name })" data-view-delete @click="drop(v)" />
        </li>
      </ul>
    </section>
    <template #footer>
      <UiButton variant="secondary" @click="editing ? start() : (open = false)">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" :loading="busy" :disabled="!valid">{{ t(editing ? 'views.change' : 'views.save') }}</UiButton>
    </template>
  </UiModal>
</template>
