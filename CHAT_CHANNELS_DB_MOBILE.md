# تعدد القنوات في الشات (DB + Mobile Response)

مرجع سريع لما اتعمل لما زوّدنا قنوات زي Telegram على نفس جداول الشات والـ contacts، وكيف الموبايل بيفرّق بينهم في الـ response.

للتفاصيل التشغيلية للتطبيق انظر [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md) و [MOBILE_CHANNELS_IMPLEMENTATION.md](MOBILE_CHANNELS_IMPLEMENTATION.md).

---

## الفكرة الأساسية

ما عملناش جداول شات منفصلة لكل قناة. نفس الجداول (`contacts` / `chats` / `campaigns`) واتسابّت، واتضاف عمود `channel` (قيمة نصية ثابتة زي `whatsapp` / `telegram` / `messenger`…). الافتراضي لكل الصفوف القديمة = `whatsapp` عشان مفيش backfill.

القيم معرفة في [`app/Services/Messaging/Channel.php`](app/Services/Messaging/Channel.php).

```mermaid
flowchart LR
  webhook[Webhook Telegram Meta TikTok] --> account[channel_accounts]
  account --> contact[contacts.channel + channel_identifier]
  contact --> chat[chats.channel + wam_id namespaced]
  chat --> mobile[Mobile sync JSON]
```

---

## الداتابيز: إيه اللي اتزاد؟

### 1) جدول جديد: `channel_accounts`

حسابات الربط (بوت تيليجرام، صفحة فيسبوك، …). واتساب فضل في `organizations.metadata.whatsapp` وما اتنقلش هنا.

أعمدة مهمة:

- `channel` — نوع القناة
- `external_id` — معرّف الحساب عند المنصة (bot id / page id)
- `credentials` — توكنات مشفّرة
- `status`, `token_expires_at`, …

Unique: حساب واحد للمنصة لكل منشأة، وكمان فريد عالمياً على `(channel, external_id)` عشان webhook ما يروحش لمنشأة غلط.

Migration: [`database/migrations/2026_09_23_100000_create_channel_accounts_table.php`](database/migrations/2026_09_23_100000_create_channel_accounts_table.php)

### 2) على `contacts` (مش رقم تليفون بس بقى)

- `channel` — `VARCHAR(20) NOT NULL DEFAULT 'whatsapp'`
- `channel_identifier` — معرّف العميل عند المنصة (chat_id لتيليجرام، PSID لميتا، …). لواتساب غالباً الـ phone هو المعرّف
- `channel_account_id` — ربط بحساب القناة
- عمود مولّد + unique: `(organization_id, channel, channel_identifier)` للأحياء فقط
- Indexes للبحث ولفلترة قائمة المحادثات حسب القناة

`phone` فضل زي ما هو؛ جهات القنوات التانية غالباً `phone = NULL`.

اليوزرنيم (`@username`) مش عمود مستقل — بيتخزن في metadata وبيطلع عبر `channelUsername()`.

Migration: [`database/migrations/2026_09_23_100100_add_channel_to_contacts_table.php`](database/migrations/2026_09_23_100100_add_channel_to_contacts_table.php)

### 3) على `chats` (الرسائل)

- عمود واحد بس: `channel` DEFAULT `'whatsapp'`
- `wam_id` فضل نفس العمود، لكن للقنوات الجديدة بيتنمّق (namespace) عشان الفهرس الفريد العالمي ما يتصادمش:

| قناة | شكل `wam_id` |
|------|----------------|
| WhatsApp | خام زي ما هو (ما اتغيّرش) |
| Telegram | `tg:{accountId}:{chatId}:{messageId}` |
| Messenger | `fb:…` |
| Instagram | `ig:…` |
| TikTok | `tt:…` |
| Webchat | `wc:…` |

المنطق في [`app/Services/Messaging/Support/MessageId.php`](app/Services/Messaging/Support/MessageId.php).

Migration: [`database/migrations/2026_09_23_100200_add_channel_to_chats_table.php`](database/migrations/2026_09_23_100200_add_channel_to_chats_table.php)

### 4) على `campaigns`

- `channel`
- `channel_account_id`
- `message_payload` — نص/ميديا حر للقنوات اللي مش قوالب واتساب معتمدة

### 5) جداول مساعدة تانية

- `channel_templates` — قوالب محفوظة لتيليجرام/إيميل
- `webchat_visitors` — لزوار الودجت (`channel_identifier` بتاعهم = معرّف الزائر)

---

## الموبايل: بيفرّق إزاي؟

التطبيق بيعتمد على حقل **`channel`** في الـ JSON (مش على شكل رقم أو اسم الجدول).

### في مزامنة الرسائل (`list-messages-from-uuid-to-end` / `-v2`)

من [`ApiController`](app/Http/Controllers/ApiController.php):

على الـ **contact** (v2) عبر `syncChannelFields()`:

- `channel` → `"telegram"` / `"whatsapp"` / …
- `channel_identifier`
- `channel_username`
- `messaging_window_hours` → `24` لواتساب/ميتا، و`null` لتيليجرام/webchat (مفيش نافذة 24 ساعة)

على كل **message**:

- `channel` من `chats.channel`
- تنبيه مهم للموبايل: `phone` ممكن يبقى `null`، و`wam_id` منمّق للقنوات التانية

فلترة اختيارية: `?channel=telegram` على نفس الـ endpoints.

### في `ContactResource` (قوائم جهات الاتصال)

نفس الحقول + `channel_capabilities` (التطبيق يخفي القوالب/الموقع حسب القناة).

### كتالوج القدرات

`GET /api/v1/channels` — التطبيق ياخد مرة واحدة إيه المتاح لكل قناة، ومش بيتكرر في كل contact في الـ sync.

---

## جملة جاهزة لو اتسألت

> «زوّدنا قنوات متعددة بنفس جداول الشات والكونتاكتس: عمود `channel` + `channel_identifier` + جدول `channel_accounts` للحسابات المربوطة. واتساب فضل الافتراضي. الرسائل بتتفرّق في الـ API بحقل `channel` على الكونتاكت والرسالة، و`wam_id` بيتنمّق ببادئة زي `tg:` عشان ما يتصادمش مع واتساب.»

---

## ملفات ترجع لها لو حابب تفاصيل أدق

- [`app/Services/Messaging/Channel.php`](app/Services/Messaging/Channel.php) — أسماء القنوات
- [`tests/Feature/MobileApi/MobileChatChannelsTest.php`](tests/Feature/MobileApi/MobileChatChannelsTest.php) — أمثلة الـ JSON المتوقعة للموبايل
- Migrations بتاريخ `2026_09_23_100*` — تغييرات الـ schema
