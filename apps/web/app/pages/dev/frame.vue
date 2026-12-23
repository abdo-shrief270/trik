<script setup lang="ts">
import type { SideItem } from '../../../layers/ui/components/UiSideGroup.vue'

/**
 * The shell preview: the rail, UiFrame with its side panel, top bar and end panel, side groups in every state, a
 * table with its bulk bar, the bottom action bar. A development page (not in production builds). Resize the window:
 * from 1200 px all columns show; below it the side and end panels open from buttons; below 768 px the rail gives
 * way to the phone tabs (drawn here as a plain bar, the real ones need a session).
 * Sample text is not product copy (`L()` picks the language).
 */
definePageMeta({ layout: false, auth: 'public' })
const { locale, setLocale } = useI18n()
const L = (ar: string, en: string) => (locale.value === 'ar' ? ar : en)

// what a layout provides: the head of the side panel, and the counters UiFrame reports to
const SideHead = defineComponent({
  setup: () => () => h('div', { class: 'flex min-h-9 items-center gap-2 px-1' }, [
    h(resolveComponent('UiAvatar'), { name: L('ليلى فاشون', 'Laila Fashion'), size: 'xs', square: true }),
    h('strong', { class: 'min-w-0 flex-1 truncate font-semibold' }, L('ليلى فاشون', 'Laila Fashion')),
    h(resolveComponent('UiIcon'), { name: 'chevronDown', size: 14, class: 'text-muted' }),
  ]),
})
const frames = ref(0)
const sides = ref(0)
provide(UI_FRAME_HOST, { sideHead: SideHead, frames, sides })

const status = ref('confirming')
const statuses = computed<SideItem[]>(() => [
  { key: 'all', label: L('كل الطلبات', 'All orders'), count: 1284 },
  { key: 'new', label: L('جديد', 'New'), count: 6 },
  { key: 'confirming', label: L('بيتأكد', 'Confirming'), count: 23 },
  { key: 'deposit', label: L('مستني العربون', 'Awaiting deposit'), count: 5 },
  { key: 'returned', label: L('مرتجع', 'Returned'), count: 74, tone: 'danger' },
  { key: 'cancelled', label: L('ملغي', 'Cancelled'), count: 0 },
].map((i) => ({ ...i, active: i.key === status.value })) as SideItem[])
const queues = computed<SideItem[]>(() => [
  { key: 'wait', label: L('مستنية تأكيد', 'Awaiting confirmation'), icon: 'confirm', count: 23, to: '/dev/frame' },
  { key: 'risk', label: L('خطر عالي', 'High risk'), icon: 'alert', count: 4, tone: 'danger', to: '/dev/kit' },
  { key: 'auto', label: L('الأتمتة', 'Automations'), icon: 'bolt', mark: 'new', to: '/dev/kit' },
  { key: 'camp', label: L('الحملات', 'Campaigns'), icon: 'megaphone', mark: 'locked', to: '/dev/kit' },
  { key: 'insta', label: 'Instagram', icon: 'chat', mark: 'soon', to: '/dev/kit' },
  { key: 'ai', label: L('المساعد الذكي', 'AI agent'), icon: 'sparkle', mark: 'beta', to: '/dev/kit' },
])
const team = computed<SideItem[]>(() => [
  { key: 'n', label: L('نادين (إنتِ)', 'Nadine (you)'), count: 7 }, { key: 'k', label: L('كريم', 'Karim'), count: 9 }, { key: 'h', label: L('هنا', 'Hana'), count: 4 },
])

