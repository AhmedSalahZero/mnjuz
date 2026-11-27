# رسائل الشات — الأعمدة وقيمها لتطبيق الموبايل

## 0) أي قناة يتكلّم عنها هذا التقرير؟

| القناة | ماذا تحمل | هل هي موضوع هذا التقرير؟ |
|---|---|---|
| `GET /api/v1/list-messages-from-uuid-to-end` (و v2) | الرسالة كاملة | ✅ |
| **Pusher** — `NewChatEvent` على `chats.ch{orgId}.{userId}` | نفس الرسالة كاملة | ✅ |
| **Firebase (FCM)** — إشعار الجوال | عنوان + نصّ + معرّفات فقط | ❌ (انظر آخر التقرير، القسم 8) |

كل الأمثلة في هذا التقرير هي **`value` الرسالة** كما تصل من REST ومن Pusher.
تحقّقنا من تطابق المسارين: `ApiController::formatChatValue` (REST) و`ChatBroadcastPayloadBuilder::buildMinimalValue` (Pusher) يُخرجان **نفس المفاتيح ونفس القيم** بايتاً ببايت — عدا مفاتيح القناة: كلاهما يحمل `channel` و`channel_identifier`، وPusher وحده يحمل `channel_username` (انظر [MOBILE_CHANNELS_IMPLEMENTATION.md](MOBILE_CHANNELS_IMPLEMENTATION.md)). الفارق الوحيد أن حمولة Pusher قد **تُقلَّص** إن تجاوزت 10KB (تُحذف `contact_full_name` ثم `phone` ثم تُقصّ `logs` ثم `metadata`)، بينما REST لا تُقلَّص أبداً.

**إشعار Firebase ليس رسالة** — لا يحمل `metadata` ولا `media` ولا `id` الرسالة. لا تبنِ عليه فقاعة؛ استخدمه لإيقاظ التطبيق ثم اقرأ الرسالة من REST أو Pusher.

---

## 1) الغلاف

**REST:** `data[]` عنصر لكل جهة اتصال:

| العمود | القيمة | nullable |
|---|---|---|
| `contact_id` | int | لا |
| `last_inbound_chat_created_at` | `"2026-08-24 10:00:00"` | **نعم** |
| `is_blocked` | bool | نعم |
| `ticket_status` | `open` / `pending` / `closed` | **نعم** (لا تذكرة) |
| `ticket_assigned_to` | int (user id) | **نعم** |
| `unread_messages_count` | int | لا |
| `contact_categories` | `[{id, name, background_color, text_color}]` | لا (قد تكون `[]`) |
| `messages` | `[{type, value}]` | لا |
| `pagination` | `{page, per_page, total_contacts, last_page}` | **يغيب كلياً** بدون `per_page` |

`messages[i].type` = `chat` أو `ticket` أو `notes`. **الرسالة الفعلية = `chat` فقط**، وباقي هذا التقرير عنها.

**Pusher:** `{ "chat": [ { "type": "chat", "value": {...}, "tempMessageId": "..." } ] }`
قد يصل بدون مصفوفة: `{ "chat": { "type": "chat", "value": {...} } }`. `tempMessageId` يظهر عند الإرسال من التطبيق فقط.

---

## 2) أعمدة `value` — مشتركة لكل الأنواع

| العمود | القيمة | nullable |
|---|---|---|
| `id` | int — معرّف الرسالة | لا |
| `uuid` | string — معرّف الرسالة عندنا، أو `msg_uuid` المرسل من التطبيق إن أُرسل | لا (العمود NOT NULL) |
| `contact_uuid` | string | نعم |
| `contact_id` | int | نعم |
| `is_new_contact` | bool — دائماً `false` في REST | لا |
| `phone` | `"9665XXXXXXX"` | **نعم** (يُحذف عند ضغط حجم Pusher، و`null` دائماً لجهات القنوات الأخرى) |
| `formatted_phone_number` | `"+966 5X XXX XXXX"` | **نعم** (نفس السبب) |
| `contact_full_name` | string ≤120 بايت | **نعم** |
| `organization_id` | int | نادراً |
| `latest_chat_created_at` | datetime | نعم |
| `is_blocked` / `is_favorite` | **يصل `0` / `1` كأرقام لا `true`/`false`** | نعم |
| `unread_messages_count` | int | لا |
| `created_at` | `"2026-08-24 10:00:04"` | نادراً |
| `deleted_at` | datetime — غير null ⇒ الرسالة محذوفة | **نعم غالباً** |
| `metadata` | **string JSON** (محتوى الرسالة) | **نعم** (قد يصل `"{}"` أو `null` عند الضغط) |
| `type` | `inbound` / `outbound` — **اتجاه لا نوع** | لا |
| `wam_id` | `"wamid.…"` | نعم |
| `channel` | `whatsapp` · `telegram` · `messenger` · `instagram` · `tiktok` · `webchat` | لا (القديم `whatsapp`). في v2 قناة الرسالة — كانت `whatsapp` دائماً قبل ١٦ نوفمبر |
| `channel_identifier` | معرّف العميل لدى المنصّة — v1 وPusher فقط | **نعم** (`null` لواتساب) |
| `status` | `accepted` · `sent` · `delivered` · `read` · `failed` فقط | **نعم** (أي قيمة أخرى تُحوَّل null، و`played` ⇒ `delivered`) |
| `media` | object (جدول 3) | **نعم** |
| `logs` | array (جدول 4) | لا (قد تكون `[]`) |
| `user` | `{"full_name": "..."}` — المُرسِل | **نعم** (دائماً null في الوارد) |

> `user.full_name` هو الحقل الوحيد. `first_name` / `last_name` لم يعودا يخرجان، وقد يصل `""`.

في **v2** حقول جهة الاتصال (`contact_uuid`, `contact_id`, `phone`, `formatted_phone_number`, `contact_full_name`, `is_blocked`, `is_favorite`, `unread_messages_count`, `latest_chat_created_at`, `is_new_contact`, `organization_id`) لا تتكرّر داخل الرسالة — تأتي مرة واحدة في كائن `contact`، ومعها منذ ١٦ نوفمبر `channel` و`channel_identifier` و`channel_username` و`messaging_window_hours`.

---

## 3) `value.media` — للأنواع image/video/audio/document/sticker فقط

| العمود | القيمة | nullable |
|---|---|---|
| `type` | MIME: `image/jpeg` · `video/mp4` · `audio/ogg` · `application/pdf` | نعم |
| `size` | بايت — **قد يصل string لا int** | نعم |
| `path` | رابط كامل، مقصوص لـ200 بايت | نعم / قد يكون `""` |
| `name` | اسم الملف، مقصوص لـ80 بايت — غالباً `"N/A"` في الوارد | نعم |

`media == null` أو `path` فارغ ⇒ اعرض «المحتوى غير متاح».

---

## 4) `value.logs` — آخر 6 (أو 2 عند ضغط Pusher)

| العمود | القيمة | nullable |
|---|---|---|
| `logs[i].metadata` | **string JSON** يحوي `status` / `errors` / `id` فقط | لا |

---


**مثال كامل — رسالة صادرة مقروءة بثلاثة سجلات حالة:**

```json
{
  "id": 3279809,
  "uuid": "22fd78ee-c759-4a6e-9036-65bb805fddb8",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:15:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"text\":{\"body\":\"وعليكم السلام، تفضّل كيف أقدر أساعدك؟\"}}",
  "type": "outbound",
  "wam_id": "wamid.SEED.841936A668FF",
  "status": "read",
  "media": null,
  "logs": [
    {
      "metadata": "{\"id\":\"wamid.SEED.841936A668FF\",\"status\":\"sent\"}"
    },
    {
      "metadata": "{\"id\":\"wamid.SEED.841936A668FF\",\"status\":\"delivered\"}"
    },
    {
      "metadata": "{\"id\":\"wamid.SEED.841936A668FF\",\"status\":\"read\"}"
    }
  ],
  "user": {
    "full_name": "غاليه الدوسري"
  }
}
```

