<script setup lang="ts">
/**
 * The motion and 3D preview (M6, M7, M8): the confirm signature, rows that glide, numbers that count up once,
 * panels, charts that draw once, the card tilt, the typing dots, and UiTrik3D with its flat fallback.
 * A development page (not in production builds). Turn on "reduce motion" in the system to see every one of them
 * become an instant swap. Sample text is not product copy.
 */
definePageMeta({ layout: false, auth: 'public' })
const { locale, setLocale } = useI18n()
const L = (ar: string, en: string) => (locale.value === 'ar' ? ar : en)
const reduced = useReducedMotion()

// the confirm signature: one row, driven by useTrikd()
interface Row { id: string; number: string; customer: string }
const queue = ref<Row[]>([
  { id: 'a', number: '1048', customer: L('منى عادل', 'Mona Adel') }, { id: 'b', number: '1052', customer: L('عمر خالد', 'Omar Khaled') },
  { id: 'c', number: '1050', customer: L('يوسف علي', 'Youssef Ali') }, { id: 'd', number: '1044', customer: L('طارق منصور', 'Tarek Mansour') },
])
const waiting = ref(23)
const playing = ref<string | null>(null)
const trikd = useTrikd({
  onDone: () => {
    queue.value = queue.value.filter((r) => r.id !== playing.value)
    waiting.value--
    playing.value = null
    trikd.undo()
  },
})
function confirm(id: string) {
  if (playing.value) return
  playing.value = id
  trikd.play()
}
function undo() { playing.value = null; trikd.undo() }
let n = 0
function arrive() {
  n++
  queue.value = [{ id: `n${n}`, number: String(1060 + n), customer: L('عميل جديد', 'New customer') }, ...queue.value]
  waiting.value++
}
function shuffle() { queue.value = [...queue.value].reverse() }

const first = ref<number | null>(null)
function load() { first.value = null; setTimeout(() => (first.value = 1284), 300) }
onMounted(load)

const card = ref<HTMLElement | null>(null)
useTilt(card)
const bars = [42, 55, 61, 70, 58, 77, 64]
const chart = ref<HTMLElement | null>(null)
const drawn = useInView(chart, { once: true })
const panel = ref(false)
</script>

