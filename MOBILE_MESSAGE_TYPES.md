# Chat messages: columns and values for the mobile app

## 0) Which channel does this report cover?

| Channel | What it carries | Is it covered in this report? |
|---|---|---|
| `GET /api/v1/list-messages-from-uuid-to-end` (and v2) | The full message | ✅ |
| **Pusher**: `NewChatEvent` on `chats.ch{orgId}.{userId}` | The same full message | ✅ |
| **Firebase (FCM)**: mobile notification | Title + text + IDs only | ❌ (see the end of the report, section 8) |

All examples in this report are the **message `value`** as it arrives from REST and from Pusher.
We checked that both paths match: `ApiController::formatChatValue` (REST) and `ChatBroadcastPayloadBuilder::buildMinimalValue` (Pusher) output **the same keys and the same values**, byte for byte. The only exception is the channel keys: both carry `channel` and `channel_identifier`, and only Pusher carries `channel_username` (see [MOBILE_CHANNELS_IMPLEMENTATION.md](MOBILE_CHANNELS_IMPLEMENTATION.md)). The only other difference is that the Pusher payload may be **shrunk** if it goes over 10KB (`contact_full_name` is removed, then `phone`, then `logs` is cut, then `metadata`). REST is never shrunk.

**The Firebase notification is not a message.** It has no `metadata`, no `media` and no message `id`. Do not build a bubble from it. Use it to wake the app, then read the message from REST or Pusher.

---

## 1) The wrapper

**REST:** `data[]` has one item per contact:

| Column | Value | nullable |
|---|---|---|
| `contact_id` | int | No |
| `last_inbound_chat_created_at` | `"2026-08-24 10:00:00"` | **Yes** |
| `is_blocked` | bool | Yes |
| `ticket_status` | `open` / `pending` / `closed` | **Yes** (no ticket) |
| `ticket_assigned_to` | int (user id) | **Yes** |
| `unread_messages_count` | int | No |
| `contact_categories` | `[{id, name, background_color, text_color}]` | No (may be `[]`) |
| `messages` | `[{type, value}]` | No |
| `pagination` | `{page, per_page, total_contacts, last_page}` | **Missing entirely** without `per_page` |

`messages[i].type` = `chat` or `ticket` or `notes`. **The real message is `chat` only**, and the rest of this report is about it.

**Pusher:** `{ "chat": [ { "type": "chat", "value": {...}, "tempMessageId": "..." } ] }`
It may arrive without an array: `{ "chat": { "type": "chat", "value": {...} } }`. `tempMessageId` only appears when the message is sent from the app.

---

## 2) `value` columns shared by all types

| Column | Value | nullable |
|---|---|---|
| `id` | int, the message ID | No |
| `uuid` | string, our message ID, or the `msg_uuid` the app sent if it sent one | No (the column is NOT NULL) |
| `contact_uuid` | string | Yes |
| `contact_id` | int | Yes |
| `is_new_contact` | bool, always `false` in REST | No |
| `phone` | `"9665XXXXXXX"` | **Yes** (removed when Pusher shrinks the payload, and always `null` for contacts from other channels) |
| `formatted_phone_number` | `"+966 5X XXX XXXX"` | **Yes** (same reason) |
| `contact_full_name` | string ≤120 bytes | **Yes** |
| `organization_id` | int | Rarely |
| `latest_chat_created_at` | datetime | Yes |
| `is_blocked` / `is_favorite` | **Arrives as the numbers `0` / `1`, not `true`/`false`** | Yes |
| `unread_messages_count` | int | No |
| `created_at` | `"2026-08-24 10:00:04"` | Rarely |
| `deleted_at` | datetime. Not null ⇒ the message was deleted | **Yes, usually** |
| `metadata` | **JSON string** (the message content) | **Yes** (may arrive as `"{}"` or `null` when shrunk) |
| `type` | `inbound` / `outbound`. **A direction, not a type** | No |
| `wam_id` | `"wamid.…"` | Yes |
| `channel` | `whatsapp` · `telegram` · `messenger` · `instagram` · `tiktok` · `webchat` | No (old rows: `whatsapp`). In v2 this is the message channel. It was always `whatsapp` before November 16 |
| `channel_identifier` | The customer's ID on the platform. v1 and Pusher only | **Yes** (`null` for WhatsApp) |
| `status` | `accepted` · `sent` · `delivered` · `read` · `failed` only | **Yes** (any other value becomes null, and `played` ⇒ `delivered`) |
| `media` | object (table 3) | **Yes** |
| `logs` | array (table 4) | No (may be `[]`) |
| `user` | `{"full_name": "..."}`, the sender | **Yes** (always null for inbound) |

> `user.full_name` is the only field. `first_name` / `last_name` are no longer sent, and it may arrive as `""`.

In **v2** the contact fields (`contact_uuid`, `contact_id`, `phone`, `formatted_phone_number`, `contact_full_name`, `is_blocked`, `is_favorite`, `unread_messages_count`, `latest_chat_created_at`, `is_new_contact`, `organization_id`) are not repeated inside the message. They come once in a `contact` object, and since November 16 that object also has `channel`, `channel_identifier`, `channel_username` and `messaging_window_hours`.

---

## 3) `value.media`: for image/video/audio/document/sticker types only

| Column | Value | nullable |
|---|---|---|
| `type` | MIME: `image/jpeg` · `video/mp4` · `audio/ogg` · `application/pdf` | Yes |
| `size` | Bytes. **May arrive as a string, not an int** | Yes |
| `path` | Full URL, cut to 200 bytes | Yes / may be `""` |
| `name` | File name, cut to 80 bytes. Usually `"N/A"` for inbound | Yes |