## 5) `metadata` حسب النوع

`metadata` نص JSON. بعد فكّه: `metadata.type` هو نوع المحتوى، والكتلة الداخلية `metadata[type]` **قد تكون `null`** (الخادم يحوّل الفارغ إلى null صراحةً).

> كل «مثال كامل» أدناه هو **مخرَج حقيقي** من نفس الكود الذي يبني رد الـAPI والبثّ (`ChatBroadcastPayloadBuilder`)، مأخوذ من محادثة الاختبار في القسم 7 — منسوخ كما هو بلا تحرير. لاحظ أن `metadata` فيه **نصّ** لا object.

### 5.1 `text`

```json
{"type":"text","text":{"body":"مرحباً"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `text` | object | نعم |
| `text.body` | نصّ الرسالة | نعم |
| `text.footer` | نصّ تذييل القالب | نعم غالباً |
| `header.text` | عنوان القالب | نعم غالباً |
| `buttons` | `[{type,text,value,parameters}]` أزرار قالب صادر | نعم (غائب غالباً) |
| `buttons[i].type` | `URL` · `QUICK_REPLY` · `PHONE_NUMBER` · `COPY_CODE` | نعم |
| `buttons[i].text` | نصّ الزر | نعم |
| `buttons[i].value` | الرابط/الرقم/الكود | نعم |
| `location_request` | `true` = رسالة «شاركنا موقعك» | نعم (غائب غالباً) |


**مثال كامل — نصّ وارد:**

```json
{
  "id": 3279808,
  "uuid": "97014b05-c8b2-44fb-8354-12c816e80982",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:13:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"text\":{\"body\":\"السلام عليكم، عندي استفسار عن الطلب.\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.58CFDFD716D4",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```


**مثال كامل — قالب صادر بعنوان وأزرار:**

```json
{
  "id": 3279810,
  "uuid": "0f8bc72f-3297-4f11-bba8-33f15fcfdafe",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:17:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"header\":{\"text\":\"تأكيد الطلب\"},\"text\":{\"body\":\"طلبك رقم 12345 قيد التجهيز.\",\"footer\":\"منجز\"},\"buttons\":[{\"type\":\"URL\",\"text\":\"تتبّع الطلب\",\"value\":\"https://example.com/track/12345\"},{\"type\":\"QUICK_REPLY\",\"text\":\"إلغاء الطلب\",\"value\":null},{\"type\":\"PHONE_NUMBER\",\"text\":\"اتصل بنا\",\"value\":\"+966500000001\"},{\"type\":\"COPY_CODE\",\"text\":\"نسخ الكود\",\"value\":\"MNJZ2026\"}]}",
  "type": "outbound",
  "wam_id": "wamid.SEED.646555274060",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": {
    "full_name": "غاليه الدوسري"
  }
}
```

### 5.2 `image`

```json
{"type":"image","image":{"caption":"الفاتورة"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `image` | object | نعم |
| `image.caption` | التعليق — قد يصل `""` أو `"null"` (عاملها فارغة) | **نعم غالباً** |
| `image.mime_type` | صادر فقط؛ استخدم `media.type` بدله | نعم |
| `buttons` | نفس جدول text | نعم (غائب غالباً) |

الملف: `value.media.path`.


**مثال كامل — صورة واردة بتعليق:**

```json
{
  "id": 3279812,
  "uuid": "2325bf4b-53b7-4899-a64b-4a54b29b187e",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:21:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"image\",\"image\":{\"caption\":\"الفاتورة المرفقة\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.7964BF61FE2B",
  "status": "delivered",
  "media": {
    "type": "image/jpeg",
    "size": "6080",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/photo.jpg",
    "name": "N/A"
  },
  "logs": [],
  "user": null
}
```

### 5.3 `video`

```json
{"type":"video","video":{"caption":null}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `video` | object | نعم |
| `video.caption` | التعليق | **نعم غالباً** |
| `buttons` | نفس جدول text | نعم (غائب غالباً) |
| `transcode_retry_status` | `"retrying"` / `"failed"` — أثناء إعادة الإرسال | نعم (غائب غالباً) |
| `transcode_retry_count` | `1` | نعم (غائب غالباً) |

`retrying` ⇒ اعرض «يُعاد الإرسال» لا «فشل».


**مثال كامل — فيديو وارد:**

```json
{
  "id": 3279815,
  "uuid": "8a30716a-d0c8-47b2-8bf2-7e5ae854289b",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:27:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"video\",\"video\":{\"caption\":\"شاهد المشكلة في الفيديو\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.27440AD5C9D1",
  "status": "delivered",
  "media": {
    "type": "video/mp4",
    "size": "43136",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/clip.mp4",
    "name": "N/A"
  },
  "logs": [],
  "user": null
}
```


**مثال كامل — فيديو صادر فشل وتُعاد محاولته:**

```json
{
  "id": 3279816,
  "uuid": "92bfbd9e-3d1f-4633-a219-c99e4eb1a636",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:29:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"video\",\"video\":{\"caption\":null},\"transcode_retry_status\":\"retrying\",\"transcode_retry_count\":1}",
  "type": "outbound",
  "wam_id": "wamid.SEED.658FC08C38FF",
  "status": "failed",
  "media": {
    "type": "video/mp4",
    "size": "43136",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/clip.mp4",
    "name": "clip.mp4"
  },
  "logs": [
    {
      "metadata": "{\"id\":\"wamid.SEED.658FC08C38FF\",\"status\":\"failed\",\"errors\":[{\"code\":131053,\"title\":\"Media upload error\"}]}"
    }
  ],
  "user": {
    "full_name": "غاليه الدوسري"
  }
}
```

### 5.4 `audio`

```json
{"type":"audio","audio":{"voice":true}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `audio` | object | نعم |
| `audio.voice` | `true` = ملاحظة صوتية، غيرها = ملف صوتي | **نعم** |
| `audio.mime_type` | صادر فقط | نعم |
| `transcript` | تفريغ نصّي — على مستوى `metadata` لا داخل `audio` | نعم (غائب غالباً) |

لا يوجد caption للصوت إطلاقاً.


**مثال كامل — ملاحظة صوتية واردة:**

```json
{
  "id": 3279817,
  "uuid": "11abbb23-f432-4356-a919-37661e4c096d",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:31:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"audio\",\"audio\":{\"voice\":true}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.ACD1AB5D8487",
  "status": "delivered",
  "media": {
    "type": "audio/ogg",
    "size": "37671",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/voice.ogg",
    "name": "N/A"
  },
  "logs": [],
  "user": null
}
```

### 5.5 `document`

```json
{"type":"document","document":{"filename":"invoice.pdf"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `document` | object | نعم |
| `document.filename` | اسم الملف (وارد) | نعم |
| `document.caption` | صادر فقط | **نعم دائماً في الوارد** |
| `document.mime_type` | صادر فقط | نعم |

الاسم للعرض: `media.name` ثم `document.filename`.


**مثال كامل — مستند وارد:**

```json
{
  "id": 3279819,
  "uuid": "d47ff47c-2006-4268-b9c1-1262e3305c6c",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:35:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"document\",\"document\":{\"filename\":\"invoice.pdf\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.B921BE2CA460",
  "status": "delivered",
  "media": {
    "type": "application/pdf",
    "size": "544",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/offer.pdf",
    "name": "invoice.pdf"
  },
  "logs": [],
  "user": null
}
```

### 5.6 `sticker`

```json
{"type":"sticker","sticker":null}
```

| العمود | القيمة | nullable |
|---|---|---|
| `sticker` | **دائماً فارغ عملياً** — لا تقرأ داخله | **نعم (الحالة الطبيعية)** |

المحتوى كله = `media.path` (webp).


**مثال كامل — ملصق وارد:**

```json
{
  "id": 3279821,
  "uuid": "8a1217d5-43ca-4cdc-8fc3-87cca911beb5",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:39:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"sticker\",\"sticker\":null}",
  "type": "inbound",
  "wam_id": "wamid.SEED.29F49D28E9D1",
  "status": "delivered",
  "media": {
    "type": "image/webp",
    "size": "2052",
    "path": "http://127.0.0.1:8000/media/public/seed-message-types/sticker.webp",
    "name": "N/A"
  },
  "logs": [],
  "user": null
}
```

### 5.7 `location`

```json
{"type":"location","location":{"latitude":21.485811,"longitude":39.192505}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `location` | object | نادراً نعم |
| `location.latitude` | رقم — **قد يصل int أو double** | لا (بدونه لا خريطة) |
| `location.longitude` | رقم | لا |
| `location.name` | اسم المكان | **نعم غالباً** |
| `location.address` | العنوان | **نعم غالباً** |
| `location.url` | رابط خرائط (وارد أحياناً) | **نعم غالباً** |
| `context.id` | wamid رسالة «طلب الموقع» التي يردّ عليها | نعم (غائب غالباً) |

لا يوجد `media` لهذا النوع.


**مثال كامل — موقع وارد ردّاً على طلب موقع:**

```json
{
  "id": 3279822,
  "uuid": "14a0e319-de47-47dd-b6c1-8fee27111085",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:41:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"location\",\"location\":{\"latitude\":21.485811,\"longitude\":39.192505,\"name\":\"فرع الروضة\",\"address\":\"الروضة، جدة\",\"url\":\"https://maps.google.com/?q=21.485811,39.192505\"},\"context\":{\"id\":\"wamid.SEED.LOCREQ\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.1E65D76BC9A0",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```


**مثال كامل — موقع صادر:**

```json
{
  "id": 3279823,
  "uuid": "02906abb-a229-4371-b1b5-809925e728a4",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:43:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"location\",\"location\":{\"latitude\":24.774265,\"longitude\":46.738586}}",
  "type": "outbound",
  "wam_id": "wamid.SEED.6609A6F83775",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": {
    "full_name": "غاليه الدوسري"
  }
}
```

### 5.8 `contacts`

```json
{"type":"contacts","contacts":[{"name":{"formatted_name":"محمد أحمد"},"phones":[{"phone":"+9665X","wa_id":"9665X","type":"CELL"}]}]}
```

| العمود | القيمة | nullable |
|---|---|---|
| `contacts` | array (قد تحوي أكثر من جهة) | **نعم** (`null` أو `[]`) |
| `contacts[i].name.formatted_name` | الاسم الجاهز | نعم |
| `contacts[i].name.first_name` / `last_name` | الاحتياطي | نعم |
| `contacts[i].phones[j].phone` | الرقم | نعم |
| `contacts[i].phones[j].wa_id` | رقم واتساب بلا `+` | نعم |
| `contacts[i].phones[j].type` | `CELL` / `WORK` | نعم |
| `contacts[i].emails[j].email` | البريد | نعم |
| `contacts[i].org.company` | الشركة | نعم |
| `contacts[i].addresses` / `urls` / `birthday` | كما وصلت | نعم |
| `vcard` | **محذوف — لا يصل** | — |


**مثال كامل — مشاركة جهتَي اتصال:**

```json
{
  "id": 3279824,
  "uuid": "c2b33afc-f634-471b-9557-a4cabce136e5",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:45:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"contacts\",\"contacts\":[{\"name\":{\"formatted_name\":\"محمد أحمد\",\"first_name\":\"محمد\",\"last_name\":\"أحمد\",\"middle_name\":null,\"prefix\":null,\"suffix\":null},\"phones\":[{\"phone\":\"+966551112233\",\"wa_id\":\"966551112233\",\"type\":\"CELL\"}],\"emails\":[{\"email\":\"m@example.com\",\"type\":\"WORK\"}],\"org\":{\"company\":\"شركة النور\",\"department\":null,\"title\":null},\"addresses\":[],\"urls\":[],\"birthday\":null},{\"name\":{\"first_name\":\"سالم\",\"last_name\":null},\"phones\":[{\"wa_id\":\"966554445566\"}]}]}",
  "type": "inbound",
  "wam_id": "wamid.SEED.F50D9B8CDC8D",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.9 `interactive` — وارد فقط (ردّ العميل على زر/قائمة)

```json
{"type":"interactive","interactive":{"type":"button_reply","button_reply":{"id":"btn_yes","title":"أوافق"}}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `interactive` | object | **نعم** |
| `interactive.type` | `button_reply` / `list_reply` / غيرها | نعم |
| `interactive.button_reply.id` | معرّف الزر | نعم |
| `interactive.button_reply.title` | النصّ المعروض | نعم |
| `interactive.list_reply.id` | معرّف العنصر | نعم |
| `interactive.list_reply.title` | العنوان | نعم |
| `interactive.list_reply.description` | الوصف | **نعم غالباً** |

نوع غير معروف ⇒ اعرض «رسالة تفاعلية».


**مثال كامل — ردّ على زر:**

```json
{
  "id": 3279826,
  "uuid": "02566310-1665-4ae2-b9c3-d26b554721ac",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:49:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"interactive\",\"interactive\":{\"type\":\"button_reply\",\"button_reply\":{\"id\":\"btn_yes\",\"title\":\"أوافق\"}}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.F2F0F72F075D",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.10 `button` — وارد فقط (ردّ على زر قالب)

```json
{"type":"button","button":{"text":"نعم","payload":"YES"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `button` | object | نعم |
| `button.text` | النصّ المعروض | نعم |
| `button.payload` | القيمة الداخلية | نعم |

**اعرض `button.text` دائماً لا `payload`.** ضغطة زرّ «مشاركة الموقع» في قالب تصل `payload` بقيمة داخلية `mnjz:location_request:<uuid القالب>`، وبعدها مباشرةً رسالة صادرة `location_request: true` (5.1) أرسلها النظام، ثم موقع العميل (5.7) حين يشاركه.


**مثال كامل — ردّ على زر قالب:**

```json
{
  "id": 3279830,
  "uuid": "880a671e-0266-4476-9c90-32ec5637e674",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:57:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"button\",\"button\":{\"text\":\"نعم\",\"payload\":\"YES\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.6A3DDAD9EADE",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.11 `system` — وارد (تغيّر رقم العميل)

```json
{"type":"system","system":{"body":"changed to +9665Y","type":"user_changed_number","wa_id":"9665YYYYYYY"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `system` | object | نعم |
| `system.body` | نصّ جاهز للعرض | نعم |
| `system.type` | `user_changed_number` | نعم |
| `system.wa_id` | الرقم الجديد | نعم |


**مثال كامل — تغيّر رقم العميل:**

```json
{
  "id": 3279831,
  "uuid": "011470af-cff9-4275-89e7-eb1850f4e74f",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:59:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"system\",\"system\":{\"body\":\"تم تغيير الرقم إلى +966500000009\",\"type\":\"user_changed_number\",\"wa_id\":\"966500000009\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.BDAC9DBB7B2E",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.12 `edit` — وارد (العميل عدّل رسالته)

```json
{"type":"edit","edit":{"original_message_id":"wamid.…","message":{"type":"text","text":{"body":"النصّ الجديد"}}}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `edit` | object | نعم |
| `edit.original_message_id` | wamid الأصلية | نعم |
| `edit.message.text.body` | النصّ بعد التعديل | نعم |


**مثال كامل — رسالة معدَّلة:**

```json
{
  "id": 3279832,
  "uuid": "9d5be5ef-7a3d-4086-abd2-81f1667ecacd",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 19:01:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"edit\",\"edit\":{\"original_message_id\":\"wamid.SEED.ORIGINAL\",\"message\":{\"type\":\"text\",\"text\":{\"body\":\"النصّ بعد التعديل\"}}}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.3760B01D68F7",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.13 `revoke` — وارد (حذف للجميع)

```json
{"type":"revoke","revoke":{"original_message_id":"wamid.…"}}
```

| العمود | القيمة | nullable |
|---|---|---|
| `revoke` | object | نعم |
| `revoke.original_message_id` | wamid الأصلية | نعم |

لا محتوى — اعرض «تم حذف هذه الرسالة». (غير `value.deleted_at` وهو حذف من داخل نظامنا.)


**مثال كامل — رسالة محذوفة للجميع:**

```json
{
  "id": 3279833,
  "uuid": "f25f743f-c5fd-4262-807b-ffcc5c18873c",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 19:03:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"revoke\",\"revoke\":{\"original_message_id\":\"wamid.SEED.ORIGINAL\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.2B5A32CD3A94",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.14 `unsupported` — وارد

```json
{"type":"unsupported","errors":[{"code":131051,"error_data":{"details":"Message type is not currently supported."}}]}
```

| العمود | القيمة | nullable |
|---|---|---|
| `errors` | array | **نعم** (احرسها قبل `[0]`) |
| `errors[0].code` | رقم خطأ Meta | نعم |
| `errors[0].error_data.details` | وصف الخطأ | نعم — **غائب** في Telegram وTikTok وماسنجر (فيها `title` وحده) |
| `unsupported_type` | ما تقوله Meta عمّا أرسله العميل: `unknown` غالباً، أو `edit`، `video_note`… | نعم — مفتاح جديد (٢٦ نوفمبر)، للدعم لا للعرض |
| `unsupported` | منذ ظهر 9 فبراير 2026: `null` في ردود القوائم (`list-messages-from-uuid-to-end` و`-v2`)، وغائب تماماً في البثّ المباشر للرسالة الجديدة. و106 صفوف أقدم (31 يناير – 9 فبراير الساعة 10 صباحاً) حُفظت خاماً فيصل فيها object مثل `{"type":"unknown"}` | نعم — أو غائب، أو object في الصفوف القديمة |

> **إضافة (٢٦ نوفمبر) — ما يعرضه التطبيق:** هذه الرسالة **لم يُرسل واتساب محتواها أصلاً**، ولا سبيل إليه من أي API. نصّ Meta الإنجليزي جعل الموظّفين يظنّون أن النظام أضاع بيانات العميل، فالداشبورد صار يعرض جملةً تقول ما حدث وما العمل. المطلوب من التطبيق الشيء نفسه:
>
> | الحالة | النصّ العربي | النصّ الإنجليزي |
> |---|---|---|
> | واتساب، وارد (`type = inbound`) | رفض واتساب صيغة الرسالة المرسلة من العميل. اطلب من العميل إعادة إرسالها أو إرسال صورة من الشاشة. | WhatsApp rejected the format of this customer message. Ask the customer to resend it or send a screenshot. |
> | واتساب، صادر من تطبيق واتساب للأعمال | لم يُرسل واتساب محتوى هذه الرسالة. | WhatsApp did not deliver the content of this message. |
> | قناة أخرى (`channel` ليس `whatsapp`) | لا يمكن عرض هذا النوع من الرسائل هنا. | This message type cannot be displayed here. |
>
> - `channel` الفارغ أو الغائب = واتساب (صفوف قديمة).
> - `errors[0].code` يُعرض تحت الجملة بخطّ صغير إن وُجد («رمز الخطأ : 131051»)، ولا يُعرض إن غاب.
> - **لا تقرأ `error_data.details` دون حارس:** في القنوات الأخرى غائب، وقراءته كانت تُسقط فقاعة الداشبورد فارغة.
> - **علامة الألبوم:** أغلب هذه الرسائل (73% في الإنتاج) ليست رسالة ضائعة، بل علامة يرسلها واتساب قبل مجموعة صور، والصور نفسها تصل تحتها. القاعدة والنصّ في القسم 9 («علامة الألبوم من واتساب»).

---


**مثال كامل — رسالة غير مدعومة:**

```json
{
  "id": 3279834,
  "uuid": "ef50c30c-c6ce-43cf-8b0f-cd51dfa6f709",
  "contact_uuid": "4895c0cc-0366-4650-8aa9-ff83e6e36160",
  "contact_id": 839286,
  "is_new_contact": false,
  "phone": "+966500000000",
  "formatted_phone_number": "+966 50 000 0000",
  "organization_id": 211,
  "latest_chat_created_at": "2026-08-24 16:15:48",
  "is_blocked": 0,
  "is_favorite": 0,
  "contact_full_name": "اختبار أنواع الرسائل",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 19:05:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"unsupported\",\"errors\":[{\"code\":131051,\"title\":\"Message type not supported\",\"error_data\":{\"details\":\"Message type is not currently supported.\"}}]}",
  "type": "inbound",
  "wam_id": "wamid.SEED.212D7D7B358A",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

## 6) أنواع لن تصل / غير معروضة

| النوع | الحالة |
|---|---|
| `reaction` | **مستبعَد من كل الاستعلامات والبثّ** — لن يصل التطبيق أبداً |
| `template` | القوالب الصادرة تُخزَّن `text`/`image`/`video`/`document`؛ وصول `template` نادر وغير مدعوم |
| أي نوع جديد من واتساب | يصل خاماً — التعامل معه في `default`: «لا يمكن عرض هذا النوع» |

---

## 7) محادثة اختبار فيها كل الأنواع

لا توجد في الإنتاج جهة اتصال واحدة تجمع الأنواع كلها (أقصى تغطية 9 من 14)، فيوجد seeder يبنيها:

```bash
SEED_ORG_ID=211 SEED_MEDIA_BASE_URL=http://127.0.0.1:8000 \
  php artisan db:seed --class=ChatMessageTypesSeeder
```

- ينشئ جهة اتصال `+966500000000` ويضع عليها **56 رسالة** تغطّي الـ14 نوعاً + الحالات الحافّة + حالات الألبوم.
- يولّد ملفات ميديا حقيقية (jpg · mp4 · ogg · pdf · webp) تحت `storage/app/public/seed-message-types`.
- إعادة التشغيل تمسح وتبني من جديد (لا تُكرّر).
- متغيّرات: `SEED_ORG_ID` · `SEED_TEST_PHONE` · `SEED_MEDIA_BASE_URL`.

حالات مقصودة داخل المحادثة يجب أن يتعامل معها التطبيق:

| الحالة | المتوقَّع |
|---|---|
| `image` بلا `media` | «المحتوى غير متاح» لا انهيار |
| `video` بـ`transcode_retry_status: retrying` | «يُعاد الإرسال» لا «فشل» |
| `contacts: []` | يصل `null` — يُعامل كقائمة فارغة |
| `interactive.type = nfm_reply` | فقاعة عامّة «رسالة تفاعلية» |
| `unsupported` بلا `errors` | نصّ عام بلا قراءة `errors[0]` |
| `reaction` | **لا يظهر في رد الـAPI إطلاقاً** |
| `order` (نوع مجهول) | يقع في `default` |
| رسالة بـ`deleted_at` | تُعرض كمحذوفة |

### حالات الألبوم في آخر المحادثة

آخر جزء من المحادثة مخصص للألبوم (القسم 9). ستة مواضع يجب أن تُجمع، وثلاثة يجب ألا تُجمع:

| الحالة | المتوقَّع |
|---|---|
| صورتان بينهما 4 ثوانٍ | ألبوم — أصغر مجموعة ممكنة |
| خمس صور | **أربع بلاطات و«+1»** على الرابعة |
| صورة + فيديو + صورة | ألبوم واحد. الفيديو بلاطة عليها علامة تشغيل، ولا يُفتح في معاينة الصور |
| ألبوم فيه رسالة `failed` | الحالة المجمّعة **`failed`** — الأدنى يحكم |
| ألبوم فيه صورة بلا `media` | بلاطة «المحتوى غير متاح» **تبقى داخل المجموعة** |
| صورتان واردتان | ألبوم — الاتجاه لا يمنع الضم، لكن الوارد لا يُضم إلى الصادر |
| صورة + مستند + صورة | **ثلاث فقاعات** — المستند يقطع المجموعة |
| صورتان بينهما 3 دقائق | **فقاعتان** — الفجوة أطول من 60 ثانية |
| مستند كبير (`catalog-2026.pdf`) | يمثل ملفًا رُفع عبر chunks. الشكل الواصل واحد سواء رُفع في request واحد أو على قطع |

التعليق يوضع على أول رسالة في المجموعة فقط، وهو ما يظهر تحت الألبوم كله.

---

## 8) إشعار Firebase (FCM) — للتفريق فقط

يُرسَل بجانب البثّ لا بدلاً منه (`SendNewChatPushNotificationJob`)، وشكله مختلف تماماً:

```json
{
  "message": {
    "token": "<device_token>",
    "notification": {
      "title": "اختبار أنواع الرسائل",
      "body": "📷 صورة: الفاتورة المرفقة"
    },
    "android": { "notification": { "sound": "on_notification.wav", "color": "#0A0A0A" } },
    "apns":    { "payload": { "aps": { "sound": "on_notification.wav" } } },
    "data": {
      "contactFullName": "اختبار أنواع الرسائل",
      "phone": "+966500000000",
      "chatId": "839286",
      "organizationId": "211",
      "createdAt": "2026-08-24 21:15:00",
      "userId": "1234"
    }
  }
}
```

| العمود | القيمة | nullable |
|---|---|---|
| `notification.title` | اسم جهة الاتصال، أو رقمها إن لم يوجد اسم | لا (قد يكون `"Unknown"`) |
| `notification.body` | نصّ الرسالة، أو `<إيموجي> <نوع>: <caption>` للميديا | لا (قد يكون `""`) |
| `data.contactFullName` | نفس الاسم | قد يكون `""` |
| `data.phone` | رقم جهة الاتصال | قد يكون `""` |
| `data.chatId` | **`contact_id` وليس `chat.id`** — نصّ لا رقم | قد يكون `""` |
| `data.organizationId` | نصّ لا رقم | لا |
| `data.createdAt` | وقت إرسال الإشعار لا وقت الرسالة | لا |
| `data.userId` | الموظّف المستلِم للإشعار | لا |

**كل قيم `data` نصوص (strings)** — هذا شرط FCM.

ما **لا** يحمله الإشعار: `metadata` · `media` · `wam_id` · `status` · `logs` · معرّف الرسالة نفسه.
الاستخدام الصحيح: الإشعار يفتح المحادثة على `chatId` (= contact_id)، والمحتوى يأتي من `list-messages-from-uuid-to-end` أو من Pusher.

### 8.1 رسالة جماعية من إدارة المنصّة (`type = platform_announcement`)

يرسلها أدمن المنصّة إلى ملّاك المنشآت (`SendPlatformAnnouncementPushJob`). تصل إلى المالك الداخل في التطبيق فقط (`current_mobile_organization_id` غير فارغ)، ولكل أجهزته.

```json
{
  "notification": {
    "title": "حدّث التطبيق",
    "body": "صدر إصدار جديد من تطبيق الجوال، يرجى التحديث."
  },
  "data": {
    "type": "platform_announcement",
    "announcementUuid": "9b2f0c1e-6a3d-4f7b-9c55-2d8e1f4a7b10",
    "contactFullName": "",
    "phone": "",
    "chatId": "",
    "organizationId": "211",
    "userId": "1234",
    "createdAt": "2026-11-25 12:00:00"
  }
}
```

| العمود | القيمة | nullable |
|---|---|---|
| `notification.title` | عنوان الرسالة كما كتبه الأدمن (حتى 100 حرف) | لا |
| `notification.body` | نصّ الرسالة (حتى 500 حرف) | لا |
| `data.type` | `platform_announcement` دائماً. إشعار المحادثة لا يحمل `type` | لا |
| `data.announcementUuid` | معرّف الرسالة الجماعية | لا |
| `data.contactFullName` · `data.phone` · `data.chatId` | فارغة دائماً: الرسالة ليست محادثة | `""` |
| `data.organizationId` | منشأة المالك المفتوحة في التطبيق إن كانت من جمهور الرسالة، وإلا أوّل منشآته فيه | لا |
| `data.userId` | المالك المستلِم | لا |
| `data.createdAt` | وقت إرسال الإشعار | لا |

**عند الضغط:** إن كان `data.type = platform_announcement` فلا تُفتح محادثة (`chatId` فارغ). يكفي فتح التطبيق، أو عرض العنوان والنصّ من الإشعار نفسه. لا يوجد في هذه المرحلة endpoint لقائمة هذه الرسائل أو لتعليمها مقروءة.

---

## 9) عرض الصور المرسَلة دفعةً واحدة (ألبوم)

**لا شيء تغيّر في الـAPI.** لا حقل جديد ولا شكل جديد؛ التطبيق يعمل كما هو بلا أي تعديل. هذا القسم لمن أراد أن يعرضها شبكةً واحدة كما صار الداشبورد يفعل.

### لماذا لا يوجد «معرّف دفعة»

واجهة واتساب السحابية **لا تعرف الألبوم**: كل صورة رسالة مستقلّة، ولا شيء في ردّها يقول إنها أُرسلت مع غيرها. الألبوم في تطبيق واتساب نفسه **تجميعٌ عند العرض** لرسائل منفصلة. فالضمّ استنتاجٌ من الرسائل لا حقلٌ يصل.

### قاعدة الضمّ — كما ينفّذها الداشبورد حرفياً

تُضمّ رسالتان متتاليتان في المجموعة نفسها إذا تحقّق **كل** ما يلي:

| الشرط | القيمة |
|---|---|
| نوع المحتوى | `metadata.type` ∈ `image` أو `video` — لا غير |
| الاتجاه | `value.type` واحد (كلاهما وارد أو كلاهما صادر) |
| التجاور | متتاليتان في القائمة المعروضة بلا شيء بينهما |
| الفجوة | ≤ **60 ثانية** بين كل رسالتين متجاورتين (لا بين أوّل المجموعة وآخرها) |
| غير محذوفة | `deleted_at` فارغ |
| أقلّ عدد | **2** — الصورة الواحدة تبقى فقاعة عادية |

وأي رسالة أخرى بينهما — نصّ أو **مستند** أو صوت أو تذكرة أو رسالة من الطرف الآخر — **تقطع** المجموعة. هذا سلوك واتساب نفسه: الألبوم صورٌ وفيديو لا مستندات.

`created_at` يصل نصّاً `'Y-m-d H:i:s'` بتوقيت المنشأة. **إن تعذّر تحليله فلا تضمّ**: الضمّ الخاطئ يُخفي رسالةً في شبكة لا يتوقّعها القارئ، والفصل الخاطئ لا يزيد على إبقاء الشكل كما كان.

### العرض

| العنصر | القاعدة |
|---|---|
| البلاطات | حتى **4**، والزائد يظهر «+N» على الرابعة |
| التعليق | أوّل تعليق غير فارغ في المجموعة — الإرسال الدفعي يُرفقه بالأولى وحدها |
| الوقت | وقت **آخر** رسالة في المجموعة |
| الحالة | **الأدنى يحكم**: مجموعة فيها رسالة لم تُقرأ ليست «مقروءة». و`failed` تعلو الكلّ |
| الفيديو | بلاطة بعلامة تشغيل — لا تفتحه في معاينة الصور |
| بلا ملف | `media` فارغ ⇒ بلاطة «المحتوى غير متاح»، وتبقى ضمن مجموعتها |

### علامة الألبوم من واتساب (٢٦ نوفمبر)

حين يرسل العميل — أو تطبيق واتساب للأعمال — عدّة صور دفعةً واحدة، يرسل واتساب قبلها رسالة `unsupported` (رمز 131051) بلا محتوى، ثم تصل الصور نفسها كاملة. في الإنتاج: 418 من 424 علامة تلتها صورتان فأكثر خلال 15 ثانية. عرضها فقاعة خطأ جعل الموظّفين يظنّون أن شيئاً ضاع.

الداشبورد يعرضها سطراً صغيراً رمادياً بدل الفقاعة، في جهة الرسالة نفسها:

> أُرسلت مجموعة صور وتظهر أدناه. — *Several photos were sent; they appear below.*

تكون الرسالة علامة ألبوم إذا تحقّق **كل** ما يلي — كما ينفّذها الداشبورد حرفياً:

| الشرط | القيمة |
|---|---|
| النوع | `metadata.type = unsupported` |
| القناة | واتساب (`channel` = `whatsapp` أو فارغ) |
| ما يليها | **ألبوم** بقاعدة هذا القسم (صورتان فأكثر) — صورة واحدة لا تكفي. سطور التذكرة والملاحظات بينهما (`type` على مستوى العنصر نفسه، خارج `value`، = `ticket` أو `notes`) لا تقطعها: فتح التذكرة يُكتب في الثانية نفسها بعد الرسالة. أي رسالة بينهما تقطعها |
| الاتجاه | `value.type` نفسه للرسالة والألبوم |
| الفجوة | أوّل رسالة في الألبوم بعدها بـ 0 إلى **15 ثانية** (شاملة) |
| التاريخ | إن تعذّر تحليل أحد التاريخين فليست علامة |

وغير ذلك يبقى فقاعة القسم 5.14 التي تطلب من الموظّف مراسلة العميل. لا تُخفَ الرسالة ولا تُضمّ إلى الألبوم.

### ملاحظة عن الترتيب

كان إرسال الدفعة يُلقي وظيفةً لكل ملف على حدة، فيصل الملف البطيء (مستند كبير أو فيديو يُعاد ترميزه) **بين** الصور فيقطع تجاورها. صار الإرسال سلسلةً مرتَّبة، فترتيب الوصول = ترتيب اختيار المرسِل. هذا ما يجعل القاعدة أعلاه تعمل عند الطرفين.

### إن أردتم معرّف دفعة صريحاً

يمكن إضافة حقل في `metadata` (مثل `"batch": {"id": "...", "index": 0, "total": 5}`) فيصير الضمّ حتمياً بلا استنتاج. تكلفته: تغيير ما يُخزَّن، وتحديث هذا التقرير، وتعامل التطبيق مع الصفوف القديمة التي لا تحمله (يُستعمل معها الاستنتاج أعلاه). لم يُنفَّذ لأن واتساب نفسه لا يفعله — أخبرونا إن أردتموه.

---

## 10) إرسال الملفات من التطبيق

### الـ endpoint

```
POST /api/v1/send-msg
Authorization: Bearer <sanctum token>
Accept: application/json
Content-Type: multipart/form-data
```

endpoint واحد للنص والملفات معًا.

قبل كده كان عندنا ٣ endpoints لنفس الغرض: `/send-msg` للنص، و `/send-media` للملفات (وكانت متقفلة أصلًا)، و `/send/media` اللي بتاخد link جاهز مش ملف. دلوقتي `/send-msg` بس، و `/send-media` **متقفلة عن قصد وبترجع 404**.

كل الملفات بتتبعت في request واحد، مش request لكل ملف.

### الحقول

| الحقل | النوع | مطلوب؟ | ملاحظات |
|---|---|---|---|
| `phone` | string | نعم، **أو** `contact_uuid` | رقم العميل بصيغة دولية `+9665…`. لو مش موجود هننشئ الـ contact |
| `contact_uuid` | uuid | بدل `phone` | **إجباري** لجهات القنوات التانية (مالهاش رقم)، والأفضل لكل الجهات — انظر MOBILE_CHANNELS_IMPLEMENTATION.md |
| `file[]` أو `files[]` | file (متعدد) | للملفات | الاسمين شغالين. كرّر نفس المفتاح لكل ملف. والمفرد بدون أقواس شغال برضو |
| `msg_uuid[]` | string (متعدد) | لا | **UUID لكل ملف** — مش UUID واحد للمجموعة كلها |
| `caption` أو `message` | string | لا | بيتحط على **أول ملف بس**. لو بعت الاتنين، `caption` هو اللي بيتنفذ |
| `type` | string | لا | `text` للنص. **وجود ملف أقوى منه**: لو بعت ملف و `type=text` هنبعت الملف والنص يبقى caption عليه |
| `first_name` / `last_name` | string | لا | بتتستخدم لما ننشئ contact جديد |

### الـ request بيروح فين

| الـ request | اللي بيحصل |
|---|---|
| من غير ملف و `type=text` | رسالة نص، زي ما هي |
| ملف واحد | نفس مسار الـ batch، بملف واحد |
| أكتر من ملف | chain واحد مرتّب |

### الخطوات اللي التطبيق بيعملها

1. **ابعت كل الملفات في request واحد**، بنفس الترتيب اللي اختاره المستخدم. الترتيب في `file[]` هو الترتيب اللي هيوصل بيه للعميل.
2. **ولّد UUID لكل ملف** وابعتهم في `msg_uuid[]` بنفس الترتيب (`msg_uuid[i]` بتخص `file[i]`). لو بعت UUID واحد لأكتر من ملف، أول ملف بينجح والباقي بيفشل — عمود `uuid` في الداتابيز unique. وأي ملف مش لاقي UUID، إحنا بنولّده.
3. **ابعت `caption` مرة واحدة بس**، متكررهاش على كل ملف.
4. **متستناش response ملف عشان تبعت اللي بعده.** السيرفر بيحطهم في chain مرتّب على queue اسمه `high`، فبيتبعتوا واحد ورا التاني بالترتيب. لو التطبيق بعتهم parallel، الترتيب هيبوظ والصور مش هتتجمع في album.
5. **الـ response معناه إن الرسالة دخلت الـ queue، مش إنها وصلت** (`data.queued: true`). حالة كل رسالة بتوصل في `logs` عن طريق Pusher أو الـ history زي أي رسالة تانية.
6. **اعرضهم كـ album** حسب قواعد القسم 9 (النوع image أو video، الفرق ≤ 60 ثانية، نفس الاتجاه، رسالتين على الأقل).

### الحدود

| الحد | القيمة |
|---|---|
| عدد الملفات في الـ request | `CHAT_MAX_BATCH_FILES` = **10** |
| الصور | مفيش حد لنوعها (السيرفر بيضغطها لحد واتساب 5MB) |
| الفيديو / الصوت | 16MB للملف |
| المستندات | 100MB للملف |
| مجموع الـ request | `post_max_size` على السيرفر — بيتحسب على **مجموع** الملفات مش ملف لوحده |

الامتدادات المقبولة:
- **صور**: `jpg, jpeg, png, gif, bmp, webp, svg, ico, heic, heif`
- **فيديو**: `mp4, avi, mov, wmv, flv, mkv, webm, 3gp, mpeg, mpg`
- **صوت**: `mp3, wav, ogg, aac, m4a, flac, wma, amr, opus`
- **مستندات**: `pdf, doc, docx, xls, xlsx, ppt, pptx, txt, csv, rtf, odt, ods, odp`

النوع بيتحدد من امتداد كل ملف لوحده، فينفع تبعت صورة وفيديو ومستند في نفس الـ request.

### الـ response لما ينجح

```json
{
  "statusCode": 200,
  "success": true,
  "message": "Message sent successfully",
  "data": {
    "queued": true,
    "files": 3,
    "contact_id": 91,
    "contact_uuid": "f66618e3-a3bc-43d5-a81f-2eed83ed77f2",
    "phone": "+966500000001"
  }
}
```

### الـ response لما يترفض

| الحالة | `statusCode` | إمتى |
|---|---|---|
| بيانات غلط | 400 | رقم غير صالح، امتداد مش مدعوم، أكتر من 10 ملفات — التفاصيل في `errors` |
| ملف أكبر من الحد | 400 | الـ `message` بيقول الحد بتاع النوع ده |
| الاشتراك مش فعّال | 403 | |
| واتساب مش متربط | 403 | |
| نافذة الـ 24 ساعة مقفولة | 422 | مفيش حاجة هتتبعت — استخدم template |
| فشل تجهيز الـ batch | 422 | الـ `message` فيه السبب |

الشكل ثابت في كل الردود: `statusCode` + `success` + `message`. ولو الـ request اترفض، يبقى **مفيش ولا ملف** دخل الـ queue — مش نص المجموعة اتبعت والباقي لأ.

### لو ملف فشل جوه المجموعة

الملفات اللي بعده بتكمل عادي. كل job في الـ chain بيكمل اللي بعده (`continueBatchOnFailure`)، والملف الفاشل بيظهر عند العميل بحالة `failed` وسببه في `logs`. والملف المؤقت على السيرفر مابيتمسحش غير بعد إرسال ناجح، عشان لو الـ job اتعاد يلاقي الملف موجود.

### مثال (cURL)

```bash
curl -X POST https://app.mnjz.net/api/v1/send-msg \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json" \
  -F "phone=+966500000001" \
  -F "caption=الفاتورة المرفقة" \
  -F "files[]=@first.jpg"  -F "msg_uuid[]=1b9d…" \
  -F "files[]=@second.jpg" -F "msg_uuid[]=2c0e…" \
  -F "files[]=@third.pdf"  -F "msg_uuid[]=3d1f…"
```

---

## 11) الملفات الكبيرة — الرفع بالـ chunks

> التعليمات الكاملة الجاهزة لمطور الجوال في ملف منفصل: `MOBILE_CHUNKED_UPLOAD.md`.

### المشكلة

Cloudflare بيقطع أي request بياخد أكتر من **125 ثانية**، بغض النظر عن حجمه. يعني لو سرعة الرفع 0.3MB/ثانية، أي ملف أكبر من ~40MB هيفشل مهما اتبعت لوحده. اللي بيحصل: 499 في لوج السيرفر، و 524 عند المستخدم، من غير أي رسالة خطأ — الـ progress bar بيقف في نصه وخلاص.

وفوق ده، `/send-msg` محكوم بـ `post_max_size` على **مجموع** الملفات.

الحل إن مفيش request ياخد وقت طويل: نبعت chunk صغير في كل request، فالوقت بيتحسب على الـ chunk مش على الملف كله. ده اللي الـ dashboard بيعمله من زمان، ودلوقتي بقى متاح للتطبيق.

### إمتى نستخدم إيه

| مجموع حجم الملفات | الطريق |
|---|---|
| **≤ 5MB** | `POST /api/v1/send-msg` — request واحد بكل الملفات (القسم 10) |
| **أكبر من 5MB** | chunks: كل ملف بيتقسم لقطع 5MB وبتتبعت على `POST /api/v1/chats/upload/chunk` |

الحساب على **المجموع** مش على عدد الملفات: 10 ملفات صغيرة في request واحد ممكن تعدي الـ 125 ثانية على نت ضعيف زي ما ملف كبير بيعديها.

### ينفع نستخدم الـ chunks دايمًا؟

آه، ينفع. الملف الصغير بيبقى chunk واحدة (`index=0`, `total=1`) بتتجمع وتتبعت في نفس الـ request — مفيش حالة خاصة ولا `if` زيادة في كود التطبيق.

بس ليها تمن، وده قرار محتاج تاخده:

| | `/send-msg` | chunks دايمًا |
|---|---|---|
| عدد الـ requests لـ 3 صور صغيرة | **1** | 3 |
| ضمان الترتيب | **chain السيرفر بيضمنه** | ترتيب رفع التطبيق، فلازم يرفع واحد ورا التاني |

لو المهم عندك إن كود الموبايل يبقى مسار واحد: استخدم الـ chunks دايمًا وارفع الملفات واحد ورا التاني. ولو المهم أقل عدد requests وأقوى ضمان لترتيب الـ album: استخدم `/send-msg` لما المجموع يكون ≤ 5MB.

### الـ endpoint

```
POST /api/v1/chats/upload/chunk       (multipart/form-data)
Authorization: Bearer <sanctum token>
```

| الحقل | النوع | مطلوب؟ | ملاحظات |
|---|---|---|---|
| `upload_id` | string ≤ 64 | نعم | **ID مستقل لكل ملف**. السيرفر بيبني منه اسم فولدر الـ chunks، فلو استخدمت نفس الـ ID لملفين هيتخلطوا ويبوظوا الاتنين |
| `index` | int ≥ 0 | نعم | رقم الـ chunk، بيبدأ من صفر |
| `total` | int ≥ 1 | نعم | عدد chunks الملف ده (≤ 4000) |
| `chunk` | file | نعم | البايتات نفسها، 5MB |
| `phone` | string | نعم، **أو** `contact_uuid` | نفس رقم `/send-msg` |
| `contact_uuid` | uuid | بدل `phone` | زي `/send-msg`. لو قناة الجهة مفصولة بيرجع `403` قبل ما أي chunk يتخزن |
| `file_name` | string ≤ 255 | نعم | الاسم كامل بامتداده — منه بنعرف النوع |
| `file_type` | string | لا | `image\|video\|audio\|document` — لو مبعتوش بنستنتجه من الامتداد |
| `caption` | string | لا | مع **أول ملف بس** |
| `msg_uuid` | string ≤ 64 | لا | UUID رسالة الملف ده |
| `first_name` / `last_name` | string | لا | لما ننشئ contact جديد |

### الخطوات اللي التطبيق بيعملها

1. احسب مجموع أحجام الملفات. لو ≤ 5MB استخدم `/send-msg` وخلاص.
2. لو أكبر: **لكل ملف لوحده، وواحد ورا التاني (مش parallel)**:
   - `uploadId = "<uuid>-<رقم الملف>"` — ID يخص الملف ده بس.
   - قسّم الملف لقطع 5MB: `total = ceil(size / 5MB)`.
   - ابعت كل chunk في request لوحده مع `index` و `total`.
   - `caption` مع أول ملف بس، و `msg_uuid` مختلف لكل ملف.
3. الـ response على أي chunk مش أخيرة: `data.completed = false` ومعاها `received` و `total` — استخدمهم في الـ progress bar.
4. الـ response على آخر chunk: `data.completed = true` — يعني الملف اتجمع والـ job اتبعت للـ queue. اتنقل للملف اللي بعده.
5. لو المستخدم لغى: `DELETE /api/v1/chats/upload/chunk` ومعاه `upload_id` — بيفضي المساحة على طول. (واللي بيتساب من غير إلغاء بيتمسح تلقائيًا بعد 24 ساعة.)

### قاعدتين مهمين

**chunk واحدة في الهوا في نفس اللحظة.** الـ chunks بتتقبل بأي ترتيب (التجميع بيمشي على `index` مش على وقت الوصول)، لكن لو بعتهم parallel ممكن requestين يشوفوا إن الـ chunks كملت في نفس اللحظة، فالملف يتجمع مرتين ويوصل العميل مرتين. ابعت chunk، استنى الـ response، ابعت اللي بعدها.

**إعادة المحاولة آمنة.** النت قطع في chunk؟ ابعت **نفس الـ index** تاني: بيتكتب مكان القديم ومابيتحسبش مرتين. وللاستئناف بعد انقطاع: نفس الـ `upload_id` وابعت اللي مجاش ليه response — رقم `received` في كل response بيقولك وصل كام.

### الـ responses

```jsonc
// chunk وصلت، الملف لسه مكملش
{"statusCode":200,"success":true,"message":null,
 "data":{"completed":false,"received":3,"total":12}}

// آخر chunk: الملف اتجمع والـ job اتبعت
{"statusCode":200,"success":true,"message":"Message sent successfully",
 "data":{"completed":true,"queued":true,"received":12,"total":12,
         "contact_id":91,"contact_uuid":"f666…","phone":"+966500000001"}}
```

| الحالة | `statusCode` |
|---|---|
| حقل ناقص أو امتداد مش مدعوم | 400 (التفاصيل في `errors`) |
| الملف بعد التجميع أكبر من حد نوعه | 400 |
| اشتراك مش فعّال / واتساب مش متربط | 403 |
| نافذة الـ 24 ساعة مقفولة | 422 |
| فشل التجميع | 500 |

كل الفحوصات (الاشتراك، الربط، النافذة، الامتداد) بتحصل **قبل ما نخزّن أي byte**، عشان مايحصلش إن المستخدم يرفع ملف كامل وبعدين يترفض.

### الحدود هنا

الملف بعد التجميع بيتقاس **بحد نوعه بس**: فيديو وصوت 16MB، مستندات 100MB، صور من غير حد (بتتضغط بعدين لحد واتساب 5MB). حد `post_max_size` مالوش دخل هنا — مفيش chunk بتوصله أصلًا.

### الترتيب والـ album

كل ملف بيبعت الـ job بتاعه لحظة ما chunks بتاعته تكمل، يعني ترتيب الوصول = ترتيب رفع التطبيق للملفات. عشان كده **ارفع واحد ورا التاني مش parallel**، وإلا الصور مش هتتجمع في album واحد (القسم 9). والمجموعة الصغيرة عن طريق `/send-msg` ضمانها أقوى: chain واحد السيرفر هو اللي بيتحكم فيه.

---

## 12) شكل الـ response بالضبط

كل الأمثلة هنا مأخوذة من ردود حقيقية للـ endpoints، لا من قراءة الكود.

### الغلاف المشترك

كل ردود `/send-msg` و `/chats/upload/chunk` لها نفس الغلاف:

| الحقل | النوع | ملاحظات |
|---|---|---|
| `statusCode` | int | يساوي HTTP status دائمًا |
| `success` | boolean | |
| `message` | string \| **null** | قد يكون `null` حتى عند النجاح |
| `data` | object \| **غائب** | غائب في كل ردود الخطأ (400 و 403 و 422 و 500) |
| `errors` | object \| غائب | في **400 فقط**. مفاتيحه أسماء الحقول، وقيمة كل مفتاح `string[]` |

يعني الـ model العام:

```kotlin
data class ApiResponse<T>(
    val statusCode: Int,
    val success: Boolean,
    val message: String?,          // nullable
    val data: T?,                  // null في الأخطاء
    val errors: Map<String, List<String>>? // 400 فقط
)
```

### `POST /api/v1/send-msg` — نجاح مع ملفات

```json
{
  "statusCode": 200,
  "success": true,
  "message": "Message sent successfully",
  "data": {
    "queued": true,
    "files": 2,
    "contact_id": 1,
    "contact_uuid": "92615169-3f8d-4eba-9af1-d00381aaac2c",
    "phone": "+966500000001"
  }
}
```

| الحقل | النوع | nullable | ملاحظات |
|---|---|---|---|
| `data.queued` | boolean | لا | دائمًا `true` |
| `data.files` | int | لا | عدد الملفات التي دخلت الـ queue |
| `data.contact_id` | int | لا | |
| `data.contact_uuid` | string | لا | UUID |
| `data.phone` | string | لا | بصيغة E.164 |

الشكل نفسه لملف واحد، مع `files: 1`.

### `POST /api/v1/chats/upload/chunk` — قطعة لم تُكمل الملف

```json
{
  "statusCode": 200, "success": true, "message": null,
  "data": { "completed": false, "received": 1, "total": 2 }
}
```

### `POST /api/v1/chats/upload/chunk` — القطعة الأخيرة

```json
{
  "statusCode": 200,
  "success": true,
  "message": "Message sent successfully",
  "data": {
    "completed": true,
    "queued": true,
    "received": 2,
    "total": 2,
    "contact_id": 1,
    "contact_uuid": "92615169-3f8d-4eba-9af1-d00381aaac2c",
    "phone": "+966500000001"
  }
}
```

| الحقل | النوع | nullable | ملاحظات |
|---|---|---|---|
| `data.completed` | boolean | لا | **المفتاح الوحيد الذي تحتاجه للتفريع** |
| `data.received` | int | لا | القطع التي وصلت |
| `data.total` | int | لا | كما أرسلته أنت |
| `data.queued` | boolean | يظهر عند `completed: true` فقط | |
| `data.contact_id` | int | يظهر عند `completed: true` فقط | |
| `data.contact_uuid` | string | يظهر عند `completed: true` فقط | |
| `data.phone` | string | يظهر عند `completed: true` فقط | |

الأسلم أن تُعرَّف الأربعة الأخيرة nullable وتُقرأ فقط عندما يكون `completed = true`.

### `DELETE /api/v1/chats/upload/chunk`

```json
{ "statusCode": 200, "success": true, "message": null, "data": { "discarded": true } }
```

### 400 — بيانات غير صالحة

```json
{
  "statusCode": 400,
  "success": false,
  "message": "The provided data is invalid.",
  "errors": { "phone": ["The phone number is not valid."] }
}
```

مفاتيح `errors` هي أسماء الحقول. **ملاحظة**: حتى لو أرسلت الملفات باسم `files[]`، مفتاح الخطأ يكون `file` — لأن السيرفر يوحّد الاسمين إلى `file` قبل التحقق.

### 403 و 422 و 500 — بلا `data` وبلا `errors`

```json
{
  "statusCode": 422,
  "success": false,
  "message": "WhatsApp does not allow sending messages 24 hours after they last messaged you. However, you can send them a template message."
}
```

اعرض `message` كما هو للمستخدم — نصّه مترجم وجاهز للعرض.

### قاعدة التفريع

```
success == false            →  اعرض message، وإن كان statusCode == 400 فصّل من errors
data.completed == false     →  حدّث الـ progress bar فقط
data.completed == true      →  الملف اكتمل ودخل الـ queue، انتقل للملف التالي
```

`queued: true` تعني أن الرسالة دخلت الـ queue، لا أنها وصلت العميل. حالة التسليم تصل لاحقًا في `logs` عبر Pusher أو الـ history (القسم 4).

### ⚠️ رسالة النص — الشكل غير مستقر حاليًا

`POST /api/v1/send-msg` **بدون ملف** (`type=text`) يرجع `data` بثلاثة أشكال مختلفة حسب ما حدث داخليًا:

| الحالة | شكل `data` |
|---|---|
| الرسالة دخلت الـ queue | `{queued, contact_id, contact_uuid, phone}` |
| أُرسلت فورًا ونجحت | `{success: true, data: {messaging_product, contacts[], messages[], chat{…}}}` |
| أُرسلت فورًا وفشلت | `{success: false, message?}` — ومع ذلك الغلاف يقول `statusCode: 200` و `success: true` |

وتطبيق الجوال لا يرسل `tempMessageId`، فرسائله النصية تسلك المسار الفوري دائمًا — أي الشكلين الثاني والثالث.

هذا خلل حقيقي: لا يمكن كتابة parser واحد لثلاثة أشكال، والفشل يصل بحالة نجاح فلا يمكن اكتشافه.

**الإصلاح المقترح**: توحيد `data` لرسالة النص على نفس شكل الملفات:

```json
{ "statusCode": 200, "success": true, "message": "Message sent successfully",
  "data": { "queued": true, "contact_id": 1, "contact_uuid": "…", "phone": "+9665…" } }
```

وإرجاع 422 عند الفشل الحقيقي بدل 200. لم يُنفَّذ بعد لأنه يغيّر شكل رد يستهلكه التطبيق المنشور اليوم.
