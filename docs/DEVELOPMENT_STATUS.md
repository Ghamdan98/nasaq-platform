# حالة التطوير

**آخر فحص:** 16 ديسمبر 2026. الحالات تصف المصدر المرصود ولا تعني اعتماد التغييرات المحلية أو إصدارها.

الحالات: `COMPLETED` مكتملة ومتحقق منها ضمن نطاق؛ `PARTIALLY COMPLETED` موجودة جزئياً؛ `IN PROGRESS` يجري العمل عليها؛ `NOT STARTED` لا يوجد تنفيذ مرصود؛ `NEEDS REVIEW` تحتاج تحققاً/قراراً؛ `BLOCKED` متوقفة.

| الوحدة | الحالة | المنجز المرصود | المتبقي/الحد | الملفات/الاختبارات |
|---|---|---|---|---|
| إعداد المنشأة وسياق الشركة | PARTIALLY COMPLETED | bootstrap وعضويات وسياق وشاشات مراجعة/اكتمال | مراجعة العزل على محرك الإنتاج | `CompanySetupController`; `CompanySetupTest`, `CompanyContextIsolationTest` |
| الإعداد المالي | PARTIALLY COMPLETED | نسخ إعداد ومراجعة واعتماد وسجل تدقيق | تغييرات محلية غير معتمدة؛ تحقق جاهزية السنوات والفترات | `CompanyFinancialSetupController`, `FinancialSetupPage`; `CompanyFinancialSetupTest` |
| دليل الحسابات | PARTIALLY COMPLETED | شجرة وتصنيف واستيراد وقالب | مراجعة السياسة والتهيئة الآلية | `AccountingSetupController`, `ChartOfAccountsImportService`; `AccountingSetupTest`, import/reset tests |
| السنوات والفترات | PARTIALLY COMPLETED | حفظ وتحقق من تاريخ القيد والفترة | إقفال/إعادة فتح وسياسة تقويم؛ افحص التغيير الجاري | accounting setup; tests setup/journal |
| القيود اليومية | PARTIALLY COMPLETED | مسودة ومراجعة وإرجاع ورفض واعتماد وإلغاء | لا توجد دورة مصادر تشغيلية متكاملة؛ راجع DB والتزامن | `AccountingJournalEntryController`, `AccountingJournalWorkflowService`; `AccountingJournalEntryTest` |
| الترحيل والأستاذ العام | PARTIALLY COMPLETED | توازن بالوحدات الصغرى، idempotency، دفتر مرحل | تحقق على محرك DB الهدف واختبر التزامن والإقفال | workflow/ledger; journal tests |
| العكس | PARTIALLY COMPLETED | قيد عكسي مستقل يمر بدورة المراجعة والترحيل | تحقق التشغيل وسياسة الفترات المغلقة | journal workflow; journal tests |
| الأرصدة الافتتاحية | PARTIALLY COMPLETED | دفعة متوازنة تنشئ قيداً مسوداً ذرياً | لا دفاتر مساعدة أو مصالحة تفصيلية | `AccountingOpeningBalanceController`; `AccountingOpeningBalanceTest` |
| التقارير | PARTIALLY COMPLETED | ميزان مراجعة وأستاذ ومركز مالي ودخل وتصدير | لا تدفقات نقدية/مقارنات؛ تصنيف القوائم يحتاج اعتماداً | `AccountingReportController`; `AccountingReportTest` |
| بنوك/صندوق/عملاء/موردون/مبيعات/مشتريات/مخزون/أصول | NOT STARTED كدورة محاسبية | لا دورة مصدر إلى قيد متكاملة مرصودة | بناء دفاتر مساعدة وربط ومصالحة | لا تغطية دورة متكاملة |
| الضرائب والفوترة الإلكترونية | NOT STARTED | لا تنفيذ مرصود | تحديد السياسة والمتطلبات أولاً | لا اختبارات مرصودة |
| HR والتسويات والسلف | PARTIALLY COMPLETED | وحدات واسعة وعمليات workflow وتصدير | ليست بديلاً عن المحاسبة؛ تحديد نطاقها وربطها | `app/Services/Settlement`, `HRTransactions`; اختبارات Feature عديدة |
| المستخدمون والتدقيق والنسخ | PARTIALLY COMPLETED | صلاحيات وتدقيق ونسخ مشفر | تحقق الاستعادة التشغيلية على بيئة منفصلة | controllers/services; user/settings/backup tests |

لا تتوفر أدلة لتحديد آخر مهمة تطوير تاريخية مستقلة عن ملاحظات roadmap. شجرة العمل عند بدء الفحص في [CURRENT_TASK.md](CURRENT_TASK.md).
