<?php

return [
    // Authentication Messages
    'registration_successful' => 'تم التسجيل بنجاح. يرجى التحقق من بريدك الإلكتروني للتحقق من رمز OTP.',
    'account_verified' => 'تم التحقق من الحساب بنجاح.',
    'login_successful' => 'تم تسجيل الدخول بنجاح.',
    'logout_successful' => 'تم تسجيل الخروج بنجاح.',
    'token_refreshed' => 'تم تحديث الرمز المميز بنجاح.',
    'account_deleted' => 'تم حذف الحساب بنجاح.',
    'password_reset_successful' => 'تم إعادة تعيين كلمة المرور بنجاح. يمكنك الآن تسجيل الدخول بكلمة المرور الجديدة.',
    'otp_sent' => 'إذا كان البريد الإلكتروني موجوداً، تم إرسال رمز OTP إلى عنوان بريدك الإلكتروني.',

    // Error Messages
    'customer_not_found' => 'العميل غير موجود.',
    'invalid_credentials' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
    'account_not_verified' => 'الحساب غير مُتحقق منه. يرجى التحقق من بريدك الإلكتروني أولاً.',
    'otp_invalid' => 'رمز OTP غير صحيح أو منتهي الصلاحية.',
    'email_already_exists' => 'البريد الإلكتروني مستخدم بالفعل.',
    'validation_failed' => 'فشل التحقق.',
    'unauthorized' => 'غير مصرح به. يرجى تسجيل الدخول أولاً.',
    'server_error' => 'حدث خطأ. يرجى المحاولة مرة أخرى لاحقاً.',

    // Field Labels
    'id' => 'المعرف',
    'name' => 'الاسم',
    'email' => 'البريد الإلكتروني',
    'phone' => 'الهاتف',
    'country_code' => 'رمز الدولة',
    'birthdate' => 'تاريخ الميلاد',
    'avatar' => 'الصورة الشخصية',
    'foodics_customer_id' => 'معرف عميل Foodics',
    'is_verified' => 'مُتحقق منه',
    'verified' => 'مُتحقق',
    'unverified' => 'غير مُتحقق',
    'created_at' => 'تاريخ الإنشاء',
    'updated_at' => 'تاريخ التحديث',

    // Foodics Errors
    'foodics_unauthorized' => 'فشل المصادقة مع Foodics. يرجى التحقق من بيانات الاعتماد.',
    'foodics_forbidden' => 'الوصول محظور إلى مورد Foodics.',
    'foodics_not_found' => 'المورد غير موجود في Foodics.',
    'foodics_validation' => 'خطأ في التحقق من Foodics.',
    'foodics_rate_limit' => 'طلبات كثيرة جداً إلى Foodics. يرجى المحاولة لاحقاً.',
    'foodics_server_error' => 'خطأ في خادم Foodics. يرجى المحاولة مرة أخرى لاحقاً.',
    'foodics_maintenance' => 'Foodics قيد الصيانة حالياً.',
    'foodics_timeout' => 'انتهت مهلة الطلب إلى Foodics.',
    'foodics_mapping_error' => 'خطأ في تعيين بيانات Foodics إلى النموذج المحلي.',

    // Cart & Order Messages
    'cart_initialized' => 'تم تهيئة السلة بنجاح.',
    'item_added' => 'تمت إضافة العنصر إلى السلة.',
    'item_updated' => 'تم تحديث العنصر.',
    'item_removed' => 'تمت إزالة العنصر من السلة.',
    'promo_applied' => 'تم تطبيق رمز الخصم بنجاح.',
    'promo_removed' => 'تمت إزالة رمز الخصم.',
    'cart_abandoned' => 'تم وضع علامة على السلة كمتروكة.',
    'cart_empty' => 'السلة فارغة.',
    'cart_not_found' => 'السلة غير موجودة.',
    'invalid_promo_code' => 'رمز الخصم غير صحيح أو منتهي الصلاحية.',
    'minimum_order_not_met' => 'لم يتم استيفاء الحد الأدنى لمبلغ الطلب.',
    'order_created' => 'تم إنشاء الطلب بنجاح.',
    'cart_recreated' => 'تم إعادة إنشاء السلة من الطلب.',

    // QR Receipt Messages
    'receipt_submitted' => 'تم إرسال الإيصال بنجاح.',

    // Error Messages
    'product_not_found' => 'المنتج غير موجود.',
    'order_not_found' => 'الطلب غير موجود.',

    // Secret menu
    'app_only_product' => 'هذا المنتج متاح فقط في تطبيق كيبيز.',

    // Rewards wallet
    'wallet_item_counter_only' => 'اعرض رمز QR الخاص بهذه الهدية عند الكاشير؛ لا يمكن استخدامها في سلة التطبيق.',

    // Partner codes / birthdate lock
    'partner_code_invalid' => 'هذا الكود غير صالح.',
    'signup_code_invalid' => 'هذا الكود غير صالح.',
    'partner_code_already_set' => 'تم إضافة كود شريك لحسابك بالفعل.',
    'partner_code_set' => 'تمت إضافة كود الشريك.',
    'birthdate_locked' => 'لا يمكن تغيير تاريخ الميلاد، يرجى التواصل مع الدعم.',

    // Payments
    'apple_pay_payment_failed' => 'لم تتم عملية الدفع. حاول مرة أخرى أو استخدم وسيلة دفع أخرى.',
    'payment_in_progress' => 'توجد عملية دفع جارية لهذه السلة. انتظر بضع دقائق وراجع طلباتك قبل المحاولة مرة أخرى.',
    'payment_unconfirmed' => 'لم نتمكن من تأكيد الدفع مع البنك. راجع طلباتك قبل المحاولة مرة أخرى أو تواصل معنا.',
    'payment_gateway_error' => 'تعذر الاتصال بالبنك. حاول مرة أخرى.',

    // Kiosk card terminal
    'terminal_disabled' => 'الدفع بالبطاقة على الجهاز غير متاح هنا.',
    'terminal_needs_card' => 'الدفع على الجهاز يتطلب اختيار الدفع بالبطاقة.',
    'terminal_zero_total' => 'لا يوجد مبلغ لدفعه بالبطاقة في هذا الطلب.',
    'idempotency_key_required' => 'الترويسة Idempotency-Key مطلوبة.',
    'order_already_paid' => 'تم دفع هذا الطلب بالفعل.',
    'payment_unresolved' => 'توجد عملية دفع بالبطاقة لهذا الطلب بدون نتيجة واضحة. راجع جهاز الدفع أولاً.',
    'order_not_payable' => 'لم يعد من الممكن دفع هذا الطلب هنا.',
    'card_check_at_cashier' => 'نتيجة الدفع بالبطاقة لهذا الطلب غير واضحة. من فضلك ادفع عند الكاشير.',
    'attempt_not_found' => 'محاولة الدفع غير موجودة.',
    'attempt_id_in_use' => 'رقم محاولة الدفع هذا يخص طلباً آخر.',
];
