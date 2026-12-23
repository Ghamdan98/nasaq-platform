# حالة التطوير

**آخر فحص:** 18 ديسمبر 2026. الحالات تصف المصدر والبيئة المحلية المرصودة، ولا تعني اعتماد السياسات أو الجاهزية للإنتاج.

الحالات: `COMPLETED` مكتملة ومتحقق منها ضمن نطاق؛ `PARTIALLY COMPLETED` موجودة جزئياً؛ `IN PROGRESS` يجري العمل عليها؛ `NOT STARTED` لا يوجد تنفيذ مرصود؛ `NEEDS REVIEW` تحتاج تحققاً/قراراً؛ `BLOCKED` متوقفة.

| الوحدة | الحالة | المنجز المرصود | المتبقي/الحد | الملفات/الاختبارات |
|---|---|---|---|---|
| إعداد المنشأة وسياق الشركة | PARTIALLY COMPLETED | bootstrap وعضويات وسياق وشاشات مراجعة/اكتمال | مراجعة العزل على محرك الإنتاج | `CompanySetupController`; `CompanySetupTest`, `CompanyContextIsolationTest` |
| الإعداد المالي | PARTIALLY COMPLETED | نسخ إعداد ومراجعة واعتماد وسجل تدقيق؛ التنفيذ ملتزم في `a8b13f1` واختباره المستهدف اجتاز ضمن 19 اختباراً/258 assertion في 18 ديسمبر | لا يثبت الالتزام موافقة المالك؛ تحقق جاهزية السنوات والفترات ومحرك قاعدة البيانات | `CompanyFinancialSetupController`, `FinancialSetupPage`; `CompanyFinancialSetupTest` |
| دليل الحسابات | PARTIALLY COMPLETED | شجرة وتصنيف واستيراد وقالب | مراجعة السياسة والتهيئة الآلية | `AccountingSetupController`, `ChartOfAccountsImportService`; `AccountingSetupTest`, import/reset tests |
| السنوات والفترات | PARTIALLY COMPLETED | حفظ وتحقق من تاريخ القيد والفترة | إقفال/إعادة فتح وسياسة تقويم؛ افحص التغيير الجاري | accounting setup; tests setup/journal |
| القيود اليومية | PARTIALLY COMPLETED | مسودة ومراجعة وإرجاع ورفض واعتماد وإلغاء؛ حذف المسودة مع سجل تدقيق ملتزم في `ac1424f` واجتاز الاختبار المستهدف ضمن 19 اختباراً/258 assertion في 18 ديسمبر | لا توجد دورة مصادر تشغيلية متكاملة؛ تحقق محرك DB والتزامن، ومعايير قبول الحذف غير موثقة | `AccountingJournalEntryController`; `AccountingJournalEntryTest` |
| الترحيل والأستاذ العام | PARTIALLY COMPLETED | توازن بالوحدات الصغرى، idempotency، دفتر مرحل | تحقق على محرك DB الهدف واختبر التزامن والإقفال | workflow/ledger; journal tests |
| العكس | PARTIALLY COMPLETED | قيد عكسي مستقل يمر بدورة المراجعة والترحيل | تحقق التشغيل وسياسة الفترات المغلقة | journal workflow; journal tests |
| الأرصدة الافتتاحية | PARTIALLY COMPLETED | دفعة متوازنة تنشئ قيداً مسوداً ذرياً | لا دفاتر مساعدة أو مصالحة تفصيلية | `AccountingOpeningBalanceController`; `AccountingOpeningBalanceTest` |
| التقارير | PARTIALLY COMPLETED | ميزان مراجعة وأستاذ ومركز مالي ودخل وتصدير | لا تدفقات نقدية/مقارنات؛ تصنيف القوائم يحتاج اعتماداً | `AccountingReportController`; `AccountingReportTest` |
| بنوك/صندوق/عملاء/موردون/مبيعات/مشتريات/مخزون/أصول | NOT STARTED كدورة محاسبية | لا دورة مصدر إلى قيد متكاملة مرصودة | بناء دفاتر مساعدة وربط ومصالحة | لا تغطية دورة متكاملة |
| الضرائب والفوترة الإلكترونية | NOT STARTED | لا تنفيذ مرصود | تحديد السياسة والمتطلبات أولاً | لا اختبارات مرصودة |
| HR والتسويات والسلف | PARTIALLY COMPLETED | وحدات واسعة وعمليات workflow وتصدير | ليست بديلاً عن المحاسبة؛ تحديد نطاقها وربطها | `app/Services/Settlement`, `HRTransactions`; اختبارات Feature عديدة |
| المستخدمون والتدقيق والنسخ | PARTIALLY COMPLETED | صلاحيات وتدقيق ونسخ مشفر لـSQLite وPostgreSQL؛ استعادة يدوية اختُبرت على cluster مؤقت: 48 جدولاً و121 FK وملفا تخزين | التحقق الآلي داخل التطبيق يفحص custom archive والفهرس فقط؛ لا ينفذ استعادة فعلية أو FK check | controllers/services; user/settings/backup tests |

