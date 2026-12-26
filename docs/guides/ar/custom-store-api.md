---
title: واجهة المتاجر البرمجية للمطوّرين
description: اربط متجرًا بنيته بنفسك: أرسل الطلبات والمنتجات والعملاء والسلال المتروكة إلى تريك بمفتاح API، واستقبل webhooks موقّعة عندما تتغير الطلبات.
order: 4.5
updated: 2026-12-24
---

# واجهة المتاجر البرمجية للمطوّرين

## نظرة سريعة

إذا لم يكن متجرك على Shopify أو EasyOrders أو WooCommerce، يستطيع السيرفر الخاص بك إرسال طلباته إلى تريك. يؤكدها تريك على
WhatsApp مثل أي طلب آخر، ويبلّغ السيرفر بما حدث عن طريق الـ webhooks.

أولًا ينشئ أحد من لديه صلاحية **الإعدادات** › **المتاجر** المتجر ومفتاحًا له (راجع [ربط المتجر](./connect-store.md)):

1. **الإعدادات** › **المتاجر** › **متجرك الخاص**: اكتب **اسم المتجر** واختر **اعمل المتجر**.
2. تفتح صفحة **مفاتيح API والـ webhooks** لهذا المتجر (ولاحقًا: اختر المتجر من القائمة ثم
   **مفاتيح API والـ webhooks**). اختر **مفتاح جديد**، وسمّه، واختر ما يستطيع المفتاح فعله، ثم **اعمل**:

| الصلاحية | ما تسمح به |
|---|---|
| orders:write | إرسال الطلبات الجديدة والمعدّلة |
| orders:read | قراءة حالة الطلب في تريك |
| products:write | إرسال المنتجات |
| customers:write | إرسال العملاء |
| carts:write | إرسال السلال المتروكة |
| pages:read | عرض الطلبات والأرقام في صفحة تريك داخل متجرك |
| pages:write | تغيير الإعدادات والإرسال من صفحة تريك داخل متجرك |

3. انسخ المفتاح (يبدأ بـ trk_live_). يظهر مرة واحدة فقط، لأن تريك يحتفظ ببصمته فقط. احفظه على السيرفر، ولا تضعه أبدًا في
   صفحة ويب أو تطبيق.

تُفتح واجهة المتاجر للبائعين على حدة. إلى أن تُفعَّل لمساحة عملك لا يظهر **متجرك الخاص** وترد الواجهة بـ 404.

## أرسل طلبًا

كل طلب يحمل المفتاح: `Authorization: Bearer trk_live_…`. المبالغ أرقام صحيحة بأصغر وحدة (بالقرش: 475.00 جنيه تُكتب
47500). ويمكن كتابة رقم الموبايل كما كتبه العميل.

```bash
curl https://api.trik.chat/v1/store-api/orders \
  -H "Authorization: Bearer $TRIK_KEY" \
  -H "Idempotency-Key: order-1001-v1" \
  -H "Content-Type: application/json" \
  -d '{
    "external_id": "1001",
    "number": "1001",
    "customer": { "phone": "01012345678", "name": "منى عادل" },
    "address": { "line": "12 شارع التحرير، الدقي", "governorate": "GZ" },
    "items": [ { "title": "فستان كتان", "quantity": 2, "unit_price": 47500, "sku": "LD-01" } ],
    "shipping": 6000,
    "payment_method": "cod",
    "updated_at": "2026-12-15T10:00:00Z"
  }'
```

يرد تريك بـ 201 ومعه الطلب (معرّفه في تريك `id` و`status` و`result: recorded`). القواعد:

- **external_id** هو رقم الطلب عندك (حتى 50 حرفًا من الحروف والأرقام و`. _ : -`). إرسال الرقم نفسه مرة أخرى يحدّث الطلب،
  بشرط أن يكون `updated_at` أحدث من آخر نسخة طبّقها تريك؛ والنسخة الأقدم ترد بـ 200 و`result: stale` ولا تغيّر شيئًا.
- **Idempotency-Key** مطلوب. إعادة المحاولة بالمفتاح نفسه والمحتوى نفسه تُرجع الرد نفسه (مع الهيدر
  `Idempotent-Replayed: true`) ولا تسجّل شيئًا مرتين. والمفتاح نفسه بمحتوى مختلف يُرفض (422 `idempotency-key-reused`).
  يتذكر تريك المفاتيح 24 ساعة.
