<?php

namespace App\Services\WebChat;

use Illuminate\Support\Facades\Cache;

/**
 * ملفّات الـ widget المبنيّة (npm run build:widget) في public/widget/v1.
 *
 * loader.js باسم ثابت لأنه في كود التاجر ولا يتغيّر رابطه أبداً؛ يُخزَّن
 * دقائق. app.js يُطلب برابط فيه بصمة محتواه (?v=)، فيُخزَّن طويلاً ويتجدّد
 * مع كل بناء من غير أن يلمس التاجر شيئاً.
 *
 * الرابطان من المضيف الذي يخدم الطلب (url()) لا من APP_URL: يُبنيان في
 * صفحة الإعدادات وفي /config، وكلاهما طلب HTTP على نطاقنا. فيخرجان مطلقين
 * صحيحين ولو كان APP_URL بلا scheme، ويطابق رابطُ app.js مضيفَ loader.js.
 */
final class WebChatAssets
{
    public const DIRECTORY = 'widget/v1';

    public static function bundleUrl(): ?string
    {
        $path = public_path(self::DIRECTORY . '/app.js');

        if (!is_file($path)) {
            return null;
        }

        return url(self::DIRECTORY . '/app.js') . '?v=' . self::version($path, 'webchat_bundle_version:');
    }

    /**
     * loader.js ببصمته، لصفحة المحادثة المباشرة مع الدعم وحدها: بعد كل نشر
     * يُحمَّل الجديد فوراً. كود التاجر يبقى على loaderUrl() الثابت.
     */
    public static function versionedLoaderUrl(): string
    {
        $path = public_path(self::DIRECTORY . '/loader.js');

        return is_file($path)
            ? self::loaderUrl() . '?v=' . self::version($path, 'webchat_loader_version:')
            : self::loaderUrl();
    }

    private static function version(string $path, string $prefix): string
    {
        return Cache::remember(
            $prefix . filemtime($path),
            3600,
            static fn () => substr((string) md5_file($path), 0, 12)
        );
    }

    public static function loaderUrl(): string
    {
        return url(self::DIRECTORY . '/loader.js');
    }
}
