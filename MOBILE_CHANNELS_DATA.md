# شكل الداتا لكل قناة — مرجع التطبيق

آخر تحديث: ٢٦ نوفمبر ٢٠٢٦

كل مثال هنا **ردّ حقيقي** سُجّل من الخادم (منشأة تجريبية: «متجر الريان»)، واختُصرت بعض المعرّفات بـ `…`. حين يختلف ملف قديم عن هذا الملف، فهذا هو المرجع.

```
Base:    https://app.mnjz.net/api/v1
Headers: Authorization: Bearer <token>
         Accept: application/json
         Accept-Language: ar        (لغة الرسائل والأخطاء)
```

النصوص في الأمثلة بالإنجليزية. مع `Accept-Language: ar` يصل النصّ نفسه بالعربية، مثلاً `"القوالب غير متاحة على Telegram."`.

---

## ٠. خمس قواعد

1. **`contact_uuid` هو مفتاح جهة الاتصال** في كل مكان. `phone` يصل `null` لكل قناة غير واتساب.
2. **ما يظهر من أزرار تقرّره `capabilities`** من `GET /channels`، لا اسم القناة.
3. **`value.type` هو الاتجاه** (`inbound` أو `outbound`). نوع المحتوى في `metadata.type`.
4. **`wam_id` نصّ مُعتم**: للمطابقة وإزالة التكرار فقط، لا تحلّله.
5. **`403` ومعه `"code": "message_limit_reached"`** يعني أن المنشأة بلغت حدّ رسائل شهرها (القسم ٧). اعرض `message` كما يصل.

---

## ١. القنوات وما تدعمه — `GET /channels`

```json
{
  "data": {
    "connected": ["whatsapp", "telegram", "webchat"],
    "channels": [
      { "channel": "telegram", "label": "Telegram", "connected": true, "capabilities": { "…": "…" } }
    ]
  }
}
```

`channels` فيها القنوات الستّ دائماً. القيم الفعلية:

| المفتاح | WhatsApp | Telegram | Messenger | Instagram | TikTok | Web Chat |
|---|---|---|---|---|---|---|
| `window_hours` | 24 | `null` | 24 | 24 | 48 | `null` |
| `templates` | ✓ | ✗ | ✗ | ✗ | ✗ | ✗ |
| `interactive` | ✓ | ✓ | ✗ | ✗ | ✗ | ✓ |
| `location` (إرسال موقع) | ✓ | ✓ | ✗ | ✗ | ✗ | ✗ |
| `location_request` (طلب موقع) | ✓ | ✗ | ✗ | ✗ | ✗ | ✗ |
| `media_caption` / `text_with_media` | ✓ | ✓ | ✗ | ✗ | ✗ | ✓ |
| `multiple_attachments` | ✗ | ✗ | ✗ | ✗ | ✗ | ✗ |
| `delivery_receipts` | ✓ | ✗ | ✓ | ✗ | ✗ | ✓ |
| `read_receipts` | ✓ | ✗ | ✓ | ✓ | ✓ | ✓ |
| `block_contact` | ✓ | ✗ | ✗ | ✗ | ✗ | ✗ |
| `reactions` | ✓ | ✗ | ✗ | ✓ | ✗ | ✗ |
| `reply_to` | ✓ | ✓ | ✓ | ✓ | ✓ | ✗ |
| `campaigns` (حملة جديدة) | ✓ | ✓ | ✗ | ✗ | ✗ | ✗ |

- `media_limits` بالبايت لكل نوع. Telegram مثلاً: صورة 10MB، وفيديو وصوت ومستند 50MB، وملصق 512KB.
- `window_hours: null` يعني بلا نافذة، فلا شريط «24 ساعة».
- البريد (`email`) ليس هنا: قناة حملات فقط (القسم ٦).

---

## ٢. جهة الاتصال حسب القناة

