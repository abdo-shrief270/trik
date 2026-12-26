# Glossary

Terms we settled on, so every app says the same thing. Arabic is Egyptian, short, and uses Western digits.
Add a row when you settle a new term.

## Everywhere

| English | Arabic | Notes |
|---|---|---|
| WhatsApp | WhatsApp (Latin letters) | Decided 2026-12-14, in every app, guide, email and message. Not "واتساب" / "الواتساب". Keep the grammar around it: "على WhatsApp", "رقم WhatsApp", "لـWhatsApp", "بـWhatsApp"; "WhatsApp Business", not "واتساب للأعمال" |

## Trik HQ (staff, `apps/admin`)

| English | Arabic | Notes |
|---|---|---|
| Failed jobs | المهام اللي فشلت | Not "المهام الفاشلة" (too formal). Stored ones: "مهام فشلت ومتخزنة" |
| Queue | الطابور (جمع: الطوابير) | |
| Scheduled tasks / scheduler | المهام المجدولة | |
| Alert | تنبيه | |
| Held (alert stays open) | "التنبيه هيفضل مفتوح … احتياطي" | Say what happens, not "محتجز" |
| Failures dropped | الفشل قلّ | |
| Watch (the failed-jobs monitor) | مراقبة | |
| Retry / forget (failed jobs) | أعد المحاولة / انساها | |
| Parked webhooks | الـ Webhooks المركونة | Gave up after 5 attempts |
| System Lab | المختبر | |
| Workspace | مساحة العمل | |
| Trik staff ("Trik's owners" in English copy) | فريق تريك | Decided 2026-12-14. Not "ملاك تريك", "الموظفين" or "الفريق" alone (that is the seller's team) |
| Class name (code) | اسم الكلاس | Not "فئة" |
| Case-sensitive | الحروف الكبيرة والصغيرة فارقة | |

Staff emails (`PlatformAlertNotice`, the staff copy of `WorkspaceDeletionNotice`) stay in English.

More HQ terms (settled with the staff handbook, `docs/guides/hq/`):

| English | Arabic | Notes |
|---|---|---|
| Help desk (page "Desk") | مكتب الدعم (in the menu: الدعم) | |
| Ticket | تذكرة | |
| Internal note | ملاحظة داخلية | Staff only |
| Support access | صلاحية الدعم (card: دخول دعم تريك) | Records the seller's consent |
| Step-up | أكّد إنه إنت + كود جديد من تطبيق المصادقة | |
| Suspend / reactivate | وقّف / رجّع | |
| Limit / ceiling | الحد / الحد الأقصى | Not "السقف" |
| Health | حالة النظام | |
| Operations | التشغيل | Not "العمليات" |
| Status page | صفحة الحالة | |
| Incident | عطل | Not "حادثة" |
| Planned maintenance | صيانة متخطط لها | Not "الصيانة المجدولة" |
| Maintenance mode | وضع الصيانة | |
| Announcement | إعلان | |
| Backup / restore drill | نسخة احتياطية / تجربة استرجاع | |
| Release | إصدار | |
| Deletion request | طلب حذف | |
| Webhook | Webhook (Latin letters) | Not "ويب هوك" |
| Webhook delivery | وصلة | Not "رسالة" |
| Reel / post / link | ريل (الريلز) / بوست (البوستات) / لينك | |

## Seller app (`apps/web`) and the user guides (`docs/guides/`)

The app's labels are colloquial Egyptian and the guides quote them exactly. Guides written since 2026-12-23 are in plain
Egyptian Arabic too; the older ones write the rest in clear Modern Standard Arabic (`docs/guides/README.md`).

| English | Arabic | Notes |
|---|---|---|
| Workspace | مساحة العمل | The app still says "مساحة الشغل" in most places; new copy uses مساحة العمل |
| Organisation | المؤسسة | The business above the workspaces; British spelling in English |
| Audit log | سجل التغييرات | Seller app. Not "سجل التدقيق" |
| Time zone | المنطقة الزمنية | "بتوقيت مساحة العمل" in a sentence |
| Contacts | العملاء | The list of customers; a single one: عميل |
| Supervisor / Confirmation agent / Marketer / Read-only (roles) | مشرف / موظف تأكيد / مسوّق / مشاهدة فقط | The same words as the API's role labels |
| Feature not turned on | الميزة مش مفعّلة | Not "غير متاحة" |
| Inbox | الرسايل | The page and the menu entry |
| Team & hours (settings page) | الفريق والمواعيد | Working hours: مواعيد الشغل. In the guide's title: الفريق ومواعيد الشغل |
| Team (a group inside the workspace) / Teams | فريق / الفِرق | "الفريق" alone is still the people page (Settings › Team) |
| Online / Away / Offline (agent status) | متاح / بعيد / مش متاح | Never "أونلاين" |
| Assign / Automatic assignment | وزّع / التوزيع التلقائي | Take turns: بالدور; least busy: الأقل انشغالاً |
| Capacity / Shift | الحد الأقصى / الوردية | |
| Response target / Overdue | هدف وقت الرد / متأخرة | Due soon: باقي {time} |
| Welcome message / Away message | رسالة الترحيب / رسالة خارج المواعيد | |
| Closure (holiday) | يوم قفل / إجازة | |
| Confirmation board / Confirmations | لوحة التأكيدات / التأكيدات | Phone tab: التأكيد |
| Needs a call (board stage) | محتاجة مكالمة | Feminine, as the other stages (مستنية العميل) |
| Trik'd (confirmed stage) | اتأكدت (stage) / اتأكد (order status) | Lime only means this |
| Cash on delivery (COD) | الدفع عند الاستلام | Order field: يتحصّل عند الاستلام |
| Prepaid | مدفوع مقدمًا | |
| Refusal risk | خطر الرفض | |
| Flag line (risk threshold) | خط العلامة | |
| Address needs fixing | العنوان محتاج يتصلّح | |
| Message template | قالب (قوالب الرسايل) | |
| Approved (template) | متوافق عليه / معتمد | Status badge: متوافق عليه |
| 24-hour window | نافذة الـ 24 ساعة | |
| Quick-reply button | زرار رد سريع | |
| Owner / Admin / Agent / Custom role | المالك / مدير / موظف / دور مخصص | |
| Two-step sign-in | الدخول بخطوتين | "2FA" only in HQ badges |
| Timeline (order) | اللي حصل | Not "الخط الزمني" |
| Go-live (results) | بداية التشغيل | |
| Median | الوسيط | Not "المتوسط" (that is the mean) |
| Meta | Meta (Latin letters) | Not "ميتا" |
| Shopify, EasyOrders | Shopify، EasyOrders (Latin letters) | Not "شوبيفاي"، "إيزي أوردرز" |
| Guide (help) | دليل (plural أدلة); in the app's Help menu: شرح | |
| Change request | طلب تغيير | The customer tapped Change (#111). Badge: "العميل طلب تغيير"; the action: "راجع التغيير" |
| Approve and notify / Reject | وافق وبلّغ العميل / ارفض | Not "اعتمد" (that is for templates) |
| Shipment / shipping | شحنة / الشحن | "احجز شحنة" for booking with a courier |
| Courier | شركة الشحن | The person at the door is "المندوب" |
| Tracking number | رقم التتبع | |
| Picked up / In transit / Out for delivery | اتستلم من المخزن / في الطريق / خارج للتوصيل | Delivery statuses (#113) |
| Delivery attempt failed / Returned | محاولة توصيل فشلت / مرتجع | The order status "returned" stays "اترفض" |
| Shipping updates | تحديثات الشحن | The settings section |
| Review request | طلب تقييم | Answers: كويس / مقبول / وحش |
| Unhappy review | تقييم وحش | The inbox badge and the notice |
| Segment (customers) | شريحة / الشرايح | |
| Deal / Follow-up task | صفقة / مهمة (المهام) | |
| Automation / Recipe | الأتمتة / وصفة جاهزة | |
| Deposit / Payment link | العربون / لينك دفع | |
| Label (courier) | بوليصة / بوالص | Not "ملصق" |
| Delivery rescue | إنقاذ التوصيل | The action on a row: انقذها |
| Coaching notes / Checklist (quality) | ملاحظات التدريب / قايمة مراجعة | |
| AI agent (answers customers) | المساعد الذكي للعملاء | Decided 2026-12-24. Not "الوكيل الذكي". Its settings page is "المساعد الذكي" |
| AI assistant (the team's, in the inbox) | المساعد الذكي في صندوق الرسائل | |
| Plan | خطة / الخطط | Decided 2026-12-24. Not "باقة"; the orders in it: "طلبات الخطة"; over it: "زيادة عن الخطة" |
| Coming soon / Tell me | قريب / بلّغني | |
| Payments (settings page) | المدفوعات | |
| Create order (from a chat) | اعمل طلب | |
