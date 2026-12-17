# معمارية النظام

**تاريخ الفحص:** 16 ديسمبر 2026

## مخطط الطبقات

```text
React SPA (frontend/src)
  ├─ hash routing وحالة واجهة محلية
  └─ frontend/src/services/api.js → /api (JSON + Bearer token)
       ↓
Laravel 12 API (routes/api.php)
  ├─ Sanctum + middleware المصادقة والحالة النشطة
  ├─ سياق المنشأة وعضويتها والصلاحيات
  ├─ Controllers/validation
  ├─ Services لدورات العمل
  └─ Eloquent models → قاعدة البيانات
```

في التطوير، إعداد Vite يوجه `/api` إلى Laravel؛ في النشر يلزم proxy مماثل أو ضبط `VITE_API_BASE_URL`.

## Backend

- المسارات المركزية في `routes/api.php`، مع مسارات عامة للدخول وبعض إعدادات النظام، ومجموعات محمية بـ `auth:sanctum` و`EnsureUserIsActive`.
- عمليات الشركة تتطلب `RequireCompanyContext`، ووظائف محددة تتطلب `RequireCompletedCompanySetup`.
- `CompanyContextService` و`CompanyPermissions` و`UserPermissions` تنفذ اختيار العضوية والتفويض. middleware يرفض معرف الشركة المرسل من العميل.
- Controllers تحت `app/Http/Controllers/Api`. من الخدمات المهمة `AccountingJournalWorkflowService` و`AccountingJournalEntryValidator` و`ChartOfAccountsImportService` و`CompanyContextService` وخدمات التسوية والسلف.
- توجد Form Request classes محدودة؛ كثير من التحقق موجود في controllers/services. يوجد Policy مرصود لـ `SystemSetting`.
- يوجد Listener ظاهر (`ApplySystemMailBranding`) وجداول queue قياسية؛ لم يعثر الفحص على Jobs تطبيقية في `app/`.
- عمليات القيد والأرصدة الافتتاحية تستخدم معاملات وأقفالاً وسجل تدقيق وتاريخ انتقالات.

## Frontend

- تطبيق React داخل `frontend/src`: صفحات ومكونات layout/accounting/settlement وخدمات API وسياق إعدادات وأدوات مساعدة.
- التوجيه يدوي عبر `window.location.hash` في `App.jsx` وليس React Router.
- تحفظ بيانات الدخول والمستخدم في `localStorage`؛ تضيف خدمة API Bearer token وتمسح الجلسة عند انتهاء المصادقة.
- الحالة موزعة على React hooks؛ لا تظهر مكتبة حالة مركزية.
- اتجاه RTL/LTR يعتمد على `display.locale`؛ النص العربي أساسي مع دعم أجزاء إنجليزية.
- صفحات المحاسبة محملة lazy: الإعداد والقيود والأرصدة الافتتاحية والتقارير.

## المصادقة وتدفق القيد

- Sanctum tokens للمصادقة، مع شرط المستخدم النشط وعضوية المنشأة المختارة.
- الصلاحيات تفصل عرض/إدارة الإعداد والقيود والتقديم والمراجعة والترحيل والعكس. حماية الواجهة لا تغني عن فحص API.
- تدفق القيد: React → API → middleware سياق الشركة → controller/validator → transaction → سجل الحالة والتدقيق. عند الترحيل تنسخ البنود إلى `accounting_ledger_lines`، ثم تقرأ التقارير الدفتر المرحل.

## مراجع

راجع `routes/api.php`, `bootstrap/app.php`, `frontend/src/App.jsx`, `frontend/src/services/api.js` و[قواعد المحاسبة](ACCOUNTING_RULES.md).