| | WhatsApp | Telegram | Web Chat | Messenger / Instagram / TikTok |
|---|---|---|---|---|
| `phone` | الرقم | `null` | `null` | `null` |
| `formatted_phone_number` | الرقم منسّقاً | `null` | رقم الزائر إن كتبه | `null` |
| `channel_identifier` | `null` | chat id | uuid الزائر | معرّف المنصّة |
| `channel_username` | `null` | اسم المستخدم بلا @ | `null` | TikTok فقط |
| `messaging_window_hours` | 24 | `null` | `null` | 24 / 24 / 48 |

`GET /contacts/{uuid}` لجهة Telegram (مختصر):

```json
{
  "data": {
    "uuid": "299024e9-…", "full_name": "خالد",
    "phone": null, "formatted_phone_number": null,
    "channel": "telegram", "channel_identifier": "5512399", "channel_username": "khaled_88",
    "messaging_window_hours": null, "is_messaging_window_open": true,
    "channel_capabilities": { "templates": false, "location": true, "reply_to": true, "campaigns": true, "…": "…" },
    "webchat_visitor": null,
    "chat_ticket": null
  }
}
```

- `webchat_visitor` كائن لزائر المحادثة المباشرة، و`null` لغيره.
- **تحت الاسم في رأس المحادثة:** `formatted_phone_number`، وإلّا `@` + `channel_username`، وإلّا اسم القناة.

---

## ٣. الرسائل — المزامنة `GET /list-messages-from-uuid-to-end-v2`

معاملات اختيارية: `channel` (قناة واحدة)، `contact_uuid` (محادثة واحدة)، `created_at`، `per_page`، `page`.

مثال Telegram (رسالة نصّ ثم صورة بلا تعليق):

```json
{
  "data": [{
    "contact": {
      "contact_id": 2, "contact_uuid": "299024e9-…", "phone": null, "formatted_phone_number": null,
      "contact_full_name": "خالد", "unread_messages_count": 2,
      "channel": "telegram", "channel_identifier": "5512399", "channel_username": "khaled_88",
      "messaging_window_hours": null
    },
    "messages": [
      { "type": "chat", "value": {
          "uuid": "880a84ad-…", "created_at": "2026-11-24 11:41:00", "type": "inbound",
          "metadata": "{\"type\":\"text\",\"text\":{\"body\":\"عندكم توصيل لجدة؟\"}}",
          "wam_id": "tg:7712345678:5512399:57", "channel": "telegram", "status": "delivered",
          "media": null, "logs": [], "user": null } },
      { "type": "chat", "value": {
          "uuid": "e87bc1b2-…", "created_at": "2026-11-24 11:42:00", "type": "inbound",
          "metadata": "{\"type\":\"image\",\"image\":null}",
          "wam_id": "tg:7712345678:5512399:58", "channel": "telegram", "status": "delivered" } }
    ]
  }],
  "assigned_only": false
}
```

**`metadata` بالشكل نفسه على كل القنوات**، مع فروق يجب أن يتحمّلها الكود:

| الحالة | ما يصل |
|---|---|
| صورة أو ملصق بلا تعليق (Telegram، TikTok) | `"image": null` (لا `{"caption": null}`) |
| مستند Telegram | `document` فيه `filename` وقد يحمل `caption` |
| ميديا المحادثة المباشرة | فيها `mime_type` |
| فشل تنزيل الوسائط | `"media_failed": true` |
| موقع Telegram | `latitude` و`longitude` فقط، بلا `name` ولا `address` |
| ضغطة زرّ (Telegram، Web Chat) | `interactive` بنوع `button_reply` أو `list_reply` |

**بادئات `wam_id`:** `tg:` و`fb:` و`ig:` و`tt:` و`wc:`، وواتساب بلا بادئة (`wamid.…`).

**الحالة:** Telegram لا يُبلغ بالتسليم ولا القراءة، فالرسالة الصادرة تقف عند `sent`. هذا طبيعي.

