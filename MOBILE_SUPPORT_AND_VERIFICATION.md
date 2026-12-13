# New app endpoints: support tickets, live support chat and verification setting

Last update: 2026-12-13

What is here:

1. The **verification** setting inside `/profile`. It was missing.
2. **Support tickets**. They had no endpoint at all.
3. Comments, status and priority on a support ticket.
4. **Live chat with support** (new, section 3).

Everything here follows the general rules in `MOBILE_NEW_ENDPOINTS.md`: the same Bearer token, the same response envelope (`statusCode` · `success` · `message` · `data`) and the same `Accept-Language` header.

---

## Note: there are two kinds of "tickets" and they are not related

| | Conversation tickets | Support tickets |
|---|---|---|
| Meaning | A customer conversation: open or closed, assigned to an employee | A request **you open** to our support team |
| Endpoint | `GET /api/v1/tickets` | `GET /api/v1/support-tickets` |
| Web screen | "Tickets" | "Support" |

The first kind already existed and did not change. Everything new is in the second kind.

---

## 1) Verification setting

Matches the **Verification** tab in the profile window on the web. One setting: does the user have to pass one verification step before entering the dashboard?

**Do not mix it up with** `POST /verification/send` and `POST /verification/confirm`. Those **run** the verification (send the code and confirm it). This setting decides whether verification is asked for at all.

### Read

```
GET /api/v1/profile
```

Three new fields in `data`:

```json
{
  "verification_enabled": true,
  "is_verified": true,
  "verification_available": true
}
```

| Field | Meaning |
|---|---|
| `verification_enabled` | The setting itself: is verification required |
| `is_verified` | Has the user actually verified |
| `verification_available` | **Should you show the option at all** |

`verification_available` follows the **Google Authenticator** addon. The web hides the whole tab when the addon is off. Do the same: when it is `false`, do not show the option.

### Update

```
PUT /api/v1/profile
```

```json
{
  "first_name": "Ahmed",
  "last_name": "Salah",
  "email": "ahmed@example.com",
  "verification_enabled": true
}
```

| Point | Behavior |
|---|---|
| The field is optional | If you do not send it, it is **not touched**. Saving the profile screen is safe |
| Value | `true` or `false` only. Anything else is **400** |
| Addon is off | The field is ignored silently, so a setting with no effect is never saved |

`first_name`, `last_name` and `email` are still **required** as before.

---

## 2) Support tickets

### List

```
GET /api/v1/support-tickets?page=1&per_page=10
```

```json
{
  "data": {
    "items": [
      {
        "uuid": "3b1f…",
        "reference": "SUP-000012-260919",
        "subject": "Messages are not delivered",
        "message": "We tried sending and nothing arrived",
        "status": "open",
        "priority": "high",
        "category": { "id": 2, "name": "Billing" },
        "created_at": "2026-09-19 10:14:00",
        "updated_at": "2026-09-19 10:14:00"
      }
    ],
    "pagination": { "page": 1, "per_page": 10, "total": 1, "last_page": 1 },
    "categories": [ { "id": 2, "name": "Billing" } ],
    "statuses": ["open", "pending", "resolved", "closed"],
    "priorities": ["critical", "high", "medium", "low"],
    "waz_tickets": [],
    "waz_available": false
  }
}
```

**`items`** holds the current user's tickets only, not the tickets of other members of the organization.

**`categories`**, **`statuses`** and **`priorities`** are the pick lists, ready in the same response. No extra call is needed and you should not hard-code them in the app.

**`waz_tickets`** and **`waz_available`**: see the next part.

### The support team works in another system

A ticket is opened in two places: here, and in **Waz Business**, where the support team actually works. So:

| Field | Meaning |
|---|---|
| `waz_available: true` | The support system is reachable, and `waz_tickets` holds the tickets as the team sees them |
| `waz_available: false` | It cannot be reached right now. Show `items` only and say the support status may be out of date |

`waz_tickets` is the source of truth for status and replies. `items` is our local copy. Show both, like the web does.

Each item in `waz_tickets` looks like this:

```json
{
  "id": 412,
  "subject": "Messages are not delivered",
  "status": "1",
  "department": "1",
  "priority": "2",
  "date": "2026-12-05 10:14:00",
  "url": "https://business.waz.com.sa/forms/tickets/0123456789abcdef0123456789abcdef"
}
```

The fields are as Waz Business sends them. `status` and `department` are numbers, and the web page shows them like this (`Support/Index.vue`):

| `status` | Meaning | `department` | Meaning |
|---|---|---|---|
| 1 | Open | 1 | Support |
| 2 | In progress | 2 | Accounting |
| 3 | Answered | 3 | Sales |
| 4 | On hold | | |
| 5 | Closed | | |

