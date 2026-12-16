# Who replies to a conversation (mobile app)

For the mobile app developer. All changes are **additive**. No existing key or endpoint changed, and current app versions keep working as they are.

## The two options

There are two new options in the web Ticket settings. **Both are off** for every organization until the owner or an admin turns them on from the web. There is no endpoint to change them from the app yet.

| Option | Key | Works in | What it does |
|---|---|---|---|
| "First to reply takes the conversation" | `tickets.claim_on_reply` | "Manual" and "Shared with everyone" assignment modes, with tickets on | The first agent who sends in an unassigned conversation gets it. After that **nobody else can send in it**, not even the owner or an admin, until they assign it to themselves |
| "Block two replies at the same time" | `chat.reply_lock` | All modes, also when tickets are off | The first agent who starts typing holds the conversation for a few seconds. Other agents see their composer locked with "Name is replying now", and the server refuses their sends while the hold is alive |

The server enforces both options in every case. A send from the app is refused with `409` when it is not allowed, even if the app shows no lock. The app shows the lock only so the agent does not type a reply that will not be sent.

Sends with no agent behind them are never refused and never take a conversation: automations, AI, auto replies, campaigns, and `/api/send` with the organization key.

---

## `reply_state` in contact details

`GET /api/v1/contacts/{id|uuid}` returns `data.reply_state`, the state of the conversation **for the current user**:

| Key | Type | Meaning |
|---|---|---|
| `claim_on_reply` | boolean | "First to reply takes the conversation" is on in this organization now |
| `assigned_to` | int\|null | Who the conversation is assigned to now (latest ticket) |
| `assigned_to_name` | string\|null | Their name |
| `assignee_active` | boolean | They are still in the team and active. Someone who left or was suspended does not block the conversation |
| `can_send` | boolean | The user can send here as far as assignment goes. **This does not include the typing hold**: see `reply_lock` |
| `blocked_code` | string\|null | `conversation_assigned_to_other` when `can_send = false` |
| `can_assign_self` | boolean | The conversation is with a colleague and this user is an owner or admin: show "Assign to me" |
| `can_take_over` | boolean | The user is an owner or admin (can assign it to themselves if a colleague takes it later) |
| `reply_lock_enabled` | boolean | "Block two replies at the same time" is on in this organization now |
| `reply_lock` | object\|null | Who is typing now: `{user_id, name, expires_at}`, or `null`. It can be the user themselves (another tab or device) |
| `reply_lock_ping_seconds` | int | How often the app renews the hold while typing (5) |
| `server_time` | int | Server time in milliseconds, to convert `expires_at` to the device clock |

`expires_at` is in milliseconds on the server clock. On the device clock: `expires_at - server_time + Date.now()`, taken when the response arrives.

---

## Send refused: `409`

Every send endpoint used by the app returns `409` with a code the app can read when sending is not allowed:

- `POST /send-msg` (by phone number and by `contact_uuid`, text and file)
- `POST /chats/upload/chunk` (see the note below)
- `POST /send-template` and `POST /send-auth-template`
- `POST /request-location` and `POST /send-location`

### The conversation is with a colleague

```json
{
  "statusCode": 409,
  "success": false,
  "code": "conversation_assigned_to_other",
  "message": "This conversation is with Sara Ahmed. Only they can reply to it.",
  "assignee": { "id": 12, "name": "Sara Ahmed" }
}
```

`POST /assign-ticket` returns the same code when an agent tries to take a colleague's conversation by assigning it, while the option is on. Owners and admins can assign as they like. An agent can assign a conversation that nobody holds, or hand their own conversation to a colleague.

### A colleague is typing now

```json
{
  "statusCode": 409,
  "success": false,
  "code": "conversation_reply_locked",
  "message": "Sara Ahmed is replying to this conversation now. Wait until they send their reply.",
  "assignee": null,
  "replying": { "id": 12, "name": "Sara Ahmed", "expires_at": 1764374415000 },
  "server_time": 1764374400000
}
```

If both reasons apply, `conversation_assigned_to_other` comes first.

**Chunked upload:** "The conversation is with a colleague" is checked on every chunk. "A colleague is typing now" is checked **on the first chunk only**. An upload that started before the colleague began typing finishes, so uploaded chunks are not thrown away.

**Old app versions** do not know the two codes. They show `message` like any other error, and the text is already translated to the user's language.

---

## Typing hold

