<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import { afterDelete, branchFor, districtsByRegion, openRegions, type Branch } from '../../utils/branches'

/** Settings › Branches (#291): where the shop delivers from, who serves which places, and a try-out of one address. */
const { t, locale } = useI18n()
const { can } = usePermissions()
const governorates = useGovernorates()
const districts = useDistrictNames()
const { branches, known, error, refresh } = useBranches()
const { nameOf: teamName } = useTeams()
useHead({ title: () => `${t('settingsNav.branches')} · ${t('brand.name')}` })
const manage = computed(() => can('workspace.branches.manage'))
const { item, panel, dirty, open } = useDirtyPanel<Branch>()

const joined = (list: string[]) => list.join(locale.value === 'ar' ? '، ' : ', ')
/** "Cairo, Giza +2": the first three governorates, then the districts of the shared ones. */
function places(b: Branch): string[] {
  const whole = b.regions.map((r) => governorates.nameOf(r) ?? r)
  const parts = districtsByRegion(b.districts).map(([r, codes]) => t('branches.nDistricts', { n: formatNumber(codes.length, locale.value), place: governorates.nameOf(r) ?? r }, codes.length))
  return [...(whole.length ? [`${joined(whole.slice(0, 3))}${whole.length > 3 ? ` +${formatNumber(whole.length - 3, locale.value)}` : ''}`] : []), ...parts]
}
const columns = computed<SettingsColumn[]>(() => [
  { id: 'name', label: t('branches.name'), primary: true }, { id: 'serves', phone: 'block', label: t('branches.serves') }, { id: 'team', phone: 'line', phoneLabel: true, phoneEmpty: (b) => !teamName((b as Branch).team_id), label: t('branches.team') },
])
const rest = computed(() => branches.value.find((b) => b.fallback))
const uncovered = computed(() => openRegions(branches.value, governorates.options.value.map((o) => o.value)))

const place = reactive({ region: 'GZ', district: '' })
watch(() => place.region, (r) => { place.district = ''; void districts.load([r]) }, { immediate: true })
const answer = computed(() => branchFor(branches.value, place.region, place.district))
const saved = async (b: Branch) => { await refresh(); await open(branches.value.find((x) => x.id === b.id), true) }
// the open branch changed or went somewhere else: the panel follows, unless somebody is typing in it
watch(branches, (list) => {
  if (!item.value) return
  const now = list.find((b) => b.id === item.value?.id)
  if (now) item.value = now
  else if (!dirty.value) void open(undefined, true)
})

const confirm = useConfirm()
const { run } = useSettingsAction()
async function remove(b: Branch) {
  const { names, open: some } = afterDelete(branches.value, b)
  const body = [t('branches.delete.orders'), names.length ? t(some ? 'branches.delete.some' : 'branches.delete.rest', { name: joined(names) }) : t('branches.delete.none')].join(' ')
  if (!(await confirm({ title: t('branches.delete.title', { name: b.name }), body, confirmLabel: t('branches.delete.confirm'), tone: 'danger' }))) return
  await run('remove', async () => {
    await call(useApi().DELETE('/team/branches/{branch}', { params: { ...inWorkspace(), path: { branch: b.id } } }))
    await open(undefined, true)
    await refresh()
  }, t('branches.delete.done'))
}
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('branches.sub')" panel feature="branches" permission="workspace.branches.view" :aside-label="t('settingsNav.branches')">
    <UiAlert v-if="branches.length && uncovered.length && !rest" tone="warning" :title="t('branches.open.title', { n: formatNumber(uncovered.length, locale) }, uncovered.length)">{{ t('branches.open.none') }}</UiAlert>
    <SettingsCard :title="t('branches.title')" :description="branches.length ? t('branches.desc') : undefined">
      <template v-if="manage && branches.length" #actions><UiButton size="sm" variant="secondary" data-new-branch @click="open(null)"><UiIcon name="plus" :size="14" />{{ t('branches.new') }}</UiButton></template>
      <SettingsTable :caption="t('branches.title')" :columns="columns" :rows="branches" clickable :current="item?.id" :loading="!known && !error" :error="!!error" :skeleton-rows="3" @row-click="open($event)">
        <template #cell-name="{ row }"><span class="flex flex-wrap items-center gap-2"><button type="button" class="relative text-start font-medium hit-44 hover:text-indigo" data-branch @click="open(row)"><bdi>{{ row.name }}</bdi></button><UiChip v-if="row.fallback" tone="info">{{ t('branches.rest') }}</UiChip></span></template>
        <template #cell-serves="{ row }">
          <span v-for="(p, i) in places(row)" :key="p" class="block" :class="i && row.regions.length ? 'text-caption text-muted' : ''"><bdi>{{ p }}</bdi></span>
          <span v-if="!places(row).length" class="text-muted">{{ t(row.fallback ? 'branches.restLong' : 'branches.nothing') }}</span>
        </template>
        <template #cell-team="{ row }"><bdi v-if="teamName(row.team_id)">{{ teamName(row.team_id) }}</bdi><span v-else class="text-muted">{{ row.team_id ? '—' : t('branches.noTeam') }}</span></template>
        <template #empty><UiEmptyState compact icon="building" :title="t('branches.empty')" :body="t('branches.emptyBody')"><UiButton v-if="manage" size="sm" @click="open(null)">{{ t('branches.new') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
      </SettingsTable>
      <template v-if="branches.length && uncovered.length && rest" #footer>{{ t('branches.open.title', { n: formatNumber(uncovered.length, locale) }, uncovered.length) }}. {{ t('branches.open.rest', { name: rest.name }) }}</template>
    </SettingsCard>
    <SettingsCard v-if="branches.length" :title="t('branches.try.title')" :description="t('branches.try.desc')" padded>
      <div class="grid gap-3 md:grid-cols-2">
        <UiSelect v-model="place.region" :label="t('rates.governorate')" :options="governorates.options.value" />
        <UiSelect v-model="place.district" :label="t('branches.try.district')" :options="[{ value: '', label: t('branches.try.any') }, ...districts.optionsOf(place.region)]" />
      </div>
      <p class="mt-3 rounded-control px-3 py-2.5" :class="answer.branch ? 'bg-success-bg text-success' : 'bg-warning-bg text-warning'" role="status" data-answer>
        <strong class="font-semibold">{{ answer.branch ? t('branches.try.to', { name: answer.branch.name }) : t('branches.try.nowhere') }}</strong>
        <span class="block text-caption">{{ t(`branches.try.why.${answer.why}`) }}</span>
      </p>
    </SettingsCard>
    <template v-if="item !== undefined" #aside>
      <BranchPanel :key="item?.id ?? 'new'" :branch="item" :branches="branches" :may-edit="manage" @close="open(undefined)" @saved="saved" @remove="remove" @dirty="dirty = $event" />
    </template>
  </SettingsFrame>
</template>