- **status** اختياري، وهو لما حدث في متجرك فقط: `cancelled` أو `shipped` أو `delivered` أو `returned`. تريك هو من يؤكد
  الطلبات.
- **governorate** هو الكود (C للقاهرة، GZ للجيزة، ALX للإسكندرية…) أو الاسم بالعربية أو الإنجليزية.
- الحقول التي لا يعرفها تريك تُرفض (422)، حتى لا يمر خطأ كتابة دون أن تلاحظه.

## اقرأ طلبًا

```bash
curl https://api.trik.chat/v1/store-api/orders/1001 -H "Authorization: Bearer $TRIK_KEY"
```

يحتوي الرد على `status` الطلب في تريك (new وconfirming وconfirmed وready_to_ship وshipped وdelivered وreturned
وcancelled…)، وحالة التوصيل، ورقم الشحنة، والعنوان كما هو في تريك (بعد التصحيح إذا صححه العميل). استخدمه إذا لم تستطع
استقبال الـ webhooks، فالـ webhooks أفضل.

## أرسل المنتجات والعملاء والسلال المتروكة

حتى 100 في كل طلب. لكل عنصر `external_id` الخاص بك، وإرساله مرة أخرى يحدّثه إذا كان `updated_at` أحدث.

```bash
curl https://api.trik.chat/v1/store-api/products \
  -H "Authorization: Bearer $TRIK_KEY" -H "Content-Type: application/json" \
  -d '{ "products": [ { "external_id": "P1", "title": "فستان كتان", "price": 47500, "stock": 4, "updated_at": "2026-12-15T10:00:00Z" } ] }'

curl https://api.trik.chat/v1/store-api/carts \
  -H "Authorization: Bearer $TRIK_KEY" -H "Content-Type: application/json" \
  -d '{ "carts": [ { "external_id": "cart-77", "phone": "01012345678", "total": 47500,
        "items": [ { "title": "فستان كتان", "quantity": 1 } ],
        "recovery_url": "https://example.com/cart/77", "updated_at": "2026-12-15T10:00:00Z" } ] }'
```

`POST /v1/store-api/customers` يأخذ `{ "customers": [ … ] }` بالطريقة نفسها. عندما تتحول السلة إلى طلب، أرسلها مرة أخرى
مع `"completed": true`. يعدّ الرد ما وصل وما طُبّق وما تجاهله تريك لأنه أقدم (`stale`).

<a id="webhooks"></a>

## استقبل الـ webhooks

من صفحة **مفاتيح API والـ webhooks** اختر **ضيف عنوان**، والصق عنوان https على السيرفر الخاص بك، واختر الأحداث، ثم
**اعمل**. للمتجر الواحد 5 عناوين على الأكثر.

| الحدث | متى |
|---|---|
| order.created | وصل طلب إلى تريك (ومنها الطلبات التي أرسلتها أنت: يحمل معرّف تريك) |
| order.status_changed | أكّد تريك طلبًا أو ألغاه أو نقله (مع `previous_status`) |
| order.address_fixed | صُحّح العنوان في تريك |
| order.items_changed | تغيّرت المنتجات أو الكميات أو مصاريف التوصيل أو الخصم في تريك مع العميل |
| order.payment_changed | دفع العميل عربونًا أو دفع أونلاين عبر تريك: المطلوب تحصيله أقل |
| order.delivery_changed | أين الشحنة |

في `data.order` الطلب كما هو الآن، مثل رد `GET /v1/store-api/orders/{external_id}`: معه `items` و`total` و`amount_paid`
و`amount_to_collect`، وهو ما تطلبه شركة الشحن عند التسليم. إذا لم يستقبل أي عنوان حدثي المنتجات والدفع، يقول سجل الطلب في
تريك إن متجرك لم يُبلَّغ.

يحتفظ تريك بالمنتجات الجديدة حتى يرسل متجرك الطلب بالمنتجات والإجمالي نفسيهما: أي تحديث بالمنتجات القديمة لا يعيدها.

انسخ مفتاح التوقيع (whsec_…)، فهو يظهر مرة واحدة فقط. كل إرسال هو POST بمحتوى JSON وثلاثة هيدرات:

