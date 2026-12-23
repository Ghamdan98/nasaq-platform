# الاختبارات والتحقق

**آخر تحقق:** 18 ديسمبر 2026 — PHP 8.4.25، PHPUnit 11.5.57.

**تحقق التغييرات الملتزمة:** 18 ديسمبر 2026 — نجح تشغيل الاختبارين المستهدفين بعد تحديد PHP 8.4.25 عبر `scripts/php-runtime.ps1`.

**تحقق PostgreSQL المحلي:** 18 ديسمبر 2026 — اكتملت migrations على `nasaq_dev` في PostgreSQL 19. أظهر `migrate:status --database=pgsql` أن جميع migrations الـ26 بحالة `Ran`. عرض `db:show --database=pgsql` الاتصال والمنفذ 5432 والمستخدم `nasaq_app` و48 جدولاً، ثم خرج بخطأ تنسيق بسبب غياب PHP `intl`. هذا تحقق migrations محلي فقط، وليس اختبار ميزات على PostgreSQL أو اعتماداً لمحرك الإنتاج.

بعد تحويل إعداد PHPUnit الافتراضي، شُغّلت `php artisan test --no-coverage` دون تمرير إعدادات قاعدة يدوياً على PostgreSQL 19 وقاعدة الاختبار المنفصلة `nasaq_test`: **268 اختباراً، 2,152 assertion، بلا إخفاق** (106.85 ثانية). سبق أن اجتاز تشغيل `vendor/bin/phpunit --no-coverage` المجموعة نفسها (104.328 ثانية). نتيجة SQLite السابقة محفوظة كاختبار توافق: **268/2,152** (49.721 ثانية). كما نجح تمرين استعادة يدوي في PostgreSQL المؤقت المعزول: استُعيد سجل الموظف التجريبي و48 جدولاً و121 قيداً مرجعياً، وطابق ملفا التخزين الخاص والعام المحتوى المتوقع. أُوقف الخادم المؤقت وحُذفت قواعده وملفاته. لا تعني هذه النتائج اعتماد الإنتاج أو محركه.

اجتاز `SystemBackupTest` منفرداً على SQLite وPostgreSQL **4 اختبارات و22 assertion لكل محرك**. أحدث تشغيل كامل أعلاه يشمل إصلاحات PostgreSQL السابقة لاختبارات JSON وtrigger وoverlapping IDs وترتيب صفوف التصدير.

## Backend

- الإعداد: PHPUnit 11.5.57، PHP 8.4.25 عبر `scripts/php-runtime.ps1`، و`phpunit.xml` يوجه الاختبارات إلى PostgreSQL `nasaq_test` محلياً؛ cache/session/mail/queue معزولة. قاعدة الاختبار قابلة لإعادة التهيئة ويجب ألا تحوي بيانات تشغيل.
- الأمر: `vendor\\bin\\phpunit --no-coverage`.
- النتيجة الافتراضية الحالية على PostgreSQL: **268 اختباراً ناجحاً و2,152 assertion، دون إخفاق** عبر `php artisan test --no-coverage` (106.85 ثانية). تشغيل PHPUnit المباشر: 268/2,152 (104.328 ثانية). توافق SQLite السابق: 268 اختباراً و2,152 assertion (49.721 ثانية).
- استعادة يدوية منفصلة: `pg_restore --exit-on-error --no-owner --no-acl` نجح على هدف فارغ في cluster مؤقت؛ تحقق سجل واحد و48 جدولاً و121 FK وملفا التخزين. هذا تمرين محلي مؤقت، وليس استعادة تلقائية داخل الخدمة.
- تغطي الملفات إعداد المنشأة والقيود والتقارير والأرصدة الافتتاحية والصلاحيات والعزل وHR والسلف والإعدادات والنسخ.

نتيجة المجموعة الكاملة الحالية تتضمن اختبارات الإعداد المالي وحذف المسودات على PostgreSQL. الاختباران المستهدفان السابقان على SQLite أدناه سجل تاريخي منفصل.

