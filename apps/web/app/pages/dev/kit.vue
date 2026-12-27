<script setup lang="ts">
/**
 * The kit preview: every Ui* component in every state, in both languages and both themes, for development and
 * screenshots. The shell (rail, UiFrame, side groups, end panel) is on /dev/frame; motion and 3D on /dev/motion.
 * Left out of production builds (nuxt.config.ts `$production.ignore`); build it with TRIK_KIT_PREVIEW=1.
 * The one page whose sample text is not in the locale files: it is not product copy (`L()` picks the language).
 */
definePageMeta({ layout: false, auth: 'public' })

const { locale, setLocale } = useI18n()
const L = (ar: string, en: string) => (locale.value === 'ar' ? ar : en)
const toast = useToast()
const confirm = useConfirm()

const name = ref('')
const price = ref('1250')
const password = ref('')
const note = ref('')
const role = ref('')
const day = ref('2026-12-14')
const q = ref('')
const agree = ref(true)
const some = ref(false)
const remind = ref(true)
const risk = ref('all')
const tab = ref('open')
const status = ref('all')
const applied = ref([{ id: 'gov', label: L('القاهرة', 'Cairo') }, { id: 'risk', label: L('خطر عالي', 'High risk') }])
// the filters of a list: several channels, one teammate, one sort that is always on
const demoFields = computed<FilterField[]>(() => [
  { id: 'channel', title: L('القناة', 'Channel'), many: true, options: [{ value: 'whatsapp', label: 'WhatsApp', count: 37 }, { value: 'instagram', label: L('إنستجرام', 'Instagram'), count: 7 }, { value: 'webchat', label: L('شات الموقع', 'Live chat'), count: 0 }] },
  { id: 'who', title: L('مع مين', 'Teammate'), many: false, options: [{ value: 'mona', label: L('منى', 'Mona'), count: 7 }, { value: 'karim', label: L('كريم', 'Karim'), count: 9 }] },
  { id: 'sort', title: L('الترتيب', 'Sort'), many: false, required: true, options: [{ value: 'newest', label: L('الأحدث', 'Newest') }, { value: 'wait', label: L('الأطول انتظارًا', 'Longest wait') }] },
])
const demoChosen = ref<Record<string, string[]>>({ channel: ['whatsapp'], who: ['karim'] })
const demoApplied = computed(() => appliedFilters(demoFields.value, demoChosen.value))
const demoSheet = ref(false)
const demoText = ref('')
const demoPress = (id: string, value: string) => { demoChosen.value = { ...demoChosen.value, [id]: pressValue(demoChosen.value[id] ?? [], value, demoFields.value.find((f) => f.id === id)!) } }
const demoRemove = (id: string) => demoPress(filterOf(id).field, filterOf(id).value)
const modal = ref(false)
const sheet = ref(false)
const answer = ref('')
const loading = ref(false)
const failed = ref(false)
const picked = ref<string[]>(['o2'])
const count = ref(4)
// the newer pieces
const range = ref<{ from: string; to: string } | null>({ from: '2026-12-16', to: '2026-12-22' })
const compare = ref(true)
const cities = ref<string[]>(['cairo', 'giza', 'alex'])
const cityOptions = computed(() => [
  { value: 'cairo', label: L('القاهرة', 'Cairo'), count: 512 }, { value: 'giza', label: L('الجيزة', 'Giza'), count: 233 }, { value: 'alex', label: L('الإسكندرية', 'Alexandria'), count: 148 },
  { value: 'mansoura', label: L('المنصورة، الدقهلية', 'Mansoura, Dakahlia'), count: 41 }, { value: 'damanhour', label: L('دمنهور، البحيرة', 'Damanhour, Beheira'), count: 12 },
  { value: 'tanta', label: L('طنطا، الغربية', 'Tanta, Gharbia'), count: 9 }, { value: 'aswan', label: L('أسوان', 'Aswan'), count: 3, disabled: true },
])
const store = ref<string | null>(null)
const payment = ref(3)
const command = ref(false)
const commands = computed(() => [
  { id: 'p1', kind: 'page' as const, group: L('روح لـ', 'Jump to'), label: L('التأكيدات', 'Confirmations'), hint: L('23 مستنية', '23 waiting'), icon: 'confirm' as const, to: '/confirmations' },
  { id: 'p2', kind: 'page' as const, group: L('روح لـ', 'Jump to'), label: L('الرسايل', 'Inbox'), icon: 'inbox' as const, to: '/inbox' },
  { id: 'p3', kind: 'page' as const, group: L('روح لـ', 'Jump to'), label: L('الطلبات', 'Orders'), icon: 'orders' as const, to: '/orders' },
  { id: 'a1', kind: 'action' as const, group: L('إجراءات', 'Actions'), label: L('طلب جديد', 'New order'), icon: 'plus' as const, run: () => toast.info(L('طلب جديد', 'New order')) },
  { id: 'a2', kind: 'action' as const, group: L('إجراءات', 'Actions'), label: L('خلّي حالتي بعيد', 'Set my status to Away'), icon: 'user' as const, run: () => toast.info(L('بعيد', 'Away')) },
])
const timeline = computed(() => [
  { id: 't1', title: L('لينك العربون اتبعت', 'Deposit link sent'), meta: L('10:44 بواسطة نادين', '10:44 by Nadine'), body: L('200 ج.م · بينتهي بعد 12 ساعة', 'EGP 200 · expires in 12 h'), icon: 'card' as const, tone: 'danger' as const },
  { id: 't2', title: L('العربون اتطلب تلقائي', 'Deposit required automatically'), meta: '10:44', body: L('الخطر 72 أعلى من حدّك 60', 'Risk 72 is above your limit of 60'), icon: 'alert' as const, tone: 'warning' as const },
  { id: 't3', title: L('المقاس اتغيّر', 'Size changed'), meta: L('10:43 بواسطة نادين', '10:43 by Nadine'), icon: 'edit' as const, tone: 'info' as const },
  { id: 't4', title: L('العميل ردّ على WhatsApp', 'Customer replied on WhatsApp'), meta: '10:42', icon: 'chat' as const, tone: 'success' as const },
  { id: 't5', title: L('الطلب اتعمل', 'Order created'), meta: '10:28 · Shopify', icon: 'orders' as const },
])
const skeleton = ref<'list' | 'table' | 'cards' | 'lines' | 'chat'>('list')

