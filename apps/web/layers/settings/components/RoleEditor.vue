<script setup lang="ts">
import { catalogAreas, grantsInclude, OWNER_ONLY, roleDescription, roleLabel, type ApiRole } from '../utils/team'

/**
 * A role in the end panel (S4): a built-in one to read, a custom one to change, or a new one started from another
 * role's permissions. Nobody ticks what they do not have themselves (the grant ceiling; the API checks again).
 */
const props = defineProps<{ role: ApiRole | null; from?: ApiRole | null; roles: ApiRole[]; people: number; mayEdit: boolean; /** It is the reader's own role: only someone else may change it. */ mine?: boolean }>()
const emit = defineEmits<{ close: []; saved: [id: string]; deleted: []; dirty: [boolean] }>()
const { t, te, locale } = useI18n()
const { can } = usePermissions()
const confirm = useConfirm()
const { busy, run } = useSettingsAction()

const { data: catalog, error, refresh } = useAsyncData(() => `permission-catalog:${useSessionStore().workspaceId}`, async () => (await call(useApi().GET('/workspace/permissions/catalog', { params: inWorkspace() }))).data ?? [])
const areas = computed(() => catalogAreas(catalog.value ?? []))
const total = computed(() => areas.value.reduce((n, a) => n + a.permissions.length, 0))
const own = (r: string) => (te(`roles.${r}`) ? t(`roles.${r}`) : null)
const editable = computed(() => props.mayEdit && !props.role?.built_in && !props.mine)
/** What a custom role may be given here: the giver's own permissions, without the ones the API keeps for owners. */
const givable = (key: string) => can(key) && !OWNER_ONLY.includes(key)
const areaName = (id: string) => (te(`permAreas.${id}`) ? t(`permAreas.${id}`) : id)
const words = (p: { key: string; description: string }) => (te(`perms.${p.key}`) ? t(`perms.${p.key}`) : p.description || p.key)

const name = ref('')
const description = ref('')
const picked = ref<Set<string>>(new Set())
const start = ref('')
const nameError = ref<string>()
const problem = ref('')
const expand = (grants: readonly string[]) => new Set(areas.value.flatMap((a) => a.permissions.map((p) => p.key)).filter((k) => grantsInclude(grants, k)))
const source = computed(() => props.role ?? props.from ?? null)
let original = ''
const snapshot = () => JSON.stringify([name.value, description.value, [...picked.value].sort()])
const dirty = computed(() => editable.value && !!catalog.value && snapshot() !== original)
watch(dirty, (v) => emit('dirty', v))
watch([source, catalog], () => {
  name.value = props.role ? roleLabel(props.role, locale.value, own) : ''
  description.value = props.role ? roleDescription(props.role, locale.value) : ''
  picked.value = new Set([...expand(source.value?.permissions ?? [])].filter((k) => props.role || givable(k)))
  start.value = props.from?.id ?? ''
  nameError.value = undefined
  problem.value = ''
  original = snapshot()
}, { immediate: true })

const starts = computed(() => props.roles.filter((r) => r.id && r.id !== props.role?.id).map((r) => ({ value: r.id!, label: roleLabel(r, locale.value, own) })))
function startFrom(id: string) {
  start.value = id
  const r = props.roles.find((x) => x.id === id)
  if (r) picked.value = new Set([...expand(r.permissions ?? [])].filter((k) => givable(k)))
}
function toggle(key: string, on: boolean) {
  const next = new Set(picked.value)
  if (on) next.add(key)
  else next.delete(key)
  picked.value = next
}
const count = (keys: { key: string }[]) => keys.filter((p) => picked.value.has(p.key)).length
const of = (n: number, all: number) => t('settingsUi.team.of', { n: formatNumber(n, locale.value), all: formatNumber(all, locale.value) })

async function save() {
  nameError.value = !name.value.trim() ? t('forms.required') : name.value.trim().length > 60 ? t('forms.tooLong') : undefined
  if (nameError.value) return
  problem.value = picked.value.size ? '' : t('settingsUi.team.pickOne')
  if (problem.value) return
  const body = { name: name.value.trim(), description: description.value.trim() || null, permissions: [...picked.value] }
  let id = props.role?.id ?? ''
  const ok = await run('save', async () => {
    const res = props.role?.id
      ? await call(useApi().PATCH('/workspace/roles/{role}', { params: { ...inWorkspace(), path: { role: props.role.id } }, body }))
      : await call(useApi().POST('/workspace/roles', { params: inWorkspace(), body }))
    id = res.data.id ?? id
    original = snapshot()
  }, t('settingsUi.team.roleSaved'), (e) => {
    if (!(e instanceof ApiError) || !e.field('name')) return undefined
    nameError.value = t('settingsUi.team.roleNameTaken')
    return true
  })
  if (ok) emit('saved', id)
}
async function remove() {
  if (!props.role?.id || !(await confirm({ title: t('settingsUi.team.deleteRoleTitle', { name: name.value }), body: t('settingsUi.team.deleteRoleBody'), confirmLabel: t('settingsUi.team.deleteRole'), tone: 'danger' }))) return
  if (await run('delete', () => call(useApi().DELETE('/workspace/roles/{role}', { params: { ...inWorkspace(), path: { role: props.role!.id! } } })), t('settingsUi.team.roleDeleted'))) emit('deleted')
}
</script>

