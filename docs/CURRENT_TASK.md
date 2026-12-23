# نقطة الاستئناف الحالية

**آخر تحديث:** 18 ديسمبر 2026

## المرحلة الحالية

تحويل إعدادات التشغيل والاختبار والأوامر المحلية الافتراضية من SQLite إلى PostgreSQL. الفرع `main` عند `fe0b48a` ومتقدم بثلاثة التزامات على `origin/main`؛ توجد تغييرات كود وتوثيق سابقة وجديدة غير ملتزمة ويجب الحفاظ عليها. لا يعني اختيار PostgreSQL محلياً اعتماد محرك الإنتاج أو معايير المحاسبة.

## آخر ما وصل إليه التنفيذ

- تغييرات الإعداد المالي التي كانت موصوفة سابقاً كتعديلات محلية أصبحت ضمن `a8b13f1`: إعداد مالي بإصدارات ومراجعة واعتماد وجاهزية وسنة وفترات مالية.
- حذف مسودات القيود اليومية موجود في `ac1424f` وتاريخه المدمج: نقطة حذف API، إجراء واجهة، واختبار ميزة للحذف وسجل التدقيق والحماية من حذف قيد مرحل.
- تغيير النصوص الافتراضية للعلامة التجارية إلى المحاسبة موجود في السجل الملتزم أيضاً؛ لم يُعثر على قرار مستقل يثبت اعتماده.
- نتيجة المجموعة الكاملة السابقة هي baseline بتاريخ 16 ديسمبر 2026: 266 اختباراً و2,132 assertion على SQLite في الذاكرة.

## تحقق 18 ديسمبر 2026

شُغّل `AccountingJournalEntryTest` و`CompanyFinancialSetupTest` عبر PHPUnit 11.5.57 على PHP 8.4.25 وSQLite `:memory:`؛ نجح **19 اختباراً و258 assertion** في 74.304 ثانية. النتيجة تخص هذين الملفين فقط.

اتصل Laravel محلياً بـPostgreSQL 19 على `nasaq_dev` (127.0.0.1:5432، المستخدم `nasaq_app`). اكتملت migrations، وأظهر `migrate:status` أن 26 migration بحالة Ran. عرض `db:show` 48 جدولاً ثم أخفق في تنسيق المخرجات بسبب امتداد PHP `intl` المفقود؛ لا يعني ذلك فشل الاتصال أو migrations.

شُغّلت المجموعة الكاملة على SQLite في الذاكرة ثم PostgreSQL. بعد تحويل `phpunit.xml`، نجح `php artisan test --no-coverage` دون متغيرات اتصال إضافية على `nasaq_test`: **268 اختباراً و2,152 assertion بلا إخفاق** (106.85 ثانية). اكتمل تمرين `pg_restore` على cluster مؤقت معزول: تحقق سجل تجريبي و48 جدولاً و121 FK وملفا تخزين؛ أُوقف الخادم المؤقت وحُذفت قواعده وملفاته. لم تمس `nasaq_dev` أو خدمة PostgreSQL الأصلية.

## ما تغيّر في هذا التحديث

أُزيل وصف الإعداد المالي وحذف المسودات كعمل غير ملتزم/محلي، لأنه لا يطابق حالة Git الحالية. حُفظت المعلومة التاريخية بأنها كانت محلية عند الفحص السابق، مع توضيح أنها أصبحت ملتزمة لاحقاً. لم يتغير التطبيق.

في متابعة 18 ديسمبر، فُعّل `pdo_pgsql` في PHP 8.4.25، وأُنشئت قاعدة تطوير `nasaq_dev` ومستخدم `nasaq_app`، وضُبط `.env` محلياً للاتصال بها. لا تحفظ كلمة المرور في هذه الوثيقة. اكتملت migrations الـ26؛ لم تُشغّل اختبارات على هذه القاعدة. أضيف دعم backup PostgreSQL بواسطة `pg_dump` custom وفحص `pg_restore --list` وأمر `backup:extract` للاستعادة التشغيلية اليدوية. لم تُجر استعادة على `nasaq_dev`.

