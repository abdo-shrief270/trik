<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { OrgMember } from '../composables/useOrganisation'
import { mayManageOrgMember, ORG_ROLES, type OrgRole } from '../utils/organisation'
import type { RoleName } from '../utils/team'

/** S6: the organisation's people (#367): their organisation role, the brands they work in, adding them to one more. */
const props = defineProps<{ mayManage: boolean; mayPlace: boolean }>()
const emit = defineEmits<{ count: [number] }>()
const { t, te } = useI18n()
const { mine, params } = useOrganisation()
const session = useSessionStore()
const confirm = useConfirm()
const { busy, run } = useSettingsAction()

const people = ref<OrgMember[]>([])
const cursor = ref<string | null>(null)
const state = ref<'loading' | 'ok' | 'failed'>('loading')
const more = ref(false)
async function load(next?: string) {
  if (!mine.value?.id) return
  if (next) more.value = true
  try {
    const res = await call(useApi().GET('/organization/members', { params: { ...params(), query: { per_page: 50, ...(next ? { cursor: next } : {}) } } }))
    people.value = next ? [...people.value, ...res.data] : res.data
    cursor.value = res.meta.next_cursor ?? null
    state.value = 'ok'
    if (!cursor.value) emit('count', people.value.length)
  } catch {
    if (!next) state.value = 'failed'
  } finally {
    more.value = false
  }
}
watch(() => mine.value?.id, () => { state.value = 'loading'; void load() }, { immediate: true })

