<script setup lang="ts">
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { PROBLEM_GROUPS, problemAction, problemRow } from '../../utils/setupFlow'

/**
 * Connecting WhatsApp: problems and fixes (W53). The connection itself at the top (it can be tried from here; `?code=`
 * opens it on one problem), then every way it can stop, with what happened and the one next step.
 */
const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const session = useSessionStore()
const { can, loaded } = usePermissions()
const { enabled, optIn } = useFeatures()
const { limit, active } = useWhatsAppNumbers()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('setup.problems.title')} · ${t('brand.name')}` })

const inOrganisation = computed(() => session.organizations.some((o) => o.id && o.id === session.workspace?.organization_id))
const nav = computed(() => settingsNav(can, enabled, inOrganisation.value).map((g) => ({
  id: g.id, title: te(`settingsNav.groups.${g.id}`) ? t(`settingsNav.groups.${g.id}`) : t(`settingsNav.${g.items[0]!.id}`),
  items: g.items.map((i): SideItem => ({ key: i.id, label: t(`settingsNav.${i.id}`), to: i.to, active: i.id === 'whatsapp' })),
})))
const mayConnect = computed(() => can('whatsapp.numbers.manage') && optIn('whatsapp_onboarding'))
const asked = computed(() => problemRow(route.query.code))
const failed = ref<{ code: string; reference: string | null } | null>(null)
const now = computed(() => problemRow(failed.value?.code) ?? asked.value)
const test = computed(() => active.value.find((n) => n.test) ?? null)

const text = (code: string) => {
  const n = limit.value?.limit
  const general = (code === 'plan-number-limit' && !(limit.value?.plan && n)) || (code === 'number-limit' && !n)
  const args = { n: formatNumber(n ?? 0, locale.value), plan: limit.value?.plan ?? '' }
  return { title: t(general ? `setup.problems.general.${code}.title` : `whatsapp.onboard.failures.${code}.title`, args), body: t(general ? `setup.problems.general.${code}.body` : `whatsapp.onboard.failures.${code}.body`, args), next: t(`whatsapp.onboard.failures.${code}.next`, args) }
}
const button = (code: string) => { const a = problemAction(code); return t(a === 'account' ? 'whatsapp.onboard.email.action' : `whatsapp.onboard.actions.${a}`) }
const target = (code: string) => ({ billing: '/settings/billing', support: '/support', account: '/settings' } as Record<string, string>)[problemAction(code)] ?? null
const connect = ref<{ start: () => Promise<void> } | null>(null)
function act() {
  document.getElementById('connect')?.scrollIntoView({ block: 'start' })
  void connect.value?.start()
}
// a phone opens one group at a time; the group of the problem at hand first
const open = ref<string | null>(null)
watch(now, (c) => (open.value = PROBLEM_GROUPS.find((g) => c && g.codes.includes(c))?.id ?? PROBLEM_GROUPS[0]!.id), { immediate: true })
async function copy(v: string) {
  try {
    await navigator.clipboard.writeText(v)
    toast.success(t('ui.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}
const need = computed(() => (['number', 'facebook', 'details'] as const).map((k) => ({ k, stopped: k === 'number' && now.value === 'number-registered-elsewhere' })))
</script>

<template>
  <UiFrame :title="t('setup.problems.title')" :side-label="t('nav.settings')">
    <template #side><UiSideGroup v-for="g in nav" :key="g.id" :title="g.title" :items="g.items" collapsible /></template>
    <template #topbar><UiButton class="ms-auto" variant="secondary" size="sm" to="/settings/whatsapp">{{ t('setup.problems.back') }}</UiButton></template>

    <div class="grid gap-4 px-gutter py-4 desk:grid-cols-[minmax(0,1fr)_20rem]">
      <div v-if="!loaded || mayConnect || test" class="flex min-w-0 flex-col gap-4">
        <section v-if="mayConnect" id="connect" class="rounded-card border border-line bg-surface" aria-labelledby="connect-title">
          <header class="border-b border-line px-4 py-3"><h2 id="connect-title" class="text-title font-semibold">{{ t('setup.problems.connect') }}</h2><p class="text-caption text-muted">{{ t('whatsapp.onboard.sub') }}</p></header>
          <ConnectWhatsApp ref="connect" :key="session.workspaceId ?? ''" plain :code="asked" @failed="failed = $event" @connected="router.replace({ query: {} })" />
        </section>
        <UiAlert v-if="mayConnect" :title="t('setup.whatsapp.notReady')">
          {{ t(test ? 'setup.whatsapp.testHave' : 'setup.whatsapp.testBody') }}
          <template #action><UiButton variant="secondary" size="sm" to="/settings/whatsapp">{{ t('setup.whatsapp.testOpen') }}</UiButton></template>
        </UiAlert>
      </div>
      <aside class="flex flex-col gap-4" :class="mayConnect || test ? '' : 'desk:col-span-2'">
        <section class="rounded-card border border-line bg-surface p-4">
          <h2 class="text-title font-semibold">{{ t('setup.problems.need') }}</h2>
          <ul>
            <li v-for="x in need" :key="x.k" class="flex items-start gap-2.5 border-b border-line-soft py-2.5"><UiIcon :name="x.stopped ? 'alert' : 'info'" :size="14" class="mt-1" :class="x.stopped ? 'text-danger' : 'text-muted'" /><span><span class="block font-medium">{{ t(`whatsapp.onboard.need.${x.k}.title`) }}</span><span v-if="x.stopped" class="block text-caption text-danger">{{ t('setup.problems.this') }}</span></span></li>
            <li class="flex items-start gap-2.5 py-2.5"><UiIcon :name="session.user?.email_verified ? 'check' : 'alert'" :size="14" class="mt-1" :class="session.user?.email_verified ? 'text-success' : 'text-danger'" /><span class="font-medium">{{ t(session.user?.email_verified ? 'setup.emailConfirmed' : 'whatsapp.onboard.email.title') }}</span></li>
          </ul>
        </section>
        <section class="rounded-card border border-line bg-surface p-4">
          <h2 class="text-title font-semibold">{{ t('setup.problems.stuck') }}</h2>
          <p class="mt-1 text-caption text-muted">{{ t(failed?.reference ? 'setup.problems.stuckCode' : 'setup.problems.stuckBody') }}</p>
          <p v-if="failed?.reference" class="mt-2.5 flex items-center justify-between gap-2 rounded-control border border-line bg-surface-page ps-3 pe-1"><code class="min-w-0 truncate" dir="ltr">{{ failed.reference }}</code><UiButton icon="copy" :label="t('ui.copy')" variant="ghost" size="sm" @click="copy(failed.reference)" /></p>
          <UiButton class="mt-2.5" variant="secondary" size="sm" to="/support">{{ t('whatsapp.onboard.actions.support') }}</UiButton>
        </section>
      </aside>

      <section class="overflow-hidden rounded-card border border-line bg-surface desk:col-span-2" aria-labelledby="all-problems">
        <header class="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
          <div><h2 id="all-problems" class="text-title font-semibold">{{ t('setup.problems.all') }}</h2><p class="text-caption text-muted">{{ t('setup.problems.allSub') }}</p></div>
          <a :href="helpUrl('whatsapp-problems', locale)" target="_blank" rel="noopener" class="relative inline-flex items-center gap-1.5 text-caption text-indigo hit-44 hover:underline"><UiIcon name="book" :size="14" />{{ t('ui.help.guide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
        </header>
        <div v-for="g in PROBLEM_GROUPS" :key="g.id">
          <h3 class="border-y border-line bg-surface-page">
            <button v-if="!tablet" type="button" class="flex min-h-11 w-full items-center justify-between gap-3 px-4 text-start font-semibold" :aria-expanded="open === g.id" @click="open = open === g.id ? null : g.id">{{ t(`setup.problems.groups.${g.id}`) }}<span class="flex items-center gap-2 text-caption font-normal text-muted">{{ formatNumber(g.codes.length, locale) }}<UiIcon :name="open === g.id ? 'chevronDown' : 'chevronRight'" :size="16" /></span></button>
            <span v-else class="block px-4 py-2 font-semibold">{{ t(`setup.problems.groups.${g.id}`) }} <span class="font-normal text-muted">· {{ formatNumber(g.codes.length, locale) }}</span></span>
          </h3>
          <ul v-if="tablet || open === g.id">
            <li v-for="c in g.codes" :id="c" :key="c" class="grid gap-x-6 gap-y-1.5 border-b border-line-soft px-4 py-3 last:border-b-0 md:grid-cols-[minmax(0,1.25fr)_minmax(0,1fr)_auto]" :class="c === now ? 'bg-surface-selected' : ''" :aria-current="c === now ? 'true' : undefined">
              <div><p class="font-semibold">{{ text(c).title }} <UiChip v-if="c === now" tone="bad">{{ t('setup.problems.yours') }}</UiChip></p><p class="text-caption text-muted">{{ text(c).body }}</p></div>
              <p><span class="font-semibold md:sr-only">{{ t('whatsapp.onboard.next') }}</span>{{ ' ' }}{{ text(c).next }}</p>
              <div class="md:text-end">
                <UiButton v-if="target(c)" variant="secondary" size="sm" :to="target(c)!">{{ button(c) }}</UiButton>
                <UiButton v-else-if="mayConnect" variant="secondary" size="sm" @click="act">{{ button(c) }}</UiButton>
              </div>
            </li>
          </ul>
        </div>
      </section>
    </div>
  </UiFrame>
</template>
