import { computed, ref } from 'vue'

export type Language = 'ar' | 'en'
export type Both = Record<Language, string>

/** The language of the admin around the page: Arabic for any Arabic locale, English for every other one. */
export const languageOf = (locale: string | undefined): Language => (/^ar\b/i.test(locale ?? '') ? 'ar' : 'en')

export const language = ref<Language>('en')
export const direction = computed(() => (language.value === 'ar' ? 'rtl' : 'ltr'))

const words = {
  // SH3, the first time
  welcome: { en: 'Welcome to Trik', ar: 'أهلاً بيك في تريك' },
  welcomeSub: { en: 'Ship only the orders your customers really want.', ar: 'اشحن الطلبات اللي عملاءك عايزينها بجد بس.' },
  getStarted: { en: 'Get started', ar: 'ابدأ من هنا' },
  done: { en: '{n} of 4 done', ar: 'خلص {n} من 4' },
  stepStore: { en: 'Connect your store', ar: 'اربط متجرك' },
  stepStoreDone: { en: 'Done: new orders reach Trik by themselves.', ar: 'تم: الأوردرات الجديدة بتوصل تريك لوحدها.' },
  stepNumber: { en: 'Connect your WhatsApp number', ar: 'اربط رقم WhatsApp' },
  stepNumberSub: { en: 'Customers get the confirmation from your own number.', ar: 'رسالة التأكيد بتوصل العميل من رقمك إنت.' },
  connect: { en: 'Connect', ar: 'اربط' },
  stepMessage: { en: 'Choose the confirmation message', ar: 'اختار رسالة التأكيد' },
  stepMessageSub: { en: 'A ready message in Egyptian Arabic, or your own.', ar: 'رسالة جاهزة بالمصري، أو رسالتك إنت.' },
  choose: { en: 'Choose', ar: 'اختار' },
  stepTest: { en: 'Send yourself a test', ar: 'ابعت تجربة لنفسك' },
  stepTestSub: { en: 'See what your customer sees.', ar: 'شوف اللي عميلك هيشوفه.' },
  send: { en: 'Send', ar: 'ابعت' },
  yourPhone: { en: 'Your WhatsApp number', ar: 'رقم WhatsApp بتاعك' },
  phoneHelp: { en: 'With the country code, like +20 10 1234 5678', ar: 'بكود الدولة، زي ‎+20 10 1234 5678' },
  testSent: { en: 'Sent. Open WhatsApp on your phone.', ar: 'اتبعتت. افتح WhatsApp على موبايلك.' },
  phoneInvalid: { en: 'Check the number and its country code.', ar: 'راجع الرقم وكود الدولة.' },
  customerSees: { en: 'What your customer sees', ar: 'اللي عميلك هيشوفه' },
  stepDone: { en: 'Done', ar: 'تم' },
  // the message, as an example
  waText1: { en: 'Hi Mona 👋 we got your order {order}:', ar: 'أهلاً منى 👋 استلمنا طلبك {order}:' },
  waText2: { en: 'Cotton sheet set × 2', ar: 'طقم ملايات قطن × 2' },
  waTotal: { en: 'Total EGP 480', ar: 'الإجمالي 480 ج.م' },
  waText3: { en: ', cash on delivery.', ar: '، الدفع عند الاستلام.' },
  waText4: { en: 'Shall we ship it?', ar: 'نشحنه؟' },
  waConfirm: { en: 'Confirm', ar: 'تأكيد' },
  waChange: { en: 'Change something', ar: 'تغيير حاجة' },
  waCancel: { en: 'Cancel', ar: 'إلغاء' },
  // SH4, every day
  today: { en: 'Today, {day}', ar: 'النهارده، {day}' },
  openTrik: { en: 'Open Trik', ar: 'افتح تريك' },
  ordersToday: { en: 'Orders today', ar: 'طلبات النهارده' },
  cod: { en: 'cash on delivery', ar: 'دفع عند الاستلام' },
  confirmed: { en: 'Confirmed', ar: 'اتأكد' },
  withoutPerson: { en: '{n} without a person', ar: '{n} من غير تدخل' },
  needsCall: { en: 'Needs a call', ar: 'محتاجة مكالمة' },
  oldest: { en: 'oldest: {time}', ar: 'الأقدم من {time}' },
  noneWaiting: { en: 'nobody is waiting', ar: 'محدش مستني' },
  cancelledBefore: { en: 'Cancelled before shipping', ar: 'اتلغت قبل الشحن' },
  openAll: { en: 'Open all in Trik', ar: 'افتحهم في تريك' },
  noCalls: { en: 'No order needs a call now.', ar: 'مفيش طلب محتاج مكالمة دلوقتي.' },
  order: { en: 'Order', ar: 'الطلب' },
  customer: { en: 'Customer', ar: 'العميل' },
  total: { en: 'Total', ar: 'الإجمالي' },
  reason: { en: 'Reason', ar: 'السبب' },
  connection: { en: 'Connection', ar: 'الربط' },
  store: { en: 'Store', ar: 'المتجر' },
  connected: { en: 'Connected', ar: 'مربوط' },
  disconnected: { en: 'Disconnected', ar: 'مفصول' },
  waiting: { en: 'Waiting', ar: 'مستني' },
  lastOrder: { en: 'Last order {ago}', ar: 'آخر أوردر {ago}' },
  noOrders: { en: 'No orders yet', ar: 'لسه مفيش أوردرات' },
  automatic: { en: 'Automatic confirmation', ar: 'التأكيد التلقائي' },
  quality_good: { en: 'good quality', ar: 'جودة كويسة' },
  quality_medium: { en: 'medium quality', ar: 'جودة متوسطة' },
  quality_low: { en: 'low quality', ar: 'جودة ضعيفة' },
  // XX1, when the connection breaks
  broken: { en: 'New orders are not being confirmed', ar: 'الطلبات الجديدة مش بتتأكد' },
  brokenAt: { en: 'Your WhatsApp number was disconnected at {time}.', ar: 'رقم WhatsApp اتفصل الساعة {time}.' },
  brokenOn: { en: 'Your WhatsApp number was disconnected on {time}.', ar: 'رقم WhatsApp اتفصل يوم {time}.' },
  brokenNow: { en: 'Your WhatsApp number is disconnected.', ar: 'رقم WhatsApp مفصول.' },
  ordersWait: { en: '{n} orders are waiting. They go out by themselves when it is back.', ar: 'فيه {n} مستنية، وهتتبعت لوحدها أول ما يرجع.' },
  orderWaits: { en: '1 order is waiting. It goes out by itself when it is back.', ar: 'فيه طلب واحد مستني، وهيتبعت لوحده أول ما يرجع.' },
  twoWait: { en: '2 orders are waiting. They go out by themselves when it is back.', ar: 'فيه طلبين مستنيين، وهيتبعتوا لوحدهم أول ما يرجع.' },
  connectAgain: { en: 'Connect again', ar: 'اربطه تاني' },
  meanwhile: { en: 'Meanwhile', ar: 'لحد ما يرجع' },
  meanwhileText: { en: 'Orders that wait more than {time} move to "Needs a call", so your team can phone.', ar: 'أي طلب يستنى أكتر من {time} بيروح لـ "محتاجة مكالمة" عشان فريقك يتصل.' },
  seeOrders: { en: 'See the {n} orders', ar: 'شوف الـ {n}' },
  seeTwo: { en: 'See the 2 orders', ar: 'شوف الطلبين' },
  seeOrder: { en: 'See the order', ar: 'شوف الطلب' },
  // SH5, confirmation rules
  confirmation: { en: 'Confirmation', ar: 'التأكيد' },
  save: { en: 'Save', ar: 'احفظ' },
  discard: { en: 'Discard', ar: 'الغي التعديل' },
  message: { en: 'Message', ar: 'الرسالة' },
  confirmCod: { en: 'Confirm cash on delivery orders', ar: 'أكّد طلبات الدفع عند الاستلام' },
  template: { en: 'Template', ar: 'القالب' },
  noTemplates: { en: 'No approved message yet. Make one in Trik.', ar: 'لسه مفيش رسالة متوافق عليها. اعملها في تريك.' },
  templatesDown: { en: 'WhatsApp didn\'t send the list. Try again in a minute.', ar: 'WhatsApp مبعتش القايمة. جرّب كمان دقيقة.' },
  pickTemplate: { en: 'Choose a template', ar: 'اختار قالب' },
  remindAfter: { en: 'Remind after', ar: 'ذكّر بعد' },
  noReminder: { en: 'No reminder', ar: 'من غير تذكير' },
  moveAfter: { en: 'Move to "Needs a call" after', ar: 'انقله لـ "محتاجة مكالمة" بعد' },
  quietHours: { en: 'Quiet hours', ar: 'ساعات الهدوء' },
  quietOff: { en: 'No quiet hours', ar: 'من غير ساعات هدوء' },
  quietElsewhere: { en: 'Reminders keep to them once "Reminders and quiet hours" is on in Trik.', ar: 'التذكير هيلتزم بيها لما "التذكير وساعات الهدوء" تشتغل في تريك.' },
  tellStore: { en: 'Tell the store', ar: 'بلّغ المتجر' },
  tag: { en: 'Tag the order when it is confirmed', ar: 'حط علامة على الطلب لما يتأكد' },
  cancelHere: { en: 'Cancel here when the customer cancels', ar: 'الغيه هنا لما العميل يلغي' },
  cancelOff: { en: 'Off: your team cancels by hand', ar: 'مقفول: فريقك بيلغي بإيده' },
  preview: { en: 'Preview', ar: 'شكل الرسالة' },
  saved: { en: 'Saved', ar: 'اتحفظ' },
  changedElsewhere: { en: 'Someone changed these settings in the meantime. This is how they are now.', ar: 'حد غيّر الإعدادات دي وإنت فاتحها. ده شكلها دلوقتي.' },
  needsTemplateFirst: { en: 'Choose the message first.', ar: 'اختار الرسالة الأول.' },
  // linking the shop to a workspace (no drawing: Shopify opens the app before Trik knows who it is)
  linkTitle: { en: 'Connect your store', ar: 'اربط متجرك' },
  linkSub: { en: 'Sign in to Trik, or open an account, in a new tab.', ar: 'ادخل تريك، أو افتح حساب، في صفحة جديدة.' },
  linkOpen: { en: 'Continue in Trik', ar: 'كمّل في تريك' },
  linkDigits: { en: 'The 6 digits Trik shows you', ar: 'الـ 6 أرقام اللي تريك هيوريهالك' },
  linkDigitsHelp: { en: 'They tell us it is really you on both sides. Don\'t type digits somebody else sent you.', ar: 'بيأكدوا إن إنت نفسك في الناحيتين. ماتكتبش أرقام حد تاني بعتهالك.' },
  linkFinish: { en: 'Connect', ar: 'اربط' },
  linkWrong: { en: 'These are not the digits Trik showed. Check them and try again.', ar: 'دي مش الأرقام اللي تريك وراهالك. راجعها وجرّب تاني.' },
  linkExpired: { en: 'That took too long. Press "Continue in Trik" again.', ar: 'الوقت خلص. دوس "كمّل في تريك" تاني.' },
  linkElsewhere: { en: 'This store is connected to another Trik workspace. Disconnect it there first.', ar: 'المتجر ده مربوط بمساحة عمل تانية في تريك. افصله من هناك الأول.' },
  linkNotAllowed: { en: 'The person who agreed in Trik can\'t connect stores there. Ask the owner or an admin.', ar: 'اللي وافق في تريك مالوش صلاحية يربط متاجر. اطلب من المالك أو مدير.' },
  linked: { en: 'Your store is connected', ar: 'متجرك اتربط' },
  // linked, without these pages
  offTitle: { en: 'Your store is connected to Trik', ar: 'متجرك مربوط بتريك' },
  offText: { en: 'Your orders reach Trik as usual. These pages are not open for your account yet: work from Trik.', ar: 'أوردراتك بتوصل تريك زي العادة. الصفحات دي لسه ما اتفتحتش لحسابك: اشتغل من تريك.' },
  // trouble
  failed: { en: 'This page didn\'t load', ar: 'الصفحة مفتحتش' },
  failedText: { en: 'Your orders are fine and Trik keeps working.', ar: 'أوردراتك تمام وتريك شغال.' },
  retry: { en: 'Try again', ar: 'جرّب تاني' },
  notSaved: { en: 'Not saved. Try again.', ar: 'ما اتحفظش. جرّب تاني.' },
  notSent: { en: 'Not sent. Try again.', ar: 'ما اتبعتش. جرّب تاني.' },
  tooMany: { en: 'Too many tries. Wait a little and try again.', ar: 'محاولات كتير. استنى شوية وجرّب تاني.' },
  loading: { en: 'Loading', ar: 'بيحمّل' },
} satisfies Record<string, Both>