interface Order { id: string; number: string; customer: string; city: string; total: { amount: number; currency: string }; risk: number; placed: string }
const all = computed<Order[]>(() => [
  { id: 'o1', number: '#1041', customer: L('منى أحمد', 'Mona Ahmed'), city: L('القاهرة', 'Cairo'), total: { amount: 76000, currency: 'EGP' }, risk: 12, placed: '2026-12-14T09:20:00Z' },
  { id: 'o2', number: '#1042', customer: L('كريم عبد الله', 'Karim Abdallah'), city: L('الجيزة', 'Giza'), total: { amount: 125050, currency: 'EGP' }, risk: 67, placed: '2026-12-13T17:05:00Z' },
  { id: 'o3', number: '#1043', customer: L('سارة محمود', 'Sara Mahmoud'), city: L('الإسكندرية', 'Alexandria'), total: { amount: 43500, currency: 'EGP' }, risk: 82, placed: '2026-12-12T11:40:00Z' },
  { id: 'o4', number: '#1044', customer: L('يوسف إبراهيم', 'Youssef Ibrahim'), city: L('أسيوط', 'Assiut'), total: { amount: 98000, currency: 'EGP' }, risk: 35, placed: '2026-12-10T08:00:00Z' },
])
const rows = computed(() => all.value.slice(0, count.value))
const columns = computed(() => [
  { id: 'number', label: L('الطلب', 'Order'), primary: true },
  { id: 'customer', label: L('العميل', 'Customer') },
  { id: 'city', label: L('المحافظة', 'Governorate') },
  { id: 'risk', label: L('الخطر', 'Risk'), numeric: true },
  { id: 'total', label: L('الإجمالي', 'Total'), numeric: true },
  { id: 'placed', label: L('التاريخ', 'Placed'), class: 'whitespace-nowrap' },
])
const steps = computed(() => [
  { id: 'email', title: L('أكّد إيميلك', 'Confirm your email'), state: 'done' as const },
  { id: 'wa', title: L('اربط رقم WhatsApp', 'Connect a WhatsApp number'), state: 'pending' as const, meta: L('مستني مراجعة Meta', 'Waiting for Meta'), body: L('المراجعة بتاخد من دقايق ليوم.', 'The review takes minutes to a day.') },
  { id: 'store', title: L('اربط متجرك', 'Connect your store'), state: 'todo' as const, meta: L('دقيقتين', '2 min'), body: L('الطلبات الجديدة هتوصل لوحدها لقايمة التأكيد.', 'New orders will arrive on the confirmation board by themselves.'), actionLabel: L('اربط متجر', 'Connect a store') },
  { id: 'rules', title: L('قواعد التأكيد', 'Confirmation rules'), state: 'blocked' as const, actionLabel: L('افتح', 'Open') },
])