اكتملت migrations الـ26 بنجاح على `nasaq_dev` باستخدام PostgreSQL 19. أصبح PostgreSQL الافتراضي للاختبارات، واجتازت المجموعة `nasaq_test` 268 اختباراً و2,152 assertion؛ اختبار SQLite السابق محفوظ كدليل توافق. ونجح تمرين استعادة يدوي بـ`pg_restore` على cluster اختباري مؤقت منفصل، ثم أُوقف وحُذف. محرك الإنتاج لم يُعتمد. أمر `db:show` اتصل وعرض 48 جدولاً ثم أخفق في تنسيق التقرير لغياب PHP `intl`؛ راجع [TESTING.md](TESTING.md).

لا تتوفر أدلة لتحديد آخر مهمة تطوير تاريخية مستقلة عن ملاحظات roadmap. شجرة العمل عند بدء الفحص في [CURRENT_TASK.md](CURRENT_TASK.md).
# System administrator permissions — 18 December 2026

The active `admin` role now includes `manage-system-settings` in its effective permissions and can access the central system settings panel. HR and reviewer remain excluded; developer accounts remain financially isolated. Verification results are recorded in `docs/TESTING.md`.

## Opening balance setup prerequisite — 20 December 2026

The development database has a completed company setup and one fiscal year, but no financial setup version. Opening balance creation requires an approved financial setup with `opening_balance_approach=trial_balance` and SAR. Missing approval now returns an actionable conflict instead of a generic missing-model response. The accounting workflow and approval policy are unchanged.

## Unified posting readiness — 23 December 2026

`capabilities.can_start_posting` (GET `/api/company/financial-setup`) and `setup.readiness.can_start_posting` now come from one computation (`CompanyFinancialSetupController::postingReadiness`). Readiness requires an approved setup, at least one active non-group account, a fiscal year with periods, **at least one open period** (new reason `no_open_period`), and the trial-balance opening method. Previously the two flags disagreed and neither checked for an open period or a postable account. `capabilities.ledger` follows the same flag; `postable_account_count` and `open_period_count` were added to `capabilities`. The indicator is informational; journal posting enforcement in `AccountingJournalWorkflowService`/validator is unchanged. Policy reasons (reporting framework/accounting basis verification) are still listed but do not gate the flag; see `KNOWN_ISSUES.md`.

## Period close governance — 23 December 2026

| الوحدة | الحالة | المنجز | المتبقي |
|---|---|---|---|
| إقفال الفترات وإعادة فتحها | PARTIALLY COMPLETED | طلب، وفحص آلي، واعتماد مستقل، ورفض وسحب، وإعادة فتح لآخر فترة، واعتماد ذاتي اختياري بصلاحية فردية، وواجهة، و13 اختبارًا جديدًا | تجربة المتصفح وE2E، واختبار التزامن على PostgreSQL، وإقفال السنة المالية (خارج النطاق) |