في متابعة التحويل، أصبح PostgreSQL الافتراضي في Laravel وqueue و`.env.example`؛ PHPUnit يستخدم `nasaq_test` حصراً؛ وحواجز E2E تشترط `nasaq_e2e` المحلي. أزيل إنشاء ملف SQLite من Composer و`setup-local.ps1`، وأضيف اكتشاف أدوات PostgreSQL إلى runtime. بقي دعم SQLite داخل تعريف الاتصال للتحقق من أرشيفات النسخ القديمة.

أكد المستخدم أن بيانات SQLite السابقة تجريبية ولا تحتاج إلى نقل. يعرض `migrate:status --database=pgsql` جميع migrations الـ26 بحالة `Ran` على اتصال PostgreSQL المحلي؛ لم تُنفذ تغييرات بيانات.

عند ظهور رسالة SQLite في المتصفح، كان `.env` وتهيئة Laravel الحالية على PostgreSQL ولا يوجد config cache؛ وُجد خادم PHP قديم على المنفذ 8000. أُعيد تشغيل خادم التطوير على الإعداد الحالي، ثم أعاد `/up` الحالة HTTP 200. لم يتطلب الأمر تغيير قاعدة البيانات أو migrations.

## التالي المقترح

1. شغّل lint/build وE2E بعد تجهيز قاعدة PostgreSQL المعزولة `nasaq_e2e`، وسجل النتائج الفعلية.
2. اختبر التزامن على PostgreSQL بعد تأكيد نطاق الإطلاق؛ اختيار المحرك المحلي لا يعتمد الإنتاج أو قرارات المحاسبة.
3. إن كان مطلوباً، أضف تمرين استعادة آلياً إلى قاعدة مؤقتة ضمن CI؛ الخدمة حالياً تفك النسخة وتفحص الأرشيف، والاستعادة التشغيلية يدوية.

## احتياطات

- لا تُنسب تغييرات الالتزامات السابقة إلى جلسة التوثيق الحالية.
- اختبارات PostgreSQL تستخدم `nasaq_test` فقط. لا تشغّل `migrate:fresh` أو `db:seed` أو `pg_restore` على قاعدة غير مخصصة للاختبار.
- `nasaq_dev` قاعدة تطوير محلية جديدة؛ لم تُقرأ أو تُتحقق قاعدة التشغيل الفعلية، ولا توجد أدلة على جاهزية الإنتاج.
# Current resume point — 18 December 2026

The active `admin` role now has system settings access in addition to all business permissions. The next action is to sign in with the existing system administrator account, refresh the app, and confirm the “إعدادات المطور” navigation item and page. Verification results are in `docs/TESTING.md`.

## 20 December 2026 — Opening balance prerequisite

The development database inspection found the company setup completed, one fiscal year, zero financial setup versions, and zero opening balance batches. The opening balance endpoint required an approved financial setup but returned a generic `firstOrFail` 404. It now returns an actionable 409 and has a regression test. Next user action: create/save, review, and approve the financial setup with the intended opening balance method and matching fiscal-year start, then retry the opening balance draft.

## 23 December 2026 — Accounting Phase 1 started

Baseline is green (269/2,150 on `nasaq_test`; lint 1 pre-existing warning; build OK). Posting readiness is unified in `CompanyFinancialSetupController::postingReadiness()` and now requires an open period and an active postable account. Uncommitted. Next: owner decision on whether policy-verification reasons should block readiness, then design Phase 3 period close/reopen.

## 23 December 2026 — Period close design pending decisions

Policy readiness reasons are now warnings (user decision). The period close design is in `docs/ACCOUNTING_PERIOD_CLOSE_DESIGN.md`; implementation waits for the owner to confirm the six decisions in section 14.

## 23 December 2026 — Period close slice 1 done

Design approved (decision 4 amended: opt-in `self_approve_accounting_period_close`, off by default for every role). Slice 1 (schema, checklist service, and read-only endpoint) is implemented and green (276/2,271). Next: slice 2, the close request workflow and permissions. Run `php artisan migrate` on local `nasaq_dev` when ready.

## 23 December 2026 — Period close workflow implemented (slices 1–4)

Request → checklist → independent approval, reopen, opt-in self-approval, and UI are done and green (283/2,383). Not committed. Next: `php artisan migrate` on local `nasaq_dev`, a manual UI check, then E2E.

`nasaq_dev` migrated (23 Dec 2026): all 27 migrations Ran; 1 open period, 0 close requests. Next: manual UI check of the close flow.