async function ask(tone: 'primary' | 'danger') {
  const ok = await confirm({
    title: L('تلغي الطلب #1042؟', 'Cancel order #1042?'),
    body: L('العميل هيوصله إشعار. تقدر ترجّعه خلال 24 ساعة.', 'The customer is told. You can restore it within 24 hours.'),
    confirmLabel: L('الغي الطلب', 'Cancel order'),
    cancelLabel: L('سيبه', 'Keep it'),
    tone,
  })
  answer.value = ok ? L('اتأكد', 'confirmed') : L('اتلغى', 'cancelled')
}
function reload() {
  failed.value = false
  loading.value = true
  count.value = 0
  setTimeout(() => { loading.value = false; count.value = 4 }, 1200)
}
</script>

<template>
  <UiPage width="page">
    <UiPageHeader :title="L('مكونات الواجهة', 'UI kit')" :subtitle="L('كل مكونات Ui* في صفحة واحدة. للمطورين بس.', 'Every Ui* component on one page. Developers only.')" back-to="/" help-href="https://trik.chat/help">
      <template #badge><UiBadge tone="info">dev</UiBadge></template>
      <template #actions>
        <UiThemePicker compact />
        <UiButton variant="secondary" size="sm" to="/dev/frame">{{ L('الهيكل', 'Shell and frame') }}</UiButton>
        <UiButton variant="secondary" size="sm" to="/dev/motion">{{ L('الحركة والـ3D', 'Motion and 3D') }}</UiButton>
        <UiButton variant="secondary" size="sm" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"><UiIcon name="globe" :size="14" />{{ locale === 'ar' ? 'English' : 'العربية' }}</UiButton>
      </template>
      <UiTabs id="kit" v-model="tab" :label="L('أقسام', 'Sections')" :tabs="[{ id: 'open', label: L('مفتوحة', 'Open'), count: 3 }, { id: 'waiting', label: L('مستنية العميل', 'Awaiting customer') }, { id: 'done', label: L('خلصت', 'Done'), icon: 'check' }]" />
    </UiPageHeader>

    <div :id="tabPanelId('kit', tab)" role="tabpanel" :aria-labelledby="tabDomId('kit', tab)" class="flex flex-col gap-6">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <UiStat :label="L('نسبة التأكيد', 'Confirmation rate')" :value="formatPercent(0.712, locale)" :delta="L('+4.2 نقطة', '+4.2 pts')" delta-tone="success" delta-direction="up" :hint="L('عن قبل تريك', 'vs before Trik')">
          <template #help><UiHelp :title="L('نسبة التأكيد', 'Confirmation rate')" href="https://trik.chat/help/results">{{ L('الطلبات اللي العميل أكّدها من كل الطلبات اللي اتبعتلها رسالة.', 'Orders the customer confirmed, out of all orders that got a message.') }}</UiHelp></template>
        </UiStat>
        <UiStat :label="L('نسبة الرفض', 'Refusal rate')" :value="formatPercent(0.083, locale)" :delta="L('-2.1 نقطة', '−2.1 pts')" delta-tone="success" delta-direction="down" />
        <UiStat :label="L('طلبات النهارده', 'Orders today')" :value="1284" to="/orders" />
        <UiStat :label="L('مستنية اتصال', 'Need a call')" :value="7" tone="danger" loading />
      </div>

      <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <UiKpi :label="L('مستنية تأكيد', 'Awaiting confirmation')" :value="23" :hint="L('14 اتسألوا، 9 ماردّوش', '14 asked, 9 no reply')" to="/confirmations" />
        <UiKpi :label="L('محتاجة مكالمة', 'Need a call')" :value="9" tone="danger" :hint="L('الأقدم من 09:10', 'Oldest since 09:10')" />
        <UiKpi :label="L('اتأكد النهارده', 'Confirmed today')" :value="61" tone="success" :hint="L('71,480 ج.م جاهزة للشحن', 'EGP 71,480 ready to ship')" />
        <UiKpi :label="L('بيتحمّل', 'Loading')" :value="null" loading :hint="L('سطر', 'A line')" />
      </div>

      <UiCard :title="L('شرايح الحالة', 'Chips')" :description="L('الليموني لشريحة Trik\'d بس: طلب اتأكد.', 'Lime is the Trik\'d chip only: a confirmed order.')">
        <div class="flex flex-wrap items-center gap-2">
          <UiChip tone="ok">{{ L('العربون اتدفع', 'Deposit paid') }}</UiChip>
          <UiChip tone="warn">{{ L('مستني العربون', 'Awaiting deposit') }}</UiChip>
          <UiChip tone="bad">{{ L('خطر 72', 'Risk 72') }}</UiChip>
          <UiChip tone="info">{{ L('بيتأكد', 'Confirming') }}</UiChip>
          <UiChip tone="mute">{{ L('مفيش رد', 'No reply') }}</UiChip>
          <UiChip tone="out" dir="ltr">#1052</UiChip>
          <UiChip tone="trik">Trik'd</UiChip>
          <UiChip tone="ok" icon="check">{{ L('العنوان 94%', 'Address 94%') }}</UiChip>
          <UiFeatureMark state="new" /><UiFeatureMark state="new" long /><UiFeatureMark state="locked" /><UiFeatureMark state="locked" long plan="Growth" /><UiFeatureMark state="soon" /><UiFeatureMark state="soon" long /><UiFeatureMark state="beta" /><UiFeatureMark state="pilot" /><UiFeatureMark state="off" />
          <UiKbd>Ctrl</UiKbd><UiKbd>K</UiKbd>
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2">
          <UiMenu :label="L('المتجر', 'Store')">
            <template #trigger="{ toggle, attrs }"><UiFilterChip :label="L('المتجر', 'Store')" :value="store ?? L('الكل', 'All')" :active="!!store" v-bind="attrs" @click="toggle" @clear="store = null" /></template>
            <template #default="{ close }">
              <UiMenuItem icon="store" :checked="store === 'Shopify'" @click="store = 'Shopify'; close()">Shopify</UiMenuItem>
              <UiMenuItem icon="store" :checked="store === 'EasyOrders'" @click="store = 'EasyOrders'; close()">EasyOrders</UiMenuItem>
              <UiMenuDivider />
              <UiMenuItem icon="edit" keys="E" @click="close()">{{ L('عدّل', 'Edit') }}<template #hint>{{ L('إعدادات', 'settings') }}</template></UiMenuItem>
              <UiMenuItem icon="x" tone="danger" @click="close()">{{ L('الغي الطلب', 'Cancel order') }}</UiMenuItem>
            </template>
          </UiMenu>
          <UiFilterChip :label="L('الدفع', 'Payment')" :count="payment" @clear="payment = 0" />
          <UiFilterChip :label="L('المحافظة', 'Governorate')" />
          <UiFilterChip add :label="L('ضيف فلتر', 'Add filter')" />
          <UiDateRange v-model="range" v-model:compare-on="compare" compare :label="L('الفترة', 'Period')" today="2026-12-22" max="2026-12-22" />
          <UiDateRange :model-value="null" clearable :label="L('أي وقت', 'Any time')" today="2026-12-22" />
        </div>
        <div class="mt-4 grid gap-4 sm:grid-cols-2">
          <UiMultiSelect v-model="cities" :label="L('المدينة', 'City')" :options="cityOptions" :placeholder="L('أي مدينة', 'Any city')" />
          <div class="flex flex-col gap-2">
            <UiProgress :value="41" :max="150" :label="L('ميزانية WhatsApp', 'WhatsApp budget')" :value-text="L('41 من 150 دولار', 'USD 41 of 150')" />
            <UiProgress :value="72" tone="danger" :label="L('خطر الرفض', 'Refusal risk')" :value-text="L('72 من 100', '72 of 100')" />
            <UiProgress :value="55" tone="warning" :label="L('خطر متوسط', 'Medium risk')" />
            <UiProgress :value="18" tone="success" :label="L('خطر قليل', 'Low risk')" />
            <div class="flex flex-wrap items-center gap-2 pt-1"><UiThemePicker /><UiButton size="sm" variant="secondary" @click="command = true"><UiIcon name="search" :size="14" />{{ L('شريط الأوامر', 'Command bar') }}<UiKbd>Ctrl K</UiKbd></UiButton></div>
          </div>
        </div>
      </UiCard>

      <UiCard :title="L('أزرار وشارات', 'Buttons and badges')">
        <div class="flex flex-wrap items-center gap-2">
          <UiButton>{{ L('حفظ', 'Save') }}</UiButton>
          <UiButton variant="secondary"><UiIcon name="plus" :size="16" />{{ L('طلب جديد', 'New order') }}</UiButton>
          <UiButton variant="ghost">{{ L('إلغاء', 'Cancel') }}</UiButton>
          <UiButton variant="danger">{{ L('امسح', 'Delete') }}</UiButton>
          <UiButton variant="danger-quiet">{{ L('الغي', 'Cancel order') }}</UiButton>
          <UiButton size="lg">{{ L('كبير', 'Large') }}</UiButton>
          <UiButton disabled>{{ L('مقفول', 'Disabled') }}</UiButton>
          <UiButton loading>{{ L('حفظ', 'Save') }}</UiButton>
          <UiButton size="sm" variant="secondary">{{ L('صغير', 'Small') }}</UiButton>
          <UiTooltip :text="L('امسح الطلب', 'Delete order')" :describe="false"><UiButton icon="trash" :label="L('امسح الطلب', 'Delete order')" variant="ghost" /></UiTooltip>
          <UiButton icon="more" :label="L('إجراءات', 'Actions')" variant="secondary" size="sm" />
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2">
          <UiBadge>{{ L('جديد', 'New') }}</UiBadge>
          <UiBadge tone="info">{{ L('معلومة', 'Info') }}</UiBadge>
          <UiBadge tone="success">{{ L('اتسلّم', 'Delivered') }}</UiBadge>
          <UiBadge tone="warning">{{ L('مستني', 'Pending') }}</UiBadge>
          <UiBadge tone="danger">{{ L('مرفوض', 'Refused') }}</UiBadge>
          <UiBadge tone="ink"><BrandMark tone="ink" :size="16" />Trik'd</UiBadge>
          <UiBadge :count="128" tone="indigo" />
          <UiTooltip :text="L('درجة خطر الرفض من 0 لـ100', 'Refusal risk score, 0 to 100')"><UiBadge tone="danger">82</UiBadge></UiTooltip>
          <UiBadge :count="7" tone="alert" />
          <UiAvatar name="Mona Ahmed" size="xs" /><UiAvatar name="Mona Ahmed" size="sm" /><UiAvatar name="Karim Samy" size="md" /><UiAvatar name="Laila Fashion" size="lg" square />
          <BrandMark tone="tile" :size="32" /><BrandMark :size="32" />
          <UiSpinner class="text-indigo" />
        </div>
      </UiCard>

      <UiCard :title="L('حقول', 'Form controls')">
        <div class="grid gap-5 sm:grid-cols-2">
          <UiInput v-model="name" :label="L('الاسم', 'Name')" :hint="L('زي ما هيظهر لفريقك.', 'As your team will see it.')" :placeholder="L('منى أحمد', 'Mona Ahmed')" />
          <UiInput v-model="price" type="number" inputmode="decimal" :label="L('السعر', 'Price')" suffix="EGP" dir="ltr">
            <template #help><UiHelp :title="L('السعر', 'Price')" :text="L('بالجنيه، من غير الشحن.', 'In pounds, without shipping.')" /></template>
          </UiInput>
          <UiInput v-model="password" type="password" :label="L('كلمة السر', 'Password')" :error="L('استخدم 10 حروف على الأقل.', 'Use at least 10 characters.')" />
          <UiSelect v-model="role" :label="L('الدور', 'Role')" :placeholder="L('اختار…', 'Choose…')" :options="[{ value: 'admin', label: L('مدير', 'Admin') }, { value: 'agent', label: L('موظف', 'Agent') }]" />
          <UiDateField v-model="day" :label="L('من يوم', 'From')" />
          <UiSearchField v-model="q" :label="L('بحث في الطلبات', 'Search orders')" :placeholder="L('رقم الطلب أو الموبايل', 'Order number or phone')" show-label />
          <UiTextarea v-model="note" :label="L('ملاحظة', 'Note')" :maxlength="200" :hint="L('للفريق بس.', 'Only your team sees it.')" class="sm:col-span-2" />
          <div class="flex flex-col gap-3">
            <UiCheckbox v-model="agree" :label="L('ابعت تذكير تلقائي', 'Send an automatic reminder')" :description="L('بعد 6 ساعات من غير رد.', 'After 6 hours with no reply.')" />
            <UiCheckbox v-model="some" indeterminate :label="L('اختيار جزئي', 'Partly selected')" />
            <UiCheckbox :label="L('مقفول', 'Disabled')" disabled />
          </div>
          <div class="flex flex-col gap-4">
            <UiSwitch v-model="remind" :label="L('التذكير شغال', 'Reminders on')" :description="L('بيتطبق فوراً.', 'Applies at once.')" />
            <UiSegmented v-model="risk" :label="L('فلتر الخطر', 'Risk filter')" :options="[{ value: 'all', label: L('الكل', 'All') }, { value: 'high', label: L('عالي', 'High'), count: 4 }, { value: 'low', label: L('قليل', 'Low') }]" />
          </div>
        </div>
      </UiCard>

      <UiCard :title="L('فلاتر', 'Filter chips')">
        <UiFilterChips v-model="status" :label="L('الحالة', 'Status')" :chips="[{ id: 'all', label: L('الكل', 'All'), count: 1284 }, { id: 'new', label: L('جديد', 'New'), count: 42 }, { id: 'waiting', label: L('مستني العميل', 'Awaiting customer'), count: 19 }, { id: 'call', label: L('محتاج اتصال', 'Needs a call'), count: 7 }, { id: 'confirmed', label: L('اتأكد', 'Confirmed') }, { id: 'cancelled', label: L('اتلغى', 'Cancelled') }]" />
        <UiFilterChips class="mt-3" removable clearable wrap :label="L('الفلاتر المطبقة', 'Applied filters')" :chips="applied" @remove="(id) => (applied = applied.filter((c) => c.id !== id))" @clear="applied = []" />
      </UiCard>

      <UiCard :title="L('فلاتر القوايم', 'List filters')">
        <div class="grid gap-6 md:grid-cols-[15rem_1fr]">
          <UiFilterSide :fields="demoFields" :chosen="demoChosen" @press="demoPress" @clear="demoChosen = {}" />
          <div>
            <UiFilterSearch v-model="demoText" class="mb-3" :fields="demoFields" :chosen="demoChosen" :label="L('دوّر، أو اكتب فلتر', 'Search, or type a filter')" :placeholder="L('دوّر، أو اكتب فلتر', 'Search, or type a filter')" @press="demoPress" />
            <UiFilterBar button :applied="demoApplied" :shortcuts="shortcuts(demoFields, demoChosen, [['channel', 'whatsapp'], ['who', 'karim']])" :total="L('4 محادثات', '4 conversations')" @open="demoSheet = true" @remove="demoRemove" @press="demoRemove" @clear="demoChosen = {}" />
            <UiFilterNone class="mt-3" :title="L('مفيش محادثات بالفلاتر دي', 'No conversations match these filters')" :applied="demoApplied" @remove="demoRemove" @clear="demoChosen = {}" />
          </div>
        </div>
        <UiFilterSheet v-model="demoSheet" :fields="demoFields" :chosen="demoChosen" :done="L('اعرض 4 محادثات', 'Show 4 conversations')" @press="demoPress" @clear="demoChosen = {}" />
      </UiCard>

      <div class="flex flex-wrap items-center gap-2">
        <UiButton size="sm" variant="secondary" @click="reload">{{ L('حمّل', 'Loading state') }}</UiButton>
        <UiButton size="sm" variant="secondary" @click="count = 0">{{ L('فاضي', 'Empty state') }}</UiButton>
        <UiButton size="sm" variant="secondary" @click="failed = true">{{ L('خطأ', 'Error state') }}</UiButton>
        <UiButton size="sm" variant="secondary" @click="failed = false; count = 4">{{ L('بيانات', 'Data') }}</UiButton>
      </div>
      <UiTable
        v-model:selected="picked"
        :caption="L('الطلبات', 'Orders')"
        :columns="columns"
        :rows="rows"
        stack
        selectable
        :loading="loading"
        :error="failed"
        :row-label="(o) => o.number"
        :row-to="(o) => `/orders/${o.id}`"
        :loaded="rows.length"
        :total="128"
        has-more
      >
        <template #head-risk="{ column }">{{ column.label }} <UiHelp :title="L('خطر الرفض', 'Refusal risk')" :text="L('احتمال إن العميل يرفض الاستلام، من 0 لـ100.', 'How likely the customer is to refuse delivery, 0 to 100.')" /></template>
        <template #bulk="{ selected }">
          <UiButton size="sm">{{ L(`أكّد ${selected.length}`, `Confirm ${selected.length}`) }}</UiButton>
          <UiButton size="sm" variant="secondary"><UiIcon name="bell" :size="14" />{{ L('ابعت تذكير', 'Send reminder') }}</UiButton>
          <UiButton size="sm" variant="danger-quiet">{{ L('الغي الطلبات', 'Cancel orders') }}</UiButton>
        </template>
        <template #cell-number="{ row }"><span dir="ltr">#{{ orderNo(row.number) }}</span></template>
        <template #cell-risk="{ row }"><UiBadge :tone="row.risk > 60 ? 'danger' : row.risk > 30 ? 'warning' : 'success'">{{ row.risk }}</UiBadge></template>
        <template #cell-total="{ row }"><bdi>{{ formatMoney(row.total, locale) }}</bdi></template>
        <template #cell-placed="{ row }">{{ formatDateTime(row.placed, locale, 'Africa/Cairo') }}</template>
        <template #empty>
          <UiEmptyState variant="filtered" compact :title="L('مفيش طلبات بالفلاتر دي', 'No orders match these filters')">
            <UiButton size="sm" variant="secondary" @click="count = 4">{{ L('امسح الفلاتر', 'Clear filters') }}</UiButton>
          </UiEmptyState>
        </template>
        <template #error>
          <UiErrorState compact :message="L('مش قادرين نوصل لتريك. اتأكد من النت وجرّب تاني.', 'We can\'t reach Trik. Check your connection and try again.')" request-id="req_01JF8K2M4T" support-to="/support" @retry="reload" />
        </template>
      </UiTable>

      <div class="grid gap-4 lg:grid-cols-2">
        <UiCard :title="L('تنبيهات', 'Alerts')">
          <div class="flex flex-col gap-3">
            <UiAlert :title="L('نافذة الـ24 ساعة', 'The 24-hour window')">{{ L('بعد 24 ساعة من آخر رسالة للعميل، تقدر تبعت قوالب بس.', 'After 24 hours since the customer\'s last message you can only send templates.') }}</UiAlert>
            <UiAlert tone="success" dismissible>{{ L('المتجر اتربط.', 'Store connected.') }}</UiAlert>
            <UiAlert tone="warning" :title="L('القالب تحت المراجعة', 'Template in review')">
              {{ L('Meta بتراجعه. ده بياخد لحد يوم.', 'Meta is reviewing it. This can take up to a day.') }}
              <template #action><UiButton size="sm" variant="secondary">{{ L('شوف القوالب', 'See templates') }}</UiButton></template>
            </UiAlert>
            <UiAlert tone="danger">{{ L('الرقم اتفصل. اربطه تاني.', 'The number was disconnected. Connect it again.') }}</UiAlert>
          </div>
        </UiCard>
        <UiCard :title="L('خطوات البداية', 'Setup checklist')">
          <UiChecklist :steps="steps" @action="(s) => toast.info(s.title)" />
        </UiCard>
      </div>

      <div class="grid gap-4 lg:grid-cols-3">
        <UiCard flush><UiEmptyState variant="first-run" icon="orders" :title="L('لسه مفيش طلبات', 'No orders yet')" :body="L('الطلبات هتظهر هنا أول ما توصل من متجرك.', 'Orders appear here as soon as they arrive from your store.')" :steps="[L('اربط متجرك', 'Connect your store'), L('استقبل أول طلب', 'Receive your first order')]" learn-more-href="https://trik.chat/help/orders"><UiButton>{{ L('اربط متجر', 'Connect a store') }}</UiButton></UiEmptyState></UiCard>
        <UiCard flush><UiEmptyState variant="done" :title="L('خلصت كله', 'All caught up')" :body="L('مفيش طلبات مستنية تأكيد.', 'No orders are waiting for confirmation.')" /></UiCard>
        <UiCard flush><UiErrorState :message="L('حصلت مشكلة عندنا. جرّب تاني كمان دقيقة.', 'Something went wrong on our side. Try again in a minute.')" request-id="req_01JF8K2M4T" /></UiCard>
      </div>

      <UiCard flush :title="L('شريط الاختيار', 'Bulk bar')">
        <UiBulkBar :count="3" :total="23">
          <UiButton size="sm"><UiIcon name="check" :size="14" />{{ L('أكّد 1', 'Confirm 1') }}</UiButton>
          <UiButton size="sm" variant="secondary">{{ L('ضيف لقايمة الاتصال', 'Add to call queue') }}</UiButton>
          <UiButton size="sm" variant="danger-quiet">{{ L('الغي الطلبات', 'Cancel orders') }}</UiButton>
          <template #note>{{ L('طلب #1050 بس اللي ينفع يتأكد دلوقتي. #1048 فيه تغيير محتاج قرار.', 'Only #1050 can be confirmed now. #1048 has a change to decide.') }}</template>
        </UiBulkBar>
      </UiCard>

      <div class="grid gap-4 lg:grid-cols-2">
        <UiCard :title="L('الخط الزمني', 'Timeline')"><UiTimeline :label="L('تاريخ الطلب', 'Order history')" :items="timeline" /></UiCard>
        <UiCard :title="L('هياكل التحميل', 'Skeletons')">
          <template #actions><UiSegmented v-model="skeleton" size="sm" :label="L('الشكل', 'Shape')" :options="[{ value: 'list', label: 'list' }, { value: 'table', label: 'table' }, { value: 'cards', label: 'cards' }, { value: 'lines', label: 'lines' }, { value: 'chat', label: 'chat' }]" /></template>
          <UiSkeletonRows :shape="skeleton" :rows="4" />
          <div class="mt-3 flex items-center gap-3" aria-hidden="true"><UiSkeleton class="size-8 rounded-pill" /><UiSkeleton class="h-4 w-40" /><UiSkeleton class="h-7 w-20 rounded-control" /></div>
        </UiCard>
      </div>

      <div class="grid gap-4 lg:grid-cols-3">
        <UiCard flush><UiProblemState kind="permission" :title="L('المالكين والمسؤولين بس بيعملوا حملات', 'Only owners and admins create campaigns')" :body="L('انتِ داخلة كموظفة. اطلبي من مالك المتجر.', 'You are signed in as an agent. Ask an owner or admin of this store.')"><UiButton size="sm" variant="secondary">{{ L('ارجع للرئيسية', 'Back to Home') }}</UiButton></UiProblemState></UiCard>
        <UiCard flush><UiProblemState kind="locked" /></UiCard>
        <UiCard flush><UiProblemState kind="soon" /></UiCard>
        <UiCard flush><UiProblemState kind="feature-off" /></UiCard>
        <UiCard flush><UiProblemState kind="hidden" /></UiCard>
        <UiCard flush><UiProblemState kind="offline" /></UiCard>
        <UiCard flush><UiProblemState kind="suspended" /></UiCard>
        <UiCard flush><UiProblemState kind="unavailable" centered><UiButton size="sm">{{ L('جرّب تاني', 'Try again') }}</UiButton></UiProblemState></UiCard>
        <UiCard flush><UiProblemState kind="not-found" compact /></UiCard>
      </div>

      <UiCard :title="L('حوارات', 'Dialogs, sheets, toasts')">
        <div class="flex flex-wrap items-center gap-2">
          <UiButton variant="secondary" @click="modal = true">{{ L('افتح حوار', 'Open modal') }}</UiButton>
          <UiButton variant="secondary" @click="sheet = true"><UiIcon name="filter" :size="16" />{{ L('فلاتر', 'Filters') }}</UiButton>
          <UiButton variant="secondary" @click="ask('primary')">{{ L('تأكيد', 'Confirm') }}</UiButton>
          <UiButton variant="danger" @click="ask('danger')">{{ L('تأكيد خطر', 'Destructive confirm') }}</UiButton>
          <UiButton variant="ghost" @click="toast.success(L('الطلب اتلغى.', 'Order cancelled.'), { action: { label: L('تراجع', 'Undo'), onClick: () => toast.info(L('رجع.', 'Restored.')) } })">{{ L('إشعار', 'Toast with undo') }}</UiButton>
          <UiButton variant="ghost" @click="toast.error(L('منفعش. جرّب تاني.', 'That didn\'t work. Try again.'))">{{ L('إشعار خطأ', 'Error toast') }}</UiButton>
          <span v-if="answer" class="text-sm text-muted">{{ answer }}</span>
        </div>
        <template #footer>
          <UiPagination :loaded="50" :total="1284" has-more />
        </template>
      </UiCard>

      <UiTabs :label="L('الإعدادات', 'Settings')" :tabs="[{ id: 'a', label: L('الحساب', 'Account'), to: '/settings' }, { id: 'k', label: L('المكونات', 'Kit'), to: '/dev/kit' }, { id: 't', label: L('الفريق', 'Team'), to: '/settings/team' }, { id: 'w', label: L('WhatsApp', 'WhatsApp'), to: '/settings/whatsapp' }, { id: 's', label: L('المتاجر', 'Stores'), to: '/settings/stores' }, { id: 'r', label: L('قواعد التأكيد', 'Confirmation rules'), to: '/confirmations/settings' }, { id: 'p', label: L('الخصوصية', 'Privacy'), to: '/settings/privacy' }]" />
    </div>

    <UiModal v-model="modal" :title="L('دعوة عضو', 'Invite a teammate')">
      <UiInput v-model="name" :label="L('الإيميل', 'Email')" type="email" dir="ltr" />
      <template #footer>
        <UiButton variant="ghost" @click="modal = false">{{ L('إلغاء', 'Cancel') }}</UiButton>
        <UiButton @click="modal = false">{{ L('ابعت الدعوة', 'Send invite') }}</UiButton>
      </template>
    </UiModal>
    <UiSheet v-model="sheet" :title="L('فلاتر', 'Filters')">
      <div class="flex flex-col gap-5">
        <UiSegmented v-model="risk" block :label="L('فلتر الخطر', 'Risk filter')" :options="[{ value: 'all', label: L('الكل', 'All') }, { value: 'high', label: L('عالي', 'High') }, { value: 'low', label: L('قليل', 'Low') }]" />
        <UiDateField v-model="day" :label="L('من يوم', 'From')" />
        <UiCheckbox v-model="agree" :label="L('محتاج تصحيح عنوان بس', 'Needs an address fix only')" />
      </div>
      <template #footer><UiButton block @click="sheet = false">{{ L('اعرض 42 طلب', 'Show 42 orders') }}</UiButton></template>
    </UiSheet>
    <UiCommandBar v-model="command" :items="commands" :recent="commands.slice(0, 2)" />
    <UiToaster />
  </UiPage>
</template>
