---
title: واجهة تريك البرمجية للمطوّرين
description: اربط أنظمتك أو Zapier أو Make أو n8n بتريك بمفتاح API، وأرسل رسائل WhatsApp ورموز الدخول، واستقبل webhooks موقّعة عندما يحدث شيء.
order: 4.6
updated: 2026-12-26
---

# واجهة تريك البرمجية للمطوّرين

## نظرة سريعة

تتيح الواجهة البرمجية للمطوّرين للسيرفر الخاص بك، أو لأداة أتمتة مثل Zapier أو Make أو n8n، أن تعمل مع مساحة العمل في تريك:

- قراءة العملاء والمحادثات والطلبات وتعديلها، وقراءة القوالب والحملات والتقارير؛
- إرسال رسالة WhatsApp أو قالب معتمد إلى عميل؛
- إرسال رمز دخول لمرة واحدة على WhatsApp والتحقق من الرمز الذي يكتبه العميل؛
- استقبال webhook موقّع عندما يتغير طلب أو محادثة أو عميل أو حملة أو أتمتة؛
- عرض مكان الطلب للعميل على موقعك أنت، بدون تسجيل دخول.

مالكو مساحة العمل ومديروها فقط هم من ينشئون المفاتيح والـ webhooks. المفتاح ملك لمساحة العمل وليس للشخص الذي أنشأه، ولا
يستطيع إلا ما تسمح به صلاحياته.

تُفتح الواجهة البرمجية للمطوّرين للبائعين بشكل منفصل: تجدها بعد أن يفعّلها تريك لك. إلى ذلك الحين لا تظهر
صفحة **المطورين** في **الإعدادات** (أو تظهر مقفولة أو «قريب»)، وترد كل العناوين التالية بـ 404.

تديرها من **الإعدادات** › **المطورين**: **مفاتيح API** و**Webhooks** و**الاستهلاك** (الطلبات كل شهر لكل مفتاح).

إذا كنت تريد فقط إرسال طلبات متجرك إلى تريك، فاستخدم [واجهة المتاجر البرمجية](./custom-store-api.md) بدلًا من ذلك.

<a id="keys"></a>

## أنشئ مفتاحًا

يبدأ المفتاح بـ `trk_dev_` (حقيقي) أو `trk_test_` (بيئة التجربة: يفحص تريك كل شيء ولا يرسل شيئًا). يظهر مرة واحدة فقط،
لأن تريك يحتفظ ببصمته فقط. احفظه على السيرفر، ولا تضعه أبدًا في صفحة ويب أو تطبيق.

1. اذهب إلى **الإعدادات** › **المطورين** واختر **مفتاح جديد**.
2. اكتب **الاسم** الذي يوضح من يستخدمه، واختر **الوضع** (**فعلي** أو **تجربة**)، وإن أردت اليوم الذي **ينتهي** فيه.
3. تحت **مسموحله** علّم على ما يستطيع المفتاح فعله. تحت كل اختيار اسم صلاحيته.
4. تحت **الحدود** اترك القيم كما هي أو حدد قيمك (كما يلي).
5. اختر **اعمل المفتاح** وانسخه.

أعطِ المفتاح الصلاحيات التي يحتاجها فقط. لا تستطيع أن تعطي المفتاح إلا ما تستطيع فعله أنت في تريك، ويظل المفتاح محدودًا بما
تستطيعه أنت: إذا تغيّر دورك يفقد المفتاح ما فقدته، وإذا خرجت من مساحة العمل يتوقف (`key-suspended`). واستبدال المفتاح
يحتاج أيضًا كل صلاحياته، والمفتاح الجديد يصبح باسمك.