When the user taps a ticket from `waz_tickets`, open its `url` in a WebView inside the app. Do not build a details screen for it. The page opens without login because the key in the link is the permission, so do not write the link to logs and do not share it. `url` can be `null` for a ticket with no key. Do not make that ticket tappable.

### One ticket

```
GET /api/v1/support-tickets/{uuid}
```

The same fields, plus `comments`:

```json
{
  "comments": [
    {
      "id": 5,
      "message": "The problem is still there",
      "seen": true,
      "created_at": "2026-09-19 11:02:00",
      "user": { "id": 9, "name": "Ahmed Salah", "is_me": true }
    }
  ]
}
```

Use `is_me` instead of comparing ids: show the reply on the right or the left based on it.

**Opening the ticket marks its replies as read** automatically. No separate call is needed.

### Create

```
POST /api/v1/support-tickets
```

```json
{
  "category": 2,
  "subject": "Wrong invoice",
  "message": "The amount taken is higher than expected"
}
```

All three are **required**. `category` is an id from `categories`. `subject` and `message` are limited to 1024 characters.

The response holds the full ticket, plus:

```json
"synced_with_support": true
```

| Value | What to show the user |
|---|---|
| `true` | "Ticket sent" |
| `false` | "Your ticket is saved. It may take a while to reach support" |

**The ticket is saved in both cases.** `false` does not mean failure. It means the sync with the support system is late. Do not ask the user to send it again, or a duplicate ticket is created.

### Comment

```
POST /api/v1/support-tickets/{uuid}/comment
{ "message": "The problem is still there" }
```

Required, up to 1024 characters. The response holds the ticket with updated `comments`, so no extra fetch is needed.

### Status and priority

```
POST /api/v1/support-tickets/{uuid}/status
{ "status": "closed" }

POST /api/v1/support-tickets/{uuid}/priority
{ "priority": "high" }
```

The accepted values are the ones you get in `statuses` and `priorities`. Anything else is **400**.

## 3) Live chat with support

A "Chat with us now" button on the Help and Support screen, next to "Create ticket". It opens a chat with the support team, who reply right away. The merchant does not type a name or a phone number. The page knows them from their account.

```
GET /api/v1/support-tickets/live-chat
```

```json
{
  "statusCode": 200,
  "success": true,
  "message": null,
  "data": {
    "available": true,
    "url": "https://app.mnjz.sa/support-chat?expires=...&lang=ar&nonce=...&organization=12&user=34&signature=..."
  }
}
```

| Field | Meaning |
|---|---|
| `available: false` | The chat is not available right now. Hide the button. `url` is `null` |
| `url` | A link you open in a WebView inside the app |

Link rules:

- Request it on every tap of the button, not when the screen opens. It is valid for 2 minutes and opens once only. Opening it a second time shows a page that asks the merchant to open the chat from the app again.
- The WebView needs no login and no token.
- It opens with the user's current organization in the app. Each organization has its own chat, and when the merchant comes back they find the same chat as before.
- The page and chat language come from the user's account language (`ar` or `en`). The merchant can change it from the chat window header. It goes back to the account language the next time the chat is opened.

WebView settings:

- Turn on JavaScript and DOM storage. On Android: `setJavaScriptEnabled(true)` and `setDomStorageEnabled(true)`. Without DOM storage the merchant is asked for a name and a phone number like an unknown visitor.
- Clear the WebView data (localStorage) on logout, so another user on the same device does not see the previous user's chat.
- The page fills the screen and has no close button. Closing is done from the app bar (back button).
- New messages arrive live while the page is open. After it is closed, no notification arrives when support replies. The merchant sees the reply the next time they open the chat.
- If the WebView reloads the page (the system killed the app in the background and the user came back), the same chat comes back and no new link is needed. If the WebView data was cleared, the page asks the merchant to open the chat from the app again.

---

## Who can use what

| Endpoint | Who | Notes |
|---|---|---|
| `GET /profile` | Everyone | Each user sees their own profile |
| `PUT /profile` | Everyone | `verification_enabled` is optional |
| `GET /support-tickets` | Everyone | The current user's tickets only |
| `GET /support-tickets/{uuid}` | Ticket owner | **404** for someone else's ticket |
| `POST /support-tickets` | Everyone, employees included | Support is not for the owner only |
| `comment` · `status` · `priority` | Ticket owner | **404** for someone else's ticket |
| `GET /support-tickets/live-chat` | Everyone | A link to the current user's chat in their current organization |

**None of them needs a specific plan.**

Someone else's ticket returns **404, not 403**, on purpose, so nobody can tell that it exists.

---

## Expected errors

| Code | When |
|---|---|
| `400` | Missing field · unknown category · status or priority not allowed · invalid value for `verification_enabled` |
| `401` | No token, or the token expired |
| `404` | The ticket does not exist or is not yours |

Field details are in `errors` as usual, and the `message` text is translated and ready to show.