```
POST   /api/v1/chats/{id|uuid}/reply-lock    started typing, or still typing
DELETE /api/v1/chats/{id|uuid}/reply-lock    cleared the text, or left the conversation
Authorization: Bearer <token>
```

No body. Limit: 120 requests per minute.

### When to call

1. **First character** in the composer: `POST`.
2. While the user keeps typing: `POST` at most once every `ping_seconds` (not on every character). The hold lives `ttl_seconds` (15) after the last renewal, so if the user stops typing it ends by itself.
3. The user clears the text, leaves the conversation, or the app goes to the background: `DELETE`.
4. **After a successful send, nothing**. The server releases the sender's hold itself.

### `POST` 200

```json
{
  "statusCode": 200,
  "success": true,
  "message": null,
  "data": {
    "enabled": true,
    "acquired": true,
    "lock": { "user_id": 7, "name": "Khalil Mansour", "expires_at": 1764374415000 },
    "ttl_seconds": 15,
    "ping_seconds": 5,
    "server_time": 1764374400000
  }
}
```

| Response | What the app does |
|---|---|
| `enabled: false` | The option is off: send no more requests for this conversation |
| `acquired: true` | The hold is the user's. Renew it as in "When to call" |
| `acquired: false` | Another request is taking the hold at the same moment. Try again with the next character after `ping_seconds` |
| `409` with `conversation_reply_locked` | A colleague is typing: lock the composer with `replying.name` until `replying.expires_at`, or until `released` arrives |
| `409` with `conversation_assigned_to_other` | The conversation is with a colleague: no hold on a conversation the user cannot send in |
| `404` | The contact is not in the user's organization |
| `403` | The user cannot see the conversation (when agent restrictions are on in the server, `MOBILE_AGENT_RESTRICTIONS`) |

### `DELETE` 200

```json
{ "statusCode": 200, "success": true, "message": null, "data": { "released": true } }
```

It releases the user's own hold only. `released: false` when the user has no hold, and a colleague's hold stays.

---

## Real-time events

On the user's own channel: `presence-chats.ch{organization_id}.{user_id}` (see [MOBILE_AUTH_GUIDE.md](MOBILE_AUTH_GUIDE.md)). They reach only users who can see the conversation, the same as its messages.

### `ConversationAssigneeChanged`: the conversation's assignee changed

```json
{
  "contact_id": 345,
  "contact_uuid": "6f1c…",
  "assigned_to": 12,
  "assigned_to_name": "Sara Ahmed",
  "assigned_to_first_name": "Sara",
  "previous_assigned_to": null,
  "via": "claim",
  "at": 1764374400000
}
```

`via`:
- `manual`: assigned from the conversation header on the web, or from `assign-ticket`.
- `claim`: first reply ("First to reply takes the conversation").
- `auto`: auto assignment of a new conversation.
- `reopen`: the customer wrote in a closed conversation, so it was reopened and assigned.
- `handoff`: the "Transfer to agent" step in an automation.
- `status`: an agent closed or reopened the conversation, so it became theirs.

`assigned_to: null` means the conversation is no longer assigned to anyone. Events can arrive out of order: ignore an event whose `at` is older than the last event you applied for the same conversation.

When an agent only sees conversations assigned to them, they also get the event if they lost the conversation or received it. The app hides it or shows it.

### `ConversationReplyLockChanged`: a colleague started or stopped typing

```json
{
  "contact_id": 345,
  "contact_uuid": "6f1c…",
  "state": "locked",
  "user_id": 12,
  "name": "Sara Ahmed",
  "expires_at": 1764374415000,
  "at": 1764374400000,
  "ttl_seconds": 15
}
```

- `state: "locked"`: started typing, or still typing (sent again about every 10 seconds with a new `expires_at`).
- `state: "released"`: sent, cleared the text, or left. `name` and `expires_at` are `null`.
- **Expiry is not broadcast**. If no renewal arrives, hide the lock at `expires_at` (on the device clock: `expires_at - at + arrival time`).
- If `user_id` is the current user, there is no lock for them.
- If the lock shows a moment too early or too late, the server still refuses the send with `409` and the correct hold.

---

## Timings

| Value | Seconds |
|---|---|
| Hold lifetime after the last renewal (`ttl_seconds`) | 15 |
| Fastest renewal rate from the app (`ping_seconds`) | 5 |
| `locked` sent again while typing | about every 10 |
