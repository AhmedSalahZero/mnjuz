<?php

namespace App\Http\Controllers\WebChat;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\WebChat\SupportLiveChat;
use App\Services\WebChat\WebChatAssets;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * الصفحة التي يفتحها التطبيق في WebView للمحادثة المباشرة مع الدعم.
 *
 * بلا تسجيل دخول: الرابط الموقّع هو الإذن، ويُفتح مرّة واحدة. لذلك خارج
 * مجموعة web (لا جلسة، ولا منشأة حالية، ولا فحص الجهاز).
 *
 * الصفحة تمسح التوقيع من العنوان بعد الفتح. فإن أعاد الـ WebView تحميلها
 * (أغلق النظام التطبيق في الخلفية) وصل الطلب بلا توقيع: تعود الصفحة بالـ
 * widget من التوكن المحفوظ في المتصفّح، ولا تكتب زائراً.
 */
class SupportLiveChatController extends Controller
{
    public function __construct(private SupportLiveChat $chat)
    {
    }

    public function show(Request $request): Response
    {
        if ($this->isReload($request)) {
            return $this->reload();
        }

        if (!$request->hasValidSignature()) {
            return $this->page(__('This link has expired. Open the live chat again from the app.'), 403);
        }

        if (!$this->chat->claim((string) $request->query('signature'))) {
            return $this->page(__('This link was already used. Open the live chat again from the app.'), 403);
        }

        $user = User::find((int) $request->query('user'));
        $organization = Organization::find((int) $request->query('organization'));

        if (!$user || !$organization || !$user->teams()->where('organization_id', $organization->id)->exists()) {
            return $this->page(__('You no longer have access to this account.'), 403);
        }

        $widget = $this->chat->widget();

        if (!$widget) {
            return $this->unavailable();
        }

        try {
            $preset = $this->chat->open($widget, $user, $organization);
        } catch (LockTimeoutException) {
            return $this->page(__('Could not open the chat right now. Open it again from the app.'), 503);
        }

        $key = (string) $widget->external_id;
        $lang = app()->getLocale() === 'en' ? 'en' : 'ar';

        return $this->page(null, 200, $key, '<script>'
            // الرابط الموقّع لا يبقى في العنوان: الـ widget يرسل location.href
            // مع كل رسالة فيراه موظّف الدعم في بطاقة الزائر. تبقى اللغة
            // لصفحة إعادة التحميل.
            . 'history.replaceState(null, "", location.pathname + ' . json_encode('?lang=' . $lang) . ');'
            . 'var preset = ' . json_encode($preset, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';'
            . 'try {'
            . ' localStorage.setItem(' . json_encode('mnjz:' . $key) . ', JSON.stringify(preset));'
            // إعداد لغة الـ widget عند فريق الدعم يغلب لغة الصفحة، فنكتبها
            // اختيارَ الزائر. يبقى له تبديلها من رأس النافذة حتى الفتحة التالية.
            . ' localStorage.setItem(' . json_encode('mnjz:' . $key . ':lang') . ', ' . json_encode($lang) . ');'
            . ' } catch (e) {}'
            . '</script>');
    }

    /** بلا توقيع ولا مستخدم ولا منشأة: لا شيء غير اللغة في العنوان. */
    private function isReload(Request $request): bool
    {
        return !$request->hasAny(['signature', 'expires', 'user', 'organization']);
    }

    private function reload(): Response
    {
        $widget = $this->chat->widget();

        if (!$widget) {
            return $this->unavailable();
        }

        $key = (string) $widget->external_id;
        $notice = __('Open the live chat again from the app.');

        // لا توكن محفوظ (مُسحت بيانات الـ WebView): لا نفتح المحادثة لزائر
        // مجهول، بل نطلب فتحها من التطبيق. وإلا نحمّل الـ loader كالفتح الأول.
        return $this->page(null, 200, $key, '<p class="note" id="reopen" hidden>' . e($notice) . '</p>'
            . '<script>'
            . 'var saved = null;'
            . 'try { saved = JSON.parse(localStorage.getItem(' . json_encode('mnjz:' . $key) . ') || "null"); } catch (e) {}'
            . 'if (saved && saved.token) {'
            . ' var loader = document.createElement("script");'
            . ' loader.async = true;'
            . ' loader.src = ' . json_encode(WebChatAssets::versionedLoaderUrl()) . ';'
            . ' loader.setAttribute("data-mnjz-key", ' . json_encode($key) . ');'
            . ' loader.setAttribute("data-mnjz-embedded", "1");'
            . ' document.body.appendChild(loader);'
            . '} else {'
            . ' document.getElementById("reopen").hidden = false;'
            . '}'
            . '</script>', false);
    }

    private function unavailable(): Response
    {
        return $this->page(__('Live chat is not available right now. You can open a ticket from the support screen.'), 503);
    }

    private function page(?string $message, int $status, ?string $key = null, string $script = '', bool $loader = true): Response
    {
        $locale = app()->getLocale();
        $rtl = $locale === 'ar';
        $fallback = __('Live chat is not available right now. You can open a ticket from the support screen.');

        $body = $message !== null
            ? '<p class="note">' . e($message) . '</p>'
            : '<p class="note" id="fallback" hidden>' . e($fallback) . '</p>'
                . $script
                . '<script>window.addEventListener("mnjz:unavailable", function () { document.getElementById("fallback").hidden = false; });</script>'
                . ($loader ? '<script async src="' . e(WebChatAssets::versionedLoaderUrl()) . '" data-mnjz-key="' . e((string) $key) . '" data-mnjz-embedded="1"></script>' : '');

        $html = '<!doctype html><html lang="' . e($locale) . '" dir="' . ($rtl ? 'rtl' : 'ltr') . '">'
            . '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . e(__('Live chat')) . '</title>'
            . '<style>html,body{margin:0;height:100%;background:#fff;font-family:system-ui,sans-serif}'
            . '.note{margin:0;padding:32px 24px;text-align:center;color:#334155;font-size:15px;line-height:1.7}</style>'
            . '</head><body>' . $body . '</body></html>';

        return response($html, $status)
            ->header('Cache-Control', 'no-store, private')
            // same-origin لا no-referrer: طلبات GET من الـ widget لا ترسل Origin
            // لنطاقنا، فيقرأ EnsureWebChatOrigin المضيف من Referer.
            ->header('Referrer-Policy', 'same-origin');
    }
}