أُعيد تشغيل الاختبارين المرتبطين بالتغييرات بالأمر `vendor\bin\phpunit --no-coverage tests/Feature/AccountingJournalEntryTest.php tests/Feature/CompanyFinancialSetupTest.php` بعد تحميل runtime المشروع. النتيجة: **19 اختباراً ناجحاً و258 assertion، دون إخفاق** (PHPUnit 11.5.57، PHP 8.4.25، 74.304 ثانية، SQLite `:memory:`). هذه نتيجة الاختبارين المحددين فقط، ولا تغيّر نتيجة baseline الكامل ولا تثبت التوافق مع محرك الإنتاج.

نتيجة baseline في 16 ديسمبر تخص SQLite في الذاكرة فقط؛ النتائج اللاحقة المنفصلة موثقة لكل محرك أعلاه، ولا تثبت حالة قاعدة التشغيل أو توافق محرك الإنتاج.

## Frontend وE2E

- لم يُشغل lint أو build؛ `npm run build` ينشئ مخرجات بناء، ومهمة الفحص تسمح بإنشاء التوثيق فقط.
- لم تُشغل Playwright؛ الدليل `frontend/e2e/README.md` يتطلب قاعدة PostgreSQL مخصصة `nasaq_e2e` وخادم API وChrome ومخرجات build. لم تنشأ قاعدة E2E على خدمة المستخدم.
- توجد ملفات E2E للموظفين والإعدادات والتسويات والسلف وإدارة البيانات، لكنها ليست ضمن نتيجة PHPUnit.

## الفجوات المقترحة

- تشغيل `npm run lint` ثم build في مهمة تسمح بمخرجاتها ومراجعتها.
- تشغيل E2E في البيئة المعزولة الموثقة مع الحفاظ على قاعدة التشغيل.
- أتمتة تمرين `pg_restore` على قاعدة مؤقتة ضمن CI؛ التحقق التشغيلي اليدوي نجح لكن `backup:verify` لا ينفذ استعادة.
- اختبار التزامن والقيود الفريدة على محرك الإنتاج المقصود.
- تغطية دورة المصدر التشغيلي إلى القيد والأستاذ قبل وصف النظام بالمحاسبة المتكاملة.
# System administrator system-settings authorization — 18 December 2026

`SystemSettingsTest` passed on the isolated PostgreSQL test database: **9 tests, 104 assertions**. This includes `test_system_admin_can_use_developer_api_while_hr_and_reviewer_cannot`, verifying active admin effective permission and API access while HR/reviewer remain denied despite a forged permission field. The first run exposed company-scoped effective permissions hiding the global admin setting; this was corrected, and the rerun passed.

Frontend production build: `npm.cmd run build` passed (Vite 8.3.4, 1,960 modules). `git diff --check` passed.

## Opening balance missing financial approval — 20 December 2026

`AccountingOpeningBalanceTest` passed on the isolated PostgreSQL test database: **4 tests, 33 assertions**. The new regression test removes the fixture's approved financial setup, verifies the API returns HTTP 409 with the required next steps, and confirms no opening batch or journal entry is created. No test ran against `nasaq_dev`.

## Unified posting readiness — 23 December 2026

- Baseline before the change: `php artisan test --no-coverage` on PostgreSQL `nasaq_test` (PHP runtime via dot-sourced `scripts/php-runtime.ps1`): **269 tests, 2,150 assertions, no failures** (263.93s). `npm run lint`: 0 errors, 1 pre-existing warning (`AccountingJournalsPage.jsx:190` set-state-in-effect). `npm run build`: passed.
- New test `CompanyFinancialSetupTest::test_posting_readiness_is_consistent_and_requires_open_period_and_postable_account`: after approval, group-only chart → both flags false with `chart_of_accounts_not_available`; with a postable account → both true; all periods closed → both false with `no_open_period`.
- After the change: `CompanyFinancialSetupTest`, `AccountingOpeningBalanceTest`, `AccountingJournalEntryTest`: **24 tests, 312 assertions, passed**. Lint (same single warning) and build passed; `git diff --check` clean on changed files. No test touched `nasaq_dev`.