- `Trik-Webhook-Id`: معرّف الحدث. إعادة المحاولة أو إعادة الإرسال تحمل المعرّف نفسه، فتجاهل أي معرّف عالجته من قبل.
- `Trik-Webhook-Timestamp`: عدد الثواني منذ 1970.
- `Trik-Signature`: ‏`v1=` ثم HMAC-SHA256 بصيغة hex لـ `<timestamp>.<raw body>` بمفتاحك.

تحقق من كل إرسال قبل أن تثق به، وارفض التوقيتات الأقدم من 5 دقائق:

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
$ts = $_SERVER['HTTP_TRIK_WEBHOOK_TIMESTAMP'] ?? '';
$expected = 'v1='.hash_hmac('sha256', $ts.'.'.file_get_contents('php://input'), $secret);
$ok = abs(time() - (int) $ts) <= 300 && hash_equals($expected, $_SERVER['HTTP_TRIK_SIGNATURE'] ?? '');
```

رد بأي 2xx خلال 10 ثوانٍ. أي رد آخر (خطأ، أو انتهاء المهلة، أو تحويل: تريك لا يتبع التحويلات أبدًا) يُعاد بعد دقيقة، ثم 5
دقائق، ثم 30 دقيقة، ثم ساعتين، ثم 6 ساعات، ثم 12 ساعة، ثم يُسجَّل فاشلًا. **سجل الإرسال** يعرض كل محاولة ورد السيرفر عليها،
و**ابعت تاني** يعيد إرسال رسالة، و**ابعت تجربة** يرسل حدث `ping`، و**مفتاح توقيع جديد** يستبدل المفتاح فورًا.

## الحدود والأخطاء

الأخطاء بصيغة JSON ‏(`application/problem+json`) ولها `code` ثابت:

| الرد | الكود | المعنى |
|---|---|---|
| 401 | invalid-api-key | المفتاح غير موجود أو مكتوب خطأ أو أُلغي أو انتهى. |
| 403 | insufficient-scope | المفتاح لا يملك هذه الصلاحية: أنشئ مفتاحًا بها. |
| 404 | | واجهة المتاجر غير مفعّلة لمساحة العمل، أو الطلب ليس من هذا المتجر. |
| 409 | orders-through-platform | المتاجر الخاصة فقط ترسل الطلبات هنا (مفتاح WooCommerce يرسل السلال فقط). |
| 422 | validation-failed | المحتوى خطأ، و`errors` يذكر الحقل. |
| 422 | invalid-order | لا يستطيع تريك قبول الطلب، مثل رقم موبايل لا يمكن مراسلته: `reason` و`detail` يذكران السبب. |
| 422 | idempotency-key-reused | المفتاح **Idempotency-Key** نفسه وصل بمحتوى مختلف. |
| 429 | rate-limited | أكثر من 300 طلب في الدقيقة للمفتاح (600 لمساحة العمل)، أو مفاتيح خاطئة كثيرة من عنوانك. انتظر عدد الثواني في `Retry-After`. |
| 429 | idempotency-budget-exceeded | أرسلت مساحة العمل هذه الساعة طلبات أكثر مما يحتفظ تريك بردوده لإعادة المحاولة، ولم يُسجَّل الطلب. أرسله مرة أخرى بعد عدد الثواني في `Retry-After`. |

**بدّل** يعطيك مفتاحًا جديدًا ويُبقي القديم شغالًا 24 ساعة، لتركّب الجديد دون توقف. و**الغي المفتاح** يوقفه فورًا.

## مشاكل شائعة وحلولها

### كل الطلبات ترد بـ 401

تأكد أن الهيدر بالضبط `Authorization: Bearer trk_live_…` دون علامات تنصيص أو مسافات داخل المفتاح. المفتاح الملغي، أو
المفتاح القديم بعد مرور 24 ساعة على **بدّل**، لا يعمل.

### سجل الإرسال يقول «السيرفر بتاعك رد بتحويل؛ تريك مش بيتبع التحويلات.»

استخدم العنوان النهائي (مع www أو بدونها، وبـ https) كعنوان الاستقبال.

### الطلبات تصل مرتين

أرسل `external_id` نفسه للطلب نفسه، فيحدّثه تريك بدل إضافة طلب جديد.

## أدلة ذات صلة

- [ربط المتجر](./connect-store.md)
- [واجهة تريك البرمجية للمطوّرين](./developer-api.md)
- [الطلبات](./orders.md)
- [قواعد التأكيد](./confirmation-rules.md)