export type Word = keyof typeof words
export const allWords: Record<string, Both> = words

export function t(word: Word, values: Record<string, string | number> = {}): string {
  return words[word][language.value].replace(/\{(\w+)\}/g, (_, key: string) => String(values[key] ?? ''))
}

/** The API's own words come in both languages. */
export const say = (both: Both | null | undefined): string => both?.[language.value] ?? ''

/** Western digits in both languages (Trik's brand rule): never a plain Arabic locale. */
const locale = () => (language.value === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB')

export const number = (n: number): string => new Intl.NumberFormat(locale()).format(n)

/** The digits in what somebody typed: an Arabic keyboard writes ٠١٢ (a Persian one ۰۱۲), and copied ones may have a space. */
export const digitsOf = (typed: string): string => typed.replace(/[٠-٩۰-۹]/g, (d) => String(d.charCodeAt(0) & 15)).replace(/\D/g, '')

/** "Thursday 24 December" / "الخميس 24 ديسمبر", for the shop's own date (no time zone involved). */
export function day(date: string): string {
  const parts = new Intl.DateTimeFormat(locale(), { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).formatToParts(new Date(`${date}T12:00:00Z`))
  const part = (type: string) => parts.find((p) => p.type === type)?.value ?? ''
  return `${part('weekday')} ${part('day')} ${part('month')}`
}

/** The time in the shop's zone, and the day in front of it when it wasn't today. */
export function clock(at: string, timeZone: string, today: string): { text: string; today: boolean } {
  const when = new Date(at)
  const time = new Intl.DateTimeFormat(locale(), { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone }).format(when)
  if (new Intl.DateTimeFormat('en-CA', { timeZone }).format(when) === today) return { text: time, today: true }
  return { text: `${new Intl.DateTimeFormat(locale(), { day: 'numeric', month: 'long', timeZone }).format(when)}، ${time}`.replace('،', language.value === 'ar' ? '،' : ','), today: false }
}

const plural = (n: number, one: string, two: string, few: string, many: string) => (n === 1 ? one : n === 2 ? two : n <= 10 ? `${n} ${few}` : `${n} ${many}`)

/** "2 hours" / "ساعتين", "30 minutes" / "30 دقيقة", "1 day" / "يوم". */
export function duration(minutes: number): string {
  const ar = language.value === 'ar'
  if (minutes >= 1440 && minutes % 1440 === 0) {
    const n = minutes / 1440
    return ar ? plural(n, 'يوم', 'يومين', 'أيام', 'يوم') : `${n} ${n === 1 ? 'day' : 'days'}`
  }
  if (minutes >= 60 && minutes % 60 === 0) {
    const n = minutes / 60
    return ar ? plural(n, 'ساعة', 'ساعتين', 'ساعات', 'ساعة') : `${n} ${n === 1 ? 'hour' : 'hours'}`
  }
  if (minutes > 60) return `${duration(Math.floor(minutes / 60) * 60)}${ar ? ' و' : ' '}${duration(minutes % 60)}`
  return ar ? plural(minutes, 'دقيقة', 'دقيقتين', 'دقايق', 'دقيقة') : `${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`
}

/** How long ago, rounded down to one unit: minutes, hours, days. */
function since(at: string, now: number): number {
  const minutes = Math.max(0, Math.floor((now - Date.parse(at)) / 60_000))
  return minutes < 60 ? minutes : minutes < 1440 ? Math.floor(minutes / 60) * 60 : Math.floor(minutes / 1440) * 1440
}

/** "4 minutes ago" / "من 4 دقايق". */
export function ago(at: string, now = Date.now()): string {
  const minutes = since(at, now)
  if (minutes === 0) return language.value === 'ar' ? 'دلوقتي' : 'just now'
  return language.value === 'ar' ? `من ${duration(minutes)}` : `${duration(minutes)} ago`
}

/** Short, for a number's note: "2 h" / "ساعتين". */
export function age(at: string, now = Date.now()): string {
  const minutes = Math.max(1, since(at, now))
  if (language.value === 'ar') return duration(minutes)
  return minutes < 60 ? `${minutes} min` : minutes < 1440 ? `${minutes / 60} h` : `${minutes / 1440} d`
}

/** "6 طلبات": Arabic counts change the noun. English says it in the sentence. */
export const orders = (n: number): string => (language.value === 'ar' ? plural(n, 'طلب', 'طلبين', 'طلبات', 'طلب') : `${n}`)
