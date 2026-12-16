# Campaigns, Team and Invite a Friend: mobile app endpoints

Three sections that were only on the web (or did not exist at all):

- **Campaigns**: 12 endpoints.
- **Team**: 7 endpoints.
- **Invite a friend**: 2 endpoints. This one is for the app only and has no screen in the dashboard.

All of them are under `/api/v1`, with the same auth, wrapper and pagination described in [`MOBILE_NEW_ENDPOINTS.md`](MOBILE_NEW_ENDPOINTS.md):

```
Authorization: Bearer <sanctum token>
Accept: application/json
Accept-Language: ar        // or en: the language of messages and errors
```

To try it on localhost there is a ready **Postman collection**. Details are in the [testing section](#testing).

> **New (2026-12-01): the template file is ready in the media header, no upload needed.**
>
> This is an addition. The released app version works as it is:
> - The media header parameter in [`GET /campaigns/templates/{uuid}`](#get-campaignstemplatesuuid) now has `template_media`: `{ "available": true, "url": "https://…" }`.
> - When `available = true`, make the template file the selected one from the start (like the web). Show `url` as a preview, and still let the user upload or pick an earlier file.
> - To send it: `selection: "template"` with no `value`. The server copies the file from the template and sends its own copy.
> - When `available = false`, the template has no file: upload or an earlier file, as before.
> - `selection` in the response is still `upload`, and `example_url` is unchanged.
>
> **New (2026-11-22): custom contact fields in the "Dynamic" list.**
>
> This is an addition. The released app version works as it is:
> - `dynamic_fields` in [`GET /campaigns/options`](#get-campaignsoptions) and [`GET /campaigns/templates/{uuid}`](#get-campaignstemplatesuuid) now also has the organization's fields (contact settings) after the five basic ones, in the settings order: `{ "id": "field:Order count", "label": "Order count" }`.
> - Send the `id` as it is in `value`, like any other item. Do not build it in the app from the field name. Take it from the list.
> - A contact with no value in the field gets "-".
> - `dynamic_values` (old versions) did not change: only the five basic ones.
> - `POST /campaigns` refuses a field that was deleted or that the organization does not own, with a message in `errors` (for example `body.parameters.0.value`). The length and URL rules now apply to the static value only (see [button rules](#get-campaignstemplatesuuid)).
>
> **New (2026-11-22): "Send to" now has two modes: a group, or specific contacts.**
>
> All changes are additions. The released app version works as it is:
> - `POST /campaigns` accepts `audience` and `contact_uuids`. Without `audience`, the old request (`contacts` = `all` or a group uuid) stays as it is. [Details](#post-campaigns).
> - Two new endpoints for the picker screen: [`GET /campaigns/recipients`](#get-campaignsrecipients) and [`GET /campaigns/recipients/ids`](#get-campaignsrecipientsids).
> - `GET /campaigns/options` adds `max_selected_contacts`.
> - `audience.type` in the list and details may come as `contacts` (with `contacts_count`). **The current app version also gets it from web campaigns**, so the screen must not crash on a type it does not know.
> - The dashboard removed "All contacts" from the group mode. The app should do the same. The server still accepts `all` for old versions.
>
> **New (2026-11-24): Telegram and email campaigns, and monthly limits.**
>
> All changes are additions. The released app version works as it is (no `channel` = a WhatsApp campaign with a template).
> - `POST /campaigns` accepts `channel` = `telegram` (`message_text` or `channel_template`, with an optional `message_media` attachment) or `email` (`subject` + `message_text` or `channel_template`). Their saved templates are in `/channel-templates/{telegram|email}`.
> - `GET /campaigns/options?channel=` counts the audience on that channel, and adds `audience_channel` and `campaign_channels`.
> - `GET /campaigns/{uuid}` adds `message` (the channel campaign's text, subject and attachment).
> - The campaign limit and the message limit are **monthly**, counted from the payment date: `limits` in `options` adds `period: "monthly"` and `resets_at`.
> - A campaign larger than the messages left this month, after the campaigns waiting to be sent in the same month, is refused on create (`400`, the error is on `contacts` or `contact_uuids`). "Resend failed" is refused the same way (`422`). If the limit runs out during sending, the rest fail with the code `message_limit_reached` and are resent by hand when the limit has room again.
> - All of this with real examples in [MOBILE_CHANNELS_DATA.md](MOBILE_CHANNELS_DATA.md).

---

## Permissions

| Section | `owner` | `manager` | `agent` |
|---|---|---|---|
| Campaigns | Everything | Everything | Everything (like the web) |
| Team | Everything | Everything | **403** on all endpoints |
| Invite a friend | ✓ | ✓ | ✓ (the link is personal) |

**Extra limits:**
- Creating a campaign and resending its failed messages need an active subscription.
- Campaigns are limited by `campaign_limit` (monthly from the payment date). Inviting and restoring a member are limited by `team_limit`.
- When a limit is reached, the error comes with a translated message ready to show.

---

## 1) Campaigns

```
GET    /api/v1/campaigns                       List
GET    /api/v1/campaigns/options               What the create form needs
GET    /api/v1/campaigns/templates/{uuid}      Template parameter structure
GET    /api/v1/campaigns/media-history?type=   Earlier header files
DELETE /api/v1/campaigns/media-history/{uuid}
GET    /api/v1/campaigns/recipients            "Specific contacts" search (page by page)
GET    /api/v1/campaigns/recipients/ids        "Select all results"
POST   /api/v1/campaigns                       Create
GET    /api/v1/campaigns/{uuid}                Details
GET    /api/v1/campaigns/{uuid}/logs           Recipients and the status of each message
POST   /api/v1/campaigns/{uuid}/resend-failed  Resend failed
DELETE /api/v1/campaigns/{uuid}                Delete
```

### Create screen flow

1. `GET /campaigns/options` to show the templates and groups.
2. The user picks a template. You call `GET /campaigns/templates/{uuid}` and get a ready structure.
3. The user fills in the values.
4. "Send to": a **group** (from `contact_groups`), or **specific contacts** (search with `GET /campaigns/recipients` and pick).
5. `POST /campaigns` with the same structure.

### `GET /campaigns/options`

```jsonc
{
  "templates": [
    { "uuid": "…", "name": "welcome_offer", "language": "ar", "category": "MARKETING", "header_format": "TEXT" }
  ],
  "contact_groups": [ { "uuid": "…", "name": "VIP", "contacts_count": 120 } ],
  "all_contacts_count": 5400,
  "max_selected_contacts": 5000,   // new (addition)
  "dynamic_values": ["first name", "last name", "name", "phone", "email"],
  "dynamic_fields": [
    { "id": "first name", "label": "Contact first name" },
    { "id": "last name",  "label": "Contact last name" },
    { "id": "name",       "label": "Contact full name" },
    { "id": "phone",      "label": "Contact phone" },
    { "id": "email",      "label": "Contact email" },
    { "id": "field:Order count", "label": "Order count" }   // a field the organization added (addition)
  ],
  "timezone": "Asia/Riyadh",
  "now": "2026-11-05 14:20",
  "limits": { "campaign_limit": 10, "used": 3, "remaining": 7, "period": "monthly", "resets_at": "2026-12-15T10:30:00+03:00" },   // period and resets_at are new
  "subscription_active": true
}
```

**Notes on the fields:**
- **Templates**: approved ones (`APPROVED`) only. `header_format` is one of: `TEXT` | `IMAGE` | `VIDEO` | `DOCUMENT` | `null`.
- **`contacts_count`** is the number of people who will actually get it. It leaves out deleted contacts and those who stopped marketing messages.
- **`campaign_limit`**: `null` means no limit. The limit is **monthly** from the payment date: `used` is this month's campaigns, and `resets_at` is the reset time (`null` when the subscription does not stay active until then).
- **`max_selected_contacts`** (addition): the maximum number in "specific contacts". Read it from here and do not hard-code it in the app. For a larger audience, use a group.
- **`now`** is the organization's current time. Use it to set the earliest value the schedule time field accepts.
- **`dynamic_fields`** are the options of the "Dynamic" list. Show `label`, and send `id` as it is in `value`. `label` comes in the `Accept-Language` language (`ar`/`en`), so do not translate it in the app.
  - After the five basic ones come the contact fields the organization added. `id` has the form `field:<field name>`, and `label` is the field name as the merchant wrote it. The list changes when the settings change, so do not save it in the app between sessions.
  - A contact with no value in the field gets "-" (Meta refuses an empty variable).
- **`dynamic_values`** is the same old list without labels. It stays only for old app versions. Do not build anything new on it.

### `GET /campaigns/templates/{uuid}`

```jsonc
{
  "template": { "uuid": "…", "name": "welcome_offer", "language": "ar", "category": "MARKETING", "status": "APPROVED" },
  "parameters": {
    "header": { "format": "TEXT", "text": "Offer {{1}}",
                "parameters": [ { "type": "text", "selection": "static", "value": "Summer" } ] },
    "body":   { "text": "Hi {{1}}, {{2}} off",
                "parameters": [ { "type": "text", "selection": "static", "value": "Sara" },
                                { "type": "text", "selection": "static", "value": "20%" } ] },
    "footer": { "text": "Mnjz" },
    "buttons": [
      { "type": "QUICK_REPLY", "text": "Stop", "value": null, "parameters": [ { "type": "static", "value": null } ], "location_request": false },
      { "type": "URL", "text": "Shop", "value": "https://shop.test/{{1}}",
        "parameters": [ { "type": "static", "value": "https://shop.test/summer" } ], "location_request": false }
    ]
  },
  "dynamic_values": ["first name", "last name", "name", "phone", "email"],
  "dynamic_fields": [
    { "id": "first name", "label": "Contact first name" },
    { "id": "last name",  "label": "Contact last name" },
    { "id": "name",       "label": "Contact full name" },
    { "id": "phone",      "label": "Contact phone" },
    { "id": "email",      "label": "Contact email" },
    { "id": "field:Order count", "label": "Order count" }   // a field the organization added (addition)
  ]
}
```

The starting values are examples from Meta, so show them as a placeholder for the user to change. This is what the app fills in:

| Place | Key | Values |
|---|---|---|
| Text `header`, `body` | `selection` | `static` means `value` is text the user types. `dynamic` means `value` is the `id` of one of the `dynamic_fields` items (like `first name`) and is filled from each contact's data |
| `buttons[].parameters` | `type` | `static` or `dynamic`, with the same meaning |
| Media header | `selection` | `template` (the template's own file, no `value`, when `template_media.available`), or `upload` (a file in the same request), or `history` (`value` = a uuid from media-history), or `default` (`value` = a direct URL) |

**Button rules:**
- Send **all** the template's buttons in their order, even the ones with no parameters. Meta knows a button by its position.
- The `QUICK_REPLY` parameter is required, and up to 25 characters long, **except the location request button**.
- `buttons[].location_request = true` (new): the "Share location" button the merchant added to the template. Do not ask for a value for it. Show "Sent automatically" instead. Send the button in its place like the other buttons, with an empty value or any value: the server sets its value when sending, and when the customer taps it, a location request is sent to them automatically. Old versions that send a value for it do not break.
- The `COPY_CODE` parameter is up to 15 characters.
- The `URL` parameter must be a valid URL.
- These three rules (and the 60 character limit for a text header) apply to the **static** value only. A dynamic parameter (`type`/`selection` = `dynamic`) is accepted if its `id` is in `dynamic_fields`. Otherwise it is refused with the message "The selected contact field is no longer available.".

**Media header:**
- It always has one parameter.
- The `example_url` field is a temporary URL for preview only. Do not send it as `value` in a real campaign.
- The `template_media` field (new) says whether the template file is ready to send, and `url` is a temporary URL for preview only:

```jsonc
{ "type": "IMAGE", "selection": "upload", "value": null, "example_url": "https://…",
  "template_media": { "available": true, "url": "https://…" } }
```

```json
"header": { "format": "IMAGE", "parameters": [ { "type": "IMAGE", "selection": "template" } ] }
```

  - When the file cannot be used, the server returns 400 with the reason in `errors["header.parameters.0.value"]`. Show it and ask for an upload.
  - The template file is not added to media-history. It shows in the campaign details `header` with `selection: "template"` and `value` = the URL of our copy.

### `POST /campaigns`

```json
{
  "name": "Winter campaign",
  "template": "<template uuid>",
  "contacts": "all",
  "skip_schedule": false,
  "time": "2026-12-01 10:30",
  "header":  { "format": "TEXT", "parameters": [ { "type": "text", "selection": "static", "value": "Winter" } ] },
  "body":    { "parameters": [ { "type": "text", "selection": "dynamic", "value": "first name" },
                               { "type": "text", "selection": "static",  "value": "30%" } ] },
  "footer":  { "text": "Mnjz" },
  "buttons": [ { "type": "QUICK_REPLY", "text": "Stop", "value": null, "parameters": [ { "type": "static", "value": "STOP" } ] },
               { "type": "URL", "text": "Shop", "value": "https://shop.test/{{1}}",
                 "parameters": [ { "type": "static", "value": "https://shop.test/winter" } ] } ]
}
```

| Field | Rules |
|---|---|
| `name` | Required, up to 128 characters, and limited by `campaign_limit` |
| `template` | uuid of a template in the same organization |
| `audience` | **Addition, optional**: `group` (the default when missing) or `contacts` |
| `contacts` | Group mode: a group uuid (or `all`, accepted for old versions, the dashboard no longer shows it). An empty audience is refused with 400. Ignored in `contacts` mode |
| `contact_uuids` | **Addition**, required when `audience = contacts`: a list of contact uuids (from `GET /campaigns/recipients`), from 1 to `max_selected_contacts`. In JSON, an array or a JSON string. In **multipart, one JSON string** (see below). Duplicates are removed |
| `skip_schedule` | `true` to send **now**. Any other value, or a missing field, means scheduled |
| `time` | Required when `skip_schedule` is not true. Format `Y-m-d H:i` **in the organization's time zone** (`options.timezone`) |
| `header`, `body`, `footer` and `buttons` | The structure from the previous endpoint. You can leave out `header` for a template with no header |

**Specific contacts** (JSON):

```json
{
  "name": "VIP campaign",
  "template": "<template uuid>",
  "audience": "contacts",
  "contact_uuids": ["<contact uuid>", "<contact uuid>"],
  "skip_schedule": true,
  "body": { "parameters": [ { "type": "text", "selection": "dynamic", "value": "first name" } ] }
}
```

- The server saves only the selected contacts from **the same organization**. A uuid from another organization is ignored.
- A contact who opts out of marketing after saving is left out at send time, as with a group.

**Uploading the header file**: send the request as `multipart/form-data` with the same keys in bracket form:

```
name=Video campaign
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

With "specific contacts" in multipart, send the list as **one field** holding a JSON string, not `contact_uuids[0]=…`:

```
audience=contacts
contact_uuids=["<contact uuid>","<contact uuid>"]
```

The reason: PHP cuts a multipart request after 1000 fields (`max_input_vars`) **with no error**, so the campaign is saved for only some of the selected contacts.

File limits:

| Type | Formats | Max size |
|---|---|---|
| Image | png, jpg | 5MB |
| Video | mp4 | 16MB |
| Document | pdf, doc(x), xls(x), ppt(x), txt | 100MB |

The uploaded file is added to media-history, so it can be picked in later campaigns with `selection: history`.

**Response:** the campaign as it shows in the list (described below), with the message `Campaign created successfully!`.

**Errors:** 400 with `errors`. The rules are the same as the web:
- Missing fields.
- The header file is missing or invalid.
- The audience is empty.
- The template or the group is not from the organization.
- `campaign_limit` is reached. The error shows on the `name` field.
- "Specific contacts": the error is on the **`contact_uuids`** key. The list is empty, or larger than `max_selected_contacts`, or none of them is in the organization ("The selected contacts are no longer available."), or the campaign reaches none of them (the message gives the count: opted out of marketing, on another channel).

### `GET /campaigns/recipients`

The "specific contacts" screen: the organization's contacts on the campaign channel, 20 per page by default, newest first.

```
GET /api/v1/campaigns/recipients?search=&page=1&per_page=20&channel=whatsapp
```

| Parameter | Rules |
|---|---|
| `search` | Optional, up to 100 characters. Searches by name, phone number (also with Arabic digits, and without leading zeros), email, and **group name** |
| `page` and `per_page` | `per_page` up to 100 |
| `channel` | Optional: `whatsapp` (the default), `telegram` or `email` |

```jsonc
{
  "items": [
    {
      "uuid": "…",
      "full_name": "Sara Ali",
      "phone": "+966 50 123 4567",   // masked with stars for an agent when the owner hides numbers
      "email": "sara@example.com",
      "opted_out": false,
      "selectable": true,             // false: the campaign will not reach them, show them disabled
      "groups": ["VIP", "Eid"]
    }
  ],
  "pagination": { "page": 1, "per_page": 20, "total": 240, "last_page": 12 }
}
```

- **`selectable`** is the same rule used at send time. `false` with `opted_out: true` = opted out of marketing (show an "Opted out of marketing" badge). `false` without `opted_out` = this campaign will not reach them for another reason.
- A parameter error: 400 with `errors`.

### `GET /campaigns/recipients/ids`

The "Select all results" button: everyone **the campaign can reach** who matches the same `search`, up to `max_selected_contacts`.

```
GET /api/v1/campaigns/recipients/ids?search=VIP&channel=whatsapp
```

```jsonc
{
  "contacts": [ { "uuid": "…", "full_name": "Sara Ali", "phone": "+966 50 123 4567" } ],
  "total": 240,        // all matches the campaign can reach
  "truncated": false,  // true: there are more results than limit, and the first limit of them were sent
  "limit": 5000
}
```

Merge `contacts` with what the user already selected, with no duplicates, and do not go over `limit`. When `truncated: true`, tell the user the rest were not selected and that a larger audience is sent to a group.

### List and details

```
GET /api/v1/campaigns?page=1&per_page=10&search=&status=
```

`status` is one of: `scheduled` | `ongoing` | `completed` | `failed`. The maximum `per_page` is 50.

```jsonc
{
  "uuid": "…",
  "name": "Winter campaign",
  "status": "scheduled",
  "channel": "whatsapp",           // new (addition): whatsapp | telegram | email. Telegram and email campaigns have no template (`template: null`)
  "failure_reason": null,          // "no_contacts" when the campaign fails because its audience is empty
  "template": { "uuid": "…", "name": "welcome_offer", "language": "ar" },   // null for a Telegram or email campaign
  "audience": { "type": "group", "group": { "uuid": "…", "name": "VIP" } },   // or { "type": "all", "group": null }
                                   // or (addition) { "type": "contacts", "group": null, "contacts_count": 12 } for "specific contacts"
  "stats": { "total": 120, "sent": 118, "delivered": 110, "read": 75, "failed": 2 },
  "scheduled_at": "2026-12-01T10:30:00+03:00",
  "created_at": "2026-11-05T14:21:07+03:00",
  "can_resend": false
}
```

**What the details endpoint `GET /campaigns/{uuid}` adds to this:**
- `metadata`: the template parameters as saved (WhatsApp campaign).
- `message` (new): the Telegram or email campaign message, `{text, subject, media, template, has_design}`, and `null` for a WhatsApp campaign.
- `resendable_count`: the number of messages that will actually be resent if the resend button is pressed.

All dates are in the organization's time zone, in ISO 8601 format. A scheduled campaign has no logs yet: its stats are zeros until its time comes.

An email campaign (`channel: "email"`) does not track delivery or reads: `delivered` and `read` are always zero, and `sent` is what the merchant's mail server accepted. Telegram does not tell the bot about delivery or reads either. Without `channel`, the campaign stays WhatsApp as before.

### Recipients: `GET /campaigns/{uuid}/logs`

```
?page=1&per_page=25&status=failed&search=Sara
```

`status` is one of: `pending` | `sent` | `delivered` | `read` | `failed`. `search` looks in the name and number, and also in the email for an email campaign. In an email campaign, `sent` = what the mail server accepted, and `delivered`/`read` are always empty.

```jsonc
{
  "id": 9812,
  "contact": { "uuid": "…", "name": "Khaled", "phone": "+966501234567", "email": null },   // email is new: the email recipient's address, null for an agent when numbers are hidden
  "status": "failed",
  "retry_count": 1,
  "error": {
    "code": 131049,
    "reason": "WhatsApp did not deliver this marketing message…",
    "raw": "Ecosystem — Not delivered"
  },
  "sent_at": "2026-11-05T14:30:02+03:00"
}
```

**The `error` field:**
- It is `null` except for failed messages.
- `reason` is a translated explanation, the same one the web shows. For an unknown code, WhatsApp's text comes as it is.

### Resend failed: `POST /campaigns/{uuid}/resend-failed`

No body. It resends only the failed messages that **can be resent**, and skips final failures: 131026, 131050, 131047 and 130472.

| Case | Response |
|---|---|
| Something was resent | `200`, with `{ "queued": 5, "status": "ongoing" }` |
| The campaign is scheduled or failed | `422` "This campaign cannot be resent." |
| Nothing failed that can be resent | `422` "No failed campaign messages to resend." |

### Delete: `DELETE /campaigns/{uuid}`

Soft delete. Sending stops if the campaign is running, and it disappears from the list.

### Earlier header files

- **`GET /campaigns/media-history?type=IMAGE`**: `type` is one of `IMAGE` | `VIDEO` | `DOCUMENT`. Returns the last 30 files. Each item has the form `{ uuid, name, path, media_type, size, created_at }`.
- **`DELETE /campaigns/media-history/{uuid}`**: removes the file from the list.

---

## 2) Team (add an agent)

```
GET    /api/v1/team                     Members + limits + pending invites
POST   /api/v1/team/invite              Invite by email
POST   /api/v1/team/invites/{id}/resend Resend the invite
DELETE /api/v1/team/invites/{id}        Cancel the invite
PUT    /api/v1/team/{uuid}              Change the role
DELETE /api/v1/team/{uuid}              Remove a member
POST   /api/v1/team/{uuid}/restore      Restore a member
```

**Owner and manager only**. An agent gets 403 from all endpoints, which is the same behavior as the web. The old endpoint `GET /list-teams` did not change. It is the one used to pick an agent when assigning a conversation.

### `GET /team`

```
?page=1&per_page=25&trashed=1&search=
```

`trashed=1` shows deleted members.

```jsonc
{
  "items": [
    {
      "uuid": "…",                    // the membership id, used in PUT/DELETE/restore
      "user": { "id": 7, "first_name": "Sara", "last_name": "Ahmed", "name": "Sara Ahmed", "email": "sara@x.com", "avatar": null },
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
  "limits": { "team_limit": 5, "used": 4, "remaining": 1 },   // team_limit = null means no limit
  "roles": ["manager", "agent"],
  "pending_invites": [
    { "id": 12, "email": "new@x.com", "role": "agent", "invited_by": "Ahmed", "expires_at": "…", "expired": false }
  ]
}
```

Use `can_edit`, `can_delete` and `can_restore` to show and hide the buttons. The owner and you cannot be edited or deleted.

### Invite: `POST /team/invite`

```json
{ "email": "new.agent@example.com", "role": "agent" }
```

| Field | Rules |
|---|---|
| `email` | A valid email that does not belong to an active team member. Limited by `team_limit` |
| `role` | `manager` or `agent` |

**Response:**

```json
{ "invite": { "id": 12, "email": "new.agent@example.com", "role": "agent", "invited_by": "Ahmed", "expires_at": "…", "expired": false }, "email_sent": true }
```

**How the invite is completed:**
- The invited person gets an email with a `/invite/{code}` link that is valid for **one day**.
- The invited person accepts the invite in the browser: they create an account, or log in with their existing account.
- Inviting the same email again renews the code and takes the new role.

**`email_sent: false`** means email is not turned on in the platform settings: the invite was saved but the email was not sent. Tell the user.

**The invite link is not returned in the response on purpose.** Accepting an invite for an email that already has an account logs its owner in without a password, so the link in the hands of anyone other than the email owner is a key to their account.

### Resend and cancel

- **`POST /team/invites/{id}/resend`**: sends the email again, and renews the code if it expired.
- **`DELETE /team/invites/{id}`**: cancels the invite, so the link that was sent stops working.

### Change the role: `PUT /team/{uuid}`

```json
{ "role": "manager" }
```

Returns the member in the same shape as the list. These are the refusal cases:

| Case | Response |
|---|---|
| Changing the owner's role | 422 |
| Changing your own role | 422 |
| `role` other than `manager` or `agent` | 400 |

### Remove and restore

- **`DELETE /team/{uuid}`**: soft delete. The owner and yourself are not allowed (422).
- **`POST /team/{uuid}/restore`**: brings the member back, limited by `team_limit` (422 if the limit is full).

---

## 3) Invite a friend

**App only**: it has no screen in the dashboard. Each user has a personal code and link, and anyone who signs up with the link is credited to them.

```
GET /api/v1/referral              The link, the share text and the numbers
GET /api/v1/referral/referrals    People who signed up with the link
```

### `GET /referral`

```json
{
  "code": "P7BGQVN9",
  "link": "https://app.mnjz.net/r/P7BGQVN9",
  "share_text": "Manage all your WhatsApp customer conversations in one place with Mnjz. Sign up with my link: https://app.mnjz.net/r/P7BGQVN9",
  "stats": { "total": 4, "subscribed": 1 }
}
```

**Response fields:**
- **`code`**: created on the first request, and stays the same. Its letters skip the look-alikes (0/O, 1/I/L).
- **`share_text`**: ready for the share sheet, in the `Accept-Language` language.
- **`stats.subscribed`**: those of them who own an organization with an active paid subscription (a plan, not a trial).

### `GET /referral/referrals`

```jsonc
{
  "items": [
    { "id": 3, "name": "Omar Ali", "email": "o•••••@example.com", "status": "subscribed", "joined_at": "2026-11-02T08:15:00+00:00" }
  ],
  "pagination": { "page": 1, "per_page": 25, "total": 4, "last_page": 1 }
}
```

`status` is either `registered` or `subscribed`. The email comes partly hidden.

### What happens after sharing

1. The friend opens `/r/CODE`. The code is saved in the session and in a cookie for thirty days, and the friend is sent to the signup page `/signup`.
2. Signup happens on the web: with the form, with Google, or with Facebook. The referral is recorded for the link owner.
3. Each user is referred **only once**, by the first link they signed up with. A user who opens their own link is not counted.
4. `/signup?ref=CODE` works exactly like the link.

---

## Testing

### Postman on localhost

The files are in the project root:

| File | Content |
|---|---|
| `mnjz-mobile-campaigns-team-referral.postman_collection.json` | The three sections, plus login |
| `mnjz-local.postman_environment.json` | `base_url` = `http://localhost:8000`, `email`, `password` and `lang` |
| `mnjz-mobile-api.postman_collection.json` | The main collection, with the same three sections added to it |

**Steps:**

1. `php artisan migrate`, then `php artisan serve`.
2. Import the collection and the environment, and pick **mnjz local**.
3. Put the email of an owner or manager from your local database in `email`. On `APP_ENV=local` any password is accepted.
4. Run the whole collection from the Runner, or from the command line:

   ```
   postman collection run mnjz-mobile-campaigns-team-referral.postman_collection.json -e mnjz-local.postman_environment.json
   ```

**What the collection does:**
- `auth/login` saves the token and the organization, and every request after it uses them.
- The test campaign is scheduled 7 days ahead and **sends nothing**. The last request in the section then deletes it.
- The test invite goes to `postman+<timestamp>@example.com` and is then cancelled.
- The role change sends the member's current role, so nothing changes.

**Requirements:**
- The organization has at least one **approved template** and one **contact**.
- The **Mobile App** addon is turned on.

**Manual requests:**
- The Runner skips requests whose name starts with **[manual]** unless `run_manual_examples = true`.
- These requests are: uploading a header file, removing a member, and restoring them.

**Warnings:**
- ⚠️ `login` revokes **all** of the user's tokens, so the mobile app logged in with the same account is logged out. Use a test account.
- If `php artisan serve` stops suddenly (segfault) on web pages, the cause is Xdebug with PHP 8.4. Run it with `XDEBUG_MODE=off php artisan serve`.

### Automated tests

```
php artisan test tests/Feature/MobileApi/MobileCampaignTest.php \
                 tests/Feature/MobileApi/MobileCampaignSelectedContactsTest.php \
                 tests/Feature/MobileApi/MobileTeamTest.php \
                 tests/Feature/MobileApi/MobileReferralTest.php \
                 tests/Unit/WhatsappErrorExplainerTest.php
```

---

## Endpoint summary

| # | Endpoint | Permission |
|---|---|---|
| 1 | `GET /campaigns` | Everyone |
| 2 | `GET /campaigns/options` | Everyone |
| 3 | `GET /campaigns/templates/{uuid}` | Everyone |
| 4 | `GET /campaigns/media-history` | Everyone |
| 5 | `DELETE /campaigns/media-history/{uuid}` | Everyone |
| 6 | `GET /campaigns/recipients` | Everyone |
| 7 | `GET /campaigns/recipients/ids` | Everyone |
| 8 | `POST /campaigns` | Everyone · active subscription · `campaign_limit` |
| 9 | `GET /campaigns/{uuid}` | Everyone |
| 10 | `GET /campaigns/{uuid}/logs` | Everyone |
| 11 | `POST /campaigns/{uuid}/resend-failed` | Everyone · active subscription |
| 12 | `DELETE /campaigns/{uuid}` | Everyone |
| 13 | `GET /team` | owner · manager |
| 14 | `POST /team/invite` | owner · manager · `team_limit` |
| 15 | `POST /team/invites/{id}/resend` | owner · manager |
| 16 | `DELETE /team/invites/{id}` | owner · manager |
| 17 | `PUT /team/{uuid}` | owner · manager |
| 18 | `DELETE /team/{uuid}` | owner · manager |
| 19 | `POST /team/{uuid}/restore` | owner · manager · `team_limit` |
| 20 | `GET /referral` | Everyone |
| 21 | `GET /referral/referrals` | Everyone |
