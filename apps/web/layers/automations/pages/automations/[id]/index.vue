<script setup lang="ts">
import { layoutFlow, type Slot } from '../../../utils/flow'

/**
 * The automation builder (W40): the flow as steps under each other, the chosen step's settings beside it. Everything the
 * mouse does the keyboard does too (FlowNodeButton); on a phone it is the drawn step list and the settings are a sheet.
 */
const { t } = useI18n()
const route = useRoute()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const id = computed(() => String(route.params.id))
const { put } = useAutomations()

const ed = useAutomationEditor(id, put)
provide(AUTOMATION_EDITOR, ed)
const { automation, error, loading, flow, selected, step, checked, past, future, busy, failure, editable, dirty, issues } = ed
const { busy: acting, pause, resume, archive } = useAutomationActions((a) => { ed.show(a); put(a) })
useHead({ title: () => `${automation.value?.name ?? t('automations.title')} · ${t('brand.name')}` })

const chain = computed(() => layoutFlow(flow.value))
const adding = ref<Slot | null>(null)
const asideOpen = ref(false)
watch(selected, (s) => { if (s) asideOpen.value = true })
function close() {
  const from = selected.value
  selected.value = null
  if (from) void nextTick(() => document.querySelector<HTMLElement>(`[data-flow-node="${from}"]`)?.focus())
}
// a folded panel was closed (Esc, the backdrop): nothing is chosen any more, so the same step opens it again
watch(asideOpen, (o) => { if (!o) selected.value = null })

const { stepTitle, triggerTitle } = useAutomationText()
const where = (at: string) => { const s = flow.value.steps.find((x) => x.id === at); return s ? stepTitle(s) : at === 'trigger' ? triggerTitle(flow.value.trigger) : '' }
const publishable = computed(() => editable.value && (dirty.value || !automation.value?.published_version || automation.value.draft_changed))

// ---- leaving with changes not saved ----------------------------------------------------------------------------------
onBeforeRouteLeave(async () => !dirty.value || (await confirm({ title: t('automations.leave.title'), body: t('automations.leave.body'), confirmLabel: t('automations.leave.action'), cancelLabel: t('automations.leave.stay'), tone: 'danger' })))
onBeforeRouteUpdate(async (to) => to.params.id === route.params.id || !dirty.value || (await confirm({ title: t('automations.leave.title'), body: t('automations.leave.body'), confirmLabel: t('automations.leave.action'), cancelLabel: t('automations.leave.stay'), tone: 'danger' })))
const guard = (e: BeforeUnloadEvent) => { if (dirty.value) e.preventDefault() }
onMounted(() => window.addEventListener('beforeunload', guard))
onBeforeUnmount(() => window.removeEventListener('beforeunload', guard))
// Ctrl / Cmd + Z undoes a change to the flow, with Shift (or Ctrl + Y) it comes back; inside a field it stays the field's own undo
const onUndo = (e: KeyboardEvent) => {
  const way = !(e.ctrlKey || e.metaKey) || e.altKey ? null : e.code === 'KeyZ' ? (e.shiftKey ? 'redo' : 'undo') : e.code === 'KeyY' && e.ctrlKey && !e.shiftKey ? 'redo' : null
  if (!way || isTypingTarget(e.target as HTMLElement | null) || document.querySelector('dialog[open]')) return
  e.preventDefault()
  ed[way]()
}
onMounted(() => window.addEventListener('keydown', onUndo))
onBeforeUnmount(() => window.removeEventListener('keydown', onUndo))

// ---- name and description --------------------------------------------------------------------------------------------
const renaming = ref(false)
const form = reactive({ name: '', description: '', error: '', busy: false })
function openRename() {
  Object.assign(form, { name: automation.value?.name ?? '', description: automation.value?.description ?? '', error: '', busy: false })
  renaming.value = true
}
async function rename() {
  if (!form.name.trim()) return void (form.error = t('automations.new.nameNeeded'))
  form.busy = true
  try {
    await ed.rename({ name: form.name.trim(), description: form.description.trim() || null })
    renaming.value = false
    toast.success(t('automations.toast.renamed'))
  } catch (e) {
    form.error = t(e instanceof ApiError ? automationError(e.problem) : 'errors.generic')
  } finally {
    form.busy = false
  }
}
async function doArchive() {
  if (automation.value && (await archive(automation.value))) await navigateTo('/automations')
}
</script>

