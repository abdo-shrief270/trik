<script setup lang="ts">
import { numberName, type WaNumber } from '../utils/whatsappSetup'
import { LIBRARY_DIALECTS, LIBRARY_USES, TEMPLATE_NAME_RULE, defaultDialect, draftFromLibrary, filterLibrary, previewTemplate, type LibraryTemplate } from '../utils/whatsappTemplates'

/**
 * The template library (#53): ready templates for what Trik sends, by use and by dialect (Egyptian Arabic, Gulf
 * Arabic, English). Each shows as the customer would see it, with what every value is. "Use this" copies it as a
 * draft for a number and opens it in the editor.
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
const useModel = computed({ get: () => use.value, set: (v: string | string[] | undefined) => (use.value = typeof v === 'string' ? v : 'all') })
const useChips = computed(() => [{ id: 'all', label: t('whatsapp.library.allUses') }, ...LIBRARY_USES.map((u) => ({ id: u, label: t(`whatsapp.library.uses.${u}`) }))])
const dialectOptions = computed(() => LIBRARY_DIALECTS.map((d) => ({ value: d, label: t(`whatsapp.library.dialects.${d}`) })))
const shown = computed(() => filterLibrary(all.value, use.value === 'all' ? null : use.value, dialect.value))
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
    <header class="max-w-xl">
      <h3 id="wa-library-title" class="flex items-center gap-1 text-title font-bold">
        {{ t('whatsapp.library.title') }}
        <UiHelp :title="t('whatsapp.library.title')" :text="t('whatsapp.library.help')" :href="helpUrl('template-library', locale)" />
      </h3>
      <p class="mt-1 text-body text-muted">{{ t('whatsapp.library.sub') }}</p>
    </header>

    <div class="mt-4 space-y-3">
      <UiSegmented v-model="dialect" :label="t('whatsapp.library.dialect')" :options="dialectOptions" size="sm" />
      <UiFilterChips v-model="useModel" :label="t('whatsapp.library.use')" :chips="useChips" />
    </div>

    <div v-if="loading" class="mt-4 grid gap-4 sm:grid-cols-2"><UiSkeleton v-for="n in 4" :key="n" class="h-64 w-full !rounded-card" /></div>
    <UiErrorState v-else-if="error" class="mt-4" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
    <UiCard v-else-if="!shown.length" class="mt-4">
      <UiEmptyState variant="filtered" :title="t('whatsapp.library.none')">
        <UiButton variant="secondary" size="sm" @click="use = 'all'">{{ t('ui.filters.clear') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <ul v-else class="mt-4 grid gap-4 sm:grid-cols-2">
      <li v-for="tpl in shown" :key="tpl.key" class="flex flex-col rounded-card border border-line bg-surface p-4" :data-library="tpl.key">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div class="min-w-0">
            <h4 class="font-bold">{{ titleOf(tpl) }}</h4>
            <p class="text-caption text-muted">{{ t(`whatsapp.library.uses.${tpl.use_case}`) }} · {{ t(`whatsapp.manager.categoryShort.${tpl.category}`) }}</p>
          </div>
        </div>
        <WaTemplatePreview class="mt-3" compact :preview="previewTemplate(draftFromLibrary(tpl))" />
        <dl v-if="tpl.variables?.length" class="mt-3 flex flex-wrap gap-x-3 gap-y-1 text-caption text-muted">
          <div v-for="(variable, i) in tpl.variables" :key="variable" class="flex items-center gap-1">
            <dt class="font-mono text-ink" dir="ltr">{{ v(i + 1) }}</dt>
            <dd>{{ variableLabel(variable) }}</dd>
          </div>
        </dl>
        <div class="mt-auto pt-4">
          <UiButton v-if="canEdit" variant="secondary" size="sm" :aria-label="t('whatsapp.library.useOne', { name: titleOf(tpl) })" data-use-template @click="pick(tpl)">{{ t('whatsapp.library.useThis') }}</UiButton>
        </div>
      </li>
    </ul>

    <UiModal v-model="pickOpen" size="md" :title="t('whatsapp.library.useTitle', { name: picking ? titleOf(picking) : '' })" :dismissible="!saving">
      <form id="wa-library-use" class="space-y-5" novalidate @submit.prevent="useIt">
        <p class="text-body text-muted">{{ t('whatsapp.library.useBody') }}</p>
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
