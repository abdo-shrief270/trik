<script setup lang="ts">
/**
 * Trik cannot open (C8): the card shown instead of the app. `updating` (the server says it is being updated), else why
 * it cannot be reached, with what is known: this device's connection and Trik's answer. It tries again by itself, more
 * slowly each time, and at once when the connection comes back; the reference is for support.
 */
export type CantLoadKind = 'updating' | 'offline' | 'unreachable' | 'busy' | 'fault'
const props = defineProps<{ kind: CantLoadKind; reference?: string; wait?: number; retrying: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t, locale } = useI18n()
const { status } = useSiteLinks()
const online = useOnline()
const whatsapp = useRuntimeConfig().public.supportWhatsapp as string

const at = ref(new Date())
let attempts = 0
let due = 0
const left = ref(0)
let timer: ReturnType<typeof setInterval> | undefined
function plan() {
  // 20 seconds, then 40, then a minute, or as long as the server asked; and up to a quarter more, so that everyone
  // who was cut off together does not come back in the same second. "Slow down" with a time is that time, not longer
  const asked = props.wait ?? 0
  const wait = Math.ceil((props.kind === 'busy' && asked > 0 ? asked : Math.max(asked, Math.min(60, 20 * (attempts + 1)))) * (1 + Math.random() / 4))
  attempts++
  due = Date.now() + wait * 1000
  left.value = wait
}
function tick() {
  if (props.retrying || document.visibilityState !== 'visible') return
  left.value = Math.max(0, Math.ceil((due - Date.now()) / 1000))
  if (!left.value && online.value) emit('retry')
}
watch(() => props.retrying, (now) => { if (!now) { at.value = new Date(); plan() } })
watch(online, (now) => { if (now && !props.retrying) emit('retry') })
onMounted(() => { plan(); timer = setInterval(tick, 1000) })
onBeforeUnmount(() => clearInterval(timer))

const title = computed(() => t({ updating: 'sessionUnavailable.updateTitle', offline: 'sessionUnavailable.offlineTitle' }[props.kind as string] ?? 'sessionUnavailable.reachTitle'))
const body = computed(() => t({ updating: 'sessionUnavailable.updateBody', offline: 'sessionUnavailable.offlineBody' }[props.kind as string] ?? 'sessionUnavailable.reachBody'))
const answer = computed(() => t(`sessionUnavailable.${({ busy: 'busy', fault: 'fault' } as Record<string, string>)[props.kind] ?? 'silent'}`))
</script>

<template>
  <div class="rounded-card border border-line bg-surface p-5 sm:p-7">
    <span class="grid size-12 place-items-center rounded-pill" :class="kind === 'updating' ? 'bg-indigo-soft text-indigo-strong' : 'bg-warning-bg text-warning'"><UiIcon :name="kind === 'updating' ? 'settings' : kind === 'offline' ? 'offline' : 'alert'" :size="22" /></span>
    <div role="status"><h1 class="mt-4 font-display text-display font-bold tracking-[-0.02em]">{{ title }}</h1></div>
    <p class="mt-1.5 text-muted">{{ body }}</p>

    <ul v-if="kind === 'updating'" class="mt-4 flex flex-col gap-2">
      <li class="flex items-start gap-2.5"><UiIcon name="check" :size="16" class="mt-0.5 text-success" />{{ t('sessionUnavailable.keptMessages') }}</li>
      <li class="flex items-start gap-2.5"><UiIcon name="clock" :size="16" class="mt-0.5 text-warning" />{{ t('sessionUnavailable.keptWork') }}</li>
    </ul>
    <template v-else>
      <dl class="mt-4 divide-y divide-line-soft rounded-card border border-line px-3.5">
        <div class="flex items-center justify-between gap-3 py-2"><dt>{{ t('sessionUnavailable.internet') }}</dt><dd><UiChip :tone="online ? 'ok' : 'warn'">{{ t(online ? 'sessionUnavailable.working' : 'sessionUnavailable.off') }}</UiChip></dd></div>
        <div v-if="kind !== 'offline'" class="flex items-center justify-between gap-3 py-2"><dt>{{ t('sessionUnavailable.trik') }}</dt><dd><UiChip tone="warn">{{ answer }}</UiChip></dd></div>
      </dl>
      <p v-if="kind === 'unreachable'" class="mt-3">{{ t('sessionUnavailable.between') }}</p>
    </template>

    <div class="mt-5 flex gap-2 max-sm:flex-col">
      <UiButton size="lg" class="flex-1 max-sm:flex-none" :loading="retrying" @click="emit('retry')">
        <UiIcon name="refresh" :size="16" />{{ t(kind === 'updating' ? 'sessionUnavailable.now' : 'sessionUnavailable.retry') }}<span v-if="online && left" class="font-normal tabular-nums opacity-80" aria-hidden="true">· {{ t('sessionUnavailable.retryIn', { n: formatNumber(left, locale) }) }}</span>
      </UiButton>
      <UiButton v-if="status" :to="status" external target="_blank" rel="noopener" size="lg" variant="secondary">{{ t('sessionUnavailable.statusPage') }}<UiIcon name="externalLink" :size="14" /><span class="sr-only">{{ t('ui.newTab') }}</span></UiButton>
      <UiButton v-if="whatsapp && kind !== 'updating'" :to="`https://wa.me/${whatsapp}`" external target="_blank" rel="noopener" size="lg" variant="secondary"><UiIcon name="chat" :size="16" />{{ t('sessionUnavailable.support') }}<span class="sr-only">{{ t('ui.newTab') }}</span></UiButton>
    </div>
    <p v-if="reference" class="mt-3 text-caption text-muted">{{ t('sessionUnavailable.reference') }} <code class="font-mono select-all" dir="ltr">{{ reference }}</code> · <bdi>{{ formatDateTime(at, locale) }}</bdi></p>
  </div>
</template>
