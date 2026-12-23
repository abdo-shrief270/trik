<script setup lang="ts">
import { NUMBER_COLORS, DEFAULT_NUMBER_COLOR, numberColor, type WaNumber } from '../utils/whatsappSetup'

/**
 * A number's settings in Trik (#267): the label the team reads, its colour in the inbox and the team new
 * conversations on it start in (PATCH /whatsapp/numbers/{id}).
 */
const props = defineProps<{ number: WaNumber }>()
const emit = defineEmits<{ saved: []; dirty: [boolean] }>()
const { t } = useI18n()
const toast = useToast()
const { teams } = useTeams()

const label = ref('')
const color = ref<string>(DEFAULT_NUMBER_COLOR)
const team = ref('none')
const error = ref('')
const saving = ref(false)
let original = ''
const snapshot = () => JSON.stringify([label.value, color.value, team.value])
watch(() => [props.number.id, props.number.label, props.number.color, props.number.default_team_id], () => {
  label.value = props.number.label ?? ''
  color.value = numberColor(props.number.color).toUpperCase()
  team.value = props.number.default_team_id ?? 'none'
  error.value = ''
  original = snapshot()
}, { immediate: true })
const dirty = computed(() => snapshot() !== original)
watch(dirty, (v) => emit('dirty', v))
const teamOptions = computed(() => [{ value: 'none', label: t('whatsapp.list.form.noTeam') }, ...teams.value.map((x) => ({ value: x.id, label: x.name }))])

const swatches = ref<HTMLButtonElement[]>([])
function onKey(e: KeyboardEvent, i: number) {
  const to = rovingIndex(e.key, i, NUMBER_COLORS.length, { rtl: getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl' })
  if (to < 0) return
  e.preventDefault()
  color.value = NUMBER_COLORS[to]!.hex
  swatches.value[to]?.focus()
}
const picked = computed(() => NUMBER_COLORS.findIndex((c) => c.hex.toUpperCase() === color.value.toUpperCase()))

async function save() {
  if (!props.number.id || saving.value) return
  const value = label.value.trim()
  error.value = [...value].length > 60 ? t('whatsapp.list.form.long') : ''
  if (error.value) return
  saving.value = true
  try {
    await call(useApi().PATCH('/whatsapp/numbers/{number}', {
      params: { ...inWorkspace(), path: { number: props.number.id } },
      body: { label: value || null, color: color.value, default_team_id: team.value === 'none' ? null : team.value },
    }))
    original = snapshot()
    emit('dirty', false)
    toast.success(t('whatsapp.list.form.saved'))
    emit('saved')
  } catch (e) {
    if (e instanceof ApiError && e.status === 422) error.value = t(e.field('default_team_id') ? 'whatsapp.list.form.teamGone' : 'whatsapp.list.form.invalid')
    else error.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsCard :title="t('nav.settings')" :level="3" padded>
    <form id="wa-number-form" class="flex flex-col gap-4" novalidate @submit.prevent="save">
      <UiInput v-model="label" dir="auto" :maxlength="60" :label="t('whatsapp.list.form.label')" :hint="t('whatsapp.list.form.labelHint')" :placeholder="t('whatsapp.list.form.labelPlaceholder')" :error="error || undefined" />
      <fieldset>
        <legend class="mb-1.5 text-caption font-medium">{{ t('whatsapp.list.form.color') }}</legend>
        <div role="radiogroup" :aria-label="t('whatsapp.list.form.color')" class="flex flex-wrap gap-1">
          <button
            v-for="(c, i) in NUMBER_COLORS"
            :key="c.id"
            ref="swatches"
            type="button"
            role="radio"
            :aria-checked="picked === i"
            :aria-label="t(`inbox.tags.colors.${c.id}`)"
            :title="t(`inbox.tags.colors.${c.id}`)"
            :tabindex="picked === i || (picked < 0 && i === 0) ? 0 : -1"
            class="relative flex size-7 items-center justify-center rounded-pill border-2 hit-44"
            :class="picked === i ? 'border-ink' : 'border-transparent'"
            @click="color = c.hex"
            @keydown="onKey($event, i)"
          >
            <span class="size-4 rounded-pill" :style="{ backgroundColor: c.hex }" aria-hidden="true" />
          </button>
        </div>
        <p class="mt-1.5 text-caption text-muted">{{ t('whatsapp.list.form.colorHint') }}</p>
      </fieldset>
      <UiSelect v-model="team" :label="t('whatsapp.list.form.team')" :hint="t(teams.length ? 'whatsapp.list.form.teamHint' : 'whatsapp.list.form.teamNone')" :options="teamOptions" :disabled="!teams.length" />
      <UiButton class="self-start" type="submit" size="sm" variant="secondary" :disabled="!dirty" :loading="saving">{{ t('settingsUi.whatsapp.saveNumber') }}</UiButton>
    </form>
  </SettingsCard>
</template>
