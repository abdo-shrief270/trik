<script setup lang="ts">
import { branchBody, branchErrorKey, branchForm, districtsByRegion, type Branch } from '../utils/branches'

/** One branch (#291): its name and team, the places it serves, and whether it takes the rest. A place another branch serves can't be chosen, and says whose it is. */
const props = defineProps<{ branch: Branch | null; branches: Branch[]; mayEdit: boolean }>()
const emit = defineEmits<{ close: []; saved: [branch: Branch]; remove: [branch: Branch]; dirty: [boolean] }>()
const { t } = useI18n()
const governorates = useGovernorates()
const districts = useDistrictNames()
const { teams } = useTeams()

const form = ref(branchForm(props.branch))
const was = ref(branchForm(props.branch))
const dirty = computed(() => JSON.stringify(form.value) !== JSON.stringify(was.value))
/** The branch changed elsewhere while somebody typed here. */
let missed = false
watch(dirty, (v) => { emit('dirty', v); if (!v && missed) show(props.branch) })
const others = computed(() => props.branches.filter((b) => b.id !== props.branch?.id))
const takenBy = (kind: 'regions' | 'districts', code: string) => others.value.find((b) => b[kind].includes(code))?.name
const mark = (kind: 'regions' | 'districts') => (o: { value: string; label: string }) => { const by = takenBy(kind, o.value); return by ? { ...o, label: t('branches.taken', { place: o.label, branch: by }), disabled: true } : o }
const regionOptions = computed(() => governorates.options.value.map(mark('regions')))
const teamOptions = computed(() => [{ value: '', label: t('branches.noTeam') }, ...teams.value.map((x) => ({ value: x.id, label: x.name }))])

// districts, one governorate at a time
const shared = ref(districtsByRegion(form.value.districts).map(([r]) => r))
watch(shared, (r) => void districts.load(r), { immediate: true })
const chosenIn = (r: string) => form.value.districts.filter((d) => d.startsWith(`${r}.`))
const choose = (r: string, list: string[]) => { form.value.districts = [...form.value.districts.filter((d) => !d.startsWith(`${r}.`)), ...list] }
// changed by somebody else: the form follows, unless somebody is typing in it
watch(() => props.branch, (b) => { if (JSON.stringify(branchForm(b)) === JSON.stringify(was.value)) missed = false; else if (dirty.value) missed = true; else show(b) })
function show(b: Branch | null) {
  missed = false
  form.value = branchForm(b)
  was.value = branchForm(b)
  shared.value = [...new Set([...shared.value, ...districtsByRegion(form.value.districts).map(([r]) => r)])].filter((r) => chosenIn(r).length)
}
const drop = (r: string) => { choose(r, []); shared.value = shared.value.filter((x) => x !== r) }
const addOptions = computed(() => [{ value: '', label: t('branches.pickOne') }, ...governorates.options.value.filter((o) => !shared.value.includes(o.value) && !form.value.regions.includes(o.value))])
const adding = computed({ get: () => '', set: (r: string) => { if (r) shared.value = [...shared.value, r] } })
const restNow = computed(() => others.value.find((b) => b.fallback)?.name)

const { busy, run, message } = useSettingsAction()
const problem = ref('')
const nameError = ref('')
async function save() {
  nameError.value = form.value.name.trim() ? '' : t('teamHours.teams.errors.name')
  problem.value = ''
  if (nameError.value) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    const res = props.branch
      ? await call(useApi().PATCH('/team/branches/{branch}', { params: { ...inWorkspace(), path: { branch: props.branch.id } }, body: branchBody(form.value, was.value, branchForm(props.branch)) }))
      : await call(useApi().POST('/team/branches', { params: inWorkspace(), body: { ...branchBody(form.value, null), name: form.value.name.trim() } }))
    if (props.branch) show(res.data)
    emit('dirty', false)
    emit('saved', res.data)
  }, t('settingsUi.saved'), (e) => {
    const refused = e instanceof ApiError ? e.problem : null
    if (refused?.errors?.name) nameError.value = t('branches.errors.name')
    else { const key = refused && branchErrorKey(refused); problem.value = key ? t(key) : message(e) }
    return true
  })
}
</script>

<template>
  <UiEndPanel :title="branch?.name ?? t('branches.new')" :subtitle="branch?.fallback ? t('branches.rest') : undefined" @close="emit('close')">
    <form id="branch-form" novalidate class="flex flex-col gap-3" :inert="busy === 'save'" @submit.prevent="save">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <SettingsCard :title="t('branches.details')" :level="3" padded>
        <fieldset :disabled="!mayEdit" class="flex flex-col gap-3">
          <UiInput v-model="form.name" :label="t('branches.name')" :placeholder="t('branches.namePlaceholder')" :maxlength="80" dir="auto" required :error="nameError || undefined" />
          <UiSelect v-model="form.team" :label="t('branches.team')" :options="teamOptions" :hint="t('branches.teamHint')" />
        </fieldset>
      </SettingsCard>
      <SettingsCard :title="t('branches.places')" :level="3" padded>
        <div class="flex flex-col gap-3">
          <UiMultiSelect v-model="form.regions" :label="t('branches.governorates')" :placeholder="t('branches.pickGovernorates')" :options="regionOptions" :disabled="!mayEdit" />
          <div v-for="r in shared" :key="r" class="flex items-end gap-1.5">
            <UiMultiSelect class="min-w-0 flex-1" :model-value="chosenIn(r)" :label="t('branches.districtsOf', { place: governorates.nameOf(r) ?? r })" :placeholder="t('branches.pickDistricts')" :options="districts.optionsOf(r).map(mark('districts'))" :disabled="!mayEdit" @update:model-value="choose(r, $event)" />
            <UiButton v-if="mayEdit" icon="x" variant="ghost" :label="t('branches.dropDistricts', { place: governorates.nameOf(r) ?? r })" @click="drop(r)" />
          </div>
          <UiSelect v-if="mayEdit" v-model="adding" :label="t('branches.districtsTitle')" :hint="t('branches.districtsHint')" :options="addOptions" />
        </div>
      </SettingsCard>
      <SettingsCard :level="3" :title="t('branches.restLong')">
        <SettingsRow :label="t('branches.rest')" :hint="form.fallback && !branch?.fallback && restNow ? t('branches.restMoves', { name: restNow }) : t('branches.restHint')" inline>
          <UiSwitch v-model="form.fallback" :label="t('branches.rest')" hide-label :disabled="!mayEdit" />
        </SettingsRow>
      </SettingsCard>
      <p class="px-1 text-caption text-muted">{{ t('branches.newOnly') }}</p>
    </form>
    <template v-if="mayEdit" #footer>
      <UiButton size="sm" type="submit" form="branch-form" :disabled="!!branch && !dirty" :loading="busy === 'save'">{{ t('branches.save') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="branch" class="ms-auto" size="sm" variant="danger-quiet" @click="emit('remove', branch)">{{ t('settingsUi.delete') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
