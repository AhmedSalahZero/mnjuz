# FlowBuilder Action Execution System

This document explains how actions are executed in the FlowBuilder module.

## Overview

The action execution system allows flows to perform various automated actions when triggered. Actions are executed in sequence as the flow progresses, and can include operations like adding contacts to groups, sending emails, making webhook calls, and conditional branching.

## Architecture

### ActionExecutionService

The `ActionExecutionService` is responsible for executing individual actions. It handles:

- **Action Type Routing**: Routes different action types to their specific execution methods
- **Error Handling**: Catches and logs errors during action execution
- **Contact Management**: Manages contact data updates and group operations
- **External Integrations**: Handles webhook calls, email sending, and AI responses

### FlowExecutionService Integration

The `FlowExecutionService` has been extended to:

- **Detect Action Nodes**: Identifies when a flow step is an action node
- **Execute Actions**: Calls the ActionExecutionService to perform the action
- **Handle Conditional Branching**: Manages flow branching based on conditional action results
- **Flow Progression**: Advances the flow to the next step after action execution

## Supported Action Types

### 1. Add to Group (`add_to_group`)
- **Purpose**: Adds a contact to a specified contact group
- **Configuration**: `group_id` (required)
- **Behavior**: Checks if contact is already in group before adding

### 2. Remove from Group (`remove_from_group`)
- **Label**: "Opt out of marketing and leave all groups" (إلغاء الاشتراك في العروض والإزالة من جميع المجموعات).
- **Purpose**: The customer's "stop offers" step. One node is enough, however many groups the organization has.
- **Configuration**: none. A `group_id` saved by old flows is ignored.
- **Behavior** (`App\Services\MarketingOptOut::optOut`, in one transaction):
  - Removes the contact from every live group of its organization.
  - Sets `contacts.marketing_opted_out_at` (the first date is kept on later passes).
  - Does the same for every live row of the same number in the organization (legacy formats such as `966…` / `+966 5…`).
- **Effect**: campaigns skip the contact on every channel, "send to everyone" included: when logs are created, at send time, on automatic retries and on "Resend failed". A contact re-created later with the same number (new message after deletion, import) starts opted out.
- **Undo**: the `resubscribe_marketing` action, or the button on the contact page (web `PUT /contacts/{uuid}/marketing`, mobile `PUT /api/v1/contacts/{uuid}/marketing`).

### 3. Update Contact (`update_contact`)
- **Purpose**: Updates a contact field with the user's message
- **Configuration**: `target_field` (required)
- **Supported Fields**: 
  - Standard fields: `first_name`, `last_name`, `email`, `phone`
  - Address fields: `address.street`, `address.city`, `address.state`, `address.zip`, `address.country`
  - Custom metadata fields: any custom field name

### 4. Send Email (`send_email`)
- **Purpose**: Sends an email to the contact
- **Configuration**: 
  - `subject` (required)
  - `body` (required)
  - `smtp_host`, `smtp_port`, `smtp_username`, `smtp_password` (required)
  - `smtp_encryption` (optional, default: 'tls')
  - `from_name` (optional)
- **Features**: Placeholder replacement, SMTP configuration

### 5. Delay (`delay`)
- **Purpose**: Introduces a delay in the flow execution
- **Configuration**: `duration` (in minutes)
- **Note**: Currently logs the delay; in production, should use job queues

### 6. Webhook (`webhook`)
- **Purpose**: Makes HTTP requests to external services
- **Configuration**:
  - `url` (required)
  - `method` (optional, default: 'POST')
- **Payload**: Includes contact data, organization info, and user message

### 7. AI Response (`ai_response`)
- **Purpose**: Generates AI-powered responses
- **Configuration**:
  - `prompt` (required)
  - `proceed_condition` (optional, default: 'always')
  - `confidence_threshold` (optional, default: 0.8)
- **Features**: Placeholder replacement, confidence-based flow control

### 8. Conditional (`conditional`)
- **Purpose**: Branches flow based on conditions
- **Configuration**:
  - `condition_type` (required): 'message_contains', 'message_equals', 'contact_field'
  - `conditions` (required): Array of condition objects with `value` property
  - `field_name` (for contact_field type)
  - `field_operator` (for contact_field type)
