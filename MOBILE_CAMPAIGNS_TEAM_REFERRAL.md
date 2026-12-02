# الحملات والفريق وادعُ صديقاً — نقاط تطبيق الجوال

ثلاثة أقسام كانت في الويب وحده (أو غير موجودة أصلاً):

- **الحملات**: 12 نقطة.
- **الفريق**: 7 نقاط.
- **ادعُ صديقاً**: نقطتان، وهي للتطبيق وحده ولا شاشة لها في لوحة التحكم.

كلها تحت `/api/v1`، وبالتوثيق والغلاف والترقيم نفسها الموصوفة في [`MOBILE_NEW_ENDPOINTS.md`](MOBILE_NEW_ENDPOINTS.md#المشترك-بين-كل-النقاط):

```
Authorization: Bearer <sanctum token>
Accept: application/json
Accept-Language: ar        // أو en — لغة الرسائل والأخطاء
```

وللتجربة على localhost: **Postman collection** جاهزة. التفاصيل في [قسم الاختبار](#الاختبار).

> **جديد (2026-12-01): ملف القالب جاهز في ترويسة الوسائط، بلا رفع.**
>
> إضافة؛ النسخة المنشورة تعمل كما هي:
> - معامل ترويسة الوسائط في [`GET /campaigns/templates/{uuid}`](#get-campaignstemplatesuuid) صار فيه `template_media`: `{ "available": true, "url": "https://…" }`.
> - حين `available = true` اجعل ملف القالب هو المختار من البداية (كالويب)، واعرض `url` معاينةً، واترك للمستخدم الرفع أو ملفاً سابقاً.
> - لإرساله: `selection: "template"` بلا `value`. الخادم ينسخ الملف من القالب ويرسل نسخته.
> - حين `available = false` لا ملف للقالب: الرفع أو ملف سابق كما كان.
> - `selection` في الردّ ما زال `upload`، و`example_url` كما هو.
>
> **جديد (2026-11-22): حقول جهة الاتصال المخصّصة في قائمة «ديناميكي».**
>
> إضافة؛ النسخة المنشورة تعمل كما هي:
> - `dynamic_fields` في [`GET /campaigns/options`](#get-campaignsoptions) و[`GET /campaigns/templates/{uuid}`](#get-campaignstemplatesuuid) تلحق بها حقول المنشأة (إعدادات جهات الاتصال) بعد الخمسة الأساسية، بترتيب الإعدادات: `{ "id": "field:عدد الطلبات", "label": "عدد الطلبات" }`.
> - أرسل `id` كما هو في `value`، كأيّ عنصر آخر. لا تبنِه في التطبيق من اسم الحقل؛ خذه من القائمة.
> - جهة اتصال بلا قيمة في الحقل تصلها «-».
> - `dynamic_values` (النسخ القديمة) لم تتغيّر: الخمسة الأساسية وحدها.
> - `POST /campaigns` يرفض حقلاً حُذف أو لا تملكه المنشأة برسالة في `errors` (مثلاً `body.parameters.0.value`)، وقواعد الطول والرابط صارت للقيمة الثابتة وحدها (انظر [قواعد الأزرار](#get-campaignstemplatesuuid)).
>
> **جديد (2026-11-22): «إرسال إلى» صار وضعين — مجموعة، أو جهات اتصال محددة.**
>
> كل التغييرات إضافية؛ النسخة المنشورة من التطبيق تعمل كما هي:
> - `POST /campaigns` يقبل `audience` و`contact_uuids`. بلا `audience` يبقى الطلب القديم (`contacts` = `all` أو uuid مجموعة) كما هو. [التفاصيل](#post-campaigns).
> - نقطتان جديدتان لشاشة الاختيار: [`GET /campaigns/recipients`](#get-campaignsrecipients) و[`GET /campaigns/recipients/ids`](#get-campaignsrecipientsids).
> - `GET /campaigns/options` يضيف `max_selected_contacts`.
> - `audience.type` في القائمة والتفاصيل قد يصل `contacts` (ومعه `contacts_count`). **النسخة الحالية من التطبيق تستقبله من حملات الويب أيضاً**، فيجب ألّا تسقط الشاشة مع نوع لا تعرفه.
> - لوحة التحكم أزالت «كل جهات الاتصال» من وضع المجموعة. يُستحسن أن يفعل التطبيق مثلها؛ الخادم ما زال يقبل `all` للنسخ القديمة.
>
> **جديد (2026-11-24): حملات Telegram والبريد، وحدود شهرية.**
>
> كل التغييرات إضافية؛ النسخة المنشورة من التطبيق تعمل كما هي (بلا `channel` = حملة واتساب بقالب).
> - `POST /campaigns` يقبل `channel` = `telegram` (`message_text` أو `channel_template`، ومرفق `message_media` اختياري) أو `email` (`subject` + `message_text` أو `channel_template`). القوالب المحفوظة لهما في `/channel-templates/{telegram|email}`.
> - `GET /campaigns/options?channel=` يعدّ الجمهور على تلك القناة، ويضيف `audience_channel` و`campaign_channels`.
> - `GET /campaigns/{uuid}` يضيف `message` (نصّ حملة القناة وموضوعها ومرفقها).
> - حدّا الحملات والرسائل **شهريان** من تاريخ الدفع: `limits` في `options` يضيف `period: "monthly"` و`resets_at`.
> - حملةٌ أكبر من المتبقّي من رسائل الشهر، بعد الحملات التي تنتظر الإرسال في الشهر نفسه، تُرفض عند الإنشاء (`400`، الخطأ على `contacts` أو `contact_uuids`)، و«إعادة إرسال الفاشل» كذلك (`422`). وإن نفد الحدّ أثناء الإرسال يفشل الباقي برمز `message_limit_reached` ويُعاد يدوياً حين يتّسع الحدّ.
> - كل ذلك بأمثلة حقيقية في [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md).

---

## الصلاحيات

| القسم | `owner` | `manager` | `agent` |
|---|---|---|---|
| الحملات | كل شيء | كل شيء | كل شيء (كالويب) |
| الفريق | كل شيء | كل شيء | **403** على كل النقاط |
| ادعُ صديقاً | ✓ | ✓ | ✓ (الرابط شخصي) |

**قيود إضافية:**
- إنشاء حملة وإعادة إرسال فاشلها يحتاجان اشتراكاً فعّالاً.
- الحملات محكومة بـ `campaign_limit` (شهري من تاريخ الدفع)، والدعوة واستعادة عضو محكومتان بـ `team_limit`.
- عند بلوغ الحدّ يصل الخطأ برسالة مترجمة جاهزة للعرض.

---

## 1) الحملات

```
GET    /api/v1/campaigns                       القائمة
GET    /api/v1/campaigns/options               ما يحتاجه نموذج الإنشاء
GET    /api/v1/campaigns/templates/{uuid}      هيكل معاملات القالب
GET    /api/v1/campaigns/media-history?type=   ملفات الترويسة السابقة
DELETE /api/v1/campaigns/media-history/{uuid}
GET    /api/v1/campaigns/recipients            بحث «جهات اتصال محددة» (صفحة صفحة)
GET    /api/v1/campaigns/recipients/ids        «تحديد كل النتائج»
POST   /api/v1/campaigns                       إنشاء
GET    /api/v1/campaigns/{uuid}                التفاصيل
GET    /api/v1/campaigns/{uuid}/logs           المستلمون وحالة كل رسالة
POST   /api/v1/campaigns/{uuid}/resend-failed  إعادة إرسال الفاشل
DELETE /api/v1/campaigns/{uuid}                حذف
```

### تسلسل شاشة الإنشاء

1. `GET /campaigns/options` لعرض القوالب والمجموعات.
2. يختار المستخدم قالباً، فتنادي `GET /campaigns/templates/{uuid}` وتحصل على هيكل جاهز.
3. يملأ المستخدم القيم.
4. «إرسال إلى»: **مجموعة** (من `contact_groups`)، أو **جهات اتصال محددة** (بحث `GET /campaigns/recipients` واختيار).
5. `POST /campaigns` بالهيكل نفسه.

### `GET /campaigns/options`

```jsonc
{
  "templates": [
    { "uuid": "…", "name": "welcome_offer", "language": "ar", "category": "MARKETING", "header_format": "TEXT" }
  ],
  "contact_groups": [ { "uuid": "…", "name": "VIP", "contacts_count": 120 } ],
  "all_contacts_count": 5400,
  "max_selected_contacts": 5000,   // جديد (إضافة)
  "dynamic_values": ["first name", "last name", "name", "phone", "email"],
  "dynamic_fields": [
    { "id": "first name", "label": "الاسم الأول لجهة الاتصال" },
    { "id": "last name",  "label": "اسم عائلة جهة الاتصال" },
    { "id": "name",       "label": "الاسم الكامل لجهة الاتصال" },
    { "id": "phone",      "label": "هاتف جهة الاتصال" },
    { "id": "email",      "label": "بريد جهة الاتصال" },
    { "id": "field:عدد الطلبات", "label": "عدد الطلبات" }   // حقل أضافته المنشأة (إضافة)
  ],
  "timezone": "Asia/Riyadh",
  "now": "2026-11-05 14:20",
  "limits": { "campaign_limit": 10, "used": 3, "remaining": 7, "period": "monthly", "resets_at": "2026-12-15T10:30:00+03:00" },   // period وresets_at جديدان
  "subscription_active": true
}
```

**ملاحظات على الحقول:**
- **القوالب** المعتمدة (`APPROVED`) فقط. قيمة `header_format` واحدة من: `TEXT` | `IMAGE` | `VIDEO` | `DOCUMENT` | `null`.
- **`contacts_count`** هو عدد من سيصلهم فعلاً: يستثني المحذوفين ومن أوقفوا الرسائل التسويقية.
- **`campaign_limit`**: القيمة `null` تعني بلا حدّ. الحدّ **شهري** من تاريخ الدفع: `used` حملات الشهر الحالي، و`resets_at` موعد التصفير (`null` حين لا يبقى الاشتراك سارياً حتى موعده).
- **`max_selected_contacts`** (إضافة): أقصى عدد في «جهات اتصال محددة». يُقرأ من هنا ولا يُكتب في التطبيق؛ للجمهور الأكبر تُستعمل مجموعة.
- **`now`** هو وقت المنشأة الحالي. استعمله لتحديد أقلّ قيمة يقبلها حقل وقت الجدولة.
- **`dynamic_fields`** خيارات قائمة «ديناميكي». اعرض `label`، وأرسل `id` كما هو في `value`. يصل `label` بلغة `Accept-Language` (`ar`/`en`)، فلا تترجمه في التطبيق.
  - بعد الخمسة الأساسية تأتي حقول جهة الاتصال التي أضافتها المنشأة، `id` بالشكل `field:<اسم الحقل>` و`label` اسم الحقل كما كتبه التاجر. القائمة تتغيّر بتغيّر الإعدادات، فلا تحفظها في التطبيق بين الجلسات.
  - جهة اتصال بلا قيمة في الحقل تصلها «-» (Meta ترفض المتغيّر الفارغ).
- **`dynamic_values`** القائمة القديمة نفسها بلا عناوين. باقية للنسخ القديمة من التطبيق فقط؛ لا تبنِ عليها شيئاً جديداً.

### `GET /campaigns/templates/{uuid}`

```jsonc
{
  "template": { "uuid": "…", "name": "welcome_offer", "language": "ar", "category": "MARKETING", "status": "APPROVED" },
  "parameters": {
    "header": { "format": "TEXT", "text": "عرض {{1}}",
                "parameters": [ { "type": "text", "selection": "static", "value": "الصيف" } ] },
    "body":   { "text": "مرحباً {{1}}، خصم {{2}}",
                "parameters": [ { "type": "text", "selection": "static", "value": "سارة" },
                                { "type": "text", "selection": "static", "value": "20%" } ] },
    "footer": { "text": "منجز" },
    "buttons": [
      { "type": "QUICK_REPLY", "text": "إيقاف", "value": null, "parameters": [ { "type": "static", "value": null } ], "location_request": false },
      { "type": "URL", "text": "تسوّق", "value": "https://shop.test/{{1}}",
        "parameters": [ { "type": "static", "value": "https://shop.test/summer" } ], "location_request": false }
    ]
  },
  "dynamic_values": ["first name", "last name", "name", "phone", "email"],
  "dynamic_fields": [
    { "id": "first name", "label": "الاسم الأول لجهة الاتصال" },
    { "id": "last name",  "label": "اسم عائلة جهة الاتصال" },
    { "id": "name",       "label": "الاسم الكامل لجهة الاتصال" },
    { "id": "phone",      "label": "هاتف جهة الاتصال" },
    { "id": "email",      "label": "بريد جهة الاتصال" },
    { "id": "field:عدد الطلبات", "label": "عدد الطلبات" }   // حقل أضافته المنشأة (إضافة)
  ]
}
```

القيم المبدئية أمثلةٌ من Meta، فاعرضها placeholder ليغيّرها المستخدم. وهذا ما يملؤه التطبيق:

| الموضع | المفتاح | القيم |
|---|---|---|
| `header` نصّية، `body` | `selection` | `static` يعني أن `value` نصّ يكتبه المستخدم. `dynamic` يعني أن `value` هي `id` أحد عناصر `dynamic_fields` (مثل `first name`) وتُملأ من بيانات كل جهة اتصال |
| `buttons[].parameters` | `type` | `static` أو `dynamic`، بالمعنى نفسه |
| ترويسة وسائط | `selection` | `template` (ملف القالب نفسه بلا `value`، حين `template_media.available`)، أو `upload` (ملف في الطلب نفسه)، أو `history` (قيمة `value` = uuid من media-history)، أو `default` (قيمة `value` = رابط مباشر) |

**قواعد الأزرار:**
- أرسل **كل** أزرار القالب بترتيبها، حتى ما ليس له معاملات: Meta تعرف الزر برقم موضعه.
- معامل `QUICK_REPLY` مطلوب، وطوله حتى 25 حرفاً — **إلا زرّ «طلب الموقع»**.
- `buttons[].location_request = true` (جديد): زرّ «مشاركة الموقع» الذي أضافه التاجر في القالب. لا تطلب له قيمة؛ اعرض بدلها «يُرسَل تلقائياً». أرسل الزرّ في مكانه كبقية الأزرار، وقيمته فارغة أو أيّاً كانت: الخادم يضع له قيمته عند الإرسال، وحين يضغطه العميل يُرسل له طلب الموقع تلقائياً. النسخ القديمة التي ترسل قيمةً له لا تنكسر.
- معامل `COPY_CODE` حتى 15 حرفاً.
- معامل `URL` يجب أن يكون رابطاً صحيحاً.
- القواعد الثلاث (ومعها حدّ 60 حرفاً للترويسة النصّية) للقيمة **الثابتة** وحدها. المعامل الديناميكي (`type`/`selection` = `dynamic`) يُقبل إن كان `id` من `dynamic_fields`، وإلا رُفض برسالة «حقل جهة الاتصال المختار لم يعد متاحاً.».

**ترويسة الوسائط:**
- لها معامل واحد دائماً.
- الحقل `example_url` رابط مؤقّت للمعاينة فقط، ولا يُرسل كـ `value` في حملة حقيقية.
- الحقل `template_media` (جديد) يقول هل ملف القالب جاهز للإرسال، و`url` رابط مؤقّت للمعاينة فقط:

```jsonc
{ "type": "IMAGE", "selection": "upload", "value": null, "example_url": "https://…",
  "template_media": { "available": true, "url": "https://…" } }
```

```json
"header": { "format": "IMAGE", "parameters": [ { "type": "IMAGE", "selection": "template" } ] }
```

  - حين يتعذّر استعمال الملف يعود 400، والسبب في `errors["header.parameters.0.value"]`: اعرضه واطلب الرفع.
  - ملف القالب لا يُضاف إلى media-history، ويظهر في `header` تفاصيل الحملة بـ `selection: "template"` و`value` رابط نسختنا.

### `POST /campaigns`

```json
{
  "name": "حملة الشتاء",
  "template": "<template uuid>",
  "contacts": "all",
  "skip_schedule": false,
  "time": "2026-12-01 10:30",
  "header":  { "format": "TEXT", "parameters": [ { "type": "text", "selection": "static", "value": "الشتاء" } ] },
  "body":    { "parameters": [ { "type": "text", "selection": "dynamic", "value": "first name" },
                               { "type": "text", "selection": "static",  "value": "30%" } ] },
  "footer":  { "text": "منجز" },
  "buttons": [ { "type": "QUICK_REPLY", "text": "إيقاف", "value": null, "parameters": [ { "type": "static", "value": "STOP" } ] },
               { "type": "URL", "text": "تسوّق", "value": "https://shop.test/{{1}}",
                 "parameters": [ { "type": "static", "value": "https://shop.test/winter" } ] } ]
}
```

| الحقل | القواعد |
|---|---|
| `name` | مطلوب، حتى 128 حرفاً، ويخضع لـ `campaign_limit` |
| `template` | uuid قالب في المنشأة نفسها |
| `audience` | **إضافة، اختياري**: `group` (الافتراضي حين يغيب) أو `contacts` |
| `contacts` | وضع المجموعة: uuid مجموعة (أو `all` — مقبول للنسخ القديمة، ولوحة التحكم لم تعد تعرضه). الجمهور الفارغ يُرفض بـ 400. يُتجاهل في وضع `contacts` |
| `contact_uuids` | **إضافة**، مطلوب حين `audience = contacts`: قائمة uuids جهات الاتصال (من `GET /campaigns/recipients`)، من 1 إلى `max_selected_contacts`. في JSON مصفوفة أو نصّ JSON؛ وفي **multipart نصّ JSON واحد** (انظر أدناه). التكرار يُحذف |
| `skip_schedule` | `true` للإرسال **فوراً**. أي قيمة أخرى أو غياب الحقل يعني جدولة |
| `time` | مطلوب حين لا يكون `skip_schedule` بقيمة true. الصيغة `Y-m-d H:i` **بتوقيت المنشأة** (`options.timezone`) |
| `header` و`body` و`footer` و`buttons` | الهيكل من النقطة السابقة. يجوز حذف `header` للقالب الذي بلا ترويسة |

**جهات اتصال محددة** (JSON):

```json
{
  "name": "حملة VIP",
  "template": "<template uuid>",
  "audience": "contacts",
  "contact_uuids": ["<contact uuid>", "<contact uuid>"],
  "skip_schedule": true,
  "body": { "parameters": [ { "type": "text", "selection": "dynamic", "value": "first name" } ] }
}
```

- الخادم يحفظ المختارين من **المنشأة نفسها** فقط؛ uuid من منشأة أخرى يُتجاهل.
- ومن ينسحب من التسويق بعد الحفظ يُستبعد وقت الإرسال، كما في المجموعة.

**رفع ملف الترويسة**: أرسل الطلب `multipart/form-data` بالمفاتيح نفسها بصيغة الأقواس:

```
name=حملة فيديو
template=<uuid>
contacts=<group uuid>
skip_schedule=0
time=2026-12-01 10:30
header[format]=VIDEO
header[parameters][0][type]=VIDEO
header[parameters][0][selection]=upload
header[parameters][0][value]=<file>
body[parameters][0][type]=text
body[parameters][0][selection]=static
body[parameters][0][value]=…
```

ومع «جهات اتصال محددة» في multipart تُرسل القائمة **حقلاً واحداً** نصّ JSON، لا `contact_uuids[0]=…`:

```
audience=contacts
contact_uuids=["<contact uuid>","<contact uuid>"]
```

السبب: PHP يقطع طلب multipart بعد 1000 حقل (`max_input_vars`) **بلا خطأ**، فتُحفظ الحملة لبعض المختارين فقط.

حدود الملف:

| النوع | الصيغ | الحجم الأقصى |
|---|---|---|
| صورة | png، jpg | 5MB |
| فيديو | mp4 | 16MB |
| مستند | pdf، doc(x)، xls(x)، ppt(x)، txt | 100MB |

الملف المرفوع يُضاف إلى media-history، فيظهر للاختيار في الحملات التالية بـ `selection: history`.

**الردّ:** الحملة كما تظهر في القائمة (الوصف أدناه)، والرسالة `Campaign created successfully!`.

**الأخطاء:** 400 ومعه `errors`، والقواعد هي نفسها قواعد الويب:
- الحقول ناقصة.
- ملف الترويسة مفقود أو مخالف.
- الجمهور فارغ.
- القالب أو المجموعة ليسا من المنشأة.
- بلوغ `campaign_limit`، ويظهر الخطأ على حقل `name`.
- «جهات اتصال محددة»: الخطأ على المفتاح **`contact_uuids`** — القائمة فارغة، أو أكبر من `max_selected_contacts`، أو لا أحد منها في المنشأة («جهات الاتصال المحددة لم تعد متاحة»)، أو لا تصل الحملة أحداً منهم (والرسالة تذكر العدد: منسحب من التسويق، على قناة أخرى).

### `GET /campaigns/recipients`

شاشة «جهات اتصال محددة»: جهات المنشأة على قناة الحملة، 20 في الصفحة افتراضياً، الأحدث أولاً.

```
GET /api/v1/campaigns/recipients?search=&page=1&per_page=20&channel=whatsapp
```

| المعامل | القواعد |
|---|---|
| `search` | اختياري، حتى 100 حرف. يبحث بالاسم، ورقم الجوال (بالأرقام العربية أيضاً، وبلا الأصفار البادئة)، والبريد، و**اسم المجموعة** |
| `page` و`per_page` | `per_page` حتى 100 |
| `channel` | اختياري: `whatsapp` (الافتراضي) أو `telegram` أو `email` |

```jsonc
{
  "items": [
    {
      "uuid": "…",
      "full_name": "سارة علي",
      "phone": "+966 50 123 4567",   // مخفيّ بنجوم للموظّف حين يُخفي المالك الأرقام
      "email": "sara@example.com",
      "opted_out": false,
      "selectable": true,             // false: لا تصله الحملة — اعرضه معطّلاً
      "groups": ["VIP", "العيد"]
    }
  ],
  "pagination": { "page": 1, "per_page": 20, "total": 240, "last_page": 12 }
}
```

- **`selectable`** هي قاعدة الإرسال نفسها. `false` مع `opted_out: true` = منسحب من التسويق (اعرض شارة «منسحب من التسويق»)، و`false` بلا `opted_out` = لا تصله هذه الحملة لسبب آخر.
- الخطأ في المعاملات: 400 ومعه `errors`.

### `GET /campaigns/recipients/ids`

زرّ «تحديد كل النتائج»: كل من **يصلهم الإرسال** ويطابقون `search` نفسه، حتى `max_selected_contacts`.

```
GET /api/v1/campaigns/recipients/ids?search=VIP&channel=whatsapp
```

```jsonc
{
  "contacts": [ { "uuid": "…", "full_name": "سارة علي", "phone": "+966 50 123 4567" } ],
  "total": 240,        // كل المطابقين الذين يصلهم الإرسال
  "truncated": false,  // true: النتائج أكثر من limit وأُرسل أوّل limit منها
  "limit": 5000
}
```

ادمج `contacts` مع ما اختاره المستخدم بلا تكرار، ولا تتجاوز `limit`. وحين `truncated: true` نبّه المستخدم أن الباقي لم يُحدَّد وأن الجمهور الأكبر يُرسل إلى مجموعة.

### القائمة والتفاصيل

```
GET /api/v1/campaigns?page=1&per_page=10&search=&status=
```

قيمة `status` واحدة من: `scheduled` | `ongoing` | `completed` | `failed`. والحدّ الأقصى لـ `per_page` هو 50.

```jsonc
{
  "uuid": "…",
  "name": "حملة الشتاء",
  "status": "scheduled",
  "channel": "whatsapp",           // جديد (إضافة): whatsapp | telegram | email — حملات تيليجرام والبريد بلا قالب (`template: null`)
  "failure_reason": null,          // "no_contacts" حين تفشل الحملة لأن جمهورها فارغ
  "template": { "uuid": "…", "name": "welcome_offer", "language": "ar" },   // null لحملة تيليجرام أو بريد
  "audience": { "type": "group", "group": { "uuid": "…", "name": "VIP" } },   // أو { "type": "all", "group": null }
                                   // أو (إضافة) { "type": "contacts", "group": null, "contacts_count": 12 } — «جهات اتصال محددة»
  "stats": { "total": 120, "sent": 118, "delivered": 110, "read": 75, "failed": 2 },
  "scheduled_at": "2026-12-01T10:30:00+03:00",
  "created_at": "2026-11-05T14:21:07+03:00",
  "can_resend": false
}
```

**ما تضيفه نقطة التفاصيل `GET /campaigns/{uuid}` على هذا:**
- `metadata`: معاملات القالب كما حُفظت (حملة واتساب).
- `message` (جديد): رسالة حملة تيليجرام أو البريد — `{text, subject, media, template, has_design}`، و`null` لحملة واتساب.
- `resendable_count`: عدد الرسائل التي ستُعاد فعلاً لو ضُغط زرّ إعادة الإرسال.

التواريخ كلها بتوقيت المنشأة بصيغة ISO 8601. والحملة المجدولة ليس لها سجلّات بعد: إحصاءاتها أصفار حتى يحين وقتها.

حملة البريد (`channel: "email"`) لا تتتبّع التسليم ولا القراءة: `delivered` و`read` صفر دائماً، و`sent` ما قبله خادم بريد التاجر. وتيليجرام لا يُبلغ البوت بالتسليم ولا القراءة كذلك. بلا `channel` تبقى الحملة واتساب كما كانت.

### المستلمون — `GET /campaigns/{uuid}/logs`

```
?page=1&per_page=25&status=failed&search=سارة
```

قيمة `status` واحدة من: `pending` | `sent` | `delivered` | `read` | `failed`. أمّا `search` فيبحث في الاسم والرقم، وفي البريد أيضاً لحملة البريد. وفي حملة البريد `sent` = ما قبله خادم البريد، و`delivered`/`read` فارغان دائماً.

```jsonc
{
  "id": 9812,
  "contact": { "uuid": "…", "name": "خالد", "phone": "+966501234567", "email": null },   // email جديد: عنوان مستلم البريد، null للموظّف حين تُخفى الأرقام
  "status": "failed",
  "retry_count": 1,
  "error": {
    "code": 131049,
    "reason": "لم يسلّم واتساب هذه الرسالة التسويقية…",
    "raw": "Ecosystem — Not delivered"
  },
  "sent_at": "2026-11-05T14:30:02+03:00"
}
```

**حقل `error`:**
- قيمته `null` إلا في الرسائل الفاشلة.
- `reason` شرحٌ مترجَم، وهو الشرح نفسه الذي يعرضه الويب. للكود المجهول يصل نصّ واتساب كما هو.

### إعادة إرسال الفاشل — `POST /campaigns/{uuid}/resend-failed`

بلا جسم. يعيد الفاشل **القابل للإعادة** وحده، ويستثني الفشل النهائي: 131026 و131050 و131047 و130472.

| الحالة | الردّ |
|---|---|
| أُعيد شيء | `200`، ومعه `{ "queued": 5, "status": "ongoing" }` |
| الحملة مجدولة أو فشلت | `422` «This campaign cannot be resent.» |
| لا يوجد فاشل يُعاد | `422` «No failed campaign messages to resend.» |

### الحذف — `DELETE /campaigns/{uuid}`

حذف ناعم. الإرسال يتوقّف إن كانت الحملة جارية، وتختفي من القائمة.

### ملفات الترويسة السابقة

- **`GET /campaigns/media-history?type=IMAGE`**: قيمة `type` واحدة من `IMAGE` | `VIDEO` | `DOCUMENT`. تعيد آخر 30 ملفاً، كل عنصر بالشكل `{ uuid, name, path, media_type, size, created_at }`.
- **`DELETE /campaigns/media-history/{uuid}`**: يحذف الملف من القائمة.

---

## 2) الفريق (إضافة موظف)

```
GET    /api/v1/team                     الأعضاء + الحدود + الدعوات المعلّقة
POST   /api/v1/team/invite              دعوة بالبريد
POST   /api/v1/team/invites/{id}/resend إعادة إرسال الدعوة
DELETE /api/v1/team/invites/{id}        إلغاء الدعوة
PUT    /api/v1/team/{uuid}              تغيير الدور
DELETE /api/v1/team/{uuid}              إزالة عضو
POST   /api/v1/team/{uuid}/restore      استعادة عضو
```

**للمالك والمدير فقط**. الموظّف يحصل على 403 من كل النقاط، وهذا هو سلوك الويب نفسه. النقطة القديمة `GET /list-teams` لم تتغيّر، وهي ما يُستعمل لاختيار موظّف عند إسناد محادثة.

### `GET /team`

```
?page=1&per_page=25&trashed=1&search=
```

`trashed=1` يعرض الأعضاء المحذوفين.

```jsonc
{
  "items": [
    {
      "uuid": "…",                    // معرّف العضوية — يُستعمل في PUT/DELETE/restore
      "user": { "id": 7, "first_name": "سارة", "last_name": "أحمد", "name": "سارة أحمد", "email": "sara@x.com", "avatar": null },
      "role": "agent",                // owner | manager | agent
      "status": "active",
      "is_owner": false,
      "is_me": false,
      "deleted": false,
      "deleted_at": null,
      "joined_at": "2026-10-01T09:00:00+00:00",
      "can_edit": true,
      "can_delete": true,
      "can_restore": false
    }
  ],
  "pagination": { "page": 1, "per_page": 25, "total": 4, "last_page": 1 },
  "limits": { "team_limit": 5, "used": 4, "remaining": 1 },   // team_limit = null يعني بلا حدّ
  "roles": ["manager", "agent"],
  "pending_invites": [
    { "id": 12, "email": "new@x.com", "role": "agent", "invited_by": "Ahmed", "expires_at": "…", "expired": false }
  ]
}
```

استعمل `can_edit` و`can_delete` و`can_restore` لإظهار الأزرار وإخفائها. المالك وأنت لا يُعدَّلان ولا يُحذفان.

### الدعوة — `POST /team/invite`

```json
{ "email": "new.agent@example.com", "role": "agent" }
```

| الحقل | القواعد |
|---|---|
| `email` | بريد صحيح، ولا ينتمي لعضو نشط في الفريق. يخضع لـ `team_limit` |
| `role` | `manager` أو `agent` |

**الردّ:**

```json
{ "invite": { "id": 12, "email": "new.agent@example.com", "role": "agent", "invited_by": "Ahmed", "expires_at": "…", "expired": false }, "email_sent": true }
```

**كيف تكتمل الدعوة:**
- يصل المدعوَّ بريدٌ فيه رابط `/invite/{code}` صالح **يوماً واحداً**.
- يقبل المدعوّ الدعوة من المتصفّح: ينشئ حساباً، أو يدخل بحسابه القائم.
- دعوة البريد نفسه مرّة ثانية تجدّد الكود وتأخذ الدور الجديد.

**`email_sent: false`** يعني أن البريد غير مفعّل في إعدادات المنصّة: الدعوة حُفظت لكن البريد لم يُرسل. أخبر المستخدم بذلك.

**رابط الدعوة لا يرجع في الردّ عمداً.** قبول دعوة لبريد له حساب قائم يُدخل صاحبه بلا كلمة مرور، فالرابط في يد غير صاحب البريد مفتاحٌ لحسابه.

### إعادة الإرسال والإلغاء

- **`POST /team/invites/{id}/resend`**: يرسل البريد مرّة أخرى، ويجدّد الكود إن كان قد انتهى.
- **`DELETE /team/invites/{id}`**: يلغي الدعوة، فيبطل الرابط الذي أُرسل.

### تغيير الدور — `PUT /team/{uuid}`

```json
{ "role": "manager" }
```

يعيد العضو بشكله في القائمة. وهذه حالات الرفض:

| الحالة | الردّ |
|---|---|
| تغيير دور المالك | 422 |
| تغيير دورك أنت | 422 |
| `role` غير `manager` أو `agent` | 400 |

### الإزالة والاستعادة

- **`DELETE /team/{uuid}`**: حذف ناعم. المالك ونفسك ممنوعان (422).
- **`POST /team/{uuid}/restore`**: يرجع العضو، ويخضع لـ `team_limit` (422 إن امتلأ الحدّ).

---

## 3) ادعُ صديقاً

**للتطبيق فقط**: لا شاشة لها في لوحة التحكم. لكل مستخدم رمز ورابط شخصيان، ومن يسجّل بالرابط يُنسب إليه.

```
GET /api/v1/referral              الرابط ونصّ المشاركة والأرقام
GET /api/v1/referral/referrals    من سجّلوا بالرابط
```

### `GET /referral`

```json
{
  "code": "P7BGQVN9",
  "link": "https://app.mnjz.net/r/P7BGQVN9",
  "share_text": "أدِر كل محادثات عملائك على واتساب في مكان واحد مع منجز. سجّل من رابطي: https://app.mnjz.net/r/P7BGQVN9",
  "stats": { "total": 4, "subscribed": 1 }
}
```

**حقول الردّ:**
- **`code`**: يُنشأ عند أوّل طلب، ويبقى ثابتاً. أحرفه بلا المتشابه (0/O، 1/I/L).
- **`share_text`**: جاهز لـ share sheet، بلغة `Accept-Language`.
- **`stats.subscribed`**: من يملك منهم منشأة باشتراك مدفوع ساري (باقة لا تجربة).

### `GET /referral/referrals`

```jsonc
{
  "items": [
    { "id": 3, "name": "Omar Ali", "email": "o•••••@example.com", "status": "subscribed", "joined_at": "2026-11-02T08:15:00+00:00" }
  ],
  "pagination": { "page": 1, "per_page": 25, "total": 4, "last_page": 1 }
}
```

قيمة `status` إمّا `registered` أو `subscribed`. البريد يصل مخفيّاً جزئياً.

### ماذا يحدث بعد المشاركة

1. يفتح الصديق `/r/CODE`، فيُحفظ الرمز في الجلسة وفي cookie ثلاثين يوماً، ويُوجَّه إلى صفحة التسجيل `/signup`.
2. التسجيل يكون من الويب: بالنموذج، أو بجوجل، أو بفيسبوك. وتُكتب الإحالة لصاحب الرابط.
3. كل مستخدم يُحال **مرّة واحدة**، بأوّل رابط سجّل به. ومن يفتح رابطه هو لا يُحسب.
4. `/signup?ref=CODE` يعمل كالرابط تماماً.

---

## الاختبار

### Postman على localhost

الملفات في جذر المشروع:

| الملف | المحتوى |
|---|---|
| `mnjz-mobile-campaigns-team-referral.postman_collection.json` | الأقسام الثلاثة ومعها تسجيل الدخول |
| `mnjz-local.postman_environment.json` | `base_url` = `http://localhost:8000`، و`email`، و`password`، و`lang` |
| `mnjz-mobile-api.postman_collection.json` | الـ collection الأساسية، وأُضيفت لها الأقسام الثلاثة نفسها |

**الخطوات:**

1. `php artisan migrate`، ثم `php artisan serve`.
2. استورد الـ collection والـ environment، واختر **mnjz local**.
3. اكتب في `email` بريد مالك أو مدير على قاعدتك المحلية. على `APP_ENV=local` تُقبل أي كلمة مرور.
4. شغّل الـ collection كاملة من Runner، أو من سطر الأوامر:

   ```
   postman collection run mnjz-mobile-campaigns-team-referral.postman_collection.json -e mnjz-local.postman_environment.json
   ```

**ماذا تفعل الـ collection:**
- `auth/login` يحفظ التوكن والمنشأة، وكل الطلبات بعده تستعملهما.
- الحملة التجريبية تُجدوَل بعد 7 أيام **ولا تُرسل شيئاً**، ثم يحذفها آخر طلب في القسم.
- الدعوة التجريبية تُرسل إلى `postman+<timestamp>@example.com` ثم تُلغى.
- تغيير الدور يرسل دور العضو الحالي نفسه، فلا يتغيّر شيء.

**المتطلّبات:**
- في المنشأة **قالب معتمد** و**جهة اتصال** على الأقل.
- إضافة **Mobile App** مفعّلة.

**الطلبات اليدوية:**
- الطلبات التي يبدأ اسمها بـ **[manual]** يتخطّاها الـ Runner إلا إذا كانت `run_manual_examples = true`.
- هذه الطلبات هي: رفع ملف ترويسة، وإزالة عضو، واستعادته.

**تحذيرات:**
- ⚠️ `login` يلغي **كل** توكنات المستخدم، فيخرج التطبيق على الجوال بالحساب نفسه. استعمل حساب تجربة.
- لو توقّف `php artisan serve` فجأة (segfault) على صفحات الويب، فالسبب Xdebug مع PHP 8.4. شغّله بـ `XDEBUG_MODE=off php artisan serve`.

### الاختبارات الآلية

```
php artisan test tests/Feature/MobileApi/MobileCampaignTest.php \
                 tests/Feature/MobileApi/MobileCampaignSelectedContactsTest.php \
                 tests/Feature/MobileApi/MobileTeamTest.php \
                 tests/Feature/MobileApi/MobileReferralTest.php \
                 tests/Unit/WhatsappErrorExplainerTest.php
```

---

## ملخّص النقاط

| # | النقطة | الصلاحية |
|---|---|---|
| 1 | `GET /campaigns` | الجميع |
| 2 | `GET /campaigns/options` | الجميع |
| 3 | `GET /campaigns/templates/{uuid}` | الجميع |
| 4 | `GET /campaigns/media-history` | الجميع |
| 5 | `DELETE /campaigns/media-history/{uuid}` | الجميع |
| 6 | `GET /campaigns/recipients` | الجميع |
| 7 | `GET /campaigns/recipients/ids` | الجميع |
| 8 | `POST /campaigns` | الجميع · اشتراك فعّال · `campaign_limit` |
| 9 | `GET /campaigns/{uuid}` | الجميع |
| 10 | `GET /campaigns/{uuid}/logs` | الجميع |
| 11 | `POST /campaigns/{uuid}/resend-failed` | الجميع · اشتراك فعّال |
| 12 | `DELETE /campaigns/{uuid}` | الجميع |
| 13 | `GET /team` | owner · manager |
| 14 | `POST /team/invite` | owner · manager · `team_limit` |
| 15 | `POST /team/invites/{id}/resend` | owner · manager |
| 16 | `DELETE /team/invites/{id}` | owner · manager |
| 17 | `PUT /team/{uuid}` | owner · manager |
| 18 | `DELETE /team/{uuid}` | owner · manager |
| 19 | `POST /team/{uuid}/restore` | owner · manager · `team_limit` |
| 20 | `GET /referral` | الجميع |
| 21 | `GET /referral/referrals` | الجميع |