interface Order { id: string; number: string; customer: string; city: string; total: { amount: number; currency: string }; state: 'info' | 'warn' | 'ok' | 'trik' | 'bad'; label: string }
const orders = computed<Order[]>(() => [
  { id: 'o1', number: '1052', customer: L('عمر خالد', 'Omar Khaled'), city: L('مدينة نصر، القاهرة', 'Nasr City, Cairo'), total: { amount: 89000, currency: 'EGP' }, state: 'info', label: L('بيتأكد', 'Confirming') },
  { id: 'o2', number: '1051', customer: L('هنا مصطفى', 'Hana Mostafa'), city: L('الهرم، الجيزة', 'Haram, Giza'), total: { amount: 214000, currency: 'EGP' }, state: 'ok', label: L('جاهز للشحن', 'Ready to ship') },
  { id: 'o3', number: '1048', customer: L('منى عادل', 'Mona Adel'), city: L('المعادي، القاهرة', 'Maadi, Cairo'), total: { amount: 125000, currency: 'EGP' }, state: 'warn', label: L('مستني العربون', 'Awaiting deposit') },
  { id: 'o4', number: '1046', customer: L('أحمد فتحي', 'Ahmed Fathy'), city: L('الدقي، الجيزة', 'Dokki, Giza'), total: { amount: 98000, currency: 'EGP' }, state: 'trik', label: "Trik'd" },
  { id: 'o5', number: '1036', customer: L('سلمى فؤاد', 'Salma Fouad'), city: L('مصر الجديدة، القاهرة', 'Heliopolis, Cairo'), total: { amount: 112000, currency: 'EGP' }, state: 'bad', label: L('مرتجع', 'Returned') },
])
const columns = computed(() => [
  { id: 'number', label: L('الطلب', 'Order'), primary: true },
  { id: 'customer', label: L('العميل', 'Customer') },
  { id: 'city', label: L('المدينة', 'City'), stackHidden: true },
  { id: 'total', label: L('الإجمالي', 'Total'), numeric: true },
  { id: 'state', label: L('الحالة', 'Status') },
])
const picked = ref<string[]>(['o3'])
const open = ref<Order | null>(null)
const asideOpen = ref(false)
const withAside = ref(true)
function show(o: Order) { open.value = o; asideOpen.value = true }
onMounted(() => { open.value = orders.value[2] ?? null })
</script>

