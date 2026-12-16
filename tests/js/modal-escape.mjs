// Esc يغلق كل نافذة مبنية على Modal.vue، والضغط خارج النافذة لا يغلقها.
// node tests/js/modal-escape.mjs
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'

const root = new URL('../../', import.meta.url).pathname
let checks = 0
const fail = []
const is = (actual, expected, msg) => { checks++; if (actual !== expected) fail.push(`${msg} — توقّعنا ${expected} ووجدنا ${actual}`) }

const modal = readFileSync(join(root, 'resources/js/Components/Modal.vue'), 'utf8')
is(/<Dialog[^>]*@close="onDialogClose"/.test(modal), true, 'Dialog يستمع لـ close')
is(/function onDialogClose\(\)\s*\{\s*if \(!escapePressed\) return/.test(modal), true, 'الإغلاق من Esc فقط، لا من الضغط خارج النافذة')
is(/addEventListener\('keydown', rememberEscape, true\)/.test(modal), true, 'Esc يُلتقط قبل headlessui')
is(/removeEventListener\('keydown', rememberEscape, true\)/.test(modal), true, 'المستمع يُزال عند إزالة النافذة')
is(/<button type="button" @click="closeModal" v-if="closeBtn === true"[^>]*:aria-label="\$t\('Close'\)"/.test(modal), true, 'زر X زر حقيقي له اسم')

// كل استخدام لـ Modal.vue يحدد ما يحدث عند الإغلاق، وإلا لا يفعل Esc شيئًا.
const files = []
const walk = (dir) => {
    for (const name of readdirSync(dir)) {
        if (name === 'node_modules') continue
        const path = join(dir, name)
        if (statSync(path).isDirectory()) walk(path)
        else if (path.endsWith('.vue')) files.push(path)
    }
}
walk(join(root, 'resources/js'))
walk(join(root, 'modules'))

let usages = 0
for (const file of files) {
    const source = readFileSync(file, 'utf8')
    if (!/import Modal from '@\/Components\/Modal\.vue'/.test(source)) continue
    for (const [tag] of source.matchAll(/<Modal\b[^>]*>/gs)) {
        usages++
        is(/@close=/.test(tag), true, `${file.replace(root, '')}: ${tag.replace(/\s+/g, ' ').slice(0, 90)} بلا @close`)
    }
}
is(usages > 40, true, `قراءة استخدامات Modal (${usages})`)

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}
console.log(`OK ${checks}`)