const me = computed(() => ({ id: session.user?.id, role: mine.value?.role }))
const label = (p: OrgMember) => p.name ?? p.email ?? ''
const roles = computed(() => ORG_ROLES.map((r) => ({ value: r, label: t(`organisation.roles.${r}`), disabled: r === 'owner' && me.value.role !== 'owner' })))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'person', label: t('settingsUi.org.person'), primary: true },
  { id: 'role', phone: 'chip', label: t('settingsUi.org.role') },
  { id: 'brands', label: t('settingsUi.org.brands') },
  ...(props.mayManage || props.mayPlace ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
const lastOwner = (e: unknown) => (e instanceof ApiError && ['last-owner', 'last-workspace-owner'].includes(e.code) ? t('settingsUi.org.lastOwner') : undefined)
// a declined question puts the list's own value back in the field
const asked = ref(0)
async function changeRole(p: OrgMember, role: string) {
  // it applies at once and an owner can do anything here: never by one key pressed in a list
  if (!(await confirm({ title: t('settingsUi.org.roleTitle', { name: label(p), role: t(`organisation.roles.${role}`) }), body: t(role === 'owner' ? 'settingsUi.org.roleOwner' : p.role === 'owner' ? 'settingsUi.org.roleFromOwner' : 'settingsUi.org.roleBody'), confirmLabel: t('team.saveRole'), tone: role === 'owner' || p.role === 'owner' ? 'danger' : 'primary' }))) {
    asked.value++
    return
  }
  await run(p.user_id!, () => call(useApi().PATCH('/organization/members/{user}', { params: { ...params(), path: { user: p.user_id! } }, body: { role: role as OrgRole } })), t('team.roleChanged', { name: label(p) }), lastOwner)
  await load()
}
async function remove(p: OrgMember) {
  if (!(await confirm({ title: t('settingsUi.org.removeTitle', { name: label(p) }), body: t('settingsUi.org.removeBody'), confirmLabel: t('settingsUi.org.remove'), tone: 'danger' }))) return
  if (await run(p.user_id!, () => call(useApi().DELETE('/organization/members/{user}', { params: { ...params(), path: { user: p.user_id! } } })), t('team.removed', { name: label(p) }), lastOwner)) await load()
}

// ---- add someone to one more brand
const placing = ref<OrgMember | null>(null)
const open = computed({ get: () => placing.value !== null, set: (v) => { if (!v) placing.value = null } })
const brand = ref('')
const role = ref<string>('agent')
const free = (p: OrgMember) => (mine.value?.workspaces ?? []).filter((w) => w.id && !(p.workspaces ?? []).some((x) => x.id === w.id))
const brands = computed(() => (placing.value ? free(placing.value).map((w) => ({ value: w.id!, label: w.name ?? '' })) : []))
const brandRoles = computed(() => (['admin', 'supervisor', 'agent', 'confirmation_agent', 'marketer', 'read_only'] as const).map((r) => ({ value: r, label: t(`roles.${r}`) })))
function place(p: OrgMember) {
  brand.value = free(p)[0]?.id ?? ''
  role.value = 'agent'
  placing.value = p
}
async function savePlace() {
  const p = placing.value
  if (!p || !brand.value) return
  if (await run('place', () => call(useApi().POST('/organization/workspaces/{workspace}/members', { params: { ...params(), path: { workspace: brand.value } }, body: { user_id: p.user_id!, role: role.value as RoleName } })), t('settingsUi.org.placed', { name: label(p) }))) {
    placing.value = null
    await load()
  }
}
</script>

<template>
  <SettingsCard id="people" :title="t('settingsUi.org.people')" :description="t('settingsUi.org.peopleSub')">
    <SettingsTable :caption="t('settingsUi.org.people')" :columns="columns" :rows="people" row-key="user_id" :stack-below="760" :loading="state === 'loading'" :error="state === 'failed'" :skeleton-rows="3" :loaded="cursor ? people.length : undefined" :has-more="!!cursor" :loading-more="more" @load-more="cursor && load(cursor)">
      <template #cell-person="{ row }">
        <span class="flex min-w-0 items-center gap-2.5">
          <UiAvatar :id="row.user_id" :name="label(row) || '?'" size="sm" />
          <span class="min-w-0"><span class="block truncate font-medium"><bdi>{{ row.name ?? '—' }}</bdi> <span v-if="row.user_id === me.id" class="font-normal text-muted">({{ t('team.you') }})</span></span><span class="block truncate text-caption font-normal text-muted" dir="ltr">{{ row.email }}</span></span>
        </span>
      </template>
      <template #phone-role="{ row }"><UiChip>{{ te(`organisation.roles.${row.role}`) ? t(`organisation.roles.${row.role}`) : row.role }}</UiChip></template>
      <template #phone-actions="{ row }">
        <RowMenu v-if="(mayPlace && free(row).length) || (mayManage && mayManageOrgMember(me, row))" v-slot="{ close }" :label="t('settingsUi.team.actionsFor', { name: label(row) })">
          <template v-if="mayManage && mayManageOrgMember(me, row)">
            <UiMenuItem v-for="r in roles" :key="r.value" :checked="r.value === (row.role ?? 'member')" :disabled="r.disabled" @click="close(false); r.value !== row.role && changeRole(row, r.value)">{{ r.label }}</UiMenuItem>
            <UiMenuDivider />
          </template>
          <UiMenuItem v-if="mayPlace && free(row).length" icon="plus" @click="close(false); place(row)">{{ t('settingsUi.org.place') }}</UiMenuItem>
          <UiMenuItem v-if="mayManage && mayManageOrgMember(me, row)" icon="trash" tone="danger" @click="close(false); remove(row)">{{ t('settingsUi.org.remove') }}</UiMenuItem>
        </RowMenu>
      </template>
      <template #cell-role="{ row }">
        <UiSelect v-if="mayManage && mayManageOrgMember(me, row)" :key="asked" class="w-36" :model-value="row.role ?? 'member'" :label="t('settingsUi.org.roleOf', { name: label(row) })" hide-label :options="roles" :disabled="busy === row.user_id" @update:model-value="changeRole(row, $event)" />
        <UiChip v-else>{{ te(`organisation.roles.${row.role}`) ? t(`organisation.roles.${row.role}`) : row.role }}</UiChip>
      </template>
      <template #cell-brands="{ row }"><span v-if="row.workspaces?.length">{{ row.workspaces.map((w) => w.name).join(' · ') }}</span><span v-else class="text-muted">{{ t('settingsUi.org.noBrands') }}</span></template>
      <template #cell-actions="{ row }">
        <span class="inline-flex items-center gap-1">
          <UiButton v-if="mayPlace && free(row).length" size="sm" variant="secondary" :aria-label="t('settingsUi.org.placeOne', { name: label(row) })" @click="place(row)">{{ t('settingsUi.org.place') }}</UiButton>
          <UiButton v-if="mayManage && mayManageOrgMember(me, row)" size="sm" variant="ghost" icon="trash" :label="t('team.removeOf', { name: label(row) })" @click="remove(row)" />
        </span>
      </template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="load()" /></template>
    </SettingsTable>
    <template #footer>{{ t('settingsUi.org.rolesHint') }}</template>

    <UiModal v-model="open" size="sm" :title="t('settingsUi.org.placeTitle', { name: placing ? label(placing) : '' })">
      <form id="org-place" class="flex flex-col gap-4" @submit.prevent="savePlace">
        <UiSelect v-model="brand" :label="t('settingsUi.org.brand')" :options="brands" />
        <UiSelect v-model="role" :label="t('team.role')" :options="brandRoles" :hint="t('settingsUi.org.placeHint')" />
      </form>
      <template #footer>
        <UiButton variant="secondary" @click="placing = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="org-place" :loading="busy === 'place'">{{ t('settingsUi.org.place') }}</UiButton>
      </template>
    </UiModal>
  </SettingsCard>
</template>