| الصلاحية | ما تسمح به |
|---|---|
| contacts:read | عرض العملاء وقراءتهم؛ واستقبال أحداث العملاء |
| contacts:write | إضافة عملاء وتعديل الاسم والبريد واللغة والحقول المخصصة |
| conversations:read | عرض المحادثات وقراءتها؛ واستقبال أحداث المحادثات |
| conversations:write | إسناد المحادثات وإغلاقها |
| messages:read | قراءة رسائل المحادثة؛ واستقبال الرسائل الواردة |
| messages:write | إرسال رسائل وقوالب WhatsApp |
| orders:read | عرض الطلبات وقراءتها؛ واستقبال أحداث الطلبات |
| orders:write | إنشاء طلبات وتصحيح عنوانها أو ملاحظتها وإلغاؤها |
| templates:read | عرض قوالب رسائلك |
| campaigns:read | عرض الحملات وقراءتها؛ واستقبال أحداث الحملات |
| campaigns:write | بدء حملة مسودة أنشأتها في التطبيق |
| reports:read | قراءة أرقام لوحة المتابعة وقمع الطلبات |
| otp:write | إرسال رموز الدخول والتحقق منها |
| webhooks:read | عرض اشتراكات الـ webhooks الخاصة بالمفتاح |
| webhooks:write | الاشتراك في الـ webhooks وإلغاؤه (Zapier وMake وn8n) |
| contacts.pii | رؤية أرقام الهواتف والبريد كاملة؛ بدونها تظهر مخفية (‎+2010••••5678) |

ويمكنك أيضًا أن تحدد لكل مفتاح:

- **عناوين IP المسموحة** (واحد في كل سطر، أو نطاقات مثل 203.0.113.0/24): تُرفض الطلبات من أي مكان آخر؛
- **طلبات في الدقيقة** (120 افتراضيًا، و1,200 كحد أقصى، و600 لكل مفاتيح مساحة العمل معًا) و**طلبات في الشهر** (بلا حد ما لم تحدده)؛
- اليوم الذي **ينتهي** فيه (عند إنشائه فقط؛ وتركه فارغًا يعني أنه لا ينتهي).

اختر مفتاحًا من القائمة لتغيّره. **بدّل** يعطيك مفتاحًا جديدًا بنفس الصلاحيات، ويبقي القديم شغالًا 24 ساعة حتى تنشر التغيير
بدون توقف. و**ألغي** يوقف المفتاح فورًا ويحذف الـ webhooks التي اشترك فيها.

## استدعِ الواجهة

كل طلب يحمل المفتاح في ترويسة `Authorization`. العنوان هو `https://api.trik.chat/v1/public/…`. تحقق من المفتاح بـ
`GET /v1/public/me`:

```bash
curl https://api.trik.chat/v1/public/me \
  -H "Authorization: Bearer $TRIK_API_KEY"
```

```js
const res = await fetch('https://api.trik.chat/v1/public/me', {
  headers: { Authorization: `Bearer ${process.env.TRIK_API_KEY}` },
})
console.log(await res.json()) // { data: { workspace: { id, name }, key: { prefix, mode, scopes } } }
```

```php
$res = (new GuzzleHttp\Client)->get('https://api.trik.chat/v1/public/me', [
    'headers' => ['Authorization' => 'Bearer '.getenv('TRIK_API_KEY')],
]);
echo $res->getBody();
```

القائمة الكاملة للعمليات موجودة في ملف OpenAPI على `https://api.trik.chat/v1/public/openapi.json` (بدون مفتاح). استورده في
Postman أو Insomnia.

الطلبات التي ترسل شيئًا تحتاج ترويسة `Idempotency-Key`: أي نص فريد، ونفسه عندما تعيد نفس الطلب. الإعادة بنفس المفتاح
تحصل على الرد الأول ولا ترسل شيئًا مرة أخرى.

<a id="resources"></a>

## العملاء والمحادثات والطلبات وغيرها

