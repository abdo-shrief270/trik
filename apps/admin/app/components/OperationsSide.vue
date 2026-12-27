<script setup lang="ts">
import type { components } from '~/types/api'

/** Beside Operations (H12): maintenance mode with its message, what to check before a release, and the shortcuts. The ticks are read from the system, nobody ticks them by hand. */
const props = defineProps<{ ops: components['schemas']['AdminOperations'] | null; health: components['schemas']['AdminHealth'] | null; lab: boolean }>()
const { t } = useI18n()
const api = useAdminApi()
const { when, num } = useWhen()
const incidents = ref<number | null>(null)
const check = ref<components['schemas']['LabCheck'] | null | undefined>(undefined)
const readIncidents = () => adminCall(() => api.GET('/admin/status/incidents')).then((r) => (incidents.value = r.data.filter((i) => i.kind === 'incident' && !i.resolved_at).length)).catch(() => {})
useLive('status', readIncidents)
onMounted(() => {
  void readIncidents()
  if (props.lab) adminCall(() => api.GET('/admin/lab/checks', { params: { query: { per_page: 1 } } })).then((r) => (check.value = r.data[0] ?? null)).catch(() => {})
})
/** null: not known (the reading failed or has not arrived), said as such and never as a pass. */
const checks = computed(() => {
  const waiting = props.health?.queues.reduce((s, q) => s + (q.pending ?? 0), 0) ?? null
  return [
    { id: 'backups', ok: props.ops ? !!props.ops.backups?.ok && !props.ops.backups.stale : null, text: t('ops.before.backups') },
    { id: 'queues', ok: waiting === null ? null : waiting < 100, text: waiting === null ? t('ops.before.queues') : t('ops.before.queuesN', { n: num(waiting) }) },
    { id: 'incident', ok: incidents.value === null ? null : incidents.value === 0, text: t('ops.before.incident') },
    ...(props.lab ? [{ id: 'check', ok: check.value === undefined ? null : check.value?.status === 'passed', text: check.value ? t('ops.before.checkAt', { when: when(check.value.created_at) }) : t('ops.before.check') }] : []),
  ]
})
</script>

<template>
  <MaintenanceCard />
  <HqCard :title="t('ops.before.title')">
    <ul class="flex flex-col gap-2">
      <li v-for="c in checks" :key="c.id" class="flex items-start gap-2" :class="c.ok === false ? 'text-warning' : c.ok === null ? 'text-muted' : ''"><UiIcon :name="c.ok ? 'check' : c.ok === false ? 'alert' : 'minus'" :size="14" class="mt-1 shrink-0" :class="c.ok ? 'text-success' : ''" /><span>{{ c.text }}<span v-if="c.ok === null"> · {{ t('ops.before.unknown') }}</span><span class="sr-only"> · {{ t(c.ok ? 'workspace.done' : 'workspace.todo') }}</span></span></li>
    </ul>
    <p class="mt-2.5 text-caption text-muted">{{ t('ops.before.how') }}</p>
  </HqCard>
  <HqCard :title="t('ops.shortcuts')">
    <ul class="flex flex-col gap-2 font-medium text-indigo"><li><NuxtLink to="/health" class="hover:underline">{{ t('nav.health') }}</NuxtLink></li><li><NuxtLink to="/status" class="hover:underline">{{ t('st.publish') }}</NuxtLink></li><li v-if="lab"><NuxtLink to="/lab" class="hover:underline">{{ t('lab.check.run') }}</NuxtLink></li></ul>
  </HqCard>
</template>
