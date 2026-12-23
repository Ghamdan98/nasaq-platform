import { useEffect, useMemo, useState } from 'react'
import {
  approveCompanyFinancialSetup,
  companyFinancialSetup,
  currentCompanyContext,
  reviewCompanyFinancialSetup,
  saveCompanyFinancialSetupDraft,
} from '../services/api'

const MODULES = [
  ['cash_bank', 'الصندوق والبنوك'],
  ['receivables', 'العملاء والتحصيل'],
  ['payables', 'الموردون والمدفوعات'],
  ['sales', 'المبيعات'],
  ['purchases', 'المشتريات'],
  ['inventory', 'المخزون'],
  ['fixed_assets', 'الأصول الثابتة'],
  ['hr_advances', 'الموظفون والسلف'],
]

const REPORTS = [
  ['trial_balance', 'ميزان المراجعة'],
  ['general_ledger', 'دفتر الأستاذ'],
  ['financial_position', 'قائمة المركز المالي'],
  ['income_statement', 'قائمة الدخل'],
  ['cash_flow', 'قائمة التدفقات النقدية'],
  ['aging', 'أعمار الذمم'],
]

const READINESS_LABELS = {
  financial_setup_not_approved: 'يلزم اعتماد الإعداد المالي.',
  chart_of_accounts_not_available: 'لا يوجد حساب فرعي نشط قابل للترحيل في دليل الحسابات.',
  fiscal_periods_not_ready: 'السنة المالية أو فتراتها غير جاهزة.',
  no_open_period: 'لا توجد فترة مالية مفتوحة لاستقبال القيود.',
  opening_balance_trial_balance_required: 'يجب اعتماد خطة الأرصدة الافتتاحية كميزان مراجعة.',
  reporting_framework_unknown: 'إطار التقارير غير محسوم.',
  reporting_framework_verification_required: 'إطار التقارير يحتاج تحققًا من محاسب مختص.',
  accounting_basis_unknown: 'أساس التسجيل غير محسوم.',
  accounting_basis_verification_required: 'أساس التسجيل يحتاج تحققًا من محاسب مختص.',
}

const STATUS_LABELS = {
  draft: 'مسودة',
  reviewed: 'تمت المراجعة',
  approved: 'اعتماد إعدادات فقط',
  system_default: 'افتراضي مقترح للنظام',
  company_choice: 'اختيار المنشأة',
  unknown: 'غير محسوم',
  verification_required: 'يتطلب تحققًا قبل تشغيل المعاملة',
}

function formFrom(setup, recommendations) {
  const source = setup || {}
  return {
    reporting_framework: source.reporting_framework ?? recommendations.reporting_framework.value,
    reporting_framework_details: source.reporting_framework_details ?? '',
    accounting_basis: source.accounting_basis ?? recommendations.accounting_basis.value,
    base_currency: source.base_currency ?? recommendations.base_currency.value,
    fiscal_year_start: source.fiscal_year_start ?? recommendations.fiscal_year_start.value,
    fiscal_year_end: source.fiscal_year_end ?? recommendations.fiscal_year_end.value,
    period_frequency: source.period_frequency ?? recommendations.period_frequency.value,
    first_year_transition: Boolean(source.first_year_transition),
    chart_setup_mode: source.chart_setup_mode ?? 'template',
    opening_balance_approach: source.opening_balance_approach ?? 'unknown',
    journal_workflow: source.journal_workflow ?? 'draft_review_approve_post',
    requested_modules: source.requested_modules ?? [],
    requested_reports: source.requested_reports ?? ['trial_balance', 'general_ledger', 'financial_position', 'income_statement'],
    tax_registration_claim: source.tax_registration_claim ?? 'unknown',
    tax_registration_number: '',
    tax_effective_from: source.tax_effective_from ?? '',
  }
}

function ToggleList({ items, selected, disabled, onChange }) {
  return (
    <div className="grid gap-2 sm:grid-cols-2">
      {items.map(([value, label]) => (
        <label className="system-preview flex items-center gap-2" key={value}>
          <input
            type="checkbox"
            checked={selected.includes(value)}
            disabled={disabled}
            onChange={event => onChange(event.target.checked
              ? [...selected, value]
              : selected.filter(item => item !== value))}
          />
          <span>{label}</span>
        </label>
      ))}
    </div>
  )
}