| العنوان | ماذا يفعل | الصلاحية |
|---|---|---|
| GET /v1/public/contacts | العملاء، الأحدث أولًا (مرشحات: phone ويحتاج contacts.pii، وblocked وupdated_since) | contacts:read |
| GET /v1/public/contacts/{id} | عميل واحد | contacts:read |
| POST /v1/public/contacts | إضافة عميل، أو إيجاده برقم هاتفه وتعديله | contacts:write |
| PATCH /v1/public/contacts/{id} | تعديل الاسم أو البريد أو اللغة أو الحقول المخصصة | contacts:write |
| GET /v1/public/conversations | المحادثات، صاحبة آخر رسالة أولًا (مرشحات: status وcontact_id وassignee_id وupdated_since) | conversations:read |
| GET /v1/public/conversations/{id}/messages | رسائل المحادثة، الأحدث أولًا | messages:read |
| POST /v1/public/conversations/{id}/assign | الإسناد لزميل يرى المحادثات، أو لا أحد | conversations:write |
| POST /v1/public/conversations/{id}/close | إغلاق محادثة | conversations:write |
| GET /v1/public/orders | الطلبات، الأحدث أولًا (مرشحات: status وsource وexternal_id وcontact_id وupdated_since) | orders:read |
| GET /v1/public/orders/{id} | طلب واحد بمنتجاته | orders:read |
| POST /v1/public/orders | إنشاء طلب (يُؤكَّد على WhatsApp مثل أي طلب) | orders:write |
| PATCH /v1/public/orders/{id} | تصحيح العنوان أو تعليمه أو تعديل الملاحظة | orders:write |
| POST /v1/public/orders/{id}/cancel | إلغاء طلب لم يُشحن بعد | orders:write |
| GET /v1/public/templates | قوالب رسائلك (`status=approved` للقوالب التي يمكنك إرسالها) | templates:read |
| GET /v1/public/campaigns | الحملات وأرقامها | campaigns:read |
| POST /v1/public/campaigns/{id}/start | بدء حملة مسودة أنشأتها في التطبيق، الآن أو في `schedule_at` | campaigns:write |
| GET /v1/public/reports/dashboard | اليوم وهذا الأسبوع وهذا الشهر | reports:read |
| GET /v1/public/reports/funnel | قمع الطلبات بين `from` و`to` | reports:read |

تصل القوائم صفحة بعد صفحة: `per_page` (حتى 100) و`meta.next_cursor` من الصفحة السابقة في `cursor`. أي طلب فيه حقل أو مرشح
لا يعرفه تريك يُرفض، حتى لا يمر خطأ كتابة دون أن تلاحظه. المبالغ بالقرش (475.00 جنيه تساوي 47500).

```bash
curl "https://api.trik.chat/v1/public/orders?status=confirmed&per_page=50" \
  -H "Authorization: Bearer $TRIK_API_KEY"
```

<a id="send-message"></a>

## أرسل رسالة WhatsApp

`POST /v1/public/messages` بصلاحية messages:write.

```bash
curl https://api.trik.chat/v1/public/messages \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Idempotency-Key: order-1001-shipped" \
  -H "Content-Type: application/json" \
  -d '{"to": "+201012345678", "type": "template",
       "template": {"name": "order_shipped", "language": "ar", "params": ["#1001", "Bosta"]}}'
```

- **النص** (`"type": "text", "text": {"body": "…"}`) يصل فقط لعميل كتب لك خلال آخر 24 ساعة. خارج هذه النافذة أرسل
  قالبًا معتمدًا.
- **القالب** يجب أن يكون معتمدًا من Meta، من فئة MARKETING أو UTILITY. القيم في `params` تملأ متغيرات القالب بالترتيب.
- تخرج الرسالة من الرقم الذي كتب له العميل آخر مرة، أو من رقمك الافتراضي. أرسل `number_id` لتختار.