## Period close slice 1 — 23 December 2026

- New `AccountingPeriodCloseChecklistTest`: **6 tests, 94 assertions, passed**. It covers the clean first period (opening-balance warning only), pending/approved entries blocking while drafts only warn, ledger imbalance and line-count mismatch blocking, sequential close, reopen limited to the latest closed period, and company scoping, permissions (reviewer allowed, hr 403) and read-only behavior.
- The migration was verified on `nasaq_test` only, via a scratch script that refuses any other database. After rollback of the new migration, legacy periods were seeded (Jan closed, Feb open) and the migration was re-applied: Jan became `closed`/`is_open=false` with one `accounting_period_status_migrated` audit row, and Feb stayed `open`. Rollback with no requests succeeded; `migrate:fresh` restored the test DB.
- Full suite on `nasaq_test`: **276 tests, 2,271 assertions, passed** (135.12s).
- `nasaq_dev` was not migrated; it needs `php artisan migrate` by the user before the endpoint works there.

## Period close slices 2–4 — 23 December 2026

- New `AccountingPeriodCloseWorkflowTest`: **7 tests, passed**. It covers the soft lock during review (no new drafts), the owner being unable to self-approve by default, independent approval closing the period with audit, reject (reason required) and cancel (requester only) restoring `open`, a blocking request returning 409 with keys, re-check under lock at approval, request-key idempotency with one pending request per period, reopen (reason required, latest closed only), opt-in self-approval granted through `PUT /api/users/{id}` (admin defaults and owner role exclude it, `self_approved` is audited), and permissions (hr/reviewer cannot request; closed period edits and the `is_open` toggle rejected).
- `AccountingJournalEntryTest` now sets period status through the model instead of the removed toggle, asserts the toggle returns 422, and asserts posting is refused in `closing_review`.
- Targeted run (workflow, checklist, journal, users): **38 tests, 503 assertions, passed**. Full suite on `nasaq_test`: **283 tests, 2,383 assertions, passed** (107.72s).
- Frontend: `npm run lint` shows only the pre-existing `AccountingJournalsPage.jsx:190` warning; `npm run build` passed. The UI was **not** exercised in a browser, and E2E was not run, because `nasaq_dev`/`nasaq_e2e` are not migrated to the new schema.

## Manual browser run of period close — 23 December 2026

- Setup: a scratch seed (refuses any DB but `nasaq_test`) ran `migrate:fresh` and created a synthetic company, owner/reviewer users, two accounts, January/February 2026 periods and one January draft. The API ran on `127.0.0.1:8001` with `DB_DATABASE=nasaq_test`; Vite ran on `5175` proxying to it. Chrome is at `C:/Program Files (x86)/Google/Chrome/Application/chrome.exe` on this machine (not the playwright.config default).
- Driven with Playwright scripts:
  - Owner: February request blocked by `previous_periods_closed` (submit disabled). January checklist showed 5 passes and 2 warnings (draft, opening balance). Request submitted and January became `قيد مراجعة الإقفال`. No approve button for the owner, which has no self-approval.
  - Reviewer: approved; January became `مقفلة`, with a success message.
  - Owner: reopen form required a reason (empty submit blocked) and showed the `latest_closed_period` check passing.
  - Reviewer: the pending panel rendered; reject stayed disabled until a reason was given. After reject, January stayed `مقفلة`.
- No browser console errors or page errors were logged. Screenshots were reviewed.
- Cleanup: both servers stopped and ports 8001/5175 freed; `nasaq_test` reset with `migrate:fresh`. `nasaq_dev` untouched.
- Observation: the pending-requests panel loads after the page and sits low on the setup page.
- Follow-up (same day): the pending-requests panel moved to the top of `AccountingSetupPage`, under the page header, with a count in its heading. Re-verified in Chrome on reseeded `nasaq_test`: the heading is at y=369 versus the chart-of-accounts heading at y=789 (viewport 900); the reviewer approved from there; the panel hides when nothing is pending; no console errors. Servers stopped, `nasaq_test` reset, lint (pre-existing warning only) and build passed.
