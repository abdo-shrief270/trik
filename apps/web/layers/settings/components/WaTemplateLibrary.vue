<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'
import { LIBRARY_DIALECTS, LIBRARY_USES, TEMPLATE_NAME_RULE, defaultDialect, draftFromLibrary, filterLibrary, previewTemplate, type LibraryTemplate } from '../utils/whatsappTemplates'

/**
 * The template library (#53): ready templates for what Trik sends, by use and by dialect (Egyptian Arabic, Gulf
 * Arabic, English), as a group under the workspace's own (S9). "Use this" shows it as the customer would see it, with
 * what every value is, then copies it as a draft for a number and opens it in the editor.
 */
const props = defineProps<{ numbers: WaNumber[] }>()
const emit = defineEmits<{ used: [id: string] }>()
const { t, te, locale } = useI18n()
const { can } = usePermissions()
const canEdit = computed(() => can('whatsapp.templates.manage'))

const all = ref<LibraryTemplate[]>([])
const loading = ref(true)
const error = ref<ApiError | null>(null)
async function load() {
  loading.value = true
  error.value = null
  try {
    all.value = (await call(useApi().GET('/whatsapp/template-library', { params: inWorkspace() }))).data ?? []
  } catch (e) {
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
onMounted(load)

const use = ref('all')
const dialect = ref<string>(defaultDialect(locale.value))
const useOptions = computed(() => [{ value: 'all', label: t('whatsapp.library.allUses') }, ...LIBRARY_USES.map((u) => ({ value: u, label: t(`whatsapp.library.uses.${u}`) }))])
const dialectOptions = computed(() => LIBRARY_DIALECTS.map((d) => ({ value: d, label: t(`whatsapp.library.dialects.${d}`) })))
const shown = computed(() => filterLibrary(all.value, use.value === 'all' ? null : use.value, dialect.value))
const open = ref(true)
const showAll = ref(false)
watch([use, dialect], () => { showAll.value = false })
const listed = computed(() => (showAll.value ? shown.value : shown.value.slice(0, 5)))
const v = (n: number) => `{{${n}}}`
const variableLabel = (name: string) => (te(`whatsapp.library.variables.${name}`) ? t(`whatsapp.library.variables.${name}`) : name.replaceAll('_', ' '))
const titleOf = (tpl: LibraryTemplate) => {
  const base = tpl.key.split('.')[0] ?? ''
  return te(`whatsapp.library.names.${base}`) ? t(`whatsapp.library.names.${base}`) : tpl.name
}

// ---- "Use this": the number and the name, then a draft
const picking = ref<LibraryTemplate | null>(null)
const pickOpen = computed({ get: () => !!picking.value, set: (o) => { if (!o) picking.value = null } })
const numberId = ref('')
const name = ref('')
const pickError = ref('')
const nameError = ref('')
const saving = ref(false)
const numberOptions = computed(() => props.numbers.map((n) => ({ value: n.id ?? '', label: n.test ? `${numberName(n)} (${t('whatsapp.list.test')})` : numberName(n) })))
function pick(tpl: LibraryTemplate) {
  picking.value = tpl
  name.value = tpl.name
  numberId.value = props.numbers.some((n) => n.id === numberId.value) ? numberId.value : (props.numbers.find((n) => !n.test) ?? props.numbers[0])?.id ?? ''
  pickError.value = nameError.value = ''
}
async function useIt() {
  const tpl = picking.value
  if (!tpl || saving.value) return
  pickError.value = ''
  nameError.value = TEMPLATE_NAME_RULE.test(name.value) ? '' : t('whatsapp.templates.nameRule')
  if (nameError.value || !numberId.value) return
  saving.value = true
  try {
    const { data } = await call(useApi().POST('/whatsapp/template-library/{key}/use', { params: { ...inWorkspaceOnce(), path: { key: tpl.key } }, body: { number_id: numberId.value, name: name.value } }))
    picking.value = null
    emit('used', data.id)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'template-exists') nameError.value = t('whatsapp.manager.errors.template-exists')
    else if (e instanceof ApiError && e.status === 422 && e.field('name')) nameError.value = t('whatsapp.templates.nameRule')
    else pickError.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section aria-labelledby="wa-library-title" data-template-library>
    <button type="button" class="flex w-full items-center gap-1.5 border-t border-line px-3.5 pt-3 pb-1 text-caption font-semibold text-muted" :aria-expanded="open" @click="open = !open">
      <UiIcon :name="open ? 'chevronDown' : 'chevronRight'" :size="14" /><h3 id="wa-library-title">{{ t('settingsUi.whatsapp.ready') }}</h3><span v-if="all.length" class="ms-auto font-normal">{{ formatNumber(all.length, locale) }}</span>
    </button>
    <template v-if="open">
      <div class="flex flex-col gap-2 px-3.5 pb-3">
        <p class="text-caption text-muted">{{ t('settingsUi.whatsapp.readySub') }}</p>
        <UiSegmented v-model="dialect" :label="t('whatsapp.library.dialect')" :options="dialectOptions" size="sm" />
        <UiSelect v-model="use" :label="t('whatsapp.library.use')" hide-label :options="useOptions" />
      </div>
      <div v-if="loading" class="px-3.5 pb-3"><UiSkeletonRows shape="lines" :rows="4" /></div>
      <UiErrorState v-else-if="error" compact :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
      <UiEmptyState v-else-if="!shown.length" compact variant="filtered" :title="t('whatsapp.library.none')"><UiButton variant="secondary" size="sm" @click="use = 'all'">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState>
      <ul v-else>
        <li v-for="tpl in listed" :key="tpl.key" class="border-t border-line-soft px-3.5 py-2.5" :data-library="tpl.key">
          <div class="flex items-start justify-between gap-2">
            <div class="min-w-0"><p class="font-medium">{{ titleOf(tpl) }}</p><p class="text-caption text-muted">{{ t(`whatsapp.library.uses.${tpl.use_case}`) }} · {{ t(`whatsapp.manager.categoryShort.${tpl.category}`) }}</p></div>
            <UiButton v-if="canEdit" variant="secondary" size="sm" :aria-label="t('whatsapp.library.useOne', { name: titleOf(tpl) })" data-use-template @click="pick(tpl)">{{ t('whatsapp.library.useThis') }}</UiButton>
          </div>
          <p class="mt-0.5 line-clamp-1 text-caption" :dir="previewTemplate(draftFromLibrary(tpl)).dir">{{ draftFromLibrary(tpl).body }}</p>
        </li>
        <li v-if="shown.length > listed.length" class="border-t border-line-soft px-3.5 py-2"><button type="button" class="relative text-caption text-indigo hit-44 hover:underline" @click="showAll = true">{{ t('settingsUi.showAll', { n: formatNumber(shown.length, locale) }) }}</button></li>
      </ul>
    </template>

    <UiModal v-model="pickOpen" size="md" :title="t('whatsapp.library.useTitle', { name: picking ? titleOf(picking) : '' })" :dismissible="!saving">
      <form id="wa-library-use" class="space-y-5" novalidate @submit.prevent="useIt">
        <p class="text-muted">{{ t('whatsapp.library.useBody') }}</p>
        <WaTemplatePreview v-if="picking" compact :preview="previewTemplate(draftFromLibrary(picking))" />
        <dl v-if="picking?.variables?.length" class="flex flex-wrap gap-x-3 gap-y-1 text-caption text-muted">
          <div v-for="(variable, i) in picking.variables" :key="variable" class="flex items-center gap-1"><dt class="font-mono text-ink" dir="ltr">{{ v(i + 1) }}</dt><dd>{{ variableLabel(variable) }}</dd></div>
        </dl>
        <UiAlert v-if="pickError" tone="danger" live="assertive">{{ pickError }}</UiAlert>
        <UiSelect v-if="numbers.length > 1" v-model="numberId" :label="t('whatsapp.templates.number')" :options="numberOptions" />
        <UiInput v-model="name" dir="ltr" autocomplete="off" :label="t('whatsapp.templates.name')" :hint="t('whatsapp.templates.nameRule')" :error="nameError || undefined" />
      </form>
      <template #footer>
        <UiButton variant="secondary" :disabled="saving" @click="picking = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="wa-library-use" :loading="saving">{{ t('whatsapp.library.useThis') }}</UiButton>
      </template>
    </UiModal>
  </section>
</template>