يرفض تريك الإرسال إذا كان العميل محظورًا، أو إذا ألغى موافقته (التسويق يحتاج موافقته)، أو في ساعات الهدوء للتسويق (يقول
الرد متى تحاول مرة أخرى)، أو إذا وصلت ميزانية WhatsApp الشهرية إلى حد الإيقاف. الرد 202 ومعه رقم الرسالة، ثم تدخل الرسالة
الطابور مثل أي رسالة من صندوق الوارد.

<a id="one-time-codes"></a>

## أرسل رمز دخول

`POST /v1/public/otp` بصلاحية otp:write يرسل رمزًا من 6 أرقام صالحًا لمدة 10 دقائق.

```bash
curl https://api.trik.chat/v1/public/otp \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Idempotency-Key: $(uuidgen)" \
  -H "Content-Type: application/json" \
  -d '{"to": "+201012345678", "template": {"name": "login_code", "language": "ar"}, "sms_fallback": true}'
```

على WhatsApp يُرسل الرمز من خلال قالب معتمد من فئة AUTHENTICATION (أنشئه أولًا من مكتبة القوالب). ليس لدى
تريك مزوّد SMS بعد: `"channel": "sms"` يرد بـ 409 `sms-unavailable`، و`"sms_fallback": true` مقبول لكنه لا يغيّر شيئًا. احتفظ بالـ
`id` من الرد، ثم تحقق مما كتبه العميل:

```bash
curl https://api.trik.chat/v1/public/otp/$CODE_ID/verify \
  -H "Authorization: Bearer $TRIK_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"code": "482913"}'
```

يمكن التحقق من الرمز 5 مرات، ويُستخدم مرة واحدة. الهاتف الواحد يحصل على رمز واحد كل 30 ثانية على الأكثر، و5 رموز في الساعة.
لا يحفظ تريك الرمز نفسه ولا يكتبه في السجلات أبدًا: سجل الرسائل يعرض نقاطًا. ومع مفتاح `trk_test_` لا يُرسل شيء ويكون الرمز
دائمًا 000000.

<a id="webhooks"></a>

## استقبل الـ webhooks

اشتراك الـ webhook يرسل طلب POST موقّعًا إلى عنوان https الخاص بك عندما يحدث حدث. من **الإعدادات** › **المطورين** اختر
**ضيف عنوان**، واكتب **الرابط**، وعلّم على **الأحداث**، ثم اختر **ضيف العنوان**. انسخ مفتاح التوقيع: يظهر مرة واحدة فقط.
لمساحة العمل 20 عنوانًا على الأكثر. وتستطيع الأداة أن تشترك بنفسها بمفتاحها (راجع Zapier وMake وn8n بالأسفل)، فيظهر عنوانها
في القائمة نفسها. الأحداث:

| الحدث | متى |
|---|---|
| order.created وorder.updated وorder.status_changed وorder.address_fixed وorder.delivery_changed | يصل طلب أو يتغير |
| conversation.opened وconversation.assigned وconversation.closed | تبدأ محادثة أو تُفتح من جديد أو تُسند أو تُغلق |
| message.received | يكتب عميل |
| contact.created وcontact.updated | عميل جديد، أو تغيير في عميل (الاسم، الحظر، العلامة) |
| campaign.started وcampaign.completed وcampaign.failed وcampaign.cancelled | تقدّم الحملة |
| automation.run_completed وautomation.run_failed | انتهت أتمتة لعميل |

يمكنك الاشتراك في مجموعة كاملة (`order.*`) أو في كل شيء (`*`). كل طلب يحمل ثلاث ترويسات: `Trik-Webhook-Id` (رقم الحدث،
وهو نفسه عند الإعادة: تجاهل رقمًا عالجته من قبل)، و`Trik-Webhook-Timestamp`، و
`Trik-Signature: v1=<HMAC-SHA256 لـ "<timestamp>.<body>" بالسر الخاص بك>`. تحقق من التوقيع وارفض التوقيتات الأقدم من 5
دقائق:

