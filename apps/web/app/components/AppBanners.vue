<script setup lang="ts">
/**
 * Everything Trik has to tell the user above the page, in one region: a suspended workspace (#423), maintenance and
 * announcements (#434), billing (#149, #150), an unverified email, and this device being offline. Suspension, maintenance, incidents and the
 * billing notice always show; otherwise the most
 * urgent notice shows on one row. The others wait behind "+N".
 * On a phone a notice is cut at two lines until it is opened. To add a kind of notice, add it to `banners` (and to
 * BANNER_STYLE / the order in app/utils/shell.ts): don't put another bar in the layout.
 */
const session = useSessionStore()
const notices = useNoticesStore()
const { t, locale } = useI18n()
const toast = useToast()
const whatsapp = useRuntimeConfig().public.supportWhatsapp as string | undefined
const pick = (ar?: string | null, en?: string | null) => (locale.value === 'ar' ? ar || en : en || ar) ?? ''

// Billing (#150, #149): a limited workspace, or a failed payment in its grace days. Owners get the way out.
const { notice: billing, canManage: managesBilling } = useBilling()

interface Banner extends ShellBanner { text: string; dismissible?: boolean; action?: { label: string; to: string } }
// This device lost its connection (M3): say so, in the shell, until it is back.
const online = useOnline()

const banners = computed<Banner[]>(() => [
  ...(session.suspended ? [{ id: 'suspended', kind: 'suspended' as const, text: t('suspended.banner') }] : []),
  ...(online.value ? [] : [{ id: 'offline', kind: 'offline' as const, text: t('shell.offline') }]),
  ...(notices.maintenance ? [{ id: 'maintenance', kind: 'maintenance' as const, text: pick(notices.maintenance.message_ar, notices.maintenance.message_en) || t('notices.maintenance') }] : []),
  ...(billing.value && !session.suspended ? [{
    id: 'billing',
    kind: 'billing' as const,
    text: t(`billing.banner.${billing.value.key}${managesBilling.value ? '' : 'Member'}`, { date: formatDate(billing.value.date, locale.value, 'long') }),
    action: billing.value.action ? { label: t(`billing.banner.action.${billing.value.action.key}`), to: billing.value.action.to } : undefined,
  }] : []),
  ...notices.visible.map((a) => ({ id: `a:${a.id}`, kind: a.tone, text: pick(a.body_ar, a.body_en), dismissible: a.tone !== 'incident' })),
  ...(session.user && !session.user.email_verified ? [{ id: 'verify', kind: 'verify' as const, text: t('verify.banner', { email: session.user.email }) }] : []),
])

const expanded = ref(false)
const view = computed(() => visibleBanners(banners.value, expanded.value))
watch(() => banners.value.length - view.value.live, (n) => { if (n < 1) expanded.value = false })

// Until the email is verified the API refuses to connect a WhatsApp number: offer the link again.
const sending = ref(false)
const sent = ref(false)
async function resend() {
  sending.value = true
  try {
    await session.resendVerification()
    sent.value = true
    toast.success(t('verify.sent', { email: session.user?.email ?? '' }))
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    sending.value = false
  }
}

let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  notices.load().catch(() => {})
  timer = setInterval(() => document.visibilityState === 'visible' && notices.load().catch(() => {}), 300_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <section v-if="banners.length" :aria-label="t('shell.notices')" class="shrink-0 border-b border-line">
    <!-- Only the notices shown unasked are live regions: the ones the user opens with "+N" were asked for. -->
    <div
      v-for="(b, i) in view.shown"
      :key="b.id"
      :role="i < view.live ? BANNER_STYLE[b.kind].role : undefined"
      class="flex items-center gap-x-2.5 gap-y-2 px-gutter py-2 text-body"
      :class="[BANNER_STYLE[b.kind].tone, i > 0 ? 'border-t border-ink/10' : '', expanded ? 'max-md:flex-wrap' : '']"
    >
      <UiIcon :name="BANNER_STYLE[b.kind].icon" :size="16" class="max-md:self-start max-md:mt-0.5" />
      <p class="min-w-0 flex-1" :class="expanded ? '' : 'max-md:line-clamp-2'">{{ b.text }}</p>
      <UiButton v-if="b.kind === 'suspended' && whatsapp" size="sm" variant="secondary" :to="`https://wa.me/${whatsapp}`" target="_blank" rel="noopener">{{ t('suspended.contact') }}</UiButton>
      <UiButton v-if="b.kind === 'verify'" size="sm" variant="secondary" :loading="sending" :disabled="sent" @click="resend">{{ sent ? t('verify.sentShort') : t('verify.resend') }}</UiButton>
      <UiButton v-if="b.action" size="sm" variant="secondary" :to="b.action.to">{{ b.action.label }}</UiButton>
      <button v-if="b.dismissible" type="button" class="relative grid size-7 shrink-0 place-items-center rounded-control hit-44 hover:bg-ink/5" :aria-label="t('notices.dismiss')" @click="notices.dismiss(b.id.slice(2))">
        <UiIcon name="x" :size="16" />
      </button>
      <!-- "+N" when more notices wait; on a phone also the way to read a notice that was cut at two lines -->
      <button
        v-if="i === view.live - 1"
        type="button"
        class="relative inline-flex h-7 shrink-0 items-center gap-1 rounded-control px-2 font-medium tabular-nums hit-44 hover:bg-ink/5"
        :class="banners.length > view.live ? '' : 'md:hidden'"
        :aria-expanded="expanded"
        :aria-label="expanded ? t('shell.noticesLess') : view.hidden > 0 ? t('shell.noticesMore', { n: view.hidden }, view.hidden) : t('shell.noticeFull')"
        @click="expanded = !expanded"
      >
        <span v-if="!expanded && view.hidden > 0" dir="ltr" aria-hidden="true">+{{ view.hidden }}</span>
        <UiIcon name="chevronDown" :size="16" :class="expanded ? 'rotate-180' : ''" />
      </button>
    </div>
  </section>
</template>
