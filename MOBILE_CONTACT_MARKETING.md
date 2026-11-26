# Contact marketing opt-out — mobile API

For the mobile developer. All changes are **additive**: no existing key or endpoint changed.

## What it is

A contact can opt out of marketing. When they do:
- no campaign reaches them, on any channel, including "send to everyone";
- that holds at send time, on automatic retries and on "Resend failed".

A contact is opted out in one of three ways:
- the customer reaches the **"Opt out of marketing and leave all groups"** step in a flow (the old "Remove from Group" step), usually by tapping a "Stop offers" button;
- the merchant sets it from the contact page on the web;
- the merchant sets it from the app, with the endpoint below.

The opt-out belongs to the **number**, not to a single row:
- every row of the same number in the organization is updated together, including legacy formats like `966…`;
- a contact that is deleted and created again with the same number stays opted out.

## New fields

`GET /api/v1/contacts` (each item) and `GET /api/v1/contacts/{id|uuid}` (`data`) now also return:

| Key | Type | Meaning |
|---|---|---|
| `marketing_opted_out` | boolean | `true` = campaigns are not sent to this contact |
| `marketing_opted_out_at_iso` | string\|null | When they opted out, ISO 8601 in UTC, e.g. `2026-11-20T21:30:00+00:00` |

The detail response also carries the raw column `marketing_opted_out_at` (`Y-m-d H:i:s`, UTC), as before. Use the `_iso` key for display.

## Change it

```
PUT /api/v1/contacts/{uuid|id}/marketing
Authorization: Bearer <token>
Content-Type: application/json

{"opted_out": true}     // stop campaigns to this contact
{"opted_out": false}    // send campaigns again (only if the customer asked)
```

- It only changes the flag. **Group memberships are not touched**, so turning it back on loses nothing.
- Show a confirmation before sending. The web uses these two keys:
  - "Stop sending campaigns to this contact? Their groups stay as they are."
  - "Send campaigns to this contact again? Do this only if the customer asked for it."
- Any team role can use it, the same as editing a contact.

### 200

```json
{
  "statusCode": 200,
  "success": true,
  "message": "Request processed successfully",
  "data": {
    "uuid": "6f1c…",
    "marketing_opted_out": true,
    "marketing_opted_out_at_iso": "2026-11-22T17:40:12+00:00",
    "affected_contacts": 2
  }
}
```

`affected_contacts` is the number of rows of the number that were changed. It can be greater than 1 (legacy duplicates) and is 0 when nothing needed to change. Pressing twice keeps the first opt-out date.

### Errors

Errors use the usual shape (`statusCode`, `success: false`, `message`).

| Status | When |
|---|---|
| 401 | No or invalid token |
| 403 | Subscription expired (same rule as `PUT /contacts/{uuid}`) |
| 404 | Contact not found in the current organization (or deleted) |
| 422 | `opted_out` missing or not a boolean. Details are in `errors.opted_out` |

## Campaign screens

- A campaign log that was skipped because the contact opted out shows status `failed`.
- Its explained reason (the existing failure explanation) is "The contact opted out of marketing, so this campaign was not sent to them." («لم تُرسل الحملة إلى جهة الاتصال لأنها ألغت اشتراكها في العروض.»).
- It is not counted in "Resend failed".