```js
import crypto from 'node:crypto'

function verify(rawBody, headers, secret) {
  const ts = headers['trik-webhook-timestamp']
  if (Math.abs(Date.now() / 1000 - Number(ts)) > 300) return false
  const expected = 'v1=' + crypto.createHmac('sha256', secret).update(`${ts}.${rawBody}`).digest('hex')
  const given = headers['trik-signature'] ?? ''
  return given.length === expected.length && crypto.timingSafeEqual(Buffer.from(given), Buffer.from(expected))
}
```

```php
function trik_verify(string $rawBody, string $ts, string $signature, string $secret): bool
{
    if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
        return false;
    }

    return hash_equals('v1='.hash_hmac('sha256', $ts.'.'.$rawBody, $secret), $signature);
}
```

رد بأي حالة 2xx خلال 10 ثوانٍ. أي رد آخر يُعاد بعد دقيقة، ثم 5 دقائق، ثم 30 دقيقة، ثم ساعتين، ثم 6 ساعات، ثم 12 ساعة. تصل الأحداث خلال ثوانٍ وبترتيب حدوثها. إذا لم يرد السيرفر، أو رد بأنه غير متاح الآن (429 أو 502 أو 503 أو 504)، ينتظر تريك دقيقة قبل أن يحاول مرة أخرى، وتنتظر معه الأحداث التالية. الحدث الذي فشل مرتين قد يصل بعد أحداث أحدث منه، و`created_at` يوضح وقت حدوث كل واحد. تريك
لا يتبع التحويلات أبدًا، ولا يرسل إلا إلى عناوين https عامة على المنفذ 443. كل محاولة تظهر في **سجل الإرسال** الخاص بالعنوان لمدة
30 يومًا (اختر العنوان من القائمة)، ومنه تستطيع إعادة إرسال حدث. و**ابعت تجربة** ترسل تجربة، و**مفتاح جديد** في لوحة العنوان
يستبدل مفتاح التوقيع فورًا. الاشتراك الذي يظل يفشل 3 أيام (10 مرات متتالية) يتوقف، ويصل بريد إلى
مالكي مساحة العمل؛ شغّله مرة أخرى من القائمة بعد إصلاح السيرفر.

<a id="zapier-make-n8n"></a>

## Zapier وMake وn8n

لا يوجد تطبيق لتريك في أدلة Zapier أو Make بعد. لكن يمكنك ربطها بمفتاح لديه webhooks:write والصلاحية التي تقرأ الأحداث
التي تريدها:

- **Zapier**: في الـ Zap استخدم Webhooks by Zapier › Catch Hook وانسخ عنوانه. ثم اشترك بهذا العنوان مرة واحدة:
  `POST /v1/public/hooks` مع `{"target_url": "<العنوان>", "event": "order.created"}`. ولكي تنفذ شيئًا في تريك من الـ Zap،
  استخدم Webhooks by Zapier › POST إلى `/v1/public/messages` مع ترويستي `Authorization` و`Idempotency-Key`.
- **Make**: أضف وحدة Webhooks › Custom webhook، وانسخ عنوانها واشترك به بنفس الطريقة. واستخدم وحدة HTTP › Make a request
  لاستدعاء الواجهة.
- **n8n**: أضف عقدة Webhook (POST)، وانسخ عنوان الإنتاج واشترك به بنفس الطريقة. واستخدم عقدة HTTP Request مع بيانات اعتماد
  من نوع Header Auth (`Authorization: Bearer trk_dev_…`) لاستدعاء الواجهة.

رد الاشتراك يحتوي على سر التوقيع الخاص به؛ تحقق من التوقيعات كما في الأعلى إذا سمحت الأداة بذلك. `GET /v1/public/hooks`
يعرض اشتراكات المفتاح، و`DELETE /v1/public/hooks/<id>` يحذف واحدًا. لكل حدث `id` فريد: استخدمه لتتجاهل التكرار.