**التاريخ:** `value.created_at` بتوقيت المنشأة، و`latest_chat_created_at` على جهة الاتصال بتوقيت UTC.

---

## ٤. الإرسال

**القاعدة:** أرسل `contact_uuid` بدل `phone`، على كل القنوات. `phone` يبقى يعمل كما كان (واتساب فقط) للنسخ القديمة.

### `POST /send-msg` — نصّ

```json
{ "contact_uuid": "299024e9-…", "type": "text", "message": "نعم، التوصيل لجدة خلال يومين", "msg_uuid": "b128a49d-…" }
```

| القناة | الردّ `data` |
|---|---|
| WhatsApp (يدخل الطابور) | `{ "queued": true, "contact_id": 1, "contact_uuid": "1163feea-…", "phone": "+966551234567" }` و`message: "Message queued for sending."` |
| Telegram (يُرسل فوراً) | `{ "contact_id": 2, "contact_uuid": "299024e9-…", "channel": "telegram", "message_id": "tg:7712345678:5512399:318" }` و`message: null` |
| Web Chat (يُرسل فوراً) | `{ "contact_id": 3, "contact_uuid": "fe46093f-…", "channel": "webchat", "message_id": "wc:wc_DRkry…:29117c04-…:o01m871…" }` |

`msg_uuid` اختياري: يصير `uuid` الرسالة، فتطابق به الفقاعة المؤقّتة.

### `POST /send-msg` — ملف (multipart)

```
contact_uuid=299024e9-…   file=@invoice-1042.pdf   caption=فاتورة الطلب   (أو files[] لعدّة ملفات)
```

المفاتيح نفسها على كل القنوات، و`phone` يصل `null` لجهة بلا رقم:

```json
{ "message": "Message sent successfully",
  "data": { "queued": true, "files": 1, "contact_id": 2, "contact_uuid": "299024e9-…", "phone": null } }
```

### `POST /chats/upload/chunk` — ملف كبير على قطع

```
contact_uuid=299024e9-…   upload_id=up-7f3a   index=0   total=2   chunk=@part0   file_name=catalog.pdf
```

| القطعة | الردّ `data` |
|---|---|
| ليست الأخيرة | `{ "completed": false, "received": 1, "total": 2 }` |
| الأخيرة — WhatsApp | `{ "completed": true, "queued": true, "received": 2, "total": 2, "contact_id": 1, "contact_uuid": "…", "phone": "+966…" }` |
| الأخيرة — غير WhatsApp | `{ "completed": true, "queued": false, "received": 2, "total": 2, "contact_id": 2, "contact_uuid": "299024e9-…", "channel": "telegram" }` |

### `POST /send-template` و`POST /send-auth-template`

```json
{ "contact_uuid": "1163feea-…", "template_uuid": "8c570080-…" }
```

- WhatsApp: `{ "message": "Template sent successfully", "data": null }`.
- أي قناة أخرى:

```json
{ "statusCode": 422, "success": false, "message": "Templates is not available on Telegram." }
```

### `POST /request-location` و`POST /send-location`

`request-location` (نصّ الطلب حتى 1024 حرفاً):

```json
{ "uuid": "299024e9-…", "body": "أرسل موقعك لو سمحت" }
```

`send-location` (`name` و`address` اختياريان، حتى 1000 حرف):

```json
{ "uuid": "299024e9-…", "latitude": 24.7136, "longitude": 46.6753, "name": "المكتب" }
```

أو موقع المنشأة المحفوظ في الإعدادات بدل الإحداثيات: `{ "uuid": "299024e9-…", "use_organization_location": true }`. لو الموقع غير محفوظ: `422` — `"Your business location is not set yet. Add it in Settings first."`.

- حقل ناقص أو خاطئ: `400` ومعه `errors`.
- نجاح الإرسال على Telegram: `{ "success": true, "data": { "messages": [ { "id": "tg:7712345678:5512399:318" } ] } }`. **اقرأ `success` وحده**، فالشكل يختلف بين القنوات، ولا `statusCode` فيه.
- قناة لا تدعمه:

