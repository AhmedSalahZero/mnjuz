<?php

/*
|--------------------------------------------------------------------------
| رسائل الـ validation بالعربية
|--------------------------------------------------------------------------
|
| مفاتيح Laravel 10 كلها (vendor/.../lang/en/validation.php) ومعها «phone»
| من lang/en/validation.php. أي مفتاح ناقص هنا يعود إلى الإنجليزية.
|
| الصيغة «حقل :attribute …»: الرسالة تُكتب مرة لكل الحقول، فلو بدأت باسم
| الحقل لأخطأت في التذكير والتأنيث («كلمة المرور مطلوب»). والأعداد بعد
| «عدد أحرف/عناصر/أرقام» حتى لا يظهر «5 حرفاً».
|
| أسماء الحقول في attributes بالمفتاح كما في الـ rules (Laravel لا يبحث
| بالجزء الأخير من المسار)، والحقول المتداخلة بصيغة «*». كل حقل جديد عليه
| rules يُسمّى هنا أو يُذكر في INTERNAL في ArabicValidationMessagesTest.
|
*/

return [

    'accepted' => 'يجب قبول حقل :attribute.',
    'accepted_if' => 'يجب قبول حقل :attribute عندما تكون قيمة :other «:value».',
    'active_url' => 'يجب أن يكون حقل :attribute رابطاً صالحاً.',
    'after' => 'يجب أن يكون حقل :attribute تاريخاً بعد :date.',
    'after_or_equal' => 'يجب أن يكون حقل :attribute تاريخاً مساوياً لـ :date أو بعده.',
    'alpha' => 'يجب أن يحتوي حقل :attribute على حروف فقط.',
    'alpha_dash' => 'يجب أن يحتوي حقل :attribute على حروف وأرقام وشرطات (-) وشرطات سفلية (_) فقط.',
    'alpha_num' => 'يجب أن يحتوي حقل :attribute على حروف وأرقام فقط.',
    'array' => 'يجب أن يكون حقل :attribute قائمة.',
    'ascii' => 'يجب أن يحتوي حقل :attribute على حروف وأرقام ورموز لاتينية فقط.',
    'before' => 'يجب أن يكون حقل :attribute تاريخاً قبل :date.',
    'before_or_equal' => 'يجب أن يكون حقل :attribute تاريخاً مساوياً لـ :date أو قبله.',
    'between' => [
        'array' => 'يجب أن يكون عدد عناصر حقل :attribute بين :min و:max.',
        'file' => 'يجب أن يكون حجم حقل :attribute بين :min و:max كيلوبايت.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute بين :min و:max.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute بين :min و:max.',
    ],
    'boolean' => 'يجب أن تكون قيمة حقل :attribute «نعم» أو «لا».',
    'can' => 'يحتوي حقل :attribute على قيمة غير مسموح بها.',
    'confirmed' => 'تأكيد حقل :attribute غير مطابق.',
    'current_password' => 'كلمة المرور غير صحيحة.',
    'date' => 'يجب أن يكون حقل :attribute تاريخاً صالحاً.',
    'date_equals' => 'يجب أن يكون حقل :attribute تاريخاً مساوياً لـ :date.',
    'date_format' => 'يجب أن يطابق حقل :attribute الصيغة :format.',
    'decimal' => 'يجب أن يكون عدد المنازل العشرية في حقل :attribute :decimal.',
    'declined' => 'يجب رفض حقل :attribute.',
    'declined_if' => 'يجب رفض حقل :attribute عندما تكون قيمة :other «:value».',
    'different' => 'يجب أن تختلف قيمة حقل :attribute عن :other.',
    'digits' => 'يجب أن يكون عدد أرقام حقل :attribute :digits.',
    'digits_between' => 'يجب أن يكون عدد أرقام حقل :attribute بين :min و:max.',
    'dimensions' => 'أبعاد الصورة في حقل :attribute غير صالحة.',
    'distinct' => 'حقل :attribute يحتوي على قيمة مكرّرة.',
    'doesnt_end_with' => 'يجب ألا ينتهي حقل :attribute بأيٍّ من القيم التالية: :values.',
    'doesnt_start_with' => 'يجب ألا يبدأ حقل :attribute بأيٍّ من القيم التالية: :values.',
    'email' => 'يجب أن يكون حقل :attribute عنوان بريد إلكتروني صالحاً.',
    'ends_with' => 'يجب أن ينتهي حقل :attribute بإحدى القيم التالية: :values.',
    'enum' => 'القيمة المختارة في حقل :attribute غير صالحة.',
    'exists' => 'القيمة المختارة في حقل :attribute غير صالحة.',
    'extensions' => 'يجب أن يكون امتداد ملف حقل :attribute أحد الامتدادات التالية: :values.',
    'file' => 'يجب أن يكون حقل :attribute ملفاً.',
    'filled' => 'يجب ألا يكون حقل :attribute فارغاً.',
    'gt' => [
        'array' => 'يجب أن يكون عدد عناصر حقل :attribute أكثر من :value.',
        'file' => 'يجب أن يكون حجم حقل :attribute أكبر من :value كيلوبايت.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute أكبر من :value.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute أكثر من :value.',
    ],
    'gte' => [
        'array' => 'يجب أن يكون عدد عناصر حقل :attribute :value أو أكثر.',
        'file' => 'يجب أن يكون حجم حقل :attribute :value كيلوبايت أو أكثر.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute :value أو أكثر.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute :value أو أكثر.',
    ],
    'hex_color' => 'يجب أن يكون حقل :attribute لوناً صالحاً بالصيغة الست عشرية.',
    'image' => 'يجب أن يكون حقل :attribute صورة.',
    'in' => 'القيمة المختارة في حقل :attribute غير صالحة.',
    'in_array' => 'يجب أن تكون قيمة حقل :attribute موجودة في :other.',
    'integer' => 'يجب أن يكون حقل :attribute عدداً صحيحاً.',
    'ip' => 'يجب أن يكون حقل :attribute عنوان IP صالحاً.',
    'ipv4' => 'يجب أن يكون حقل :attribute عنوان IPv4 صالحاً.',
    'ipv6' => 'يجب أن يكون حقل :attribute عنوان IPv6 صالحاً.',
    'json' => 'يجب أن يكون حقل :attribute نص JSON صالحاً.',
    'lowercase' => 'يجب أن يكون حقل :attribute بأحرف صغيرة.',
    'lt' => [
        'array' => 'يجب أن يكون عدد عناصر حقل :attribute أقل من :value.',
        'file' => 'يجب أن يكون حجم حقل :attribute أقل من :value كيلوبايت.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute أقل من :value.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute أقل من :value.',
    ],
    'lte' => [
        'array' => 'يجب ألا يزيد عدد عناصر حقل :attribute على :value.',
        'file' => 'يجب أن يكون حجم حقل :attribute :value كيلوبايت أو أقل.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute :value أو أقل.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute :value أو أقل.',
    ],
    'mac_address' => 'يجب أن يكون حقل :attribute عنوان MAC صالحاً.',
    'max' => [
        'array' => 'يجب ألا يزيد عدد عناصر حقل :attribute على :max.',
        'file' => 'يجب ألا يزيد حجم حقل :attribute على :max كيلوبايت.',
        'numeric' => 'يجب ألا تزيد قيمة حقل :attribute على :max.',
        'string' => 'يجب ألا يزيد عدد أحرف حقل :attribute على :max.',
    ],
    'max_digits' => 'يجب ألا يزيد عدد أرقام حقل :attribute على :max.',
    'mimes' => 'يجب أن يكون حقل :attribute ملفاً من نوع: :values.',
    'mimetypes' => 'يجب أن يكون حقل :attribute ملفاً من نوع: :values.',
    'min' => [
        'array' => 'يجب ألا يقل عدد عناصر حقل :attribute عن :min.',
        'file' => 'يجب ألا يقل حجم حقل :attribute عن :min كيلوبايت.',
        'numeric' => 'يجب ألا تقل قيمة حقل :attribute عن :min.',
        'string' => 'يجب ألا يقل عدد أحرف حقل :attribute عن :min.',
    ],
    'min_digits' => 'يجب ألا يقل عدد أرقام حقل :attribute عن :min.',
    'missing' => 'يجب ألا يُرسَل حقل :attribute.',
    'missing_if' => 'يجب ألا يُرسَل حقل :attribute عندما تكون قيمة :other «:value».',
    'missing_unless' => 'يجب ألا يُرسَل حقل :attribute إلا إذا كانت قيمة :other «:value».',
    'missing_with' => 'يجب ألا يُرسَل حقل :attribute عند وجود :values.',
    'missing_with_all' => 'يجب ألا يُرسَل حقل :attribute عند وجود :values معاً.',
    'multiple_of' => 'يجب أن تكون قيمة حقل :attribute من مضاعفات :value.',
    'not_in' => 'القيمة المختارة في حقل :attribute غير صالحة.',
    'not_regex' => 'صيغة حقل :attribute غير صالحة.',
    'numeric' => 'يجب أن يكون حقل :attribute رقماً.',
    'password' => [
        'letters' => 'يجب أن يحتوي حقل :attribute على حرف واحد على الأقل.',
        'mixed' => 'يجب أن يحتوي حقل :attribute على حرف كبير وحرف صغير على الأقل.',
        'numbers' => 'يجب أن يحتوي حقل :attribute على رقم واحد على الأقل.',
        'symbols' => 'يجب أن يحتوي حقل :attribute على رمز واحد على الأقل.',
        'uncompromised' => 'ظهرت قيمة حقل :attribute في تسريب بيانات. اختر قيمة أخرى لحقل :attribute.',
    ],
    'present' => 'يجب أن يكون حقل :attribute موجوداً.',
    'present_if' => 'يجب أن يكون حقل :attribute موجوداً عندما تكون قيمة :other «:value».',
    'present_unless' => 'يجب أن يكون حقل :attribute موجوداً إلا إذا كانت قيمة :other «:value».',
    'present_with' => 'يجب أن يكون حقل :attribute موجوداً عند وجود :values.',
    'present_with_all' => 'يجب أن يكون حقل :attribute موجوداً عند وجود :values معاً.',
    'prohibited' => 'حقل :attribute غير مسموح به.',
    'prohibited_if' => 'حقل :attribute غير مسموح به عندما تكون قيمة :other «:value».',
    'prohibited_unless' => 'حقل :attribute غير مسموح به إلا إذا كانت قيمة :other من بين: :values.',
    'prohibits' => 'حقل :attribute يمنع وجود :other.',
    'regex' => 'صيغة حقل :attribute غير صالحة.',
    'required' => 'حقل :attribute مطلوب.',
    'required_array_keys' => 'يجب أن يحتوي حقل :attribute على قيم لكلٍّ من: :values.',
    'required_if' => 'حقل :attribute مطلوب عندما تكون قيمة :other «:value».',
    'required_if_accepted' => 'حقل :attribute مطلوب عند قبول :other.',
    'required_unless' => 'حقل :attribute مطلوب إلا إذا كانت قيمة :other من بين: :values.',
    'required_with' => 'حقل :attribute مطلوب عند وجود :values.',
    'required_with_all' => 'حقل :attribute مطلوب عند وجود :values معاً.',
    'required_without' => 'حقل :attribute مطلوب عند عدم وجود :values.',
    'required_without_all' => 'حقل :attribute مطلوب عند عدم وجود أيٍّ من: :values.',
    'same' => 'يجب أن تطابق قيمة حقل :attribute قيمة :other.',
    'size' => [
        'array' => 'يجب أن يكون عدد عناصر حقل :attribute :size.',
        'file' => 'يجب أن يكون حجم حقل :attribute :size كيلوبايت.',
        'numeric' => 'يجب أن تكون قيمة حقل :attribute :size.',
        'string' => 'يجب أن يكون عدد أحرف حقل :attribute :size.',
    ],
    'starts_with' => 'يجب أن يبدأ حقل :attribute بإحدى القيم التالية: :values.',
    'string' => 'يجب أن يكون حقل :attribute نصاً.',
    'timezone' => 'يجب أن يكون حقل :attribute منطقة زمنية صالحة.',
    'unique' => 'قيمة حقل :attribute مستخدمة من قبل.',
    'uploaded' => 'تعذّر رفع الملف في حقل :attribute.',
    'uppercase' => 'يجب أن يكون حقل :attribute بأحرف كبيرة.',
    'url' => 'يجب أن يكون حقل :attribute رابطاً صالحاً.',
    'ulid' => 'يجب أن يكون حقل :attribute معرّف ULID صالحاً.',
    'uuid' => 'يجب أن يكون حقل :attribute معرّف UUID صالحاً.',

    // من lang/en/validation.php (propaganistas/laravel-phone).
    'phone' => 'يجب أن يحتوي حقل :attribute على رقم هاتف صالح.',

    /*
    |--------------------------------------------------------------------------
    | رسائل خاصة بحقل وقاعدة
    |--------------------------------------------------------------------------
    */

    'custom' => [
        // WebChatSettingsForm: السؤال المربوط بحقل جهة اتصال. الرسالة العامة
        // تذكر المسار الخام والقيمة «field».
        'prechat.questions.*.field' => [
            'required_if' => 'اختر حقل جهة الاتصال الذي يُحفظ فيه الجواب.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | القيم كما تظهر في :value و:date
    |--------------------------------------------------------------------------
    |
    | المفتاح: الحقل الذي تُقرأ قيمته، ثم القيمة كما تصل (true من Inertia
    | تصل 1).
    |
    */

    'values' => [
        'start' => ['now' => 'الآن'],
        'move_failed_contacts_to_group' => ['1' => 'مفعّل', 'true' => 'مفعّل'],
        'status' => ['1' => 'مفعّل', 'true' => 'مفعّل'],
        'type' => ['text' => 'نص', 'interactive' => 'تفاعلي'],
        'method' => ['email' => 'البريد الإلكتروني', 'whatsapp' => 'واتساب'],
    ],

    /*
    |--------------------------------------------------------------------------
    | أسماء الحقول
    |--------------------------------------------------------------------------
    */

    'attributes' => [
        // جهة الاتصال والمستخدم
        'first_name' => 'الاسم الأول',
        'last_name' => 'اسم العائلة',
        'name' => 'الاسم',
        'email' => 'البريد الإلكتروني',
        'phone' => 'رقم الهاتف',
        'password' => 'كلمة المرور',
        'password_confirmation' => 'تأكيد كلمة المرور',
        'old_password' => 'كلمة المرور القديمة',
        'language' => 'اللغة',
        'role' => 'الدور',
        'contact' => 'جهة الاتصال',
        'is_blocked' => 'الحظر',
        'opted_out' => 'الانسحاب من الرسائل التسويقية',
        'group_name' => 'اسم المجموعة',
        'component' => 'نوع الحقل',
        'notes' => 'الملاحظة',
        'token' => 'رمز التحقق',
        'code' => 'الرمز',
        'verification_enabled' => 'التحقق من الحساب',

        // العنوان والمنشأة
        'address' => 'العنوان',
        'street' => 'الشارع',
        'city' => 'المدينة',
        'state' => 'المنطقة',
        'zip' => 'الرمز البريدي',
        'country' => 'الدولة',
        'latitude' => 'خط العرض',
        'longitude' => 'خط الطول',
        'organization_name' => 'اسم المنشأة',
        'company_name' => 'اسم المنشأة',
        'timezone' => 'المنطقة الزمنية',
        'default_country' => 'الدولة الافتراضية',

        // المحتوى والرسائل
        'message' => 'الرسالة',
        'message_text' => 'نص الرسالة',
        // رسالة «كل الموظفين مشغولون» (إعدادات التذاكر، وsettings/busy-notice في التطبيق)
        'busy_notice_active' => 'رسالة انشغال الموظفين',
        'busy_notice_message' => 'نص رسالة انشغال الموظفين',
        'busy_notice_max_open' => 'عدد المحادثات النشطة لكل موظف',
        // ملكية المحادثة (إعدادات التذاكر)
        'claim_on_reply' => 'أول من يرد يستلم المحادثة',
        'reply_lock' => 'منع ردّين في الوقت نفسه',
        'max_open' => 'عدد المحادثات النشطة لكل موظف',
        'active' => 'التفعيل',
        'body' => 'نص الرسالة',
        'body.text' => 'نص الرسالة',
        'text' => 'النص',
        'subject' => 'الموضوع',
        'title' => 'العنوان',
        'description' => 'الوصف',
        'caption' => 'التعليق',
        'type' => 'النوع',
        'category' => 'الفئة',
        'status' => 'الحالة',
        'priority' => 'الأولوية',
        'url' => 'الرابط',
        'file' => 'الملف',
        'image' => 'الصورة',
        'logo' => 'الشعار',
        'media' => 'المرفق',
        'message_media' => 'المرفق',
        'media_type' => 'نوع الوسائط',
        'media_url' => 'رابط الوسائط',
        'background_color' => 'لون الخلفية',
        'text_color' => 'لون النص',
        'command' => 'الاختصار',
        'scope' => 'النطاق',

        // القوالب والحملات
        'template.name' => 'اسم القالب',
        'template.language' => 'لغة القالب',
        'channel' => 'القناة',
        'channels' => 'القنوات',
        'channels.*' => 'القناة',
        'channel_template' => 'القالب',
        'audience' => 'الجمهور',
        // الرسائل الجماعية من الأدمن إلى ملّاك المنشآت
        'plan_uuids' => 'الباقات',
        'organization_uuids' => 'المنشآت',
        'request_key' => 'معرّف الإرسال',
        'carousel.cards' => 'البطاقات',
        'carousel.format' => 'نوع وسائط البطاقات',
        'carousel.cards.*.body.text' => 'نص البطاقة',
        'carousel.cards.*.buttons' => 'أزرار البطاقة',
        'carousel.cards.*.buttons.*.text' => 'نص الزر',
        'carousel.cards.*.buttons.*.type' => 'نوع الزر',
        'design.blocks' => 'كتل التصميم',
        'design.blocks.*.type' => 'نوع الكتلة',

        // إعدادات الحملات (الويب والجوال)
        'campaign_send_pause_minutes' => 'مدة الانتظار بين دفعات الإرسال',
        'enable_campaign_resend' => 'إعادة إرسال الحملات',
        'resend_intervals' => 'فترات إعادة الإرسال',
        'resend_intervals.*' => 'فترة إعادة الإرسال',
        'move_failed_contacts_to_group' => 'نقل جهات الاتصال التي فشل الإرسال إليها',
        'failed_campaign_group' => 'مجموعة جهات الاتصال التي فشل الإرسال إليها',
        'campaigns.enable_resend' => 'إعادة إرسال الحملات',
        'campaigns.resend_intervals' => 'فترات إعادة الإرسال',
        'campaigns.resend_intervals.*' => 'فترة إعادة الإرسال',
        'campaigns.send_pause_minutes' => 'مدة الانتظار بين دفعات الإرسال',
        'campaigns.move_failed_contacts_to_group' => 'نقل جهات الاتصال التي فشل الإرسال إليها',
        'campaigns.failed_campaign_group' => 'مجموعة جهات الاتصال التي فشل الإرسال إليها',
        'auth_template' => 'قالب رمز التحقق',

        // ساعات العمل والدعم والإشعارات
        'slots' => 'ساعات العمل',
        'slots.*.day' => 'اليوم',
        'slots.*.open' => 'وقت الفتح',
        'slots.*.close' => 'وقت الإغلاق',
        'working_hours_outside_message' => 'رسالة خارج ساعات العمل',
        'support_ticket_form_url' => 'رابط نموذج تذاكر الدعم',
        'support.ticket_form_url' => 'رابط نموذج تذاكر الدعم',
        'notifications.enable_sound' => 'صوت الإشعارات',
        'notifications.tone' => 'نغمة الإشعارات',
        'notifications.volume' => 'مستوى الصوت',

        // الردود الآلية والاختصارات وأوامر واتساب
        'trigger' => 'المُشغِّل',
        'match_criteria' => 'معايير المطابقة',
        'response' => 'الرد',
        'response_type' => 'نوع الرد',
        'shortcuts' => 'الاختصارات',
        'shortcuts.*.command' => 'الاختصار',
        'shortcuts.*.message' => 'الرسالة',
        'shortcuts.*.scope' => 'نطاق الاختصار',
        'items.*.text' => 'نص بادئة المحادثة',
        'items.*.command_name' => 'اسم الأمر',
        'items.*.command_description' => 'وصف الأمر',

        // المحادثة المباشرة
        'enabled' => 'التفعيل',
        'allowed_domains' => 'النطاقات المسموح بها',
        'allowed_domains.*' => 'النطاق',
        'appearance.color' => 'اللون',
        'appearance.language' => 'لغة الواجهة',
        'appearance.position' => 'الموضع',
        'appearance.offset_x' => 'الإزاحة الأفقية',
        'appearance.offset_y' => 'الإزاحة الرأسية',
        'appearance.title' => 'العنوان',
        'appearance.title_en' => 'العنوان بالإنجليزية',
        'appearance.subtitle' => 'العنوان الفرعي',
        'appearance.subtitle_en' => 'العنوان الفرعي بالإنجليزية',
        'appearance.welcome_message' => 'رسالة الترحيب',
        'appearance.welcome_message_en' => 'رسالة الترحيب بالإنجليزية',
        'behavior.show_agent_names' => 'إظهار أسماء الموظفين',
        'behavior.sound' => 'الصوت',
        'behavior.uploads' => 'رفع الملفات',
        'prechat.default_country' => 'الدولة الافتراضية',
        'prechat.phone' => 'خيار رقم الجوال',
        'prechat.email' => 'خيار البريد الإلكتروني',
        'prechat.name_label' => 'تسمية حقل الاسم',
        'prechat.phone_label' => 'تسمية حقل الجوال',
        'prechat.consent_text' => 'نص الموافقة',
        'prechat.consent_text_en' => 'نص الموافقة بالإنجليزية',
        'prechat.handoff_message' => 'رسالة التحويل إلى موظف',
        'prechat.handoff_message_en' => 'رسالة التحويل إلى موظف بالإنجليزية',
        'prechat.questions' => 'أسئلة البداية',
        'prechat.questions.*.target' => 'مكان حفظ الجواب',
        'prechat.questions.*.field' => 'حقل جهة الاتصال',
        'prechat.questions.*.validation' => 'نوع التحقق',
        'prechat.questions.*.required' => 'إلزامية السؤال',
        'prechat.questions.*.label_ar' => 'نص السؤال بالعربية',
        'prechat.questions.*.label_en' => 'نص السؤال بالإنجليزية',
        'question' => 'السؤال',
        'answer' => 'الإجابة',
        'question_ar' => 'السؤال بالعربية',
        'question_en' => 'السؤال بالإنجليزية',
        'answer_ar' => 'الإجابة بالعربية',
        'answer_en' => 'الإجابة بالإنجليزية',
        'is_active' => 'التفعيل',

        // قناة البريد الإلكتروني
        'host' => 'خادم SMTP',
        'port' => 'المنفذ',
        'username' => 'اسم المستخدم',
        'encryption' => 'التشفير',
        'from_address' => 'بريد المرسل',
        'from_name' => 'اسم المرسل',
        'reply_to' => 'بريد الرد',

        // واتساب
        'access_token' => 'رمز الوصول',
        'app_id' => 'معرّف التطبيق',
        'phone_number_id' => 'معرّف رقم الهاتف',
        'waba_id' => 'معرّف حساب واتساب للأعمال',
        'profile_picture_url' => 'صورة الملف الشخصي',

        // الباقات والفوترة والدفع
        'plan' => 'الباقة',
        'price' => 'السعر',
        'period' => 'الفترة',
        'setup_fee' => 'رسوم التأسيس',
        'campaign_limit' => 'حد الحملات',
        'contacts_limit' => 'حد جهات الاتصال',
        'message_limit' => 'حد الرسائل',
        'canned_replies_limit' => 'حد الردود الجاهزة',
        'amount' => 'المبلغ',
        'coupon' => 'الكوبون',
        'applies_to' => 'ينطبق على',
        'percentage' => 'النسبة المئوية',
        'quantity' => 'الكمية',
        'method' => 'الطريقة',
        'mode' => 'الوضع',
        'currency' => 'العملة',
        'country_code' => 'رمز الدولة',
        'client_id' => 'معرّف العميل',
        'client_secret' => 'Client Secret (السرّ)',
        'branch' => 'الفرع',
        'branches' => 'الفروع',
        'branches.*' => 'الفرع',
        'services' => 'الخدمات',
        'services.*' => 'الخدمة',
        'employee' => 'الموظف',
        'start_at' => 'وقت الموعد',
        'custom_fields' => 'الحقول الإضافية',
        'cursor' => 'الصفحة',
        'from' => 'من تاريخ',
        'date' => 'التاريخ',
        'public_key' => 'المفتاح العام',
        'publishable_key' => 'المفتاح القابل للنشر',
        'webhook_id' => 'معرّف Webhook',
        'webhook_secret' => 'المفتاح السري لـ Webhook',

        // الإضافات (لوحة الأدمن)
        'events' => 'الأحداث',
        'events.*' => 'الحدث',
        'settings.webhook' => 'إعداد Webhook',
        'settings.flow_builder' => 'منشئ المسارات',
        'settings.default_open_ai_key' => 'مفتاح OpenAI الافتراضي',
        'settings.default_open_ai_model' => 'نموذج OpenAI الافتراضي',
        'settings.enable_api_key_input' => 'السماح بإدخال مفتاح API',
        'settings.enable_model_selection' => 'السماح باختيار النموذج',
        'settings.pabbly_product_name' => 'اسم منتج Pabbly',
        'settings.razorpay_key_id' => 'معرّف مفتاح Razorpay',
        'settings.razorpay_secret_key' => 'المفتاح السري لـ Razorpay',
        'settings.razorpay_webhook_secret' => 'المفتاح السري لـ Webhook في Razorpay',
        'settings.whatsapp_client_id' => 'معرّف تطبيق واتساب',
        'settings.whatsapp_config_id' => 'معرّف إعداد واتساب',

        // صفحات الموقع والتقييمات والاجتماعات
        'position' => 'المسمى الوظيفي',
        'rating' => 'التقييم',
        'review' => 'المراجعة',
        'comment' => 'التعليق',
        'start' => 'وقت البداية',
        'reason' => 'السبب',
    ],

];