- **Return Values**: 
  - Condition index (0, 1, 2, etc.) if condition matches
  - 'default' if no conditions match

### 9. Transfer to agent (`assign_agent`)
- **Purpose**: Hands the conversation to a named person or people (e.g. Support → Ahmed, Sales → Fawaz and Ali, Mobile app → Hossam). Usually placed after a Buttons/List node "choose a department".
- **Configuration**:
  - `user_ids` (required): 1–50 team member ids. Membership is re-checked on every run: suspended or removed members are skipped.
- **Outputs** (two source handles, matched with the node id):
  - `available`: at least one chosen member is online now (same 90-second presence the Performance page shows; recorded for every plan). The least busy online member gets the conversation.
  - `unavailable`: nobody chosen is online. The conversation is still assigned to the least busy of them (they find it when they're back), and the flow continues on this output — connect it to a Text, Buttons, List or Media node (or another transfer node as a fallback department).
- **Rules**:
  - "Least busy" = fewest open latest tickets, the same definition as automatic assignment (`Team::leastBusyUserId`).
  - A conversation already held by one of the chosen members stays with them.
  - Needs tickets enabled: with ticketing off nothing is assigned (no "assigned to" line), the output still follows presence, and the editor shows a warning.
  - An output with no edge ends the flow; the assignment stays.
  - An inactive node, or an error during the action, takes `unavailable` without assigning — it never ends the session silently.
  - Outside working hours automation doesn't run at all (existing behaviour).
- **Service**: `App\Services\Chat\ConversationHandoff`.

### 10. Resubscribe to marketing (`resubscribe_marketing`)
- **Purpose**: Undoes `remove_from_group`'s opt-out: clears `contacts.marketing_opted_out_at` on every row of the number (deleted rows included), so campaigns reach the contact again. Adding a contact to a group does **not** do this on purpose.
- **Configuration**: none.
- **Use**: only after the contact asks for it, e.g. a "Resubscribe" button that follows the opt-out step.
- **Behavior**: groups removed at opt-out are not restored (add an `add_to_group` step after it if needed). A contact that never opted out is left as is. The cleared opt-out date is written to the log (`Contact resubscribed to marketing from a flow`).

### 11. Lumora bookings (`lumora`)
- **Purpose**: Lets a WhatsApp customer book, move or cancel a Lumora appointment, or see their upcoming bookings, without staff.
- **Shown in the editor** only when the Lumora add-on is on and the organization is connected. The run checks both again.
- **Configuration**:
  - `mode` (required): `book`, `reschedule`, `cancel` or `list`.
  - `branch_id` (required): one of the connection's branches.
  - `service_ids`: 1–10 Lumora service ids, for `book` only.
  - `choose_employee`: `book` asks for the employee (up to 9, plus "Any employee").
  - `intro`: optional text above the first question (max 500).
  - `language`: `ar`, `en`, or empty for the owner's language.
- **Outputs**: `done` and `failed` (source handles). An output with no edge ends the flow.
- **How it talks**: one question at a time (list or buttons), and the customer stays on the step while it asks (`flow_user_data.state`). Each question has a number in its row ids (`lf<step>_<index>`), so a tap on an older question is ignored. A typed title also counts. A reply that matches nothing gets the question again once; the second goes to `failed`. A keyword of another flow wins over the question.
- **Writing to Lumora** runs in `LumoraFlowWriteJob`, not in the message job. The customer gets "one moment" first. An unclear result (timeout) is sent again with the same key after 30, 60 and 120 seconds. After 10 minutes the customer goes to `failed` and staff get a line in the conversation.
- **Required booking fields** are asked after the time and before "Confirm", one by one: typed (text, URL, email, phone, date as `25/12/1995`, time as `17:30`), a list (select, radio) or two buttons (checkbox, which must be agreed to). A wrong typed answer is asked again, up to 3 tries. Values go in `custom_fields` by field id. If Lumora refuses a field after sending, the fields are read again and the refused ones are asked once more, then the booking is sent again.
- **Employee**: without "The customer chooses the employee" the booking is sent without `employee_id` and Lumora picks one. If Lumora refuses it because the merchant made the employee required, the customer picks from the employees Lumora shows free at that time, and the booking is sent again once.
- **A staff reply midway** ends the session as usual. A write that already started still finishes, and the customer gets a short result message; the flow does not continue.
- **Goes to `failed`**: not WhatsApp, not connected, branch removed, missing permissions, a required booking field the flow cannot ask (file, location, several choices, a list over 10 options), no upcoming bookings (`reschedule`, `cancel`, `list`), Lumora refused or did not answer.
- **Values after `done`**: `{lumora_reference}`, `{lumora_date}`, `{lumora_time}`, `{lumora_service}` in the branch time zone, and `{lumora_total}`, the booking total Lumora returns (after its discounts and day prices).
- **Service**: `App\Services\Lumora\LumoraFlowAction`.

## Flow Execution Process

1. **Flow Detection**: FlowExecutionService detects when a user triggers a flow
2. **Step Processing**: For each step in the flow:
   - If it's a regular node (text, media, etc.), process normally
   - If it's an action node, call ActionExecutionService
3. **Action Execution**: ActionExecutionService executes the specific action
4. **Flow Advancement**: 
   - For regular actions: proceed to next step
   - For conditional actions: branch based on condition result
5. **Error Handling**: If action fails, stop the flow

## Conditional Branching

Conditional actions support multiple condition types:

### Message Contains
```php
$config = [
    'condition_type' => 'message_contains',
    'conditions' => [
        ['value' => 'hello'],
        ['value' => 'world']
    ]
];
```

### Message Equals
```php
$config = [
    'condition_type' => 'message_equals',
    'conditions' => [
        ['value' => 'yes'],
        ['value' => 'no']
    ]
];
```

### Contact Field
```php
$config = [
    'condition_type' => 'contact_field',
    'field_name' => 'email',
    'field_operator' => 'contains',
    'conditions' => [
        ['value' => '@gmail.com'],
        ['value' => '@yahoo.com']
    ]
];
```

## Placeholder Replacement

Actions support placeholder replacement in text fields:

### Available Placeholders
- `{first_name}` - Contact's first name
- `{last_name}` - Contact's last name
- `{full_name}` - Contact's full name
- `{email}` - Contact's email
- `{phone}` - Contact's phone number
- `{organization_name}` - Organization name
- `{full_address}` - Complete address
- `{street}`, `{city}`, `{state}`, `{zip_code}`, `{country}` - Address components
- `{custom_field}` - Any custom metadata field

### Example Usage
```php
$config = [
    'subject' => 'Hello {first_name}!',
    'body' => 'Welcome to {organization_name}. Your email is {email}.'
];
```

## Error Handling

- **Action Failures**: If an action fails, the flow stops and FlowUserData is deleted
- **Missing Configuration**: Actions log warnings for missing required configuration
- **External Service Failures**: Webhook and email actions handle external service failures gracefully
- **Logging**: All actions log their execution status for debugging

## Testing

Action tests:
- `tests/Feature/MarketingOptOutTest.php` — remove from group: all groups, opt-out flag, campaign audiences, atomicity.
- `tests/Feature/MarketingOptOutSamePersonTest.php` — same-number rows, re-created and restored contacts, chat import.
- `tests/Feature/MarketingResubscribeTest.php` — resubscribe to marketing.
- `tests/Feature/Campaigns/CampaignOptOutAtSendTimeTest.php` — opt-out at send time, retries and resend.
- `tests/Feature/FlowBuilder/FlowTemplateButtonLabelTest.php` — template button taps match flows by label after payload.
- `tests/Feature/FlowKeywordMatchingTest.php` and `tests/Unit/FlowBuilder/KeywordMatcherArabicFoldingTest.php` — keyword matching.

## Future Enhancements

1. **Job Queue Integration**: Implement proper delay handling with job queues
2. **AI Service Integration**: Connect to actual AI services for AI response actions
3. **Enhanced Conditional Logic**: Add more condition types and operators
4. **Action Templates**: Create reusable action templates
5. **Action Validation**: Add validation for action configurations
6. **Performance Monitoring**: Add metrics and monitoring for action execution 