```json
{ "statusCode": 422, "success": false, "message": "Location requests is not available on Telegram." }
{ "statusCode": 422, "success": false, "message": "Sending a location is not available on Messenger." }
```

### الرفض في الإرسال

| الحالة | الردّ |
|---|---|
| القناة غير مربوطة | `422` — `"Messenger is not connected. Connect it from Settings → Channels, then try again."` |
| النافذة مغلقة (Messenger وInstagram 24 ساعة، TikTok 48) | `422` بنصّ القناة |
| الميزة لا تدعمها القناة | `422` — `"… is not available on …"` |
| قناة الجهة مفصولة (القطع) | `403` عند **أول** قطعة |
| بلغت المنشأة حدّ رسائل الشهر | `403` ومعه `code: "message_limit_reached"` (القسم ٧) |

---

## ٥. القوالب

**قوالب WhatsApp:** `GET /list-templates` كما كانت. زرّ القوالب يظهر فقط حين `capabilities.templates = true`.

**قوالب Telegram والبريد المحفوظة (جديد):** بلا موافقة Meta، جاهزة فور حفظها. لكل أعضاء المنشأة، والكتابة تحتاج اشتراكاً فعّالاً: `403` بغيره، بعد التحقّق من الحقول (`400` أولاً إن كانت خاطئة).

| النقطة | العمل |
|---|---|
| `GET /channel-templates/{telegram\|email}` | القائمة وقواعد الرسالة |
| `GET /channel-templates/{channel}/{uuid}` | القالب ومعه `design` للتعديل |
| `POST /channel-templates/{channel}` | إضافة |
| `POST /channel-templates/{channel}/{uuid}` | تعديل (POST لا PUT، لأجل multipart) |
| `DELETE /channel-templates/{channel}/{uuid}` | حذف. الحملات التي أُنشئت منه تبقى برسالتها |
| `POST /channel-templates/email/images` | صورة لعنصر في البريد: `image` (JPG أو PNG حتى 5MB) |

`GET /channel-templates/email`:

```json
{
  "data": {
    "channel": "email",
    "rules": { "kind": "email", "text_max": 10000, "subject_max": 200, "media_limits": [], "unsubscribe_footer": true },
    "templates": [{
      "uuid": "71f8907d-…", "channel": "email", "name": "عرض اليوم الوطني",
      "subject": "عرض لك يا {first_name}",
      "body": "أهلاً {first_name}\n\nتسوّق الآن: https://alrayyan.sa",
      "media": null, "has_design": true, "updated_at": "2026-11-24T12:00:00+03:00"
    }]
  }
}
```

- `rules.media_limits` للبريد تصل `[]` (مصفوفة فارغة لا كائن)، لأن البريد بلا مرفقات. ولـ Telegram تصل كائناً بالحدود. اقرأها بما يقبل الشكلين، لا `Map` مباشرة.

**الإضافة:**

| القناة | الحقول |
|---|---|
| Telegram | `name`، `body` (4096 حرفاً، أو 1024 مع مرفق)، `media` اختياري (multipart)، وفي التعديل `remove_media` |
| البريد | `name`، `subject` (سطر واحد، 200 حرفاً)، و`body` نصّاً **أو** `design` بالعناصر. بلا مرفقات |

```json
POST /channel-templates/telegram
{ "name": "ترحيب", "body": "أهلاً {first_name}، نورت متجر الريان" }
```

```json
{ "message": "Template saved. It is ready to use in campaigns.",
  "data": { "uuid": "9a348fb5-…", "channel": "telegram", "name": "ترحيب", "subject": null,
            "body": "أهلاً {first_name}، نورت متجر الريان", "media": null, "has_design": false,
            "updated_at": "2026-11-24T12:00:00+03:00" } }
```

