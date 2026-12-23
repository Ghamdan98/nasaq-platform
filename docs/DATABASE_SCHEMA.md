# مخطط قاعدة البيانات

**المصدر:** migrations داخل `database/migrations`. هذا وصف schema المصدر، وليس جرداً لقاعدة مركبة حالياً. لم تُقرأ بيانات المستخدم أو إعدادات الاتصال الفعلية.

## مجموعات الجداول

### الهوية والتشغيل العام

- `users`, `password_reset_tokens`, `sessions`, `personal_access_tokens`
- `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`
- `system_settings`, `system_branding_assets`, `audit_logs`

### المنشآت والعضويات

- `companies` (UUID)، `company_memberships`, `company_provisioning_states`
- `company_financial_setup_versions` تحفظ إصدارات إعداد مالي ومراجعته واعتماده.
- migrations تضيف `company_id` وروابط مركبة/فريدة لموارد تشغيلية؛ راجع migrations كاملة عند تعديل ملكية متعددة المنشآت.

### HR والتسويات والسلف

- `employees`, `contracts`, `salary_components`, `termination_types`, `labor_rules`, `settlement_rules`
- `settlements`, `settlement_items`, `settlement_deductions`, `final_settlement_details`, `leave_settlement_details`
- `hr_transactions`, `hr_transaction_items`, `hr_transaction_deductions`, `transaction_adjustments`, `hr_transaction_status_history`, `hr_transaction_versions`
- `employee_imports`, `employee_advances`, `advance_transactions`, `settlement_advance_allocations`, `advance_documents`, `settlement_payments`

### المحاسبة

| الجدول | الدور والحقول المهمة | المفاتيح/القيود المرصودة |
|---|---|---|
| `accounting_accounts` | حساب الشركة، code، أسماء ar/en، category، parent، group/active | FK الشركة؛ فريد `(company_id, code)`؛ فهرس الشركة والأب؛ علاقة ذاتية |
| `accounting_fiscal_years` | الاسم والبداية والنهاية والحالة | FK الشركة؛ اسم فريد داخل الشركة؛ فهرس الشركة والبداية |
| `accounting_periods` | السنة والاسم والبداية والنهاية و`is_open` (علم المنع)، و`status` (`open`/`closing_review`/`closed`) و`closed_at`/`closed_by` منذ 23 ديسمبر 2026 | FK الشركة والسنة؛ الاسم فريد ضمن السنة؛ فهرس الشركة/السنة/البداية |
| `accounting_period_close_requests` | طلب إقفال/إعادة فتح: `action`، `status` (`pending`/`approved`/`rejected`/`cancelled`)، السبب، لقطة قائمة التحقق عند الطلب والاعتماد، مقدم الطلب والمعتمد، `self_approved`، `request_key` | FK مركب للفترة ضمن الشركة؛ `request_key` فريد للشركة؛ فهرس جزئي فريد: طلب معلّق واحد لكل فترة |
| `accounting_journal_entries` | UUID والشركة والفترة والتاريخ والوصف والحالة والرقم والمنشئ/المعتمد ومفاتيح التكرار والعكس | FK الشركة والفترة؛ فهارس الحالة/التاريخ والفترة؛ قيود فريدة للأرقام والمفاتيح والمصدر والعكس |
| `accounting_journal_entry_lines` | بند مرتب وحساب ووصف و`side` و`amount_minor` | FK القيد والحساب والشركة؛ ترتيب فريد؛ فهرس الشركة والحساب |
| `accounting_journal_entry_status_history` | من/إلى الحالة والسبب والمستخدم | FK الشركة والقيد والمستخدم؛ فهرس القيد/التاريخ |
| `accounting_ledger_lines` | نسخة مرحلة: القيد/البند/الفترة/الرقم/التاريخ/الحساب/الجهة/المبلغ | FK الشركة والقيد/البند والفترة والحساب؛ قيد فريد للبند المرحل وفهارس للتقارير |
| `accounting_opening_balance_batches` | الدفعة والسنة والإعداد والقيد والتاريخ والعملة والمنشئ | FK الشركة والسنة والإعداد والقيد؛ فريد لكل شركة/سنة وربط فريد بالقيد |

## أنواع البيانات النقدية والعلاقات

- IDs في HR غالباً أعداد صحيحة؛ المنشآت والقيود المحاسبية UUID بحسب migrations/models.
- مبالغ القيد والأستاذ أعداد صحيحة `amount_minor`؛ API الأرصدة يحول SAR ذي منزلتين إلى هللات.
- تستخدم عدة جداول HR أعمدة `decimal(12,2)`.
- علاقات أساسية: company → memberships/users؛ company → chart accounts/fiscal years/entries؛ year → periods؛ entry → lines/status history/ledger; account → child accounts؛ entry → opening batch.
- قيود `company_id` تدعم ملكية متعددة الشركات؛ راجع migration `2026_11_24_000003_add_company_ownership_to_hr_resources.php` لتفاصيل الموارد القديمة.

## غير متحقق

- المحرك/schema المركب على التشغيل وحالة migrations.
- بيانات seed أو عدد الصفوف؛ لم تُقرأ قاعدة بيانات.
- توافق القيود المركبة و`lockForUpdate` على محرك الإنتاج.
- هذا ملخص للمجموعات والحقول المحاسبية الأهم؛ المرجع النهائي هو جميع migrations.