إذا كانت الأداة لا تستطيع استقبال webhooks، فاسأل بشكل دوري بدلًا من ذلك: اطلب `GET /v1/public/orders?updated_since=<آخر
مرة سألت فيها>` (أو العملاء أو المحادثات) كل بضع دقائق، وتجاهل أي `id` رأيته من قبل.

<a id="order-tracking"></a>

## تتبع الطلب على موقعك

كل طلب في الواجهة وفي الـ webhooks له `tracking_token`. والطلب `GET https://api.trik.chat/v1/track/<tracking_token>`
يرد بما يعرفه العميل أصلًا: رقم الطلب وحالته ومكان الشحنة والمنتجات والإجمالي. لا يحتوي أبدًا على الهاتف أو الاسم أو
العنوان. أي موقع يستطيع قراءته بدون مفتاح، فتستطيع عرضه في صفحة تتبع الطلبات على موقعك.

## الحدود والأخطاء

تصل الأخطاء بصيغة `application/problem+json` مع `code` لا يتغير:

| الحالة | الرمز | ماذا تفعل |
|---|---|---|
| 401 | invalid-api-key | المفتاح غير موجود أو خطأ أو ملغى أو انتهت مدته. |
| 403 | ip-not-allowed | الطلب جاء من عنوان خارج قائمة العناوين المسموح بها للمفتاح. |
| 403 | insufficient-scope | المفتاح لا يستطيع هذا: أضف الصلاحية (الرد يذكر اسمها). |
| 403 | pii-required | البحث عن العملاء برقم الهاتف يحتاج صلاحية contacts.pii. |
| 403 | key-suspended | العضو الذي أنشأ المفتاح خرج من مساحة العمل: أنشئ مفتاحًا جديدًا. |
| 404 | | الواجهة (أو الجزء الذي تطلبه من تريك، مثل الحملات أو التقارير) غير مفعّلة لمساحة العمل، أو الشيء المطلوب ليس فيها. |
| 409 | window-closed وopted-out وquiet-hours وmessage-budget-reached وcontact-blocked | تريك لن يرسل هذه الرسالة: راجع «أرسل رسالة WhatsApp». |
| 409 | sms-unavailable | الرموز لا تُرسل برسالة SMS بعد: أرسل هذا الرمز على WhatsApp. |
| 422 | unknown-fields وinvalid-phone وcode-incorrect | الطلب فيه خطأ: `errors` أو `detail` يوضح ما هو. |
| 429 | rate-limited وmonthly-quota-exceeded وotp-too-soon وotp-phone-limit | طلبات كثيرة: انتظر عدد الثواني في `Retry-After`. |

كل رد يحمل `X-RateLimit-Limit` و`X-RateLimit-Remaining`. وردود مفاتيح بيئة التجربة تحمل `Trik-Sandbox: true`.

## مشاكل شائعة وحلولها

### كل الطلبات ترد بـ 404

الواجهة البرمجية للمطوّرين غير مفعّلة لمساحة عملك بعد. تواصل مع دعم تريك.

### القالب يرد بـ «template-not-approved»

اسم القالب أو لغته لا يطابقان قالبًا معتمدًا. الأسماء بحروف صغيرة وشرطة سفلية (`order_shipped`)، واللغة هي التي اخترتها في
Meta (`ar` أو `en`).

### الـ webhook توقف

عنوانك ظل يفشل 3 أيام. أصلح السيرفر، وشغّل الاشتراك مرة أخرى، وأعد إرسال الأحداث الفاشلة من سجل الإرسال.

## أدلة ذات صلة

- [واجهة المتاجر البرمجية](./custom-store-api.md)
- [قوالب الرسائل ونافذة الـ 24 ساعة](./message-templates.md)
- [الحملات والموافقة](./campaigns.md)
- [تكاليف WhatsApp والميزانية](./costs-and-budget.md)