<template>
  <UiFrame v-model:aside-open="asideOpen" :aside-label="t('automations.panel.settings')">
    <template #side><AutomationSide :current="id" @changed="(a) => a.id === id && automation && Object.assign(automation, { status: a.status, live_runs: a.live_runs })" /></template>
    <template #topbar>
      <AutomationTop :automation="automation" :loading="loading" />
      <div v-if="automation" class="ms-auto flex items-center gap-2">
        <span v-if="dirty" class="text-caption text-muted max-desk:hidden">{{ t('automations.unsaved') }}</span>
        <UiButton v-if="editable && past.length" icon="undo" :label="t('ui.undo')" variant="ghost" size="sm" data-undo @click="ed.undo" />
        <template v-if="tablet">
          <UiButton variant="secondary" size="sm" :to="{ path: `/automations/${id}/runs`, hash: '#test' }">{{ t('automations.test.title') }}</UiButton>
          <UiButton v-if="editable && dirty" variant="secondary" size="sm" :loading="busy === 'save'" :disabled="!!busy" data-save @click="ed.save">{{ t('automations.saveDraft') }}</UiButton>
          <UiButton v-if="editable" size="sm" :loading="busy === 'publish'" :disabled="!!busy || !publishable" data-publish @click="ed.publish">{{ t('automations.publish.action') }}</UiButton>
        </template>
        <UiMenu v-if="editable" :label="t('campaigns.menu.of', { name: automation.name })" placement="end" width="w-56">
          <template #trigger="{ toggle, attrs }"><UiButton icon="more" :label="t('campaigns.menu.of', { name: automation.name })" variant="ghost" size="sm" v-bind="attrs" @click="toggle" /></template>
          <template #default="{ close: shut }">
            <UiMenuItem v-if="future.length" icon="refresh" data-redo @click="shut(); ed.redo()">{{ t('automations.redo') }}</UiMenuItem>
            <UiMenuItem icon="edit" @click="shut(); openRename()">{{ t('automations.rename') }}</UiMenuItem>
            <UiMenuItem v-if="automation.status === 'active'" icon="ban" :disabled="!!acting" @click="shut(); pause(automation)">{{ t('automations.pause') }}</UiMenuItem>
            <UiMenuItem v-if="automation.status === 'paused'" icon="bolt" :disabled="!!acting" @click="shut(); resume(automation)">{{ t('automations.resume') }}</UiMenuItem>
            <UiMenuDivider />
            <UiMenuItem icon="trash" tone="danger" :disabled="!!acting" @click="shut(); doArchive()">{{ t('automations.archive.action') }}</UiMenuItem>
          </template>
        </UiMenu>
      </div>
    </template>

    <div v-if="loading" class="mx-auto flex w-full max-w-md flex-col gap-8 px-gutter py-6" aria-busy="true"><UiSkeleton v-for="i in 4" :key="i" class="h-16 w-full !rounded-card" /></div>
    <div v-else-if="error" class="px-gutter py-4">
      <UiProblemState v-if="error.status === 404" kind="not-found" :title="t('automations.goneTitle')" :body="t('automations.errors.gone')"><UiButton to="/automations" variant="secondary" size="sm">{{ t('automations.back') }}</UiButton></UiProblemState>
      <UiErrorState v-else :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :no-retry="error.status === 403" support-to="/support" @retry="ed.load" />
    </div>

    <div v-else-if="automation" class="flex flex-1 flex-col">
      <AutomationTabs :id="id" class="px-gutter" current="steps" />
      <div class="flex flex-col gap-3 px-gutter pt-4 empty:hidden">
        <UiAlert v-if="automation.status === 'archived'" tone="warning">{{ t('automations.archived') }}</UiAlert>
        <UiAlert v-else-if="session.suspended" tone="warning">{{ t('automations.suspended') }}</UiAlert>
        <UiAlert v-else-if="!editable" tone="info">{{ t('automations.readOnly') }}</UiAlert>
        <UiAlert v-else-if="automation.published_version && automation.draft_changed && !dirty" tone="warning">{{ t('automations.draftDiffers', { v: `v${automation.published_version}` }) }}</UiAlert>
        <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
        <UiAlert v-if="checked && issues.length" tone="danger" live="polite" :title="t('automations.fix.title')">
          <ul class="flex flex-col gap-0.5">
            <li v-for="i in issues.slice(0, 8)" :key="`${i.at}:${i.code}`">
              <button v-if="i.at !== 'flow'" type="button" class="relative text-start underline hit-44" @click="selected = i.at"><bdi>{{ where(i.at) }}</bdi>: {{ t(`automations.issues.${i.code}`) }}</button>
              <template v-else>{{ t(`automations.issues.${i.code}`) }}</template>
            </li>
          </ul>
        </UiAlert>
      </div>

      <div class="relative flex-1 overflow-x-auto px-gutter py-5 md:bg-surface-page md:bg-[radial-gradient(var(--trik-color-line)_1px,transparent_1px)] md:bg-[size:1.25rem_1.25rem]" role="group" :aria-label="t('automations.canvas')">
        <div class="mx-auto flex w-full flex-col md:max-w-2xl">
          <div class="mx-auto w-full md:max-w-md"><FlowNodeButton /></div>
          <div class="mx-auto w-full" :class="flow.steps.some((s) => s.type === 'branch') ? '' : 'md:max-w-md'"><FlowChain :chain="chain.main" @add="adding = $event" /></div>
          <section v-if="chain.loose.length" class="mt-6 rounded-card border border-danger bg-surface p-3" :aria-label="t('automations.loose')">
            <p class="mb-2 text-caption text-danger">{{ t('automations.loose') }}</p>
            <div class="flex flex-col gap-2"><FlowNodeButton v-for="s in chain.loose" :key="s.id" :step="s" /></div>
          </section>
        </div>
        <p v-if="editable" class="mx-auto mt-6 max-w-md text-center text-caption text-muted max-md:hidden">{{ t('automations.keys') }}</p>
      </div>

      <UiBottomBar v-if="!tablet && editable" :label="t('campaigns.menu.label')">
        <UiButton v-if="dirty" variant="secondary" :loading="busy === 'save'" :disabled="!!busy" data-save @click="ed.save">{{ t('automations.saveDraft') }}</UiButton>
        <UiButton v-else variant="secondary" :to="{ path: `/automations/${id}/runs`, hash: '#test' }">{{ t('automations.test.title') }}</UiButton>
        <UiButton :loading="busy === 'publish'" :disabled="!!busy || !publishable" data-publish @click="ed.publish">{{ t('automations.publish.action') }}</UiButton>
      </UiBottomBar>
    </div>

    <AutomationConflict />
    <AutomationAddStep v-model="adding" />
    <UiModal v-model="renaming" size="sm" :title="t('automations.rename')" :dismissible="!form.busy">
      <form id="automation-rename" class="flex flex-col gap-3" novalidate @submit.prevent="rename">
        <UiInput v-model="form.name" :label="t('automations.new.name')" :error="form.error || undefined" :maxlength="120" dir="auto" required />
        <UiTextarea v-model="form.description" :label="t('automations.description')" :rows="3" :maxlength="500" dir="auto" />
      </form>
      <template #footer><UiButton variant="secondary" :disabled="form.busy" @click="renaming = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="automation-rename" :loading="form.busy">{{ t('ui.save') }}</UiButton></template>
    </UiModal>

    <template v-if="automation && selected" #aside>
      <AutomationTriggerPanel v-if="selected === 'trigger'" @close="close" />
      <AutomationStepPanel v-else-if="step" :key="step.id" :step="step" @close="close" />
    </template>
  </UiFrame>
</template>
