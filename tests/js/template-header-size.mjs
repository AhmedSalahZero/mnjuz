/**
 * حدّ حجم ملف ترويسة القالب في صفحة الإنشاء والتعديل.
 *
 * Meta تقبل ملف المثال بأي حجم ثم ترفض إرساله، فالصفحة ترفض الملف الكبير
 * قبل الرفع وتقول حجمه والحدّ.
 */
import {
    HEADER_MEDIA_LIMITS,
    headerFileMissing,
    headerFileSizeError,
    sizeInMegabytes,
} from '../../resources/js/Composables/templateHeaderLimits.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

const MB = 1024 * 1024
const file = (size) => ({ name: 'a', size })

is(HEADER_MEDIA_LIMITS, { IMAGE: 5 * MB, VIDEO: 16 * MB, DOCUMENT: 100 * MB }, 'حدود Meta للإرسال')

// على الحدّ بالضبط مقبول، وبعده ببايت مرفوض.
is(headerFileSizeError(file(16 * MB), 'VIDEO'), null, 'فيديو 16 MB بالضبط مقبول')
is(headerFileSizeError(file(16 * MB + 1), 'VIDEO'), { key: 'The video is {size} MB. WhatsApp sends videos up to {max} MB. Choose a smaller file.', params: { size: '16.1', max: '16' } }, 'فيديو بعد الحدّ ببايت')
is(headerFileSizeError(file(5 * MB), 'IMAGE'), null, 'صورة 5 MB بالضبط مقبولة')
is(headerFileSizeError(file(5 * MB + 1024), 'IMAGE'), { key: 'The image is {size} MB. WhatsApp sends images up to {max} MB. Choose a smaller file.', params: { size: '5.1', max: '5' } }, 'صورة بعد الحدّ')
is(headerFileSizeError(file(100 * MB + 1), 'DOCUMENT'), { key: 'The file is {size} MB. WhatsApp sends documents up to {max} MB. Choose a smaller file.', params: { size: '100.1', max: '100' } }, 'مستند بعد الحدّ')

// فيديو التاجر في منشأة 214.
is(headerFileSizeError(file(19288252), 'VIDEO').params.size, '18.4', 'فيديو 19,288,252 بايت')

// لا فحص بلا ملف أو لترويسة نصّية.
is(headerFileSizeError(null, 'VIDEO'), null, 'بلا ملف')
is(headerFileSizeError(file(50 * MB), 'TEXT'), null, 'ترويسة نصّية')

// التقريب لأعلى: الملف الأكبر من الحدّ لا يظهر بحجم الحدّ نفسه.
is(sizeInMegabytes(5 * MB + 1), '5.1', 'تقريب لأعلى')
is(sizeInMegabytes(6 * MB), '6', 'رقم صحيح بلا .0')
is(sizeInMegabytes(19288252), '18.4', 'حجم فيديو التاجر')

// زرّ الإنشاء: عنوان وسائط بلا ملف لا يُرسل (كان يُنشئ القالب بلا عنوان).
is(headerFileMissing('VIDEO', null), true, 'فيديو بلا ملف')
is(headerFileMissing('IMAGE', undefined), true, 'صورة بلا ملف')
is(headerFileMissing('DOCUMENT', ''), true, 'مستند بعد حذف الملف')
is(headerFileMissing('VIDEO', file(1000)), false, 'فيديو بملف')
is(headerFileMissing('TEXT', null), false, 'عنوان نصّي')
is(headerFileMissing(undefined, null), false, 'بلا عنوان')

if (fail.length) {
    console.error(fail.join('\n'))
    console.error(`FAIL ${fail.length}/${checks}`)
    process.exit(1)
}
console.log(`PASS ${checks}`)
