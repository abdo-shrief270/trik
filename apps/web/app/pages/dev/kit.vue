<script setup lang="ts">
/**
 * The kit preview: every Ui* component in one page, in both languages, for development and screenshots.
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
const modal = ref(false)
const sheet = ref(false)
const answer = ref('')
const loading = ref(false)
const failed = ref(false)
const picked = ref<string[]>(['o2'])
const count = ref(4)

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
        <UiButton variant="secondary" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"><UiIcon name="globe" :size="16" />{{ locale === 'ar' ? 'English' : 'العربية' }}</UiButton>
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

      <UiCard :title="L('أزرار وشارات', 'Buttons and badges')" :description="L('الليموني للتأكيد بس، ومش على خلفية فاتحة.', 'Lime only means confirmed, and never on a light background.')">
        <div class="flex flex-wrap items-center gap-2">
          <UiButton>{{ L('حفظ', 'Save') }}</UiButton>
          <UiButton variant="secondary"><UiIcon name="plus" :size="16" />{{ L('طلب جديد', 'New order') }}</UiButton>
          <UiButton variant="ghost">{{ L('إلغاء', 'Cancel') }}</UiButton>
          <UiButton variant="danger">{{ L('امسح', 'Delete') }}</UiButton>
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
          <UiBadge tone="ink"><BrandMark tone="ink" :size="18" />Trik'd</UiBadge>
          <UiBadge :count="128" tone="indigo" />
          <UiTooltip :text="L('درجة خطر الرفض من 0 لـ100', 'Refusal risk score, 0 to 100')"><UiBadge tone="danger">82</UiBadge></UiTooltip>
          <UiAvatar name="Mona Ahmed" size="sm" />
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
    <UiToaster />
  </UiPage>
</template>