export default function FinancialSetupPage({ onNavigate }) {
  const [setup, setSetup] = useState(null)
  const [recommendations, setRecommendations] = useState(null)
  const [permissions, setPermissions] = useState([])
  const [form, setForm] = useState(null)
  const [taxNumberTouched, setTaxNumberTouched] = useState(false)
  const [confirmApproval, setConfirmApproval] = useState(false)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  useEffect(() => {
    let active = true
    Promise.all([companyFinancialSetup(), currentCompanyContext()])
      .then(([result, context]) => {
        if (!active) return
        setSetup(result.setup)
        setRecommendations(result.recommendations)
        setPermissions(context.context.permissions || [])
        setForm(formFrom(result.setup, result.recommendations))
        setTaxNumberTouched(false)
      })
      .catch(requestError => {
        if (active) setError(requestError.message)
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => { active = false }
  }, [])

  const setField = (field, value) => setForm(previous => ({ ...previous, [field]: value }))
  const decisionLabel = field => {
    const value = form[field]
    if (value === 'unknown' || value === '' || value === null) return STATUS_LABELS.unknown
    if (field === 'reporting_framework' || (field === 'accounting_basis' && value === 'cash')) return STATUS_LABELS.verification_required
    if (field === 'tax_registration_claim' || field === 'tax_effective_from' || field === 'reporting_framework_details') return STATUS_LABELS.verification_required
    const baseline = setup ? formFrom(setup, recommendations)[field] : recommendations[field]?.value
    if (setup && JSON.stringify(value) !== JSON.stringify(baseline)) return STATUS_LABELS.company_choice
    return STATUS_LABELS[setup?.decision_states?.[field] || recommendations[field]?.state] || STATUS_LABELS.system_default
  }
  const canManage = permissions.includes('manage_financial_setup')
  const canReview = permissions.includes('review_financial_setup')
  const canApprove = permissions.includes('approve_financial_setup')
  const dirty = useMemo(() => {
    if (!form) return false
    if (!setup) return true
    const savedForm = formFrom(setup, recommendations)
    const fields = Object.keys(form).filter(field => field !== 'tax_registration_number')
    return taxNumberTouched || fields.some(field => JSON.stringify(form[field]) !== JSON.stringify(savedForm[field]))
  }, [form, setup, recommendations, taxNumberTouched])

  const run = async action => {
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const result = await action()
      if (result?.setup) {
        setSetup(result.setup)
        setForm(formFrom(result.setup, recommendations))
        setTaxNumberTouched(false)
        setConfirmApproval(false)
      }
      return result
    } catch (requestError) {
      setError(requestError.message)
      return null
    } finally {
      setBusy(false)
    }
  }

  const saveDraft = async () => {
    const body = { ...form }
    if (!taxNumberTouched) delete body.tax_registration_number
    if (setup) {
      body.version = setup.version
      body.revision = setup.revision
    }
    const result = await run(() => saveCompanyFinancialSetupDraft(body))
    if (result) setMessage('حُفظت المسودة بإصدار ورقم مراجعة جديدين. الحفظ لا يفعّل الترحيل المحاسبي.')
  }

  const review = async () => {
    const result = await run(() => reviewCompanyFinancialSetup({ version: setup.version, revision: setup.revision }))
    if (result) setMessage('سُجلت مراجعة إعدادات هذا الإصدار.')
  }

  const approve = async () => {
    const result = await run(() => approveCompanyFinancialSetup({
      version: setup.version,
      revision: setup.revision,
      confirmation: true,
    }))
    if (result) setMessage(result.setup?.readiness?.can_start_posting
      ? 'اعتمدت نسخة الإعداد المالي وأُعدّت السنة والفترات. الآن أصبح إنشاء القيود والترحيل متاحًا وفق صلاحيات الحساب.'
      : 'اعتمدت نسخة الإعداد المالي، لكن يلزم استكمال دليل الحسابات والسنة وفترة مفتوحة قبل الترحيل.')
  }

  if (loading) return <p className="system-panel" role="status">جارٍ تحميل الإعداد المالي…</p>
  if (!form || !recommendations) {
    return (
      <main className="system-stack">
        <section className="system-panel system-stack">
          <h1 className="text-2xl font-bold">التهيئة المالية للمنشأة</h1>
          <p className="system-alert">تعذر تحميل التهيئة. تأكد من اختيار سياق المنشأة واكتمال ملفها.</p>
          {error && <p className="system-alert system-error" role="alert">{error}</p>}
          <button type="button" className="system-button" onClick={() => onNavigate?.('/company/setup')}>فتح تهيئة المنشأة</button>
        </section>
      </main>
    )
  }

  return (
    <main className="system-stack">
      <header className="system-panel system-stack">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h1 className="text-2xl font-bold">التهيئة المالية للمنشأة</h1>
          {setup && <span className="system-preview">الإصدار {setup.version}.{setup.revision} — {STATUS_LABELS[setup.status] || setup.status}</span>}
        </div>
        <p>إعدادات خاصة بالمنشأة، منفصلة عن إعدادات المطور وتفضيلات المستخدم. يمكنك حفظ التقدم والعودة إليه.</p>
        <p className="system-alert">اعتماد الإعداد المالي لا ينشئ قيودًا أو أرصدة، لكنه يُفعل التحقق من الدليل والسنة والفترات ويوجه الأرصدة الافتتاحية إلى مسار ميزان المراجعة.</p>
        {error && <p className="system-alert system-error" role="alert">{error}</p>}
        {message && <p className="system-alert" role="status">{message}</p>}
      </header>

      <section className="system-panel system-stack">
        <h2 className="text-lg font-bold">1. إطار التقارير والسنة المالية</h2>
        <p>التوصية المبدئية هي أساس الاستحقاق وسنة ميلادية وفترات شهرية. الإطار المحاسبي لا يستنتجه النظام، ويظل بحاجة إلى تحقق.</p>
        <div className="system-grid">
          <label className="system-label">إطار التقارير
            <select className="system-input" value={form.reporting_framework} disabled={!canManage || busy} onChange={event => setField('reporting_framework', event.target.value)}>
              <option value="unknown">غير محسوم — لا يمنع حفظ بقية الإعداد</option>
              <option value="ifrs_full">الإطار الكامل (يتطلب تحققًا)</option>
              <option value="ifrs_sme">إطار المنشآت الصغيرة والمتوسطة (يتطلب تحققًا)</option>
              <option value="other">إطار آخر (يتطلب تحديده والتحقق)</option>
            </select>
            <small>لا يعني اختيار الإطار تطبيق قواعده أو إثبات انطباقه على المنشأة.</small>
            <small>حالة القرار: {decisionLabel('reporting_framework')}</small>
          </label>
          {form.reporting_framework === 'other' && (
            <label className="system-label">اسم الإطار / تفاصيله
              <input className="system-input" maxLength={500} value={form.reporting_framework_details} disabled={!canManage || busy} onChange={event => setField('reporting_framework_details', event.target.value)} />
              <small>المعلومة تحتاج تحققًا قبل إعداد تقارير مالية رسمية.</small>
            </label>
          )}
          <label className="system-label">أساس التسجيل
            <select className="system-input" value={form.accounting_basis} disabled={!canManage || busy} onChange={event => setField('accounting_basis', event.target.value)}>
              <option value="accrual">الاستحقاق — افتراضي مقترح</option>
              <option value="cash">النقدي — يتطلب تحققًا من الانطباق</option>
              <option value="unknown">غير محسوم — يمنع اعتماد الإعداد</option>
            </select>
            <small>حالة القرار: {decisionLabel('accounting_basis')}</small>
          </label>
          <label className="system-label">عملة الدفتر الأساسية
            <input className="system-input" maxLength={3} value={form.base_currency} disabled={!canManage || busy || Boolean(setup?.posting_started_at)} onChange={event => setField('base_currency', event.target.value.toUpperCase())} />
            <small>الافتراضي المقترح SAR؛ قابل للتغيير قبل بدء الترحيل. لا يساوي تفضيل عرض التقارير.</small>
            <small>عملة عرض التقارير تفضيل منفصل للمستخدم، وغير مطبقة في هذه المرحلة.</small>
            <small>حالة القرار: {decisionLabel('base_currency')}</small>
          </label>
          <label className="system-label">دورية الفترات
            <select className="system-input" value={form.period_frequency} disabled={!canManage || busy} onChange={event => setField('period_frequency', event.target.value)}>
              <option value="monthly">شهرية — افتراضي مقترح</option>
              <option value="quarterly">ربع سنوية</option>
              <option value="annual">سنوية</option>
              <option value="custom">مخصصة</option>
            </select>
            <small>حالة القرار: {decisionLabel('period_frequency')}</small>
          </label>
          <label className="system-label">بداية السنة المالية
            <input className="system-input" type="date" value={form.fiscal_year_start || ''} disabled={!canManage || busy || Boolean(setup?.posting_started_at)} onChange={event => setField('fiscal_year_start', event.target.value)} />
            <small>حالة القرار: {decisionLabel('fiscal_year_start')}</small>
          </label>
          <label className="system-label">نهاية السنة المالية
            <input className="system-input" type="date" value={form.fiscal_year_end || ''} disabled={!canManage || busy || Boolean(setup?.posting_started_at)} onChange={event => setField('fiscal_year_end', event.target.value)} />
            <small>حالة القرار: {decisionLabel('fiscal_year_end')}</small>
          </label>
        </div>
        <label className="system-label flex-row">
          <input type="checkbox" checked={form.first_year_transition} disabled={!canManage || busy} onChange={event => setField('first_year_transition', event.target.checked)} />
          <span>السنة الأولى فترة انتقالية — يلزم تحديد المدة ومراجعتها قبل الاعتماد</span>
        </label>
      </section>

      <section className="system-panel system-stack">
        <h2 className="text-lg font-bold">2. خطة الدليل والقيود والأرصدة</h2>
        <p className="system-alert">الاختيارات أدناه تحدد طريقة الإعداد. عند الاعتماد، يُنشأ سنة مالية وفترات وفق دوريتهما إذا كان الدليل جاهزًا، ولا تُنشأ قيود أو أرصدة تلقائيًا.</p>
        <div className="system-grid">
          <label className="system-label">طريقة إعداد الدليل لاحقًا
            <select className="system-input" value={form.chart_setup_mode} disabled={!canManage || busy} onChange={event => setField('chart_setup_mode', event.target.value)}>
              <option value="template">قالب مبدئي للمراجعة</option>
              <option value="import">استيراد دليل قائم بعد فحصه</option>
              <option value="custom">دليل مخصص</option>
              <option value="unknown">غير محسوم</option>
            </select>
          </label>
          <label className="system-label">خطة الأرصدة الافتتاحية
            <select className="system-input" value={form.opening_balance_approach} disabled={!canManage || busy} onChange={event => setField('opening_balance_approach', event.target.value)}>
              <option value="unknown">غير محسومة</option>
              <option value="new_start">بدء من تاريخ معتمد</option>
              <option value="trial_balance">ميزان مراجعة افتتاحي</option>
              <option value="detailed">أرصدة تفصيلية للدفاتر المساعدة</option>
            </select>
          </label>
          <label className="system-label">سير القيد المقترح
            <select className="system-input" value={form.journal_workflow} disabled={!canManage || busy} onChange={event => setField('journal_workflow', event.target.value)}>
              <option value="draft_review_approve_post">مسودة ثم مراجعة واعتماد وترحيل</option>
              <option value="simplified">مسار مبسط بموافقة محددة</option>
              <option value="manual">يدوي فقط في البداية</option>
              <option value="unknown">غير محسوم</option>
            </select>
          </label>
        </div>
        <details className="system-stack">
          <summary className="cursor-pointer font-semibold">خيارات متقدمة: أولويات الوحدات والتقارير</summary>
          <p>تسجيل الأولوية لا يفعّل الوحدة. الوحدات غير الموجودة ستبقى غير متاحة.</p>
          <h3 className="font-semibold">الوحدات المطلوبة</h3>
          <ToggleList items={MODULES} selected={form.requested_modules} disabled={!canManage || busy} onChange={value => setField('requested_modules', value)} />
          <h3 className="font-semibold">التقارير المطلوبة</h3>
          <ToggleList items={REPORTS} selected={form.requested_reports} disabled={!canManage || busy} onChange={value => setField('requested_reports', value)} />
        </details>
      </section>

      <section className="system-panel system-stack">
        <h2 className="text-lg font-bold">3. الحالة الضريبية والفوترة</h2>
        <p className="system-alert">لا توجد هنا عملية ضريبية أو تكامل ZATCA. المعلومات المدخلة إقرار من المنشأة غير متحقق منه، ولا تستنتج الأهلية أو الإعفاء.</p>
        <div className="system-grid">
          <label className="system-label">الحالة التي تفيد بها المنشأة
            <select className="system-input" value={form.tax_registration_claim} disabled={!canManage || busy} onChange={event => setField('tax_registration_claim', event.target.value)}>
              <option value="unknown">غير معروفة / لم تحدد</option>
              <option value="registered_claimed">المنشأة تفيد بأنها مسجلة</option>
              <option value="not_registered_claimed">المنشأة تفيد بأنها غير مسجلة</option>
            </select>
            <small>حالة الإقرار: {decisionLabel('tax_registration_claim')}</small>
          </label>
          <label className="system-label">رقم التسجيل — اختياري ومشفر عند الحفظ
            <input className="system-input" autoComplete="off" value={form.tax_registration_number} disabled={!canManage || busy} placeholder={setup?.tax_registration_number_present ? 'رقم محفوظ؛ اكتب فقط لاستبداله' : 'أدخل الرقم إذا رغبت'} onChange={event => { setTaxNumberTouched(true); setField('tax_registration_number', event.target.value) }} />
            <small>لا يظهر الرقم المحفوظ مرة أخرى في الاستجابة، ولا يستخدمه النظام لحساب ضريبة.</small>
          </label>
          <label className="system-label">تاريخ السريان المبلغ عنه
            <input className="system-input" type="date" value={form.tax_effective_from || ''} disabled={!canManage || busy} onChange={event => setField('tax_effective_from', event.target.value)} />
          </label>
        </div>
        {setup?.tax_verification_status && <p>حالة التحقق: {setup.tax_verification_status === 'not_configured' ? 'لم يتم إدخال معلومات' : STATUS_LABELS.verification_required}</p>}
      </section>

        <section className="system-panel system-stack">
          <h2 className="text-lg font-bold">4. الملخص والجاهزية</h2>
          <dl className="system-grid">
            <div className="system-preview"><dt>أساس التسجيل</dt><dd>{form.accounting_basis}</dd></div>
            <div className="system-preview"><dt>العملة الأساسية</dt><dd>{form.base_currency}</dd></div>
            <div className="system-preview"><dt>السنة المالية</dt><dd>{form.fiscal_year_start || '—'} — {form.fiscal_year_end || '—'}</dd></div>
            <div className="system-preview"><dt>حالة الإعداد</dt><dd>{setup ? (STATUS_LABELS[setup.status] || setup.status) : 'لم تحفظ بعد'}</dd></div>
          </dl>
          {dirty && <p className="system-alert">هناك تغييرات غير محفوظة. احفظها قبل المراجعة أو الاعتماد.</p>}
          <ul className="list-disc space-y-1 pr-6">
            {(setup?.readiness?.blocking_reasons || ['financial_setup_not_approved', 'chart_of_accounts_not_available']).map(reason => (
              <li key={reason}>{READINESS_LABELS[reason] || READINESS_LABELS.financial_setup_not_approved}</li>
            ))}
          </ul>
          {setup?.readiness?.warnings?.length > 0 && (
            <div className="system-alert">
              <p className="font-bold">تنبيهات لا تمنع الترحيل، ويُنصح بحسمها مع المحاسب:</p>
              <ul className="list-disc space-y-1 pr-6">
                {setup.readiness.warnings.map(warning => <li key={warning}>{READINESS_LABELS[warning] || warning}</li>)}
              </ul>
            </div>
          )}
          <p className="system-alert">اعتماد هذا الإصدار يعني اعتماد بيانات التهيئة فقط؛ لا يعني أن المنشأة جاهزة لبدء الترحيل المحاسبي.</p>
          {canManage && <button type="button" className="system-button system-button-primary" disabled={busy || !dirty} onClick={saveDraft}>حفظ المسودة</button>}
          {setup && canReview && setup.status === 'draft' && (
            <button type="button" className="system-button" disabled={busy || dirty} onClick={review}>مراجعة الإصدار الحالي</button>
          )}
          {setup && canApprove && setup.status === 'reviewed' && (
            <label className="system-label">
              <span><input type="checkbox" checked={confirmApproval} disabled={busy || dirty} onChange={event => setConfirmApproval(event.target.checked)} /> أؤكد أنني راجعت ملخص إعدادات هذا الإصدار</span>
              <button type="button" className="system-button system-button-primary" disabled={busy || dirty || !confirmApproval} onClick={approve}>اعتماد إعدادات المنشأة</button>
            </label>
          )}
          {!canManage && !canReview && !canApprove && <p>لديك صلاحية عرض فقط؛ لا يمكنك تعديل هذه الإعدادات.</p>}
        </section>
    </main>
  )
}
