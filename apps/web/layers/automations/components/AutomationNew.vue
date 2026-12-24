<script setup lang="ts">
import { automationError } from '../utils/automations'

/** "New automation": a name, then the builder opens on an empty draft. Nothing runs until it is published. */
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const { put } = useAutomations()
const name = ref('')
const error = ref<string>()
const busy = ref(false)
watch(open, (o) => { if (o) { name.value = ''; error.value = undefined } })
async function create() {
  if (!name.value.trim()) return void (error.value = t('automations.new.nameNeeded'))
  if (busy.value) return
  busy.value = true
  try {
    const { data } = await call(useApi().POST('/automations', { params: inWorkspace(), body: { name: name.value.trim() } }))
    put(data)
    open.value = false
    await navigateTo(`/automations/${data.id}`)
  } catch (e) {
    error.value = e instanceof ApiError ? t(automationError(e.problem)) : t('errors.generic')
  } finally {
    busy.value = false
  }
}
const formId = useId() // more than one of these can be in the document
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('automations.new.action')" :dismissible="!busy">
    <form :id="formId" novalidate @submit.prevent="create">
      <UiInput v-model="name" :label="t('automations.new.name')" :hint="t('automations.new.hint')" :error="error" :maxlength="120" dir="auto" autocomplete="off" required />
    </form>
    <p class="mt-3 text-caption text-muted">{{ t('automations.new.orRecipe') }} <NuxtLink to="/automations?recipes=all" class="text-indigo hover:underline" @click="open = false">{{ t('automations.new.seeRecipes') }}</NuxtLink></p>
    <template #footer>
      <UiButton variant="secondary" :disabled="busy" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="formId" :loading="busy">{{ t('automations.new.create') }}</UiButton>
    </template>
  </UiModal>
</template>
