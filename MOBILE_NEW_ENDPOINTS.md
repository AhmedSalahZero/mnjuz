# نقاط جديدة لتطبيق الجوال

كل ما كان المستخدم يفعله في الويب وحده: التقارير، وتذاكر الدعم، والملف الشخصي، والإعدادات العامّة، وأوقات العمل، والأتمتة الأساسية.

**22 نقطة**، كلها تحت `/api/v1` وبنفس التوثيق والغلاف المستعملين اليوم. ومعها حدث لحظي واحد لحالة اتصال الموظفين ([القسم 1-ب](#1-ب-حالة-اتصال-الموظفين-لحظيًا)).

---

## المشترك بين كل النقاط

```
Authorization: Bearer <sanctum token>
Accept: application/json
```

### شكل الردّ

```jsonc
// نجاح
{
  "statusCode": 200,
  "success": true,
  "message": "Settings updated successfully",
  "data": { "timezone": "Asia/Riyadh" }
}

// خطأ في البيانات المُرسَلة
{
  "statusCode": 400,
  "success": false,
  "message": "The provided data is invalid.",
  "errors": { "email": ["The email has already been taken."] }
}

// الصلاحية لا تسمح، أو الميزة خارج الباقة
{
  "statusCode": 403,
  "success": false,
  "message": "You are not allowed to access this page."
}

// غير موجود
{
  "statusCode": 404,
  "success": false,
  "message": "Data not found"
}
```

**قواعد ثابتة في كل ردّ:**

| المفتاح | متى يظهر | ملاحظة |
|---|---|---|
| `statusCode` | دائمًا | يساوي HTTP status |
| `success` | دائمًا | boolean |
| `message` | دائمًا | **قد يكون `null` عند النجاح** — عرّفه nullable |
| `data` | عند النجاح فقط | **غائب تمامًا في كل ردود الخطأ** |
| `errors` | في 400 فقط | مفاتيحه أسماء الحقول، وقيمة كل مفتاح `string[]` |

### شكل الترقيم

كل قائمة تعيد نفس المفاتيح:

```json
{
  "data": {
    "items": [],
    "pagination": { "page": 1, "per_page": 25, "total": 130, "last_page": 6 }
  }
}
```

`items` مصفوفة العناصر، وتكون فارغة `[]` حين لا نتيجة — لا `null`.

يُمرَّر `?page=2&per_page=50`. الحدّ الأقصى لـ `per_page` هو **100**.

### الصلاحيات

| الصلاحية | ما تستطيعه |
|---|---|
| `owner` | كل شيء، ووحده يحذف التقييمات |
| `manager` | كل شيء عدا حذف التقييمات |
| `agent` | يقرأ الأتمتة والإعدادات ولا يكتبها · لا يرى التقارير إطلاقًا · يرى تذاكره وحدها |

صلاحية المستخدم تصل في `GET /api/v1/profile` تحت المفتاح `role`. اقرأها مرّة عند فتح التطبيق، وابنِ عليها إظهار الشاشات وإخفاءها — أفضل من استدعاء نقطة ثم استقبال **403**.

### شروط الباقة

ثلاث نقاط تحتاج ميزةً مفعّلة في باقة المنشأة، وترجع **403** إن لم تكن مفعّلة:

| النقطة | الميزة المطلوبة |
|---|---|
| `GET /reports/agent-performance` | `agent_performance` |
| `GET /reports/activity-log` | `activity_log` |
| `DELETE /reports/ratings/{uuid}` | `rating_delete` |
| `GET` و`POST /settings/working-hours` | إضافة **Working Hours** |

**403 ليست عطلًا برمجيًا**: إمّا أن الصلاحية لا تسمح، وإمّا أن الباقة لا تتضمّن الميزة. اعرض `message` كما هو — نصّه مترجم وجاهز للعرض.

---

## 1) التقارير

### أداء الموظفين

```
GET /api/v1/reports/agent-performance?from=2026-01-01&to=2026-01-31
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | ميزة `agent_performance` مفعّلة، وإلّا **403** |
| المعاملات | `from` و`to` بصيغة `YYYY-MM-DD`، كلاهما **اختياري** |
| بلا معاملات | آخر **30 يومًا** |
| الأخطاء | `403` صلاحية أو باقة |

```json
{
  "data": {
    "metrics": {
      "from": "2026-08-16 00:00:00",
      "to": "2026-09-14 23:59:59",
      "agents": [
        {
          "user_id": 50,
          "name": "أحمد صلاح",
          "email": "ahmed@example.com",
          "role": "manager",
          "online": true,
          "last_activity_at": "2026-09-14 10:22:00",
          "active_seconds": 18240,
          "messages_sent": 312,
          "tickets_assigned": 40,
          "tickets_closed": 35,
          "avg_first_response_seconds": 95,
          "avg_resolution_seconds": 5400
        }
      ]
    },
    "filters": { "from": "2026-08-16", "to": "2026-09-14" }
  }
}
```

| الحقل | النوع | المعنى |
|---|---|---|
| `online` | boolean | متصل الآن: له تبويب مفتوح في الويب أو تطبيق في المقدّمة ينبض. انظر [القسم 1-ب](#1-ب-حالة-اتصال-الموظفين-لحظيًا) |
| `at` | int | لحظة قراءة الحالة بمللي ثانية الخادم — للمقارنة مع أحداث البثّ |
| `last_activity_at` | string \| **null** | آخر ظهور. يكون `null` لمن لم يعمل في المدّة المحدَّدة |
| `active_seconds` | int | مجموع الوقت النشط بالثواني |
| `messages_sent` | int | عدد الرسائل المُرسَلة في المدّة |
| `tickets_assigned` | int | التذاكر التي أُسندت إليه |
| `tickets_closed` | int | التذاكر التي أغلقها |
| `avg_first_response_seconds` | int \| **null** | متوسّط زمن أوّل ردّ. `null` إذا لم يردّ على شيء |
| `avg_resolution_seconds` | int \| **null** | متوسّط زمن إغلاق التذكرة |

### 1-ب) حالة اتصال الموظفين لحظيًا

المدير يرى في شاشة الأداء من هو **متصل** ومن هو **غير متصل**، والتغيير يصله خلال ثانية أو اثنتين.

**التعريف:**
- **متصل:** له تبويب مفتوح في الويب، أو تطبيق في المقدّمة.
- **غير متصل:** أغلق كل شيء، أو انقطعت نبضته.

نظام التشغيل يوقف التطبيق في الخلفية فلا ينبض، فـ**التطبيق في الخلفية = غير متصل**.

المطلوب من التطبيق جزءان: كل مستخدم **ينبض**، والمالك والمدير **يستمعان**.

#### أ) كل مستخدم: النبضة والمغادرة

| الحدث في التطبيق | الطلب |
|---|---|
| فتح التطبيق، أو عودته إلى المقدّمة، أو عودة الشبكة | `POST /performance/heartbeat` **فورًا** |
| ما دام في المقدّمة | `POST /performance/heartbeat` كل **30 ثانية** (القيمة في `data.interval` بالردّ — اعتمدها) |
| انتقاله إلى الخلفية أو إغلاقه | `POST /performance/offline` |
| تسجيل الخروج | `POST /auth/logout` كما هو اليوم (يُسقط حضور التطبيق تلقائيًا) |

```
POST /api/v1/performance/heartbeat
{ "visible": true }      // اختياري. false = حاضر لكن لا يُحتسب وقتًا نشطًا
```

```json
{ "success": true, "interval": 30 }
```

```
POST /api/v1/performance/offline
```

```json
{ "success": true }
```

**ملاحظات:**
- **النبضة تُسجَّل لكل الباقات** (منذ خطوة «تحويل إلى موظف» في الأتمتة، التي تسأل من المتصل الآن). وقت النشاط وصفحة الأداء وتقريرها يبقيان لمن في باقته `agent_performance` (403 لغيرهم كما هو). لا تغيير مطلوب في التطبيق: انبض دائماً.
- **التوكن هو هوية الجهاز.** كل توكن جلسة مستقلّة، فجهازان لنفس الموظف عميلان منفصلان، وإغلاق أحدهما لا يُسقط الآخر.
- **المنشأة هي `current_mobile_organization_id`.** بعد `set-current-organization` يغادر التطبيق المنشأة السابقة تلقائيًا، فانبض بعده مباشرة.
- **حدود الانقطاع.** إذا لم تصل نبضة خلال **90 ثانية**، أو لم يصل `offline` بسبب قتل التطبيق أو انقطاع الشبكة، يُعلَن الموظف غير متصل خلال دقيقتين على الأكثر.
- **الإرسال يُحتسب حضورًا.** إرسال رسالة أو قالب من التطبيق يُثبت الحضور 90 ثانية. هذا مؤقّت فقط لنسخ التطبيق التي لا تنبض بعد، فلا تعتمد عليه بدل النبضة.
- **الطلبات خفيفة.** طلب كل 30 ثانية لا يقترب من حدّ الطلبات (60 في الدقيقة).

#### ب) المالك والمدير: الاستماع للتغيير

**1. القناة.** `broadcast.presence_channel` يصل مع إعداد البثّ في:
- ردّ الدخول (`organizations[].broadcast`)
- `set-current-organization`
- `GET /broadcast-config`

قيمته `private-agents.presence.ch{organization_id}` للمالك والمدير، و`null` لغيرهما. لا تشترك إن كان `null`.

**2. الاشتراك.** القناة خاصة (private)، وتصادق عليها بـ`POST /api/broadcasting/auth` بالتوكن، كقناة المحادثات تمامًا. ردّ المصادقة `{ "auth": "..." }` بلا `channel_data`.

**3. الحدث.** اسمه `AgentPresenceChanged` بلا مساحة أسماء، فاربطه بهذا الاسم حرفيًا:

```json
{
  "user_id": 50,
  "online": false,
  "last_activity_at": null,
  "at": 1793750400123
}
```

| الحقل | المعنى |
|---|---|
| `user_id` | الموظف الذي تغيّرت حالته |
| `online` | حالته الجديدة |
| `last_activity_at` | لحظة الاتصال عند `online: true`. يكون `null` عند المغادرة، فأبقِ القيمة المعروضة كما هي |
| `at` | لحظة الحدث بمللي ثانية الخادم |

**4. الترتيب.** الحدث يُطلَق عند **تغيّر** الحالة فقط، لا مع كل نبضة. وقد يصل حدثان بغير ترتيبهما، أو يصل ردّ استعلام بعد حدث أحدث منه. لذلك:
- احفظ لكل موظف آخر `at` طبّقته.
- تجاهل أي حدث أو صفّ استعلام `at` بتاعه أقدم منه.

#### ج) المصالحة: ما فات أثناء الانقطاع

الأحداث لا تُخزَّن. ما يحدث والتطبيق غير مشترك يفوته: قبل اكتمال الاشتراك، أو أثناء انقطاع الشبكة، أو في الخلفية.

اطلب نقطة الحالة الخفيفة في هذه الحالات:
- عند اكتمال الاشتراك
- عند عودة اتصال البثّ
- عند عودة التطبيق إلى المقدّمة
- كل دقيقة احتياطًا ما دامت الشاشة مفتوحة

```
GET /api/v1/performance/status
```

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | ميزة `agent_performance`، وإلّا **403** |

```json
{
  "data": {
    "agents": [
      { "user_id": 50, "online": true, "last_activity_at": "2026-11-04 10:22:00", "at": 1793750400000 }
    ]
  }
}
```

هذه النقطة لا تحسب المقاييس، فهي أخفّ بكثير من `reports/agent-performance`. لا تُعِد طلب التقرير كاملًا لتحديث الحالة.

---

### تقييمات العملاء

```
GET /api/v1/reports/ratings?rating=5&search=سارة&page=1&per_page=25
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | لا يوجد |
| المعاملات | `rating` (1–5) · `search` · `page` · `per_page` — كلها **اختيارية** |
| الأخطاء | `403` للموظّف |

```json
{
  "data": {
    "items": [{
      "uuid": "7d3a1b90-2c44-4e8f-a1d5-33e9c0b7f412",
      "contact_name": "سارة",
      "contact_phone": "+966501234567",
      "agent_name": "أحمد",
      "rating": 5,
      "comment": "خدمة ممتازة",
      "submitted_at": "2026-09-14 10:00:00"
    }],
    "pagination": { "page": 1, "per_page": 25, "total": 40, "last_page": 2 },
    "summary": { "total": 40, "average": 4.35, "pending": 6 },
    "can_delete": true,
    "deletion_allowed_by_plan": true
  }
}
```

**مهم**: `summary` محسوب على **كامل النتائج المُرشَّحة** لا على الصفحة المعروضة — فلا يتغيّر المتوسّط بتقليب الصفحات. و`pending` عدد من أُرسل لهم طلب تقييم ولم يجيبوا بعد (لا يظهرون في `items`).

استعمل `can_delete` لإظهار زر الحذف أو إخفائه بدل تجربة الحذف ثم استقبال 403.

### حذف تقييم

```
DELETE /api/v1/reports/ratings/{uuid}
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | **`owner` وحده** — المدير يتلقّى **403** |
| شرط الباقة | ميزة `rating_delete` مفعّلة، وإلّا **403** |
| المعاملات | `uuid` التقييم في المسار — **مطلوب** |
| الأخطاء | `403` صلاحية أو باقة · `404` تقييم غير موجود أو يخصّ منشأة أخرى |

المدير يرى التقييمات ولا يحذفها — قد يكون هو الطرف الذي وقع عليه التقييم السيّئ.


### سجلّ النشاط

```
GET /api/v1/reports/activity-log?user_id=50&group=chats&event=message_sent&search=سارة&from=2026-09-01&to=2026-09-14
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | ميزة `activity_log` مفعّلة، وإلّا **403** |
| المعاملات | `user_id` · `group` · `event` · `search` · `from` · `to` · `page` · `per_page` — كلها **اختيارية** |
| الأخطاء | `403` صلاحية أو باقة |

```json
{
  "data": {
    "items": [{
      "id": 1,
      "user_name": "أحمد صلاح",
      "user_id": 50,
      "event": "message_sent",
      "description": "أرسل رسالة إلى «سارة»",
      "subject_label": "سارة",
      "ip": "1.2.3.4",
      "created_at": "2026-09-14 10:00:00"
    }],
    "pagination": { "page": 1, "per_page": 50, "total": 620, "last_page": 13 },
    "members": [
      { "id": 50, "name": "أحمد صلاح" },
      { "id": 51, "name": "خالد العتيبي" }
    ],
    "groups": ["chats", "contacts", "campaigns", "settings", "team"],
    "retention_days": 7
  }
}
```

`members` و`groups` لتغذية المُرشِّحات بلا استدعاء إضافي. و`retention_days` اعرضها للمستخدم: السجلّ يُحذف تلقائيًا بعدها، فلا يبدو ناقصًا بلا سبب.

---

## 2) تذاكر الدعم

التذكرة في هذا النظام ليست كيانًا يكتبه العميل، بل **حالة المحادثة**: لكل جهة اتصال تذكرة واحدة «أحدث» تحمل حالتها ومن أُسندت إليه.

### القائمة

```
GET /api/v1/tickets?status=open&assigned_to=50&search=سارة
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع. **الموظّف يرى تذاكره وحدها** تلقائيًا بلا معامل |
| شرط الباقة | لا يوجد |
| المعاملات | `status` (`open`/`closed`) · `assigned_to` (معرّف أو `unassigned`) · `channel` · `search` · `page` · `per_page` — كلها **اختيارية** |
| الأخطاء | لا أخطاء خاصّة |

```json
{
  "data": {
    "items": [{
      "id": 12094,
      "status": "open",
      "contact_id": 130835,
      "contact_uuid": "030b2120-fb32-4d14-8e5a-dd58eafddfd9",
      "contact_name": "سارة",
      "phone": "+966501234567",
      "channel": "whatsapp",
      "channel_identifier": null,
      "formatted_phone_number": "+966 50 123 4567",
      "assigned_to": 50,
      "assigned_to_name": "خالد العتيبي",
      "assigned_seen": false,
      "last_message_at": "2026-09-14 09:30:00",
      "updated_at": "2026-09-14 09:31:00"
    }],
    "pagination": { "page": 1, "per_page": 25, "total": 52, "last_page": 3 }
  }
}
```

| الحقل | النوع | ملاحظة |
|---|---|---|
| `status` | string | `open` أو `closed` |
| `assigned_to` | int \| **null** | `null` تعني تذكرة غير مُسندة إلى أحد |
| `assigned_to_name` | string \| **null** | اسم من أُسندت إليه، جاهز للعرض بلا استدعاء آخر |
| `assigned_seen` | boolean | هل فتحها من أُسندت إليه بعد الإسناد |
| `last_message_at` | string \| **null** | وقت آخر رسالة في المحادثة |
| `contact_name` | string \| **null** | يكون `null` إذا كانت جهة الاتصال بلا اسم |
| `phone` | string \| **null** | `null` لجهات القنوات الأخرى (لا رقم لها) |
| `channel` | string | قناة جهة الاتصال (منذ ١٦ نوفمبر) |
| `channel_identifier` | string \| **null** | معرّف العميل لدى المنصّة، و`null` لواتساب |
| `formatted_phone_number` | string \| **null** | الرقم للعرض — لزائر المحادثة المباشرة رقمه هنا وحده. `search` يبحث فيه أيضاً |

`channel` معامل اختياري (`?channel=telegram`)، والقيمة المجهولة تُتجاهل. انظر [MOBILE_CHANNELS_IMPLEMENTATION.md](MOBILE_CHANNELS_IMPLEMENTATION.md).

**الموظّف (agent) يرى تذاكره وحدها** — نفس ما يحكم قائمة المحادثات. المالك والمدير يريان الكل.

### العدّادات

```
GET /api/v1/tickets/summary
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع. عدّاد الموظّف يُحسب على تذاكره وحدها |
| شرط الباقة | لا يوجد |
| المعاملات | `channel` — اختياري |
| الأخطاء | لا أخطاء خاصّة |

```json
{ "data": { "open": 12, "closed": 40, "unassigned": 5 } }
```

وللموظّف تُحسب على تذاكره وحدها.

---

## 3) الملف الشخصي

### القراءة

```
GET /api/v1/profile
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع — كلٌّ يرى ملفّه هو |
| شرط الباقة | لا يوجد |
| المعاملات | لا يوجد |
| الأخطاء | لا أخطاء خاصّة |

```json
{
  "data": {
    "id": 50,
    "first_name": "أحمد",
    "last_name": "صلاح",
    "email": "a@example.com",
    "phone": "+966501234567",
    "avatar": "public/3p8CtCIzygRYIAhPwQRO7bxrbHHCFYzH1cnKX4M1.png",
    "language": "ar",
    "role": "owner",
    "organization": { "id": 211, "uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160", "name": "متجري" }
  }
}
```

`role` هنا **صلاحية المنشأة** (`owner`/`manager`/`agent`) لا صلاحية المنصّة — نفس ما تُرجعه `list-teams` بعد تعديلها.

### التعديل

```
PUT /api/v1/profile
{
  "first_name": "أحمد",
  "last_name": "صلاح",
  "email": "ahmed@example.com",
  "phone": "+966501234567",
  "language": "ar"
}
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع — كلٌّ يعدّل ملفّه هو |
| شرط الباقة | لا يوجد |
| المطلوب | `first_name` · `last_name` · `email` |
| الاختياري | `phone` · `language` |
| الأخطاء | `400` بريد مستعمَل من عضو آخر، أو حقل مطلوب ناقص |


### كلمة المرور

```
PUT /api/v1/profile/password
{
  "old_password": "كلمة المرور الحالية",
  "password": "كلمة المرور الجديدة",
  "password_confirmation": "كلمة المرور الجديدة"
}
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع — كلٌّ يغيّر كلمته هو |
| شرط الباقة | لا يوجد |
| المطلوب | `old_password` · `password` · `password_confirmation` |
| القيود | الجديدة **6 أحرف فأكثر**، ويجب أن تطابق التأكيد |
| الأخطاء | `400` كلمة قديمة خاطئة (مفتاح `old_password`) أو تأكيد غير مطابق |


---

## 4) الإعدادات العامّة

### القراءة

```
GET /api/v1/settings/general
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع — الموظّف يقرأ ولا يكتب |
| شرط الباقة | لا يوجد |
| المعاملات | لا يوجد |
| الأخطاء | `404` إن لم تكن هناك منشأة مختارة |

```json
{
  "data": {
    "organization": {
      "id": 211,
      "uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
      "name": "متجري",
      "address": {
        "street": "الروضة",
        "city": "جدة",
        "state": "Makkah",
        "zip": "23444",
        "country": "Saudi Arabia",
        "latitude": 21.5433,
        "longitude": 39.1728
      }
    },
    "timezone": "Asia/Riyadh",
    "notifications": {
      "enable_sound": true,
      "tone": "/sounds/message-pop-alert.mp3",
      "volume": 0.5
    },
    "campaigns": {
      "enable_resend": true,
      "resend_intervals": [5, 30],
      "move_failed_contacts_to_group": true,
      "failed_campaign_group": "9f1c2e40-7a11-4a3e-9d2b-1b7c5e8a4d30",
      "send_pause_minutes": 2,
      "send_pause_group_size": 10,
      "send_pause_max_minutes": 60
    },
    "support": { "ticket_form_url": "https://support.example.com/new" },
    "auth_template": {
      "uuid": "6a1f0e22-33bd-4a0e-9f2c-8d41b2c7e590",
      "name": "startchat",
      "language": "ar",
      "status": "APPROVED",
      "components": [
        { "type": "HEADER", "format": "TEXT", "text": "رسالة من متجرنا" },
        { "type": "BODY", "text": "أهلاً {{1}}، رمز التحقق هو {{2}}" },
        { "type": "FOOTER", "text": "شكراً لك" },
        { "type": "BUTTONS", "buttons": [ { "type": "URL", "text": "موقعنا", "url": "https://example.com" } ] }
      ],
      "parameters": { "template": "6a1f0e22-33bd-4a0e-9f2c-8d41b2c7e590", "body": { "parameters": [] } }
    },
    "contact_groups": [
      { "uuid": "9f1c2e40-7a11-4a3e-9d2b-1b7c5e8a4d30", "name": "عملاء مميزون" }
    ],
    "auth_templates": [
      { "uuid": "6a1f0e22-33bd-4a0e-9f2c-8d41b2c7e590", "name": "startchat", "language": "ar" }
    ],
    "timezones": [
      { "value": "Asia/Riyadh", "label": "Asia/Riyadh" },
      { "value": "Asia/Dubai", "label": "Asia/Dubai" }
    ],
    "sounds": [
      { "value": "/sounds/message-pop-alert.mp3", "label": "Message pop alert" },
      { "value": "/sounds/long-pop.wav", "label": "Long pop alert" }
    ]
  }
}
```

`timezones` و`sounds` قوائم الاختيار الجاهزة، فلا تحتاج استدعاءً آخر. **كلّ عنصر فيهما كائن `{value, label}` لا نصّ**: اعرض `label` وأرسل `value`.

و`notifications.tone` قيمته أحد `sounds[].value` — مسار ملف مثل `/sounds/message-pop-alert.mp3`، لا اسم مختصر.

**`campaigns.send_pause_minutes`** مدة الانتظار بالدقائق بين كل `send_pause_group_size` جهات اتصال في الحملة: تُرسل الحملة إلى 10، ثم تنتظر المدة، ثم العشر التالية. **`0` (الافتراضي) يعني الإرسال دون انتظار.** الانتظار للقناة لا للحملة: حملتا واتساب تعملان معاً تتقاسمان الإيقاع، وقناة أخرى لا تنتظر.

`send_pause_group_size` و`send_pause_max_minutes` **للقراءة فقط**: بهما تكتب نصّ الحقل («بين كل 10 جهات اتصال») وحدّه الأعلى، فلا تُثبّتهما في التطبيق.

**`contact_groups`** بدائل `campaigns.failed_campaign_group` — بها ترسم قائمة اختيار «مجموعة الحملات الفاشلة».

**`auth_templates`** بدائل قالب المصادقة: **القوالب المعتمدة (`APPROVED`) وحدها**، لأن غيرها تردّه Meta عند الإرسال. لا تبنِ هذه القائمة من `GET /list-templates` — تلك لا تُرشِّح بالحالة.

**`auth_template`** القالب المختار حاليًا، أو `null` إن لم يُختَر أو حُذف. و`parameters` متغيّراته المحفوظة، أو `null` إن كانت لقالب آخر — فالمُرسِل يُهملها عندها.

**`auth_template.components`** بنية القالب كما تحفظها Meta — بها تُرسم المعاينة:

| المكوّن | ما يحمله |
|---|---|
| `HEADER` | `format` و`text` (أو وسائط) |
| `BODY` | `text` المتن، وفيه `{{1}}` و`{{2}}` مواضع المتغيّرات |
| `FOOTER` | `text` |
| `BUTTONS` | `buttons[]` ولكل زرّ `type` و`text` و`url` |

وهي **للقالب المختار وحده**. `auth_templates` تبقى خفيفة (`uuid` · `name` · `language`) لأن ردّ الإعدادات يُستدعى عند كل فتح للشاشة.

`components` **مصفوفة دائمًا** — تكون `[]` إن كانت بنية القالب ناقصة، فمرّ عليها بحلقة بلا فحص `null`.

ولا تحتاج `GET /list-templates` إلا في حالة واحدة: أن يُبدّل المستخدم القالب ويريد معاينة قالبٍ لم يُحفظ بعد.

**`address` يُعاد كما هو محفوظ**، ويشمل `latitude` و`longitude` متى ضبطهما العميل من الويب. الحقول كلّها **للقراءة فقط** من التطبيق — العنوان والاسم والإحداثيات تُزامَن مع منصّة الفوترة فبقيت في الويب. ومنشأة بلا عنوان تُرجع `[]` لا `null`.

### التعديل

```
POST /api/v1/settings/general
{ "timezone": "Asia/Dubai", "notifications": { "tone": "chime" } }
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | لا يوجد |
| الحقول | كلها **اختيارية**: `timezone` · `notifications` · `campaigns` · `support` · `auth_template` · `auth_template_parameters` |
| الإرسال | **جزئي** — ما لا تُرسله يبقى كما هو، حتى داخل القسم الواحد |
| غير متاح | اسم المنشأة وعنوانها وإحداثياتها — تبقى في الويب |
| الأخطاء | `403` للموظّف · `400` رابط دعم غير صالح، أو قالب غير معتمد، أو متغيّرات لقالب آخر |

سبب استثناء الاسم والعنوان: تغييرهما يُزامَن مع منصّة الفوترة وله أثر محاسبي.

مثال على الإرسال الجزئي: إرسال `notifications.tone` وحده يغيّر النغمة ويُبقي `volume` كما هو.

### مدة الانتظار بين دفعات الحملات

```
POST /api/v1/settings/general
{ "campaigns": { "send_pause_minutes": 3 } }
```

**قواعده**

| الحالة | ما يحدث |
|---|---|
| عدد صحيح من `0` إلى `send_pause_max_minutes` (60) | يُحفظ، ويسري على الحملات الجارية من الدفعة التالية |
| `0` | الإرسال دون انتظار |
| سالب، أكبر من 60، كسر، أو نصّ | **400** والخطأ في `errors["campaigns.send_pause_minutes"]` |
| إرسال `send_pause_minutes` وحده | بقيّة `campaigns` (إعادة المحاولة ومجموعة الفاشلة) تبقى كما هي |
| إرسال `send_pause_group_size` أو `send_pause_max_minutes` | يُتجاهلان — للقراءة فقط |
| الموظّف | **403** — يقرأ ولا يعدّل |

**في التطبيق:** حقل رقميّ في قسم الحملات من الإعدادات العامّة، عنوانه «مدة الانتظار بين كل {send_pause_group_size} جهات اتصال (بالدقائق)»، وقيمته الأولى `send_pause_minutes`. شاشة إنشاء الحملة لا تتغيّر.

### قالب المصادقة

القالب الذي يُرسَل به رمز التحقق عبر `POST /api/v1/send-auth-template`.

```json
{
  "auth_template": "6a1f0e22-33bd-4a0e-9f2c-8d41b2c7e590",
  "auth_template_parameters": {
    "template": "6a1f0e22-33bd-4a0e-9f2c-8d41b2c7e590",
    "body": { "parameters": [] },
    "buttons": []
  }
}
```

**قواعده**

| الحالة | ما يحدث |
|---|---|
| `auth_template` من `auth_templates` | يُحفظ |
| قالب غير معتمد أو لمنشأة أخرى أو غير موجود | **400** |
| `auth_template: null` أو `""` | يُلغى الاختيار، وتُحذف متغيّراته معه |
| تبديل القالب بلا إرسال متغيّرات | متغيّرات القالب السابق تُحذف — لا تصلح للجديد |
| إعادة حفظ القالب نفسه بلا متغيّرات | متغيّراته المحفوظة **تبقى** |
| `auth_template_parameters` فيها `template` مخالف للمختار | **400** |
| `auth_template_parameters: []` | تُحذف المتغيّرات ويبقى القالب |

**`parameters.template` يجب أن يساوي `auth_template`.** المُرسِل يشترط ذلك، فمتغيّرات لا تطابقه كانت تُحفظ ثم تُهمَل بلا أثر — صارت تُردّ برسالة.


---

## 5) أوقات العمل

### القراءة

```
GET /api/v1/settings/working-hours
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع |
| شرط الباقة | إضافة **Working Hours** مفعّلة، وإلّا **403** |
| المعاملات | لا يوجد |
| الأخطاء | `403` الإضافة معطّلة |

```json
{
  "data": {
    "working_hours": [{ "day": 0, "open": "09:00", "close": "17:00" }],
    "working_hours_outside_message": "نعتذر، خارج الدوام"
  }
}
```

`day` من **0 (الأحد) إلى 6 (السبت)** — يوافق `date('w')` في PHP.

### الحفظ

```
POST /api/v1/settings/working-hours
{
  "slots": [
    { "day": 0, "open": "09:00", "close": "17:00" },
    { "day": 1, "open": "10:00", "close": "18:00" }
  ],
  "working_hours_outside_message": "نعود غدًا"
}
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | إضافة **Working Hours** مفعّلة، وإلّا **403** |
| المطلوب داخل كل فترة | `day` (0–6) · `open` · `close` بصيغة `HH:MM` |
| الاختياري | `working_hours_outside_message` (4096 حرفًا كحدّ أقصى) |
| القيود | النهاية **بعد** البداية · 64 فترة كحدّ أقصى · `"slots": []` تُلغي الدوام |
| الأخطاء | `403` صلاحية أو إضافة · `400` نهاية قبل بداية، أو يوم أو وقت غير صالح |

للمالك والمدير. القواعد:

- أكثر من فترة لليوم الواحد مسموح.
- **النهاية بعد البداية إلزامًا** — وإلا 400، لأن فترة لا تُغلق تجعل المنشأة «خارج الدوام» دائمًا.
- صيغة الوقت `HH:MM` حصرًا.
- `"slots": []` تُلغي الدوام كلّه (مقصود).
- حدّ 64 فترة.

---

## 5-ب) رسالة «كل الموظفين مشغولون»

رسالة يكتبها التاجر وتصل العميل حين يبدأ كلامًا جديدًا وكل موظف **متصل** عنده `max_open` محادثة نشطة أو أكثر، أو لا يكون أحد متصلًا. هي نفس الكارت في «إعدادات التذاكر» على الويب. **مطفأة افتراضيًا.**

- **كلام جديد**: محادثة جديدة، أو محادثة مغلقة عادت، أو محادثة مفتوحة كتب فيها العميل ولم يكتب هو ولا أي موظف خلال الـ 60 دقيقة قبل رسالته (ومنها أول رسالة منه بعد حملة). تُقاس من وقت رسالته نفسها.
- **«موظف كتب»**: رسالة وصلت العميل من موظف على المنصة (الويب أو التطبيق)، أو من تطبيق واتساب للأعمال على جوال التاجر. لا تُحسب الحملات ولا الـ flow ولا مفتاح الـ API ولا الرد الآلي ولا المساعد، ولا رسالة فشل إرسالها (`failed`).
- **ما ليس كلامًا لا يُحسب**: التفاعل (👍)، وتعديل رسالة أو حذفها، وإشعارات واتساب، وضغطة زرّ «طلب الموقع» في قالب.
- **المحادثة النشطة**: مفتوحة، مُسندة للموظف، وكتب فيها العميل خلال آخر `window_minutes` دقيقة (60). **المسندة وحدها تُحتسب**: ردّ الموظف دون إسناد لا يجعله مشغولًا، فمع الإسناد «إيقاف» أو «جميع الموظفين» تُرسل فقط حين لا يكون أحد متصلًا.
- **المتصل**: من له نبضة حضور خلال آخر 90 ثانية، من الويب أو التطبيق (`POST /performance/heartbeat`).
- تعمل **والتذاكر مفعّلة فقط**: إن كانت `ticketing_active` = `false` احفظ الإعداد عاديًا، واعرض للتاجر أنها لن تعمل حتى يفعّل التذاكر.
- لا تُرسل خارج أوقات العمل (تكفي رسالة الدوام)، ولا بعد بلوغ حدّ الرسائل، ولا أكثر من مرة للعميل نفسه خلال ساعة.
- القنوات: واتساب، والمحادثة المباشرة، وتيليجرام.

**في المحادثة نفسها** تصل الرسالة للتطبيق كأي رسالة صادرة عادية: `NewChatEvent` على Pusher، وفي `list-messages-from-uuid-to-end(-v2)`، بـ `type: "outbound"` و`user: null` (بلا موظف، كرسالة الدوام). لا نوع جديد. فقط `metadata` فيها علامة إضافية `"busy_notice": true` (كعلامة `location_request`): التطبيق القديم يتجاهلها، والأحدث يقدر يميّز بها الرسالة لو أراد.

### القراءة

```
GET /api/v1/settings/busy-notice
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | الجميع |
| شرط الباقة | لا يوجد |
| المعاملات | لا يوجد |
| الأخطاء | `404` لا منشأة مختارة |

```json
{
  "statusCode": 200,
  "success": true,
  "message": null,
  "data": {
    "active": false,
    "message": "",
    "default_message": "نظراً لانشغال جميع موظفينا بخدمة عملاء آخرين، سنتواصل معك قريباً.",
    "max_open": 1,
    "max_open_limit": 50,
    "window_minutes": 60,
    "ticketing_active": true
  }
}
```

- `message` هو نصّ التاجر كما حُفظ، وقد يكون **فارغًا**. حينها يصل العميل `default_message`، فاعرضه placeholder في خانة النص.
- `max_open_limit` و`window_minutes` من الخادم: لا تكتبهما ثابتين في التطبيق.

### الحفظ

```
POST /api/v1/settings/busy-notice
{
  "active": true,
  "message": "أهلاً {first_name}، كل موظفينا مشغولون الآن وسنعود إليك قريباً",
  "max_open": 3
}
```

**شروط الاستخدام**

| الشرط | القيمة |
|---|---|
| من يستطيع | `owner` · `manager` — الموظّف يتلقّى **403** |
| شرط الباقة | لا يوجد |
| الحقول | كلها اختيارية، ويُحفظ **المُرسَل وحده**: `active` (boolean، ويُقبل `"true"`/`"false"` في multipart؛ `null` يُرفض بـ 400) · `message` (نص أو `null`، 4096 حرفًا كحدّ أقصى؛ الفارغ = النص الافتراضي) · `max_open` (عدد صحيح من 1 إلى 50) |
| الأخطاء | `403` صلاحية · `400` قيمة غير صالحة، ومعها `errors` |

الرد نفس شكل القراءة بعد الحفظ. حقول جهة الاتصال مثل `{first_name}` تعمل في النص (قائمتها من `GET /settings/placeholders`).

---

## 6) الأتمتة الأساسية (الردود الجاهزة)

ردٌّ يُرسل تلقائيًا حين تطابق رسالة العميل كلمة محدَّدة.

```
GET    /api/v1/automation/basic?search=فاتورة
GET    /api/v1/automation/basic/{uuid}
POST   /api/v1/automation/basic
PUT    /api/v1/automation/basic/{uuid}
DELETE /api/v1/automation/basic/{uuid}
```

**شروط الاستخدام**

| النقطة | من يستطيع | ملاحظات |
|---|---|---|
| `GET` القائمة | الجميع | `search` و`page` و`per_page` اختيارية |
| `GET` واحد | الجميع | `404` إن لم يوجد أو كان لمنشأة أخرى |
| `POST` إضافة | `owner` · `manager` | كل الحقول الخمسة **مطلوبة** |
| `PUT` تعديل | `owner` · `manager` | كل الحقول الخمسة **مطلوبة** — التعديل ليس جزئيًا |
| `DELETE` حذف | `owner` · `manager` | حذف **ناعم**: يختفي من القائمة ويبقى أثره |

لا شرط باقة على أيٍّ منها. والموظّف يقرأ ولا يكتب: الكتابة تُعيد له **403**.

### الحقول

```json
{
  "name": "الفواتير",
  "trigger": "فاتورة",
  "match_criteria": "contains",
  "response_type": "text",
  "response": "تجد فاتورتك في حسابك على الموقع، وإن احتجت مساعدة فاكتب لنا"
}
```

| الحقل | القيم |
|---|---|
| `match_criteria` | `exact match` أو `contains` |
| `response_type` | `text` أو `location_request` (طلب موقع العميل — جديد) |
| `response` | النصّ، حتى 4096 حرفاً لـ `text` و**1024** لـ `location_request` (حدّ Meta) |

`location_request`: يرسل الردّ للعميل رسالة «شاركنا موقعك» وتحتها زرّ «إرسال الموقع» من واتساب، و`response` هو نصّ الرسالة (يقبل المتغيّرات). يُحفظ بشكل الويب نفسه، فالردّ الذي أنشأه الويب بهذا النوع يظهر ويُعدَّل من التطبيق. نصّ أطول من 1024 يُرفض بـ **400** على `errors.response`.

الصورة والصوت يحتاجان رفع ملف ولم يُدرجا بعد. الردود القديمة التي نوعها صورة أو صوت **تظهر في القائمة** بنوعها و`response = null` — اعرضها للقراءة ولا تفتحها للتحرير.


---

## 7) متغيّرات الرسائل

تقابل نافذة **«اختر متغيّر»** في الويب. يحتاجها موضعان في التطبيق: **رسالة خارج أوقات العمل** (النقطة 13)، و**نصّ الردّ الجاهز** (النقطتان 16 و17).

```
GET /api/v1/settings/placeholders
```

**شروط الاستخدام**

| النقطة | من يستطيع | ملاحظات |
|---|---|---|
| `GET` القائمة | الجميع | بلا معاملات · بلا ترقيم صفحات · بلا شرط باقة |

### الرد

```json
{
  "statusCode": 200,
  "success": true,
  "data": [
    { "value": "{first_name}", "label": "First name" },
    { "value": "{url:first_name}", "label": "First name (URL encoded)" },
    { "value": "{رقم_الطلب}", "label": "رقم الطلب" },
    { "value": "{url:رقم_الطلب}", "label": "رقم الطلب (URL encoded)" }
  ]
}
```

### كيف يستعملها التطبيق

اعرض `label` زرًّا، وعند الضغط أدرج `value` في موضع المؤشّر داخل نصّ الرسالة. **لا تستبدل شيئًا في التطبيق** — الاستبدال كلّه في الخادم وقت الإرسال، ببيانات جهة الاتصال التي ستصلها الرسالة.

### لماذا endpoint ولا تُكتب في التطبيق

القائمة نصفان: جزء ثابت (الاسم · البريد · الجوال · المجموعة · العنوان · اسم المنشأة…)، وجزء **يخصّ كل منشأة** — الحقول المخصّصة التي يعرّفها العميل في جهات الاتصال. الثاني يتغيّر متى أضاف العميل حقلًا، فحفظه في كود التطبيق يجعله يعرض متغيّرات لا وجود لها أو يُخفي متغيّرات موجودة.

`{url:...}` هي نسخة الحقل بعد ترميز URL — تُستعمل حين يوضع المتغيّر داخل رابط.

**تنبيه**: إن كان الحقل فارغًا عند جهة الاتصال، يصلها الرمز كما هو (`{email}`) — عدا `{group}` فيختفي. تجنّب المتغيّرات التي قد لا يملأها كل العملاء، أو اكتب نصًّا يحتمل فراغها.

---

## 8) استهلاك الباقة

للمالك والمدير (الموظّف `403`). نفس ما تعرضه صفحة «استهلاك الباقة» في إعدادات الويب.

```
GET /api/v1/settings/usage
```

```json
{
  "data": {
    "plan": { "name": "Start", "status": "active", "is_active": true, "valid_until": "2027-11-15T10:30:00+03:00" },
    "cycle": { "start": "2026-11-15T10:30:00+03:00", "end": "2026-12-15T10:30:00+03:00" },
    "limits": [
      { "key": "messages", "period": "monthly", "used": 5, "limit": 60000, "remaining": 59995, "resets_at": "2026-12-15T10:30:00+03:00" },
      { "key": "campaigns", "period": "monthly", "used": 3, "limit": 1000, "remaining": 997, "resets_at": "2026-12-15T10:30:00+03:00" },
      { "key": "contacts", "period": "total", "used": 4, "limit": null, "remaining": null, "resets_at": null },
      { "key": "users", "period": "total", "used": 1, "limit": 4, "remaining": 3, "resets_at": null },
      { "key": "automated_replies", "period": "total", "used": 0, "limit": null, "remaining": null, "resets_at": null }
    ]
  }
}
```

- الرسائل والحملات **شهرية** من تاريخ الدفع، والباقي إجمالي. `limit: null` = بلا حدّ.
- الدفع والاشتراك ساري (ترقية، تجديد مبكر، أو شراء الباقة نفسها) يبدأ شهراً جديداً يحمل ما استُهلك فوق نصيب الأيام التي مضت، فقد لا يبدأ `used` من صفر. التفاصيل في [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md).
- `resets_at: null` أيضاً حين لا يبقى الاشتراك سارياً حتى موعد التصفير (لا تصفير بلا تجديد).
- التواريخ ISO 8601 بتوقيت المنشأة.
- عند بلوغ حدّ الرسائل ترفض نقاط الإرسال بـ `403` ومعه `"code": "message_limit_reached"`. التفاصيل في [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md).

---

## ملخّص النقاط

| # | النقطة | الصلاحية |
|---|---|---|
| 1 | `GET /reports/agent-performance` | owner · manager |
| 2 | `GET /reports/ratings` | owner · manager |
| 3 | `DELETE /reports/ratings/{uuid}` | **owner فقط** |
| 4 | `GET /reports/activity-log` | owner · manager |
| 5 | `GET /tickets` | الكل (الموظّف يرى تذاكره) |
| 6 | `GET /tickets/summary` | الكل |
| 7 | `GET /profile` | الكل |
| 8 | `PUT /profile` | الكل |
| 9 | `PUT /profile/password` | الكل |
| 10 | `GET /settings/general` | الكل |
| 11 | `POST /settings/general` | owner · manager |
| 12 | `GET /settings/working-hours` | الكل |
| 13 | `POST /settings/working-hours` | owner · manager |
| 14 | `GET /automation/basic` | الكل |
| 15 | `GET /automation/basic/{uuid}` | الكل |
| 16 | `POST /automation/basic` | owner · manager |
| 17 | `PUT /automation/basic/{uuid}` | owner · manager |
| 18 | `DELETE /automation/basic/{uuid}` | owner · manager |
| 19 | `GET /settings/placeholders` | الكل |
| 20 | `POST /performance/heartbeat` | الكل |
| 21 | `POST /performance/offline` | الكل |
| 22 | `GET /performance/status` | owner · manager |

**نقاط القنوات (١٦ نوفمبر)** — موثّقة في [MOBILE_CHANNELS_IMPLEMENTATION.md](MOBILE_CHANNELS_IMPLEMENTATION.md):

| # | النقطة | الصلاحية |
|---|---|---|
| 23 | `GET /channels` | الكل |
| 24 | `GET /settings/channels` | owner · manager |
| 25 | `POST /settings/channels` | owner · manager |
| 26 | `DELETE /settings/channels/{uuid}` | owner · manager |
| 27 | `DELETE /settings/channels/whatsapp` | owner · manager |
| 28 | `GET /settings/channels/email` | owner · manager |
| 29 | `POST /settings/channels/email` | owner · manager |
| 30 | `POST /settings/channels/email/test` | owner · manager |
| 31 | `GET /settings/webchat` | owner · manager + إضافة Web Chat |
| 32 | `POST /settings/webchat` | owner · manager + إضافة Web Chat |
| 33 | `POST /settings/webchat/logo` · `DELETE /settings/webchat/logo` | owner · manager + إضافة Web Chat |
| 34 | `POST /settings/webchat/rotate-key` | owner · manager + إضافة Web Chat |
| 35 | `POST /settings/webchat/faqs` · `POST /settings/webchat/faqs/{id}` · `DELETE /settings/webchat/faqs/{id}` · `POST /settings/webchat/faqs/reorder` | owner · manager + إضافة Web Chat |

**استهلاك الباقة والحملات وقوالب القنوات (٢٤ نوفمبر)** — موثّقة في [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md):

| # | النقطة | الصلاحية |
|---|---|---|
| 36 | `GET /settings/usage` | owner · manager |
| 37 | `GET /channel-templates/{telegram\|email}` · `GET /channel-templates/{channel}/{uuid}` | الكل |
| 38 | `POST /channel-templates/{channel}` · `POST /channel-templates/{channel}/{uuid}` · `DELETE /channel-templates/{channel}/{uuid}` · `POST /channel-templates/email/images` | الكل · اشتراك فعّال |

**رسالة «كل الموظفين مشغولون» (٢٥ نوفمبر)** — القسم [5-ب](#5-ب-رسالة-كل-الموظفين-مشغولون):

| # | النقطة | الصلاحية |
|---|---|---|
| 39 | `GET /settings/busy-notice` | الكل |
| 40 | `POST /settings/busy-notice` | owner · manager |

**من يرد على المحادثة (٢٩ نوفمبر)** — «أول من يرد يستلم المحادثة» و«منع ردّين في الوقت نفسه»، موثّقة في [MOBILE_CONVERSATION_OWNERSHIP.md](MOBILE_CONVERSATION_OWNERSHIP.md): `reply_state` في تفاصيل جهة الاتصال، ورفض الإرسال بـ `409`، وحدثان جديدان على قناة المستخدم.

| # | النقطة | الصلاحية |
|---|---|---|
| 41 | `POST /chats/{id\|uuid}/reply-lock` | الكل |
| 42 | `DELETE /chats/{id\|uuid}/reply-lock` | الكل |

---

## ملاحظات للتنفيذ

**403 ليست خطأ برمجيًا.** تعني إمّا أن الصلاحية لا تسمح، أو أن الباقة لا تتضمّن الميزة، أو (مع `code: "message_limit_reached"`) أن المنشأة بلغت حدّ رسائل شهرها. اعرض `message` كما هو — نصّه مترجم وجاهز.

**عزل المنشأة مضمون في كل نقطة.** بيانات منشأة أخرى لا تظهر ولا تُعدَّل ولو عُرف معرّفها، وتعود 404 لا 403 كي لا يُستدلّ على وجودها.

**لا تفترض وجود `data` في ردود الخطأ** — الغلاف يحمل `statusCode` و`success` و`message` فقط.

## Channel not in the plan (new, 22 December 2026)

`403` with `"code": "channel_not_in_plan"` means the plan of the organization does not include this channel. Show `message` as it arrives and do not retry. See "Channels in the plan" in [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md).