<template>
  <UiEndPanel :title="role ? roleLabel(role, locale, own) : t('settingsUi.team.newRole')" :subtitle="role ? `${t(role.built_in ? 'settingsUi.team.builtInRole' : 'settingsUi.team.customRole')} · ${t('settingsUi.team.people', { n: formatNumber(people, locale) }, people)}` : undefined" @close="emit('close')">
    <SettingsCard :title="t('settingsUi.team.role')" :level="3" padded>
      <div v-if="editable" class="flex flex-col gap-3">
        <UiInput v-model="name" :label="t('settingsUi.team.roleName')" :maxlength="60" :error="nameError" />
        <UiInput v-model="description" :label="t('settingsUi.team.roleFor')" :hint="t('settingsUi.team.roleForHint')" :maxlength="255" />
        <UiSelect :model-value="start" :label="t('settingsUi.team.startFrom')" :hint="t('settingsUi.team.startFromHint')" :placeholder="t('settingsUi.team.startPick')" :options="starts" @update:model-value="startFrom" />
      </div>
      <p v-else class="text-caption text-soft">{{ description }}</p>
      <p v-if="mine" class="mt-2 text-caption text-muted">{{ t('settingsUi.team.ownRole') }}</p>
    </SettingsCard>

    <SettingsCard :title="t('settingsUi.team.canDo')" :level="3">
      <template #actions>{{ of(picked.size, total) }}</template>
      <p v-if="problem" class="px-3.5 py-2 text-caption text-danger" role="alert">{{ problem }}</p>
      <UiErrorState v-if="error" compact :message="t('errors.generic')" @retry="refresh()" />
      <div v-else-if="!catalog" class="p-3"><UiSkeletonRows shape="lines" :rows="6" /></div>
      <details v-for="(a, i) in areas" v-else :key="a.area" class="group px-3.5" :open="i < 2 && count(a.permissions) > 0">
        <summary class="flex cursor-pointer list-none items-center gap-2 py-2 text-caption font-semibold [&::-webkit-details-marker]:hidden">
          <UiIcon name="chevronDown" :size="14" class="shrink-0 text-muted group-open:rotate-180" />
          <span class="min-w-0 flex-1">{{ areaName(a.area) }}</span><span class="font-normal text-muted">{{ of(count(a.permissions), a.permissions.length) }}</span>
        </summary>
        <ul class="flex flex-col gap-2 ps-5.5 pb-3">
          <li v-for="p in a.permissions" :key="p.key">
            <UiCheckbox v-if="editable" :model-value="picked.has(p.key)" :disabled="!givable(p.key) && !picked.has(p.key)" :label="words(p)" :description="OWNER_ONLY.includes(p.key) ? t('settingsUi.team.ownersOnly') : undefined" @update:model-value="toggle(p.key, $event)" />
            <span v-else class="flex items-start gap-2 text-caption" :class="picked.has(p.key) ? '' : 'text-muted'">
              <UiIcon :name="picked.has(p.key) ? 'check' : 'minus'" :size="14" class="mt-0.5 shrink-0" :class="picked.has(p.key) ? 'text-success' : ''" />
              <span>{{ words(p) }}<span class="sr-only">: {{ t(picked.has(p.key) ? 'settingsUi.team.yes' : 'settingsUi.team.no') }}</span></span>
            </span>
          </li>
        </ul>
      </details>
    </SettingsCard>
    <p v-if="editable && role && people" class="text-caption text-muted">{{ t('settingsUi.team.roleInUse') }}</p>

    <template v-if="editable" #footer>
      <UiButton :disabled="(!dirty && !!role) || !catalog" :loading="busy === 'save'" @click="save">{{ t('settingsUi.team.saveRole') }}</UiButton>
      <UiButton variant="secondary" @click="emit('close')">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="role" class="ms-auto" variant="danger-quiet" :disabled="people > 0" :loading="busy === 'delete'" @click="remove">{{ t('settingsUi.team.deleteRole') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