`media == null` or empty `path` ⇒ show "Content not available".

---

## 4) `value.logs`: the last 6 (or 2 when Pusher shrinks the payload)

| Column | Value | nullable |
|---|---|---|
| `logs[i].metadata` | **JSON string** with only `status` / `errors` / `id` | No |

---


**Full example: an outbound message that was read, with three status logs:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:15:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"text\":{\"body\":\"Hello, how can I help you?\"}}",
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
    "full_name": "Sarah Ahmed"
  }
}
```

## 5) `metadata` by type

`metadata` is a JSON string. After you decode it, `metadata.type` is the content type, and the inner block `metadata[type]` **may be `null`** (the server turns empty into null on purpose).

> Every "Full example" below is **real output** from the same code that builds the API response and the broadcast (`ChatBroadcastPayloadBuilder`), taken from the test chat in section 7. It is copied as is, without edits, except that the sample text values (names, message text, captions) are shown in English here. Note that `metadata` in it is a **string**, not an object.

### 5.1 `text`

```json
{"type":"text","text":{"body":"Hello"}}
```

| Column | Value | nullable |
|---|---|---|
| `text` | object | Yes |
| `text.body` | The message text | Yes |
| `text.footer` | Template footer text | Yes, usually |
| `header.text` | Template header | Yes, usually |
| `buttons` | `[{type,text,value,parameters}]` buttons of an outbound template | Yes (usually missing) |
| `buttons[i].type` | `URL` · `QUICK_REPLY` · `PHONE_NUMBER` · `COPY_CODE` | Yes |
| `buttons[i].text` | Button text | Yes |
| `buttons[i].value` | The URL/number/code | Yes |
| `location_request` | `true` = a "Please share your location so we can reach you accurately." message | Yes (usually missing) |


**Full example: inbound text:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:13:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"text\":{\"body\":\"Hello, I have a question about my order.\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.58CFDFD716D4",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```


**Full example: outbound template with a header and buttons:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:17:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"text\",\"header\":{\"text\":\"Order confirmation\"},\"text\":{\"body\":\"Your order 12345 is being prepared.\",\"footer\":\"Mnjz\"},\"buttons\":[{\"type\":\"URL\",\"text\":\"Track order\",\"value\":\"https://example.com/track/12345\"},{\"type\":\"QUICK_REPLY\",\"text\":\"Cancel order\",\"value\":null},{\"type\":\"PHONE_NUMBER\",\"text\":\"Call us\",\"value\":\"+966500000001\"},{\"type\":\"COPY_CODE\",\"text\":\"Copy code\",\"value\":\"MNJZ2026\"}]}",
  "type": "outbound",
  "wam_id": "wamid.SEED.646555274060",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": {
    "full_name": "Sarah Ahmed"
  }
}
```

### 5.2 `image`

```json
{"type":"image","image":{"caption":"Invoice"}}
```

| Column | Value | nullable |
|---|---|---|
| `image` | object | Yes |
| `image.caption` | The caption. May arrive as `""` or `"null"` (treat it as empty) | **Yes, usually** |
| `image.mime_type` | Outbound only. Use `media.type` instead | Yes |
| `buttons` | Same as the text table | Yes (usually missing) |

The file: `value.media.path`.


**Full example: inbound image with a caption:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:21:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"image\",\"image\":{\"caption\":\"Invoice attached\"}}",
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

| Column | Value | nullable |
|---|---|---|
| `video` | object | Yes |
| `video.caption` | The caption | **Yes, usually** |
| `buttons` | Same as the text table | Yes (usually missing) |
| `transcode_retry_status` | `"retrying"` / `"failed"`, while it is being sent again | Yes (usually missing) |
| `transcode_retry_count` | `1` | Yes (usually missing) |

`retrying` ⇒ show "Retrying", not "Failed".


**Full example: inbound video:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:27:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"video\",\"video\":{\"caption\":\"See the problem in the video\"}}",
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


**Full example: outbound video that failed and is being retried:**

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
  "contact_full_name": "Message Types Test",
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
    "full_name": "Sarah Ahmed"
  }
}
```

### 5.4 `audio`

```json
{"type":"audio","audio":{"voice":true}}
```

| Column | Value | nullable |
|---|---|---|
| `audio` | object | Yes |
| `audio.voice` | `true` = voice note, anything else = audio file | **Yes** |
| `audio.mime_type` | Outbound only | Yes |
| `transcript` | Text transcript. It is at the `metadata` level, not inside `audio` | Yes (usually missing) |

Audio never has a caption.


**Full example: inbound voice note:**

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
  "contact_full_name": "Message Types Test",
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

| Column | Value | nullable |
|---|---|---|
| `document` | object | Yes |
| `document.filename` | File name (inbound) | Yes |
| `document.caption` | Outbound only | **Yes, always for inbound** |
| `document.mime_type` | Outbound only | Yes |

Name to show: `media.name`, then `document.filename`.


**Full example: inbound document:**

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
  "contact_full_name": "Message Types Test",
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

| Column | Value | nullable |
|---|---|---|
| `sticker` | **Always empty in practice.** Do not read inside it | **Yes (the normal case)** |

All the content = `media.path` (webp).


**Full example: inbound sticker:**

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
  "contact_full_name": "Message Types Test",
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

| Column | Value | nullable |
|---|---|---|
| `location` | object | Rarely yes |
| `location.latitude` | Number. **May arrive as int or double** | No (no map without it) |
| `location.longitude` | Number | No |
| `location.name` | Place name | **Yes, usually** |
| `location.address` | The address | **Yes, usually** |
| `location.url` | Maps link (sometimes on inbound) | **Yes, usually** |
| `context.id` | wamid of the "location request" message it replies to | Yes (usually missing) |