<template>
  <div class="flex h-dvh flex-col overflow-hidden bg-surface md:flex-row md:[--ui-toast-inset:var(--trik-layout-rail)]">
    <UiRail :label="L('الرئيسية', 'Main')" class="max-md:hidden">
      <template #logo><BrandMark tone="tile" :size="32" /></template>
      <UiRailItem to="/dev/kit" icon="home" :label="L('الرئيسية', 'Home')" />
      <UiRailItem to="/dev/kit" icon="inbox" :label="L('الرسايل', 'Inbox')" :badge="7" :badge-label="L('7 مش مقروءة', '7 unread')" />
      <UiRailItem to="/dev/kit" icon="confirm" :label="L('التأكيدات', 'Confirmations')" :badge="23" />
      <UiRailItem to="/dev/frame" icon="orders" :label="L('الطلبات', 'Orders')" current />
      <UiRailItem to="/dev/kit" icon="users" :label="L('العملاء', 'Customers')" />
      <UiRailItem to="/dev/kit" icon="bolt" :label="L('الأتمتة', 'Automations')" mark="new" />
      <UiRailItem to="/dev/kit" icon="results" :label="L('التقارير', 'Analytics')" />
      <template #bottom>
        <UiRailItem icon="search" :label="L('البحث والأوامر', 'Search and commands')" keys="Ctrl K" />
        <UiRailItem icon="help" :label="L('المساعدة', 'Help')" />
        <UiRailItem to="/dev/kit" icon="settings" :label="L('الإعدادات', 'Settings')" />
        <UiRailItem :label="L('حسابك', 'Your account')"><UiAvatar name="Nadine Farouk" size="sm" /></UiRailItem>
      </template>
    </UiRail>

    <UiFrame v-model:aside-open="asideOpen" :title="L('الطلبات', 'Orders')" :side-label="L('الفلاتر', 'Filters')" :aside-label="L('الطلب', 'Order')">
      <template #side>
        <UiButton block><UiIcon name="plus" :size="16" />{{ L('طلب جديد', 'New order') }}</UiButton>
        <div class="mt-3.5">
          <UiSideGroup :title="L('الحالة', 'Status')" :items="statuses" collapsible @select="(key) => (status = key)" />
          <UiSideGroup :title="L('قوايم', 'Queues')" :items="queues" collapsible>
            <template #action><UiButton icon="plus" :label="L('ضيف عرض محفوظ', 'Add a saved view')" variant="ghost" size="sm" /></template>
          </UiSideGroup>
          <UiSideGroup :title="L('الفريق', 'Team')" :items="team">
            <template #item="{ item }"><UiAvatar :name="item.label" size="xs" /></template>
          </UiSideGroup>
        </div>
      </template>
      <template #topbar>
        <span class="text-caption text-muted">{{ L('1,284 في آخر 30 يوم', '1,284 in the last 30 days') }}</span>
        <div class="ms-auto flex items-center gap-2">
          <UiThemePicker compact />
          <UiButton size="sm" variant="secondary" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"><UiIcon name="globe" :size="14" />{{ locale === 'ar' ? 'English' : 'العربية' }}</UiButton>
          <UiButton size="sm" variant="secondary" class="max-md:hidden" @click="withAside = !withAside">{{ L('اللوحة الجانبية', 'End panel') }}</UiButton>
        </div>
      </template>

      <div class="flex flex-col gap-3 px-gutter py-4">
        <div class="flex flex-wrap items-center gap-2">
          <UiSearchField :model-value="''" :label="L('دوّر في الطلبات', 'Search orders')" :placeholder="L('رقم الطلب أو الاسم', 'Order #, name or phone')" class="w-72 max-w-full" />
          <UiFilterChip icon="calendar" :label="L('آخر 30 يوم', 'Last 30 days')" />
          <UiFilterChip :label="L('الدفع', 'Payment')" :count="3" />
          <UiFilterChip add :label="L('ضيف فلتر', 'Add filter')" />
        </div>
        <UiTable v-model:selected="picked" :caption="L('الطلبات', 'Orders')" :columns="columns" :rows="orders" stack :stack-below="560" selectable clickable :current="open?.id" :row-label="(o) => `#${o.number}`" :loaded="orders.length" :total="1284" has-more @row-click="show">
          <template #bulk="{ selected }">
            <UiButton size="sm">{{ L(`أكّد ${selected.length}`, `Confirm ${selected.length}`) }}</UiButton>
            <UiButton size="sm" variant="secondary">{{ L('ابعت تذكير', 'Send reminder') }}</UiButton>
          </template>
          <template #cell-number="{ row }"><button type="button" class="font-semibold text-indigo hover:underline" dir="ltr" @click="show(row)">#{{ row.number }}</button></template>
          <template #cell-total="{ row }"><bdi>{{ formatMoney(row.total, locale) }}</bdi></template>
          <template #cell-state="{ row }"><UiChip :tone="row.state">{{ row.label }}</UiChip></template>
        </UiTable>
      </div>
      <UiBottomBar :label="L('إجراءات الصفحة', 'Page actions')">
        <template #note>{{ L('تغيير واحد مش محفوظ', '1 unsaved change') }}</template>
        <UiButton variant="secondary" size="sm">{{ L('تجاهل', 'Discard') }}</UiButton>
        <UiButton size="sm">{{ L('احفظ التغييرات', 'Save changes') }}</UiButton>
      </UiBottomBar>

      <template v-if="withAside && open" #aside>
        <UiEndPanel :title="`#${open.number} · ${open.customer}`" :subtitle="open.city" @close="open = null">
          <template #avatar><UiAvatar :name="open.customer" size="md" /></template>
          <template #actions><UiButton icon="chat" :label="L('افتح المحادثة', 'Open chat')" variant="ghost" size="sm" /></template>
          <UiEndPanelSection :title="L('خطر الرفض', 'Refusal risk')">
            <template #end><strong class="text-danger tabular-nums" dir="ltr">72 / 100</strong></template>
            <UiProgress :value="72" tone="danger" :label="L('خطر الرفض', 'Refusal risk')" :value-text="L('72 من 100', '72 of 100')" />
            <p class="mt-2 text-caption text-muted">{{ L('حدّك 60. الطلبات اللي فوقه محتاجة عربون.', 'Your limit is 60. Orders above it need a deposit.') }}</p>
          </UiEndPanelSection>
          <UiEndPanelSection :title="L('عنوان التوصيل', 'Delivery address')">
            <template #end><UiChip tone="ok" icon="check">{{ L('العنوان 94%', 'Address 94%') }}</UiChip></template>
            <p>{{ L('عمارة 14، شارع 9، المعادي، القاهرة', 'Building 14, Street 9, Maadi, Cairo') }}</p>
          </UiEndPanelSection>
          <UiEndPanelSection :title="L('الشحن', 'Shipping')" to="/dev/kit"><template #end>{{ L('بوسطة', 'Bosta') }}</template></UiEndPanelSection>
          <template #footer>
            <UiButton size="sm"><UiIcon name="check" :size="14" />{{ L('أكّد الطلب', 'Confirm order') }}</UiButton>
            <UiButton size="sm" variant="danger-quiet">{{ L('الغي', 'Cancel') }}</UiButton>
          </template>
        </UiEndPanel>
      </template>
    </UiFrame>

    <nav class="flex h-tabbar shrink-0 items-center justify-around border-t border-line bg-surface text-micro text-muted md:hidden" :aria-label="L('تنقل الموبايل', 'Phone tabs')">
      <span v-for="tab in [['home', L('الرئيسية', 'Home')], ['inbox', L('الرسايل', 'Inbox')], ['confirm', L('التأكيد', 'Confirm')], ['orders', L('الطلبات', 'Orders')], ['more', L('المزيد', 'More')]]" :key="tab[0]" class="flex flex-col items-center gap-0.5" :class="tab[0] === 'orders' ? 'font-semibold text-indigo' : ''">
        <UiIcon :name="(tab[0] as IconName)" :size="22" />{{ tab[1] }}
      </span>
    </nav>
    <UiToaster />
  </div>
</template>
