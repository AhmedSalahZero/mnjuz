/**
 * أسماء القنوات والجماهير والحالات في صفحات الرسائل الجماعية.
 *
 * كل اسم يمرّ بالدالّة t ومفتاحه نصّ حرفي: اختبار الترجمة
 * (SchemaAndTranslationsTest) يقرأ هذه المفاتيح من الملف ويتأكّد أنها في
 * ar.json و en.json.
 */

export const channelLabel = (t, channel) => ({
    in_app: t('Dashboard popup'),
    email: t('Email'),
    push: t('Mobile push notification'),
}[channel] ?? channel)

export const channelHint = (t, channel) => ({
    in_app: t('Shows in a window the next time the owner opens the dashboard.'),
    email: t('Sent to the owner\'s email address.'),
    push: t('Reaches owners who use the mobile app and allowed notifications.'),
}[channel] ?? '')

export const audienceTypeLabel = (t, type) => ({
    all: t('All organizations'),
    plans: t('Current subscribers of specific plans'),
    active: t('Active subscriptions (including trials)'),
    trial: t('Trial period only'),
    expired: t('Expired subscriptions'),
    custom: t('Choose organizations'),
}[type] ?? type)

export const announcementStatusLabel = (t, status) => ({
    queued: t('Waiting to send'),
    sending: t('Sending'),
    sent: t('Sent'),
    failed: t('Failed'),
}[status] ?? status)

export const recipientStatusLabel = (t, status) => ({
    pending: t('Waiting to send'),
    sending: t('Sending'),
    sent: t('Sent'),
    read: t('Read'),
    failed: t('Failed'),
    skipped: t('Skipped'),
}[status] ?? status)

export const filterLabel = (t, filter) => ({
    unread: t('Unread'),
    read: t('Read'),
    sent: t('Sent'),
    pending: t('Waiting to send'),
    failed: t('Failed'),
    skipped: t('Skipped'),
}[filter] ?? filter)

export const skipReasonLabel = (t, reason) => ({
    no_owner: t('No owner'),
    no_email: t('No email address'),
    invalid_email: t('Invalid email address'),
    // لا رمز جهاز، أو خرج من التطبيق (الإشعار للداخلين فقط).
    no_device: t('Not signed in to the mobile app'),
}[reason] ?? reason)

/** أخطاء يكتبها الخادم رموزاً؛ غيرها نصّ الخطأ كما ورد. */
export const errorLabel = (t, error) => ({
    smtp_disabled: t('Email was turned off before sending'),
    push_not_configured: t('Push notifications are not set up on the server.'),
    device_unregistered: t('The device is no longer registered'),
    push_auth_failed: t('Could not connect to the push notification service'),
    interrupted: t('Sending was interrupted; it may or may not have arrived'),
    fan_out_failed: t('Sending stopped before reaching this organization'),
}[error] ?? error)