There is no `media` for this type.


**Full example: inbound location in reply to a location request:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:41:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"location\",\"location\":{\"latitude\":21.485811,\"longitude\":39.192505,\"name\":\"Al Rawdah branch\",\"address\":\"Al Rawdah, Jeddah\",\"url\":\"https://maps.google.com/?q=21.485811,39.192505\"},\"context\":{\"id\":\"wamid.SEED.LOCREQ\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.1E65D76BC9A0",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```


**Full example: outbound location:**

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
  "contact_full_name": "Message Types Test",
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
    "full_name": "Sarah Ahmed"
  }
}
```

### 5.8 `contacts`

```json
{"type":"contacts","contacts":[{"name":{"formatted_name":"Mohammed Ahmed"},"phones":[{"phone":"+9665X","wa_id":"9665X","type":"CELL"}]}]}
```

| Column | Value | nullable |
|---|---|---|
| `contacts` | array (may hold more than one contact) | **Yes** (`null` or `[]`) |
| `contacts[i].name.formatted_name` | The ready-made name | Yes |
| `contacts[i].name.first_name` / `last_name` | The fallback | Yes |
| `contacts[i].phones[j].phone` | The number | Yes |
| `contacts[i].phones[j].wa_id` | WhatsApp number without `+` | Yes |
| `contacts[i].phones[j].type` | `CELL` / `WORK` | Yes |
| `contacts[i].emails[j].email` | The email | Yes |
| `contacts[i].org.company` | The company | Yes |
| `contacts[i].addresses` / `urls` / `birthday` | As received | Yes |
| `vcard` | **Removed. It is not sent** | — |


