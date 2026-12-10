/**
 * حدّ واتساب لإرسال ملف ترويسة القالب، بحسب نوعه.
 *
 * Meta تقبل ملف المثال بأي حجم عند إنشاء القالب ثم ترفض إرساله، فتمنع صفحة
 * القالب الملف الكبير قبل الرفع. الخادم يطبّق الحدود نفسها
 * (TemplateHeaderMedia::maxKilobytes).
 */
const MB = 1024 * 1024

export const HEADER_MEDIA_LIMITS = { IMAGE: 5 * MB, VIDEO: 16 * MB, DOCUMENT: 100 * MB }

const MESSAGES = {
    IMAGE: 'The image is {size} MB. WhatsApp sends images up to {max} MB. Choose a smaller file.',
    VIDEO: 'The video is {size} MB. WhatsApp sends videos up to {max} MB. Choose a smaller file.',
    DOCUMENT: 'The file is {size} MB. WhatsApp sends documents up to {max} MB. Choose a smaller file.',
}

/** الحجم بالميجابايت مقرّباً لأعلى إلى رقم عشري واحد (5 MB وبايت ⇐ 5.1). */
export function sizeInMegabytes(bytes) {
    const tenths = Math.ceil((bytes * 10) / MB)

    return tenths % 10 === 0 ? String(tenths / 10) : (tenths / 10).toFixed(1)
}

/** رسالة الحجم ({key, params} لـ $t) حين يتجاوز الملف حدّ نوعه، وإلا null. */
export function headerFileSizeError(file, format) {
    const limit = HEADER_MEDIA_LIMITS[format]

    if (!file || !limit || typeof file.size !== 'number' || file.size <= limit) {
        return null
    }

    return { key: MESSAGES[format], params: { size: sizeInMegabytes(file.size), max: String(limit / MB) } }
}

/**
 * عنوان صورة أو فيديو أو مستند بلا ملف. الخادم كان يُنشئ القالب حينها بلا
 * عنوان، فيظنّ التاجر أنه أنشأ قالب فيديو وهو نصّ فقط.
 */
export function headerFileMissing(format, example) {
    return Object.prototype.hasOwnProperty.call(HEADER_MEDIA_LIMITS, format ?? '') && !example
}