<template>
  <UiPage width="page">
    <UiPageHeader :title="L('الحركة والـ3D', 'Motion and 3D')" :subtitle="reduced ? L('تقليل الحركة شغال: كل حاجة بتتبدل فورا.', 'Reduced motion is on: everything swaps at once.') : L('كل حركة بتوضّح إيه اللي اتغيّر. مفيش حركة للزينة.', 'Each motion shows what changed. Nothing moves for decoration.')" back-to="/dev/kit" :back-label="L('المكونات', 'UI kit')">
      <template #actions>
        <UiThemePicker compact />
        <UiButton variant="secondary" size="sm" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"><UiIcon name="globe" :size="14" />{{ locale === 'ar' ? 'English' : 'العربية' }}</UiButton>
      </template>
    </UiPageHeader>

    <div class="grid gap-4 lg:grid-cols-2 [&>*]:min-w-0">
      <UiCard :title="L('تأكيد طلب (التوقيع)', 'Confirming an order (the signature)')" :description="L('العلامة التالتة بتترسم، الشريحة بتبقى ليموني، والصف بيمشي.', 'The third tick draws, the chip turns lime, the row leaves.')" flush>
        <template #actions><UiChip tone="out"><UiNumber :value="waiting" still /></UiChip><UiButton size="sm" variant="secondary" @click="arrive">{{ L('طلب جديد وصل', 'A new order arrives') }}</UiButton><UiButton size="sm" variant="ghost" @click="shuffle">{{ L('رتّب تاني', 'Reorder') }}</UiButton></template>
        <UiListMotion tag="ul" :keys="queue.map((r) => r.id)">
          <li v-for="row in queue" :key="row.id" class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b border-line-soft bg-surface px-4 py-2.5" @pointerenter="trikd.hold(true)" @pointerleave="trikd.hold(false)">
            <UiChip tone="out" dir="ltr">#{{ row.number }}</UiChip>
            <span class="min-w-24 flex-1 truncate font-medium">{{ row.customer }}</span>
            <UiTrikChip :playing="playing === row.id" before-tone="warn"><template #before>{{ L('مستني التأكيد', 'Awaiting confirmation') }}</template></UiTrikChip>
            <UiButton v-if="playing === row.id" size="sm" variant="secondary" @click="undo">{{ L('تراجع', 'Undo') }}</UiButton>
            <UiButton v-else size="sm" @click="confirm(row.id)">{{ L('أكّد', 'Confirm') }}</UiButton>
          </li>
        </UiListMotion>
      </UiCard>

      <div class="flex flex-col gap-4">
        <div class="grid grid-cols-2 gap-3">
          <UiKpi :label="L('بيعدّ مرة واحدة', 'Counts up once')" :value="first" :loading="first === null" :hint="L('مش مع كل تحديث', 'never on a poll')" />
          <div ref="card" class="ui-tilt rounded-card border border-line bg-surface px-4 py-3.5">
            <p class="text-caption text-muted">{{ L('ميل الكارت', 'Card tilt') }}</p>
            <p class="mt-0.5 font-display text-kpi font-bold">4°</p>
            <p class="text-caption text-muted">{{ L('بالماوس بس، ومش على الجداول', 'mouse only, never on tables') }}</p>
          </div>
        </div>
        <UiCard :title="L('رسمة بتترسم مرة', 'A chart draws once')">
          <div ref="chart" class="flex h-28 items-end gap-2" role="img" :aria-label="L('طلبات آخر 7 أيام', 'Orders, last 7 days')">
            <span v-for="(b, i) in bars" :key="i" class="flex-1 rounded-t-chip bg-indigo" :class="drawn ? 'ui-draw-bar' : 'opacity-0'" :style="{ height: `${b}%`, '--i': i }" />
          </div>
        </UiCard>
        <UiCard :title="L('رسالة جديدة ونقط الكتابة', 'A new message, and the typing dots')">
          <div class="flex flex-col items-start gap-2">
            <p class="ui-rise rounded-card border border-line bg-surface px-3 py-2">{{ L('ممكن التوصيل يوم السبت؟', 'Can delivery be on Saturday?') }}</p>
            <span class="ui-typing text-muted" role="img" :aria-label="L('بيكتب', 'Typing')"><span /><span /><span /></span>
            <UiButton size="sm" variant="secondary" @click="panel = true">{{ L('افتح لوحة', 'Open a panel') }}</UiButton>
          </div>
        </UiCard>
      </div>
    </div>

    <UiCard class="mt-4" :title="L('العلامة والطرد بالـ3D', 'The 3D mark and parcel')" :description="L('بتتحمّل بعد ما الصفحة تبقى جاهزة، ولما تبان بس. من غير WebGL أو مع تقليل الحركة: الرسمة المسطحة بنفس المقاس.', 'Loads after the page is usable, and only when visible. Without WebGL or with reduced motion: the flat drawing, same size.')">
      <div class="flex flex-wrap items-end gap-x-8 gap-y-4">
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="mark" :size="160" /><figcaption class="text-caption text-muted">mark · 160</figcaption></figure>
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="success" :size="120" /><figcaption class="text-caption text-muted">success · 120</figcaption></figure>
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="parcel" :size="104" /><figcaption class="text-caption text-muted">parcel · 104</figcaption></figure>
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="empty" :size="132" /><figcaption class="text-caption text-muted">empty · 132</figcaption></figure>
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="mark" :size="56" still /><figcaption class="text-caption text-muted">still · 56</figcaption></figure>
        <figure class="flex flex-col items-center gap-2"><UiTrik3D scene="mark" :size="32" /><figcaption class="text-caption text-muted">{{ L('مسطح تحت 40', 'flat under 40') }}</figcaption></figure>
      </div>
      <div class="mt-5 grid gap-4 md:grid-cols-2">
        <div class="rounded-card border border-line"><UiEmptyState variant="done" art="mark" :title="L('خلصت النهارده', 'Done for today')" :body="L('كل طلب وصل ليه رد. الطلبات الجديدة هتظهر هنا.', 'Every order that came in has an answer. New orders land here as they arrive.')" /></div>
        <div class="rounded-card border border-line"><UiEmptyState variant="first-run" art="parcel" :title="L('لسه مفيش طلبات', 'No orders yet')" :body="L('طلبات متجرك والمحادثات والمكالمات هتظهر هنا.', 'Orders from your store, chats and calls show here.')"><UiButton size="sm">{{ L('اربط متجر', 'Connect a store') }}</UiButton></UiEmptyState></div>
      </div>
    </UiCard>

    <UiSheet v-model="panel" :title="L('لوحة', 'A panel')"><p class="text-muted">{{ L('اللوحات بتدخل من حافتها في 200 مللي ثانية وبتخرج أسرع.', 'Panels slide in from their edge in 200 ms and leave faster.') }}</p></UiSheet>
  </UiPage>
</template>