**Full example: sharing two contacts:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:45:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"contacts\",\"contacts\":[{\"name\":{\"formatted_name\":\"Mohammed Ahmed\",\"first_name\":\"Mohammed\",\"last_name\":\"Ahmed\",\"middle_name\":null,\"prefix\":null,\"suffix\":null},\"phones\":[{\"phone\":\"+966551112233\",\"wa_id\":\"966551112233\",\"type\":\"CELL\"}],\"emails\":[{\"email\":\"m@example.com\",\"type\":\"WORK\"}],\"org\":{\"company\":\"Al Noor Company\",\"department\":null,\"title\":null},\"addresses\":[],\"urls\":[],\"birthday\":null},{\"name\":{\"first_name\":\"Salem\",\"last_name\":null},\"phones\":[{\"wa_id\":\"966554445566\"}]}]}",
  "type": "inbound",
  "wam_id": "wamid.SEED.F50D9B8CDC8D",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.9 `interactive`: inbound only (the customer's reply to a button/list)

```json
{"type":"interactive","interactive":{"type":"button_reply","button_reply":{"id":"btn_yes","title":"I agree"}}}
```

| Column | Value | nullable |
|---|---|---|
| `interactive` | object | **Yes** |
| `interactive.type` | `button_reply` / `list_reply` / others | Yes |
| `interactive.button_reply.id` | Button ID | Yes |
| `interactive.button_reply.title` | The shown text | Yes |
| `interactive.list_reply.id` | Item ID | Yes |
| `interactive.list_reply.title` | The title | Yes |
| `interactive.list_reply.description` | The description | **Yes, usually** |

Unknown type ⇒ show "Interactive message".


**Full example: reply to a button:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:49:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"interactive\",\"interactive\":{\"type\":\"button_reply\",\"button_reply\":{\"id\":\"btn_yes\",\"title\":\"I agree\"}}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.F2F0F72F075D",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.10 `button`: inbound only (reply to a template button)

```json
{"type":"button","button":{"text":"Yes","payload":"YES"}}
```

| Column | Value | nullable |
|---|---|---|
| `button` | object | Yes |
| `button.text` | The shown text | Yes |
| `button.payload` | The internal value | Yes |

**Always show `button.text`, not `payload`.** A tap on the "Share location" button in a template arrives with `payload` set to the internal value `mnjz:location_request:<template uuid>`. Right after it comes an outbound message with `location_request: true` (5.1) that the system sent, then the customer's location (5.7) when they share it.


**Full example: reply to a template button:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:57:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"button\",\"button\":{\"text\":\"Yes\",\"payload\":\"YES\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.6A3DDAD9EADE",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.11 `system`: inbound (the customer changed their number)

```json
{"type":"system","system":{"body":"changed to +9665Y","type":"user_changed_number","wa_id":"9665YYYYYYY"}}
```

| Column | Value | nullable |
|---|---|---|
| `system` | object | Yes |
| `system.body` | Text ready to show | Yes |
| `system.type` | `user_changed_number` | Yes |
| `system.wa_id` | The new number | Yes |


**Full example: the customer changed their number:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 18:59:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"system\",\"system\":{\"body\":\"Number changed to +966500000009\",\"type\":\"user_changed_number\",\"wa_id\":\"966500000009\"}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.BDAC9DBB7B2E",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.12 `edit`: inbound (the customer edited their message)

```json
{"type":"edit","edit":{"original_message_id":"wamid.…","message":{"type":"text","text":{"body":"The new text"}}}}
```

| Column | Value | nullable |
|---|---|---|
| `edit` | object | Yes |
| `edit.original_message_id` | The original wamid | Yes |
| `edit.message.text.body` | The text after the edit | Yes |


**Full example: edited message:**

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
  "contact_full_name": "Message Types Test",
  "unread_messages_count": 1,
  "created_at": "2026-08-24 19:01:48",
  "deleted_at": null,
  "metadata": "{\"type\":\"edit\",\"edit\":{\"original_message_id\":\"wamid.SEED.ORIGINAL\",\"message\":{\"type\":\"text\",\"text\":{\"body\":\"The text after the edit\"}}}}",
  "type": "inbound",
  "wam_id": "wamid.SEED.3760B01D68F7",
  "status": "delivered",
  "media": null,
  "logs": [],
  "user": null
}
```

### 5.13 `revoke`: inbound (deleted for everyone)

```json
{"type":"revoke","revoke":{"original_message_id":"wamid.…"}}
```

| Column | Value | nullable |
|---|---|---|
| `revoke` | object | Yes |
| `revoke.original_message_id` | The original wamid | Yes |

No content. Show "This message was deleted". (This is not `value.deleted_at`, which is a delete from inside our system.)


**Full example: message deleted for everyone:**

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
  "contact_full_name": "Message Types Test",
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

### 5.14 `unsupported`: inbound

```json
{"type":"unsupported","errors":[{"code":131051,"error_data":{"details":"Message type is not currently supported."}}]}
```

| Column | Value | nullable |
|---|---|---|
| `errors` | array | **Yes** (guard it before `[0]`) |
| `errors[0].code` | Meta error number | Yes |
| `errors[0].error_data.details` | Error description | Yes. **Missing** in Telegram, TikTok and Messenger (they have only `title`) |
| `unsupported_type` | What Meta says the customer sent: usually `unknown`, or `edit`, `video_note`… | Yes. New key (November 26), for support, not for display |
| `unsupported` | Since noon on February 9, 2026: `null` in list responses (`list-messages-from-uuid-to-end` and `-v2`), and missing entirely in the live broadcast of a new message. 106 older rows (January 31 to February 9 at 10 AM) were saved raw, so they carry an object like `{"type":"unknown"}` | Yes, or missing, or an object in old rows |

> **Addition (November 26): what the app shows.** WhatsApp **never sent the content of this message**, and no API can get it. Meta's English text made employees think the system lost customer data, so the dashboard now shows a sentence that says what happened and what to do. The app should do the same:
>
> | Case | Arabic text | English text |
> |---|---|---|
> | WhatsApp, inbound (`type = inbound`) | رفض واتساب صيغة الرسالة المرسلة من العميل. اطلب من العميل إعادة إرسالها أو إرسال صورة من الشاشة. | WhatsApp rejected the format of this customer message. Ask the customer to resend it or send a screenshot. |
> | WhatsApp, outbound from the WhatsApp Business app | لم يُرسل واتساب محتوى هذه الرسالة. | WhatsApp did not deliver the content of this message. |
> | Another channel (`channel` is not `whatsapp`) | لا يمكن عرض هذا النوع من الرسائل هنا. | This message type cannot be displayed here. |
>
> - An empty or missing `channel` = WhatsApp (old rows).
> - `errors[0].code` is shown in small text under the sentence if it exists ("Error code : 131051"), and it is not shown if it is missing.
> - **Do not read `error_data.details` without a guard:** it is missing in other channels, and reading it used to leave the dashboard bubble empty.
> - **Album marker:** most of these messages (73% in production) are not a lost message. They are a marker that WhatsApp sends before a group of photos, and the photos themselves arrive below it. The rule and the text are in section 9 ("WhatsApp album marker").

---


**Full example: unsupported message:**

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
  "contact_full_name": "Message Types Test",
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

## 6) Types that will not arrive / are not shown

| Type | Status |
|---|---|
| `reaction` | **Left out of all queries and the broadcast.** It will never reach the app |
| `template` | Outbound templates are stored as `text`/`image`/`video`/`document`. A `template` arriving is rare and not supported |
| Any new WhatsApp type | Arrives raw. Handle it in `default`: "This message type cannot be displayed here." |

---

## 7) A test chat with every type

No single contact in production has all the types (the most any contact has is 9 of 14), so there is a seeder that builds one:

```bash
SEED_ORG_ID=211 SEED_MEDIA_BASE_URL=http://127.0.0.1:8000 \
  php artisan db:seed --class=ChatMessageTypesSeeder