- المتغيّرات بصيغة `{first_name}`، وقائمتها من `GET /settings/placeholders`.
- الاسم فريد في المنشأة والقناة (`400` على `name`).
- **قالب بريد معمول بعناصر** (صور، أزرار): تعديله بـ `body` وحده يُرفض كي لا تضيع العناصر. أرسل `design` كاملاً، أو عدّله من الويب:

```json
{ "statusCode": 400, "success": false, "message": "The provided data is invalid.",
  "errors": { "design": ["This email is built with elements such as images and buttons. Send its design to edit it, or edit it on the web."] } }
```

قالب نصّه عادي (عنصر نصّ واحد) يتعدّل بـ `body` عادي.

**صورة لعنصر في البريد** — `POST /channel-templates/email/images` (multipart، حقل `image`):

```json
{ "statusCode": 200, "success": true, "message": null,
  "data": { "uuid": "9fe9a210-…", "name": "offer.jpg",
            "path": "http://localhost/media/public/6b05c1dd47539_offer.jpg",
            "media_type": "IMAGE", "size": "3579", "created_at": "2026-11-24 09:00:00" } }
```

- ضع `path` في `props.src` لعنصر `image` أو `image_text` (أو `props.logo` لعنصر `header`) داخل `design`. الصورة تُضاف أيضاً لمكتبة صور المنشأة.
- `size` بالبايت ونصّاً لا رقماً، و`created_at` بتوقيت UTC بلا منطقة زمنية (كردّ الويب نفسه).
- نوع غير JPG/PNG أو أكبر من 5MB: `400` على `errors.image`.

---

## ٦. الحملات

### نموذج الإنشاء — `GET /campaigns/options?channel=telegram`

`channel` = `whatsapp` (الافتراضي) أو `telegram` أو `email`. يغيّر `contact_groups[].contacts_count` و`all_contacts_count` إلى من تصله الحملة على تلك القناة (للبريد: العناوين الفريدة). مفاتيح جديدة:

```json
{
  "audience_channel": "telegram",
  "campaign_channels": [
    { "channel": "whatsapp", "label": "WhatsApp", "connected": true, "coming_soon": false,
      "connect_url": "https://app.mnjz.net/settings/whatsapp", "rules": { "kind": "template" } },
    { "channel": "telegram", "label": "Telegram", "connected": true, "coming_soon": false,
      "connect_url": "https://app.mnjz.net/settings/channels/telegram",
      "rules": { "kind": "message", "text_max": 4096, "caption_max": 1024,
                 "media_limits": { "image": 5242880, "video": 20971520, "audio": 20971520, "document": 20971520 },
                 "blocked_extensions": ["html", "svg", "js", "php", "…"] } },
    { "channel": "email", "label": "Email", "connected": true, "coming_soon": false,
      "connect_url": "https://app.mnjz.net/settings/channels/email",
      "rules": { "kind": "email", "text_max": 10000, "subject_max": 200, "media_limits": [], "unsubscribe_footer": true } },
    { "channel": "sms", "label": "SMS", "connected": false, "coming_soon": true, "connect_url": null, "rules": { "kind": "unavailable" } }
  ],
  "limits": { "campaign_limit": 1000, "used": 0, "remaining": 1000, "period": "monthly", "resets_at": "2026-12-15T10:30:00+03:00" }
}
```

- عطّل القناة حين `connected: false` أو `coming_soon: true`. `connect_url` يفتح صفحة الربط في المتصفّح، ويصل `null` للموظّف.
- `rules.media_limits` للحملات: صورة Telegram 5MB، والباقي 20MB (أقلّ من الشات، لأن Telegram يجلب الملف من رابطنا). وللبريد `[]` كما في القسم ٥.

### الإنشاء — `POST /campaigns`

بلا `channel` = حملة WhatsApp بقالب كما كانت (النسخ المنشورة لا تتغيّر).