```

- It creates the contact `+966500000000` and gives it **56 messages** that cover the 14 types + the edge cases + the album cases.
- It makes real media files (jpg · mp4 · ogg · pdf · webp) under `storage/app/public/seed-message-types`.
- Running it again wipes and rebuilds (no duplicates).
- Variables: `SEED_ORG_ID` · `SEED_TEST_PHONE` · `SEED_MEDIA_BASE_URL`.

Cases placed in the chat on purpose that the app must handle:

| Case | Expected |
|---|---|
| `image` without `media` | "Content not available", not a crash |
| `video` with `transcode_retry_status: retrying` | "Retrying", not "Failed" |
| `contacts: []` | Arrives as `null`. Treat it as an empty list |
| `interactive.type = nfm_reply` | A general "Interactive message" bubble |
| `unsupported` without `errors` | General text, without reading `errors[0]` |
| `reaction` | **Never appears in the API response** |
| `order` (unknown type) | Falls into `default` |
| A message with `deleted_at` | Shown as deleted |

### Album cases at the end of the chat

The last part of the chat is for albums (section 9). Six spots must be grouped, and three must not:

| Case | Expected |
|---|---|
| Two photos 4 seconds apart | Album. The smallest possible group |
| Five photos | **Four tiles and "+1"** on the fourth |
| Photo + video + photo | One album. The video is a tile with a play icon, and it does not open in the photo preview |
| Album with a `failed` message | The group status is **`failed`**. The lowest status wins |
| Album with a photo without `media` | A "Content not available" tile **stays inside the group** |
| Two inbound photos | Album. Direction does not stop grouping, but inbound is not grouped with outbound |
| Photo + document + photo | **Three bubbles**. The document breaks the group |
| Two photos 3 minutes apart | **Two bubbles**. The gap is longer than 60 seconds |
| Large document (`catalog-2026.pdf`) | Stands for a file uploaded in chunks. It arrives in the same shape whether it was uploaded in one request or in pieces |

The caption goes on the first message in the group only, and it is what shows under the whole album.

---

## 8) Firebase notification (FCM): only to tell it apart

It is sent next to the broadcast, not instead of it (`SendNewChatPushNotificationJob`), and its shape is completely different:

```json
{
  "message": {
    "token": "<device_token>",
    "notification": {
      "title": "Message Types Test",
      "body": "📷 Photo: Invoice attached"
    },
    "android": { "notification": { "sound": "on_notification.wav", "color": "#0A0A0A" } },
    "apns":    { "payload": { "aps": { "sound": "on_notification.wav" } } },
    "data": {
      "contactFullName": "Message Types Test",
      "phone": "+966500000000",
      "chatId": "839286",
      "organizationId": "211",
      "createdAt": "2026-08-24 21:15:00",
      "userId": "1234"
    }
  }
}
```

| Column | Value | nullable |
|---|---|---|
| `notification.title` | The contact name, or their number if there is no name | No (may be `"Unknown"`) |
| `notification.body` | The message text, or `<emoji> <type>: <caption>` for media | No (may be `""`) |
| `data.contactFullName` | The same name | May be `""` |
| `data.phone` | The contact's number | May be `""` |
| `data.chatId` | **`contact_id`, not `chat.id`**. A string, not a number | May be `""` |
| `data.organizationId` | A string, not a number | No |
| `data.createdAt` | When the notification was sent, not when the message was sent | No |
| `data.userId` | The employee who receives the notification | No |

**All `data` values are strings.** FCM requires this.

What the notification does **not** carry: `metadata` · `media` · `wam_id` · `status` · `logs` · the message ID itself.
The right use: the notification opens the chat at `chatId` (= contact_id), and the content comes from `list-messages-from-uuid-to-end` or from Pusher.

### 8.1 Bulk message from the platform admin (`type = platform_announcement`)

The platform admin sends it to organization owners (`SendPlatformAnnouncementPushJob`). It only reaches an owner who is signed in to the app (`current_mobile_organization_id` is not empty), on all their devices.

```json
{
  "notification": {
    "title": "Update the app",
    "body": "A new version of the mobile app is out. Please update."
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

| Column | Value | nullable |
|---|---|---|
| `notification.title` | The message title as the admin wrote it (up to 100 characters) | No |
| `notification.body` | The message text (up to 500 characters) | No |
| `data.type` | Always `platform_announcement`. The chat notification has no `type` | No |
| `data.announcementUuid` | The bulk message ID | No |
| `data.contactFullName` · `data.phone` · `data.chatId` | Always empty: the message is not a chat | `""` |
| `data.organizationId` | The owner's organization that is open in the app, if it is in the message audience. Otherwise their first organization in the audience | No |
| `data.userId` | The owner who receives it | No |
| `data.createdAt` | When the notification was sent | No |

**On tap:** if `data.type = platform_announcement`, do not open a chat (`chatId` is empty). Opening the app is enough, or show the title and text from the notification itself. At this stage there is no endpoint to list these messages or mark them as read.

---

## 9) Showing photos sent together (album)

**Nothing changed in the API.** No new field and no new shape. The app works as it is, with no change. This section is for anyone who wants to show them as one grid, like the dashboard now does.

### Why there is no "batch ID"

The WhatsApp Cloud API **does not know about albums**. Each photo is a separate message, and nothing in its response says it was sent with others. The album in the WhatsApp app itself is **grouping at display time** of separate messages. So grouping is a guess made from the messages, not a field that arrives.

### The grouping rule, exactly as the dashboard runs it

Two messages in a row go in the same group if **all** of the following are true:

| Condition | Value |
|---|---|
| Content type | `metadata.type` ∈ `image` or `video`, nothing else |
| Direction | Same `value.type` (both inbound or both outbound) |
| Next to each other | One right after the other in the shown list, with nothing between them |
| Gap | ≤ **60 seconds** between each two neighboring messages (not between the first and the last in the group) |
| Not deleted | `deleted_at` is empty |
| Minimum count | **2**. A single photo stays a normal bubble |

Any other message between them (text, a **document**, audio, a ticket, or a message from the other side) **breaks** the group. This is how WhatsApp itself works: an album is photos and videos, not documents.

`created_at` arrives as a `'Y-m-d H:i:s'` string in the organization's time zone. **If it cannot be parsed, do not group.** Wrong grouping hides a message in a grid the reader does not expect. Wrong splitting only keeps the look as it was.

### Display

| Item | Rule |
|---|---|
| Tiles | Up to **4**. The rest shows as "+N" on the fourth |
| Caption | The first non-empty caption in the group. Batch sending attaches it to the first one only |
| Time | The time of the **last** message in the group |
| Status | **The lowest wins**: a group with an unread message is not "read". And `failed` beats everything |
| Video | A tile with a play icon. Do not open it in the photo preview |
| No file | Empty `media` ⇒ a "Content not available" tile, and it stays in its group |

### WhatsApp album marker (November 26)

When the customer (or the WhatsApp Business app) sends several photos at once, WhatsApp first sends an `unsupported` message (code 131051) with no content, then the photos themselves arrive in full. In production, 418 of 424 markers were followed by two or more photos within 15 seconds. Showing it as an error bubble made employees think something was lost.

The dashboard shows it as a small gray line instead of the bubble, on the same side as the message:

> أُرسلت مجموعة صور وتظهر أدناه. / *Several photos were sent; they appear below.*

A message is an album marker if **all** of the following are true, exactly as the dashboard runs it:

| Condition | Value |
|---|---|
| Type | `metadata.type = unsupported` |
| Channel | WhatsApp (`channel` = `whatsapp` or empty) |
| What follows it | An **album** by the rule in this section (two or more photos). One photo is not enough. Ticket and note rows between them (`type` on the item itself, outside `value`, = `ticket` or `notes`) do not break it, because opening the ticket is written in the same second, right after the message. Any message between them breaks it |
| Direction | Same `value.type` for the message and the album |
| Gap | The first message of the album comes 0 to **15 seconds** after it (inclusive) |
| Date | If either date cannot be parsed, it is not a marker |

Anything else stays the section 5.14 bubble that asks the employee to message the customer. Do not hide the message and do not add it to the album.

### A note on order

Batch sending used to dispatch a separate job for each file, so a slow file (a large document, or a video being re-encoded) arrived **between** the photos and split them up. Sending is now one ordered chain, so arrival order = the order the sender picked. This is what makes the rule above work on both sides.

### If you want an explicit batch ID

A field can be added to `metadata` (like `"batch": {"id": "...", "index": 0, "total": 5}`) so grouping is exact, with no guessing. The cost: a change to what is stored, an update to this report, and the app handling old rows that do not have it (the guess above is used for them). It was not built because WhatsApp itself does not do it. Tell us if you want it.

---

## 10) Sending files from the app

### The endpoint

```
POST /api/v1/send-msg
Authorization: Bearer <sanctum token>
Accept: application/json
Content-Type: multipart/form-data
```

One endpoint for both text and files.

Before this we had 3 endpoints for the same job: `/send-msg` for text, `/send-media` for files (it was already closed), and `/send/media`, which takes a ready link, not a file. Now there is only `/send-msg`, and `/send-media` is **closed on purpose and returns 404**.

All files are sent in one request, not one request per file.

### The fields

| Field | Type | Required? | Notes |
|---|---|---|---|
| `phone` | string | Yes, **or** `contact_uuid` | The customer number in international format `+9665…`. If the contact does not exist, we create it |
| `contact_uuid` | uuid | Instead of `phone` | **Required** for contacts from other channels (they have no number), and better for all contacts. See MOBILE_CHANNELS_IMPLEMENTATION.md |
| `file[]` or `files[]` | file (multiple) | For files | Both names work. Repeat the same key for each file. The single form without brackets also works |
| `msg_uuid[]` | string (multiple) | No | **One UUID per file**, not one UUID for the whole group |
| `caption` or `message` | string | No | Goes on the **first file only**. If you send both, `caption` is the one used |
| `type` | string | No | `text` for text. **A file wins over it**: if you send a file and `type=text`, we send the file and the text becomes its caption |
| `first_name` / `last_name` | string | No | Used when we create a new contact |

### Where the request goes

| The request | What happens |
|---|---|
| No file and `type=text` | A text message, as before |
| One file | The same batch path, with one file |
| More than one file | One ordered chain |

### Steps the app follows

1. **Send all files in one request**, in the order the user picked. The order in `file[]` is the order they reach the customer.
2. **Make a UUID for each file** and send them in `msg_uuid[]` in the same order (`msg_uuid[i]` belongs to `file[i]`). If you send one UUID for more than one file, the first file succeeds and the rest fail, because the `uuid` column in the database is unique. Any file without a UUID gets one from us.
3. **Send `caption` only once.** Do not repeat it on each file.
4. **Do not wait for one file's response before you send the next.** The server puts them in an ordered chain on a queue named `high`, so they are sent one after another, in order. If the app sends them in parallel, the order breaks and the photos will not group into an album.
5. **The response means the message entered the queue, not that it was delivered** (`data.queued: true`). The status of each message arrives in `logs` through Pusher or the history, like any other message.
6. **Show them as an album** by the rules in section 9 (type image or video, gap ≤ 60 seconds, same direction, at least two messages).

### Limits

| Limit | Value |
|---|---|
| Number of files in the request | `CHAT_MAX_BATCH_FILES` = **10** |
| Images | No limit for this type (the server compresses them to the WhatsApp limit of 5MB) |
| Video / audio | 16MB per file |
| Documents | 100MB per file |
| Request total | `post_max_size` on the server. It counts the **total** of the files, not each file alone |

Accepted extensions:
- **Images**: `jpg, jpeg, png, gif, bmp, webp, svg, ico, heic, heif`
- **Video**: `mp4, avi, mov, wmv, flv, mkv, webm, 3gp, mpeg, mpg`
- **Audio**: `mp3, wav, ogg, aac, m4a, flac, wma, amr, opus`
- **Documents**: `pdf, doc, docx, xls, xlsx, ppt, pptx, txt, csv, rtf, odt, ods, odp`

The type is taken from the extension of each file on its own, so you can send an image, a video and a document in the same request.

### The response on success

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

### The response on rejection

| Case | `statusCode` | When |
|---|---|---|
| Bad data | 400 | Invalid number, unsupported extension, more than 10 files. The details are in `errors` |
| File over the limit | 400 | The `message` says the limit for that type |
| Subscription not active | 403 | |
| WhatsApp not connected | 403 | |
| The 24-hour window is closed | 422 | Nothing is sent. Use a template |
| Preparing the batch failed | 422 | The `message` has the reason |

The shape is the same in all responses: `statusCode` + `success` + `message`. If the request is rejected, **no file at all** entered the queue. It is never half the group sent and the rest not.

### If a file fails inside the group

The files after it carry on as normal. Each job in the chain moves on to the next one (`continueBatchOnFailure`), and the failed file shows in the customer's chat with status `failed` and its reason in `logs`. The temporary file on the server is only deleted after a successful send, so if the job is retried it still finds the file.

### Example (cURL)

```bash
curl -X POST https://app.mnjz.net/api/v1/send-msg \
  -H "Authorization: Bearer $TOKEN" \
  -H "Accept: application/json" \
  -F "phone=+966500000001" \
  -F "caption=Invoice attached" \
  -F "files[]=@first.jpg"  -F "msg_uuid[]=1b9d…" \
  -F "files[]=@second.jpg" -F "msg_uuid[]=2c0e…" \
  -F "files[]=@third.pdf"  -F "msg_uuid[]=3d1f…"
```

---

## 11) Large files: chunked upload

> The full, ready-to-use instructions for the mobile developer are in a separate file: `MOBILE_CHUNKED_UPLOAD.md`.

### The problem

Cloudflare cuts any request that takes more than **125 seconds**, whatever its size. So at an upload speed of 0.3MB/second, any file larger than ~40MB fails, even when it is sent on its own. What happens: 499 in the server log and 524 for the user, with no error message. The progress bar just stops halfway.

On top of that, `/send-msg` is limited by `post_max_size` on the **total** of the files.

The fix is that no request takes a long time: we send a small chunk in each request, so the time counts per chunk, not per whole file. The dashboard has done this for a long time, and now it is available to the app.

### When to use what

| Total file size | Path |
|---|---|
| **≤ 5MB** | `POST /api/v1/send-msg`: one request with all the files (section 10) |
| **Over 5MB** | Chunks: each file is split into 5MB pieces and sent to `POST /api/v1/chats/upload/chunk` |

The check is on the **total**, not the number of files: 10 small files in one request can go over 125 seconds on a weak connection, just like one large file.

### Can we always use chunks?

Yes. A small file becomes one chunk (`index=0`, `total=1`) that is assembled and sent in the same request. No special case and no extra `if` in the app code.

But it has a cost, and this is a decision you need to make:

| | `/send-msg` | Always chunks |
|---|---|---|
| Requests for 3 small photos | **1** | 3 |
| Order guarantee | **The server chain guarantees it** | The app's upload order, so the app must upload one after another |

If one path in the mobile code matters most to you: always use chunks and upload the files one after another. If the fewest requests and the strongest album order guarantee matter most: use `/send-msg` when the total is ≤ 5MB.

### The endpoint

```
POST /api/v1/chats/upload/chunk       (multipart/form-data)
Authorization: Bearer <sanctum token>
```

| Field | Type | Required? | Notes |
|---|---|---|---|
| `upload_id` | string ≤ 64 | Yes | **A separate ID for each file**. The server builds the chunks folder name from it, so if you use the same ID for two files they get mixed and both break |
| `index` | int ≥ 0 | Yes | The chunk number, starting from zero |
| `total` | int ≥ 1 | Yes | Number of chunks for this file (≤ 4000) |
| `chunk` | file | Yes | The bytes themselves, 5MB |
| `phone` | string | Yes, **or** `contact_uuid` | Same number as `/send-msg` |
| `contact_uuid` | uuid | Instead of `phone` | Like `/send-msg`. If the contact's channel is disconnected, it returns `403` before any chunk is stored |
| `file_name` | string ≤ 255 | Yes | The full name with its extension. We get the type from it |
| `file_type` | string | No | `image\|video\|audio\|document`. If you do not send it, we get it from the extension |
| `caption` | string | No | With the **first file only** |
| `msg_uuid` | string ≤ 64 | No | The message UUID for this file |
| `first_name` / `last_name` | string | No | When we create a new contact |

### Steps the app follows

1. Add up the file sizes. If the total is ≤ 5MB, use `/send-msg` and you are done.
2. If it is larger: **for each file on its own, one after another (not in parallel)**:
   - `uploadId = "<uuid>-<file number>"`: an ID for this file only.
   - Split the file into 5MB pieces: `total = ceil(size / 5MB)`.
   - Send each chunk in its own request with `index` and `total`.
   - `caption` with the first file only, and a different `msg_uuid` for each file.
3. The response for any chunk that is not the last: `data.completed = false`, with `received` and `total`. Use them for the progress bar.
4. The response for the last chunk: `data.completed = true`. This means the file was assembled and the job was sent to the queue. Move to the next file.
5. If the user cancels: `DELETE /api/v1/chats/upload/chunk` with `upload_id`. It frees the space right away. (Anything left without a cancel is deleted automatically after 24 hours.)

### Two important rules

**One chunk in flight at a time.** Chunks are accepted in any order (assembly goes by `index`, not by arrival time). But if you send them in parallel, two requests may both see that the chunks are complete at the same moment, so the file is assembled twice and reaches the customer twice. Send a chunk, wait for the response, then send the next one.

**Retrying is safe.** Did the connection drop during a chunk? Send **the same index** again. It overwrites the old one and is not counted twice. To resume after a drop: keep the same `upload_id` and send the chunks that got no response. The `received` number in each response tells you how many arrived.

### The responses

```jsonc
// chunk arrived, the file is not complete yet
{"statusCode":200,"success":true,"message":null,
 "data":{"completed":false,"received":3,"total":12}}

// last chunk: the file was assembled and the job was sent
{"statusCode":200,"success":true,"message":"Message sent successfully",
 "data":{"completed":true,"queued":true,"received":12,"total":12,
         "contact_id":91,"contact_uuid":"f666…","phone":"+966500000001"}}
```

| Case | `statusCode` |
|---|---|
| Missing field or unsupported extension | 400 (details in `errors`) |
| The file after assembly is over its type limit | 400 |
| Subscription not active / WhatsApp not connected | 403 |
| The 24-hour window is closed | 422 |
| Assembly failed | 500 |

All checks (subscription, connection, window, extension) happen **before we store any byte**, so a user never uploads a whole file and then gets rejected.

### The limits here

The file after assembly is checked **against its type limit only**: video and audio 16MB, documents 100MB, images no limit (they are compressed later to the WhatsApp limit of 5MB). The `post_max_size` limit does not apply here, because no chunk ever reaches it.

### Order and the album

Each file sends its job the moment its chunks are complete, so arrival order = the order the app uploads the files. That is why you should **upload one after another, not in parallel**, or the photos will not group into one album (section 9). A small group sent through `/send-msg` has a stronger guarantee: one chain that the server controls.

---

## 12) The exact response shape

All examples here are taken from real endpoint responses, not from reading the code.

### The shared wrapper

All responses from `/send-msg` and `/chats/upload/chunk` have the same wrapper:

| Field | Type | Notes |
|---|---|---|
| `statusCode` | int | Always equals the HTTP status |
| `success` | boolean | |
| `message` | string \| **null** | May be `null` even on success |
| `data` | object \| **missing** | Missing in all error responses (400, 403, 422 and 500) |
| `errors` | object \| missing | In **400 only**. Its keys are field names, and the value of each key is `string[]` |

So the general model is:

```kotlin
data class ApiResponse<T>(
    val statusCode: Int,
    val success: Boolean,
    val message: String?,          // nullable
    val data: T?,                  // null on errors
    val errors: Map<String, List<String>>? // 400 only
)
```

### `POST /api/v1/send-msg`: success with files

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

| Field | Type | nullable | Notes |
|---|---|---|---|
| `data.queued` | boolean | No | Always `true` |
| `data.files` | int | No | Number of files that entered the queue |
| `data.contact_id` | int | No | |
| `data.contact_uuid` | string | No | UUID |
| `data.phone` | string | No | In E.164 format |

The same shape for one file, with `files: 1`.

### `POST /api/v1/chats/upload/chunk`: a chunk that did not complete the file

```json
{
  "statusCode": 200, "success": true, "message": null,
  "data": { "completed": false, "received": 1, "total": 2 }
}
```

### `POST /api/v1/chats/upload/chunk`: the last chunk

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

| Field | Type | nullable | Notes |
|---|---|---|---|
| `data.completed` | boolean | No | **The only key you need for branching** |
| `data.received` | int | No | The chunks that arrived |
| `data.total` | int | No | As you sent it |
| `data.queued` | boolean | Only appears when `completed: true` | |
| `data.contact_id` | int | Only appears when `completed: true` | |
| `data.contact_uuid` | string | Only appears when `completed: true` | |
| `data.phone` | string | Only appears when `completed: true` | |

The safest way is to define the last four as nullable and read them only when `completed = true`.

### `DELETE /api/v1/chats/upload/chunk`

```json
{ "statusCode": 200, "success": true, "message": null, "data": { "discarded": true } }
```

### 400: invalid data

```json
{
  "statusCode": 400,
  "success": false,
  "message": "The provided data is invalid.",
  "errors": { "phone": ["The phone number is not valid."] }
}
```

The `errors` keys are the field names. **Note**: even if you send the files as `files[]`, the error key is `file`, because the server merges both names into `file` before validation.

### 403, 422 and 500: no `data` and no `errors`

```json
{
  "statusCode": 422,
  "success": false,
  "message": "WhatsApp does not allow sending messages 24 hours after they last messaged you. However, you can send them a template message."
}
```

Show `message` to the user as it is. Its text is translated and ready to show.

### Branching rule

```
success == false            →  show message, and if statusCode == 400 add the details from errors
data.completed == false     →  update the progress bar only
data.completed == true      →  the file is complete and in the queue, move to the next file
```

`queued: true` means the message entered the queue, not that it reached the customer. The delivery status arrives later in `logs` through Pusher or the history (section 4).

### ⚠️ Text message: the shape is not stable right now

`POST /api/v1/send-msg` **without a file** (`type=text`) returns `data` in three different shapes, depending on what happened inside the server:

| Case | `data` shape |
|---|---|
| The message entered the queue | `{queued, contact_id, contact_uuid, phone}` |
| Sent right away and succeeded | `{success: true, data: {messaging_product, contacts[], messages[], chat{…}}}` |
| Sent right away and failed | `{success: false, message?}`. Even so, the wrapper says `statusCode: 200` and `success: true` |

The mobile app does not send `tempMessageId`, so its text messages always take the immediate path, which means the second and third shapes.

This is a real bug: you cannot write one parser for three shapes, and a failure arrives with a success status, so it cannot be detected.

**Suggested fix**: make the text message `data` match the files shape:

```json
{ "statusCode": 200, "success": true, "message": "Message sent successfully",
  "data": { "queued": true, "contact_id": 1, "contact_uuid": "…", "phone": "+9665…" } }
```

And return 422 on a real failure instead of 200. This has not been done yet, because it changes the shape of a response that the released app uses today.