| القناة | الحقول |
|---|---|
| Telegram | `channel: "telegram"`، و`message_text` أو `channel_template`، ومرفق `message_media` اختياري (multipart). بلا `template` |
| البريد | `channel: "email"`، و`subject` + `message_text` أو `channel_template`. بلا مرفقات |

الباقي كما كان: `name`، `contacts` (uuid مجموعة) أو `audience: "contacts"` + `contact_uuids`، و`skip_schedule` أو `time` (`Y-m-d H:i` بتوقيت المنشأة).

```json
{ "name": "عرض تيليجرام", "channel": "telegram", "message_text": "عرض اليوم يا {first_name}",
  "contacts": "<group uuid>", "skip_schedule": false, "time": "2026-11-25 10:30" }
```

```json
{ "message": "Campaign created successfully!",
  "data": { "uuid": "95d4ca39-…", "name": "عرض تيليجرام", "status": "scheduled", "channel": "telegram",
            "template": null, "audience": { "type": "group", "group": { "uuid": "…", "name": "VIP" } },
            "stats": { "total": 0, "sent": 0, "delivered": 0, "read": 0, "failed": 0 },
            "scheduled_at": "2026-11-25T10:30:00+03:00", "created_at": "2026-11-24T12:00:00+03:00", "can_resend": false } }
```

الرفض (`400`، الخطأ على الحقل):

| الحالة | الحقل والنصّ |
|---|---|
| Telegram بلا نصّ ولا قالب | `message_text` — `"The message text field is required."` |
| Messenger أو Instagram أو TikTok أو SMS | `channel` — `"This channel is not available for campaigns."` |
| القناة أو البريد غير مربوط | `channel` |
| قالب محفوظ من منشأة أو قناة أخرى، أو محذوف | `channel_template` |
| لا أحد على القناة / لا عنوان بريد | `contacts` أو `contact_uuids` |
| أكبر من المتبقّي من رسائل الشهر (أو من رسائل شهر موعدها) | `contacts` — مثلاً `"This campaign goes to 1 contacts, but only 0 messages are left this month."`. النصّ يذكر العدد والسبب، فاعرضه كما يصل |

### التفاصيل — `GET /campaigns/{uuid}`

مفتاح جديد `message` لحملة Telegram أو البريد، و`null` لحملة WhatsApp:

```json
"message": {
  "text": "أهلاً {first_name}\n\nتسوّق الآن: https://alrayyan.sa",
  "subject": "عرض لك يا {first_name}",
  "media": null,
  "template": { "uuid": "71f8907d-…", "name": "عرض اليوم الوطني" },
  "has_design": true
}
```

`has_design: true` يعني أن البريد مصمَّم بعناصر، و`text` نسخته النصّية.

### المستلمون — `GET /campaigns/{uuid}/logs`

- `contact.email` جديد: عنوان مستلم البريد، و`null` للموظّف حين تُخفى الأرقام عنه.
- حملة البريد: `status=sent` يجد ما قبله خادم البريد، و`delivered` و`read` فارغان دائماً. و`search` يبحث في البريد أيضاً.

```json
{ "id": 1, "contact": { "uuid": "1163feea-…", "name": "ندى العتيبي", "phone": "+966551234567", "email": "nada@example.com" },
  "status": "sent", "retry_count": 0, "error": null, "sent_at": "2026-11-24T12:00:00+03:00" }
```

رسالة لم تُرسل لأن حدّ الشهر نفد أثناء الحملة:

```json
{ "status": "failed",
  "error": { "code": null,
             "reason": "This month's message limit was reached before this message was sent. Resend the failed messages after the limit resets or after upgrading the plan.",
             "raw": "This month's message limit was reached, so this message was not sent." } }
```

تدخل «إعادة إرسال الفاشل» (`POST /campaigns/{uuid}/resend-failed`) حين يتّسع الحدّ. وإعادةٌ أكبر من المتبقّي تُرفض بـ `422`.

---

## ٧. حدّ الرسائل الشهري والاستهلاك

- **الرسائل والحملات شهرية:** الشهر يبدأ من تاريخ الدفع (وللتجربة من بدايتها). والدفع أثناء اشتراك ساري (ترقية أو تجديد مبكر) قد يبدأ الشهر الجديد بـ `used` أكبر من صفر. **لا تحسب شيئاً في التطبيق: اعرض `used` و`resets_at` كما يصلان.**
- **جهات الاتصال وأعضاء الفريق والردود الآلية:** أعداد إجمالية لا تتصفّر.
- الوارد والصادر وكل القنوات تُحسب من الرسائل، والمحذوف منها أيضاً. البريد والمحادثات المستوردة لا تُحسب.

### `GET /settings/usage` — للمالك والمدير (الموظّف `403`)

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

- `limit: null` يعني بلا حدّ (باقة Business Pro مثلاً).
- `resets_at: null` في الرسائل والحملات أيضاً (وفي `limits.resets_at` بـ `GET /campaigns/options`) حين ينتهي الاشتراك (`valid_until`) قبل موعد التصفير: تجربة قصيرة أو اشتراك انتهى، فلا تصفير بلا تجديد. `cycle.end` يبقى نهاية الشهر الحالي.

### بلوغ الحدّ

كل نقاط الإرسال (`send-msg`، `chats/upload/chunk`، `send-template`، `send-auth-template`، `request-location`، `send-location`):

```json
{ "statusCode": 403, "success": false, "code": "message_limit_reached",
  "message": "You have reached this month's message limit. Sending resumes on 2026-12-15 10:30, or upgrade your plan." }
```

- رسائل العملاء الواردة تبقى تصل وتظهر في المزامنة. الردود الآلية تقف حتى يتصفّر الحدّ.
- اعرض شريطاً ثابتاً بدل خانة الكتابة حين يصل هذا الرمز، وتاريخ العودة في `message` نفسه. وإن احتجت التاريخ وحده فخذه من `limits.resets_at` في `GET /campaigns/options`، لأنها لكل الأعضاء و`/settings/usage` للمالك والمدير فقط. وحين يكون `resets_at: null` يصل النصّ بلا تاريخ: `"You have reached this month's message limit. Upgrade your plan to keep sending."`.

---

## ٨. اللحظي والإشعارات

- حدث `NewChatEvent` يحمل `channel` قناة **جهة الاتصال**، و`channel_username`.
- حالات التسليم والقراءة على غير واتساب لا تصل لحظياً: تظهر في المزامنة التالية.
- إشعار FCM يحمل `channel` و`contactUuid`. افتح المحادثة بـ `contactUuid`.

---

## Channels in the plan (new, 22 December 2026)

The plan of the organization now decides which channels it can send on. A closed channel still receives customer messages. Replies, automation, campaigns and connecting are refused until the plan includes it.

**`available`** is a new boolean. It was added, and nothing else changed:

| Endpoint | Where |
|---|---|
| `GET /channels` | `data.channels[].available` |
| `GET /settings/channels` | `data.whatsapp.available`, `data.channels[].available`, `data.email.available`, `data.webchat.available` |
| `GET /campaigns/options` | each item of the channel list |

When `available` is `false`:

- In a conversation, hide the message box and show a note such as "This channel is not available in your plan". Keep showing the messages.
- In the campaign form, show the channel but do not let the user pick it.
- In the channels screen, show the channel as locked. If it is connected, keep the disconnect button. Disconnecting always works.

**Refusal.** Every send endpoint, connecting a channel, saving the email settings and resending a failed campaign can return:

```json
{ "statusCode": 403, "success": false, "code": "channel_not_in_plan",
  "message": "Telegram is not available in your plan. Upgrade your plan to use it." }
```

Show `message` as it arrives. It is already in the language of the user. Do not retry.
