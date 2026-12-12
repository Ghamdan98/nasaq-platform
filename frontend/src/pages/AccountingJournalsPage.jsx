import { useEffect, useMemo, useState } from 'react'
import {
  accountingSetup,
  cancelAccountingJournalDraft,
  downloadAccountingJournalPdf,
  approveAccountingJournal,
  createAccountingJournalDraft,
  deleteAccountingJournalDraft,
  getAccountingJournalDraft,
  listAccountingJournalDrafts,
  postAccountingJournal,
  rejectAccountingJournal,
  requestAccountingJournalReversal,
  returnAccountingJournal,
  submitAccountingJournal,
  updateAccountingJournalDraft,
} from '../services/api'
import { formatDate, todayForInput } from '../utils/dates'
import { hasUserPermission } from '../utils/permissions'
import { saveDownload } from '../utils/employees'
import AccountingReportHeader from '../components/accounting/AccountingReportHeader'

const EMPTY_LINE = () => ({ account_id: '', description: '', debit_amount: '', credit_amount: '' })
const EMPTY_FORM = () => ({
  period_id: '',
  entry_date: todayForInput(),
  description: '',
  reference: '',
  lines: [EMPTY_LINE(), EMPTY_LINE()],
})
const AMOUNT_PATTERN = /^[0-9]{1,10}(?:\.[0-9]{1,2})?$/

function toMinor(value) {
  if (!value) return null
  if (!AMOUNT_PATTERN.test(value)) return undefined
  const [whole, fraction = ''] = value.split('.')
  return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'))
}

function formatMinor(value) {
  const amount = value < 0n ? -value : value
  return `${amount / 100n}.${String(amount % 100n).padStart(2, '0')}`
}

function totalsFor(lines) {
  let debit = 0n
  let credit = 0n
  for (const line of lines) {
    const debitAmount = toMinor(line.debit_amount)
    const creditAmount = toMinor(line.credit_amount)
    if (debitAmount > 0n) debit += debitAmount
    if (creditAmount > 0n) credit += creditAmount
  }
  return { debit, credit, difference: debit > credit ? debit - credit : credit - debit }
}

function differenceLabel(totals) {
  if (totals.difference === '0.00') return 'المدين والدائن متساويان'
  const side = totals.difference_side === 'debit' ? 'المدين أعلى' : 'الدائن أعلى'
  return `فرق ${totals.difference} — ${side}`
}

function summaryFor(lines) {
  const totals = totalsFor(lines)
  const debit = formatMinor(totals.debit)
  const credit = formatMinor(totals.credit)
  const difference = formatMinor(totals.difference)
  return {
    debit,
    credit,
    difference,
    difference_side: totals.debit > totals.credit ? 'debit' : (totals.credit > totals.debit ? 'credit' : null),
  }
}

function statusLabel(status) {
  return ({
    draft: 'مسودة',
    returned: 'معاد للتعديل',
    pending_review: 'مرسل للمراجعة',
    rejected: 'مرفوض',
    approved: 'معتمد',
    posted: 'مرحّل',
    cancelled: 'ملغاة',
  })[status] || status
}

function operationKey() {
  if (!window.crypto?.randomUUID) throw new Error('المتصفح لا يدعم إنشاء مفتاح آمن لمنع تكرار العملية.')
  return window.crypto.randomUUID()
}

export default function AccountingJournalsPage({ user, initialEntryId = null }) {
  const canManage = hasUserPermission(user, 'manage_accounting_journals')
  const canSubmit = hasUserPermission(user, 'submit_accounting_journals')
  const canReview = hasUserPermission(user, 'review_accounting_journals')
  const canPost = hasUserPermission(user, 'post_accounting_journals')
  const canReverse = hasUserPermission(user, 'reverse_accounting_journals')
  const [setup, setSetup] = useState(null)
  const [result, setResult] = useState(null)
  const [page, setPage] = useState(1)
  const [form, setForm] = useState(null)
  const [editingId, setEditingId] = useState(null)
  const [detail, setDetail] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [decision, setDecision] = useState(null)
  const [decisionReason, setDecisionReason] = useState('')
  const [reversalForm, setReversalForm] = useState(null)
  const [postingKeys, setPostingKeys] = useState({})

  const accounts = useMemo(() => {
    const accountsWithChildren = new Set((setup?.accounts || [])
      .filter(account => account.parent_account_id !== null)
      .map(account => Number(account.parent_account_id)))
    return (setup?.accounts || []).filter(account => (
      account.is_active && !account.is_group && !accountsWithChildren.has(Number(account.id))
    ))
  }, [setup])
  const periods = useMemo(
    () => (setup?.fiscal_years || []).flatMap(year => year.periods
      .filter(period => period.is_open)
      .map(period => ({ ...period, fiscal_year_name: year.name }))),
    [setup],
  )

  const refresh = async (requestedPage = page) => {
    const [setupResult, entriesResult] = await Promise.all([
      accountingSetup(),
      listAccountingJournalDrafts(requestedPage),
    ])
    setSetup(setupResult)
    setResult(entriesResult.entries)
  }

  useEffect(() => {
    let active = true
    Promise.all([accountingSetup(), listAccountingJournalDrafts()])
      .then(([setupResult, entriesResult]) => {
        if (!active) return
        setSetup(setupResult)
        setResult(entriesResult.entries)
      })
      .catch(requestError => {
        if (active) setError(requestError.message)
      })
    return () => { active = false }
  }, [])

  const run = async action => {
    setBusy(true)
    setError('')
    setMessage('')
    try {
      await action()
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }

  const openNew = () => {
    const next = EMPTY_FORM()
    if (periods[0]) next.period_id = String(periods[0].id)
    setEditingId(null)
    setDetail(null)
    setDecision(null)
    setDecisionReason('')
    setReversalForm(null)
    setForm(next)
    setError('')
    setMessage('')
  }

  const openDetail = id => run(async () => {
    const response = await getAccountingJournalDraft(id)
    setDetail(response.entry)
    setForm(null)
    setEditingId(null)
    setDecision(null)
    setDecisionReason('')
    setReversalForm(null)
  })

  useEffect(() => {
    if (!initialEntryId) return undefined
    let active = true
    setBusy(true)
    setError('')
    getAccountingJournalDraft(initialEntryId)
      .then(response => {
        if (!active) return
        setDetail(response.entry)
        setForm(null)
        setEditingId(null)
        setDecision(null)
        setDecisionReason('')
        setReversalForm(null)
      })
      .catch(requestError => {
        if (active) setError(requestError.message)
      })
      .finally(() => {
        if (active) setBusy(false)
      })
    return () => { active = false }
  }, [initialEntryId])

  const editDetail = () => {
    if (!detail || !['draft', 'returned'].includes(detail.status) || !detail.period.is_open) return
    setEditingId(detail.id)
    setForm({
      period_id: String(detail.period_id),
      entry_date: detail.entry_date,
      description: detail.description,
      reference: detail.reference || '',
      reversal_locked: Boolean(detail.reversal_of),
      lines: detail.lines.map(line => ({
        account_id: String(line.account_id),
        description: line.description || '',
        debit_amount: line.debit_amount || '',
        credit_amount: line.credit_amount || '',
      })),
    })
    setDetail(null)
    setError('')
    setDecision(null)
    setReversalForm(null)
  }

  const validateForm = () => {
    if (!form || form.lines.length < 2) return 'يجب أن يحتوي القيد على بندين على الأقل.'
    for (const [index, line] of form.lines.entries()) {
      const debit = toMinor(line.debit_amount)
      const credit = toMinor(line.credit_amount)
      if (!line.account_id) return `اختر حسابًا للبند ${index + 1}.`
      if (debit === undefined || credit === undefined) return `تحقق من مبلغ البند ${index + 1}؛ الحد الأقصى منزلتان عشريتان.`
      if ((debit === null) === (credit === null)) return `أدخل مبلغًا في جهة واحدة فقط للبند ${index + 1}.`
      if ((debit ?? credit) <= 0n) return `يجب أن يكون مبلغ البند ${index + 1} أكبر من صفر.`
    }
    return ''
  }

  const save = event => {
    event.preventDefault()
    const validationMessage = validateForm()
    if (validationMessage) {
      setError(validationMessage)
      return
    }
    const body = {
      ...form,
      reference: form.reference.trim() || null,
      lines: form.lines.map(line => ({
        ...line,
        description: line.description.trim() || null,
        debit_amount: line.debit_amount || null,
        credit_amount: line.credit_amount || null,
      })),
    }
    run(async () => {
      if (editingId) {
        await updateAccountingJournalDraft(editingId, body)
        setMessage('تم تحديث المسودة وحفظ سجل التغيير.')
      } else {
        await createAccountingJournalDraft(body)
        setMessage('تم حفظ القيد كمسودة.')
      }
      setForm(null)
      setEditingId(null)
      await refresh()
    })
  }

  const cancelDraft = () => {
    if (!detail || !window.confirm('سيتم إلغاء المسودة مع الاحتفاظ بها وسجل تدقيقها. هل تريد المتابعة؟')) return
    run(async () => {
      const response = await cancelAccountingJournalDraft(detail.id)
      setDetail(response.entry)
      await refresh()
      setMessage('تم إلغاء المسودة مع الاحتفاظ بسجلها.')
    })
  }

  const deleteDraft = () => {
    if (!detail || !window.confirm('سيتم حذف المسودة وبنودها نهائيًا من القيود، مع الاحتفاظ بسجل التدقيق. لا يمكن التراجع عن هذا الإجراء. هل تريد المتابعة؟')) return
    run(async () => {
      await deleteAccountingJournalDraft(detail.id)
      setDetail(null)
      await refresh()
      setMessage('تم حذف المسودة نهائيًا مع الاحتفاظ بسجل التدقيق.')
    })
  }

  const runWorkflowAction = (action, successMessage) => run(async () => {
    const response = await action()
    setDetail(response.entry)
    setDecision(null)
    setDecisionReason('')
    await refresh()
    setMessage(successMessage)
  })

  const submitForReview = () => runWorkflowAction(
    () => submitAccountingJournal(detail.id),
    'تم إرسال القيد للمراجعة.',
  )

  const approveEntry = () => runWorkflowAction(
    () => approveAccountingJournal(detail.id),
    'تم اعتماد القيد. لم يدخل دفتر الأستاذ بعد.',
  )

  const postEntry = () => run(async () => {
    const id = detail.id
    const key = postingKeys[id] || operationKey()
    setPostingKeys(previous => ({ ...previous, [id]: key }))
    const response = await postAccountingJournal(id, key)
    setDetail(response.entry)
    setPostingKeys(previous => {
      const next = { ...previous }
      delete next[id]
      return next
    })
    await refresh()
    setMessage('تم ترحيل القيد وإنشاء رقم القيد وقيود دفتر الأستاذ.')
  })

  const saveDecision = event => {
    event.preventDefault()
    const reason = decisionReason.trim()
    if (reason.length < 10) {
      setError('اكتب سببًا واضحًا لا يقل عن 10 أحرف.')
      return
    }
    runWorkflowAction(
      () => decision === 'return'
        ? returnAccountingJournal(detail.id, { reason })
        : rejectAccountingJournal(detail.id, { reason }),
      decision === 'return' ? 'أُعيد القيد للمُعد مع حفظ السبب.' : 'رُفض القيد مع حفظ السبب.',
    )
  }

  const openReversalForm = () => {
    try {
      setReversalForm({
        period_id: '',
        entry_date: todayForInput(),
        reason: '',
        idempotency_key: operationKey(),
      })
      setError('')
    } catch (requestError) {
      setError(requestError.message)
    }
  }

  const createReversal = event => {
    event.preventDefault()
    if (!reversalForm || !reversalForm.period_id) {
      setError('اختر فترة مفتوحة صراحةً للقيد العكسي.')
      return
    }
    if (reversalForm.reason.trim().length < 10) {
      setError('اكتب سببًا واضحًا للعكس لا يقل عن 10 أحرف.')
      return
    }
    run(async () => {
      const response = await requestAccountingJournalReversal(detail.id, {
        ...reversalForm,
        period_id: Number(reversalForm.period_id),
        reason: reversalForm.reason.trim(),
      })
      setReversalForm(null)
      setDetail(response.entry)
      await refresh()
      setMessage(response.created
        ? 'أُنشئ القيد العكسي كمسودة مرتبطة بالأصل؛ أرسله للمراجعة لاستكمال الترحيل.'
        : 'هذا القيد العكسي موجود مسبقًا؛ لم يُنشأ قيد مكرر.')
    })
  }

  const formTotals = form ? summaryFor(form.lines) : null
  const entries = result?.data || []
  const activeReversalExists = detail?.reversal_attempts?.some(reversal => (
    ['draft', 'returned', 'pending_review', 'approved'].includes(reversal.status)
  )) || false

  return (
    <main dir="rtl" className="system-stack">
      <header className="system-panel system-stack">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold">القيود اليومية</h1>
            <p>إعداد القيود ومراجعتها وترحيلها ضمن الفترات المالية للمنشأة.</p>
          </div>
          {canManage && <button className="system-button system-button-primary" type="button" disabled={busy || !periods.length || !accounts.length} onClick={openNew}>قيد مسودة جديد</button>}
        </div>
        <p className="system-alert">المسودات والقيود المعتمدة لا تدخل دفتر الأستاذ أو الأرصدة؛ يقتصر ذلك على القيود المرحلة فقط.</p>
        {canManage && setup && accounts.length === 0 && <p className="system-alert" role="status">أضف حسابًا تفصيليًا فعالًا قبل إنشاء قيد.</p>}
        {canManage && setup && periods.length === 0 && <p className="system-alert" role="status">لا توجد فترة مفتوحة. افتح فترة من صفحة دليل الحسابات والفترات أولًا.</p>}
      </header>

      {error && <p className="system-alert system-error" role="alert">{error}</p>}
      {message && <p className="system-alert" role="status">{message}</p>}
      {!result && !error && <p className="system-panel" role="status">جارٍ تحميل القيود…</p>}
      {result && (
        <section className="system-panel system-stack">
          <h2 className="text-lg font-bold">القيود المحفوظة</h2>
          {entries.length === 0 ? <p>لا توجد قيود محفوظة لهذه المنشأة.</p> : (
            <div className="overflow-x-auto">
              <table className="w-full whitespace-nowrap text-right text-sm">
                <thead><tr>{['رقم القيد / المعرّف', 'التاريخ', 'الفترة', 'الوصف', 'الحالة', 'المدين', 'الدائن', 'الفرق', ''].map(label => <th className="p-3" key={label}>{label}</th>)}</tr></thead>
                <tbody>
                  {entries.map(entry => (
                    <tr className="border-t" key={entry.id}>
                      <td className="p-3 font-mono text-xs">{entry.entry_number ?? entry.id}</td>
                      <td className="p-3" dir="ltr">{entry.entry_date}</td>
                      <td className="p-3">{entry.period_name}</td>
                      <td className="p-3">{entry.description}</td>
                      <td className="p-3">{statusLabel(entry.status)}</td>
                      <td className="p-3" dir="ltr">{entry.totals.debit}</td>
                      <td className="p-3" dir="ltr">{entry.totals.credit}</td>
                      <td className="p-3"><span dir="ltr">{entry.totals.difference}</span><small className="mr-1">{entry.totals.difference_side === 'debit' ? 'المدين أعلى' : (entry.totals.difference_side === 'credit' ? 'الدائن أعلى' : 'متوازن')}</small></td>
                      <td className="p-3"><button className="system-button" type="button" disabled={busy} onClick={() => openDetail(entry.id)}>التفاصيل</button></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <div className="system-actions justify-center">
            <button className="system-button" type="button" disabled={busy || result.current_page <= 1} onClick={() => run(async () => { const next = page - 1; setPage(next); await refresh(next) })}>السابق</button>
            <span>{result.current_page} / {result.last_page}</span>
            <button className="system-button" type="button" disabled={busy || result.current_page >= result.last_page} onClick={() => run(async () => { const next = page + 1; setPage(next); await refresh(next) })}>التالي</button>
          </div>
        </section>
      )}

      {form && (
        <section className="system-panel system-stack">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-bold">{editingId ? 'تعديل مسودة قيد' : 'إنشاء مسودة قيد'}</h2>
            <button className="system-button" type="button" disabled={busy} onClick={() => { setForm(null); setEditingId(null) }}>إغلاق النموذج</button>
          </div>
          <form className="system-stack" onSubmit={save}>
            <div className="system-grid">
              <label className="system-label">الفترة المالية
                <select className="system-input" required value={form.period_id} disabled={busy} onChange={event => setForm(previous => ({ ...previous, period_id: event.target.value }))}>
                  <option value="">اختر فترة مفتوحة</option>
                  {periods.map(period => <option value={period.id} key={period.id}>{period.fiscal_year_name} — {period.name} ({period.starts_on} إلى {period.ends_on})</option>)}
                </select>
              </label>
              <label className="system-label">تاريخ القيد
                <input className="system-input" type="date" required value={form.entry_date} disabled={busy} onChange={event => setForm(previous => ({ ...previous, entry_date: event.target.value }))} />
              </label>
              <label className="system-label">الوصف
                <input className="system-input" required maxLength={2000} value={form.description} disabled={busy || form.reversal_locked} onChange={event => setForm(previous => ({ ...previous, description: event.target.value }))} />
              </label>
              <label className="system-label">المرجع (اختياري)
                <input className="system-input" maxLength={120} value={form.reference} disabled={busy || form.reversal_locked} onChange={event => setForm(previous => ({ ...previous, reference: event.target.value }))} />
              </label>
            </div>

            <h3 className="font-bold">بنود القيد</h3>
            {form.reversal_locked && <p className="system-alert">بنود العكس مولّدة من القيد المرحّل وثابتة؛ يمكن تعديل بيانات الفترة والتاريخ فقط.</p>}
            {form.lines.map((line, index) => (
              <div className="system-preview system-stack" key={index}>
                <div className="flex items-center justify-between gap-3">
                  <strong>البند {index + 1}</strong>
                  {!form.reversal_locked && form.lines.length > 2 && <button className="system-button" type="button" disabled={busy} onClick={() => setForm(previous => ({ ...previous, lines: previous.lines.filter((_, lineIndex) => lineIndex !== index) }))}>حذف البند</button>}
                </div>
                <div className="system-grid">
                  <label className="system-label">الحساب
                    <select className="system-input" required value={line.account_id} disabled={busy || form.reversal_locked} onChange={event => setForm(previous => ({ ...previous, lines: previous.lines.map((item, lineIndex) => lineIndex === index ? { ...item, account_id: event.target.value } : item) }))}>
                      <option value="">اختر حسابًا تفصيليًا فعالًا</option>
                      {accounts.map(account => <option value={account.id} key={account.id}>{account.code} — {account.name_ar}</option>)}
                    </select>
                  </label>
                  <label className="system-label">بيان البند (اختياري)
                    <input className="system-input" maxLength={500} value={line.description} disabled={busy || form.reversal_locked} onChange={event => setForm(previous => ({ ...previous, lines: previous.lines.map((item, lineIndex) => lineIndex === index ? { ...item, description: event.target.value } : item) }))} />
                  </label>
                  <label className="system-label">مدين
                    <input className="system-input" type="text" inputMode="decimal" maxLength={13} pattern="[0-9]{1,10}([.][0-9]{1,2})?" placeholder="0.00" value={line.debit_amount} disabled={busy || form.reversal_locked || Boolean(line.credit_amount)} onChange={event => setForm(previous => ({ ...previous, lines: previous.lines.map((item, lineIndex) => lineIndex === index ? { ...item, debit_amount: event.target.value } : item) }))} />
                  </label>
                  <label className="system-label">دائن
                    <input className="system-input" type="text" inputMode="decimal" maxLength={13} pattern="[0-9]{1,10}([.][0-9]{1,2})?" placeholder="0.00" value={line.credit_amount} disabled={busy || form.reversal_locked || Boolean(line.debit_amount)} onChange={event => setForm(previous => ({ ...previous, lines: previous.lines.map((item, lineIndex) => lineIndex === index ? { ...item, credit_amount: event.target.value } : item) }))} />
                  </label>
                </div>
              </div>
            ))}
            {!form.reversal_locked && <button className="system-button" type="button" disabled={busy || form.lines.length >= 500} onClick={() => setForm(previous => ({ ...previous, lines: [...previous.lines, EMPTY_LINE()] }))}>إضافة بند</button>}
            <div className="system-preview grid gap-2 text-sm sm:grid-cols-3">
              <p>إجمالي المدين: <b dir="ltr">{formTotals.debit}</b></p>
              <p>إجمالي الدائن: <b dir="ltr">{formTotals.credit}</b></p>
              <p role="status" aria-live="polite">الفرق: <b dir="ltr">{formTotals.difference}</b> {formTotals.difference === '0.00' ? 'متوازن' : (formTotals.difference_side === 'debit' ? 'المدين أعلى' : 'الدائن أعلى')}</p>
            </div>
            {!form.reversal_locked && <p className="text-sm text-amber-700">يمكن حفظ المسودة قبل التوازن؛ لن تُرحّل ولن تظهر ضمن أي رصيد رسمي.</p>}
            <div className="system-actions">
              <button className="system-button system-button-primary" type="submit" disabled={busy || periods.length === 0 || accounts.length === 0}>{editingId ? 'حفظ تعديلات المسودة' : 'حفظ كمسودة'}</button>
              <button className="system-button" type="button" disabled={busy} onClick={() => { setForm(null); setEditingId(null) }}>إلغاء</button>
            </div>
          </form>
        </section>
      )}

      {detail && (
        <div className="journal-print-modal fixed inset-0 z-40 overflow-y-auto bg-slate-950/50 p-4">
          <div className="journal-print-document" dir="rtl">
            <header className="journal-print-header">
              <div>
                {detail.header?.company?.trade_name || detail.header?.company?.legal_name ? (
                  <div className="journal-print-company">{detail.header.company.trade_name || detail.header.company.legal_name}</div>
                ) : null}
                {detail.header?.company?.commercial_registration_number && <div className="journal-print-muted">السجل التجاري: {detail.header.company.commercial_registration_number}</div>}
                {detail.header?.company?.phone && <div className="journal-print-muted">الهاتف: {detail.header.company.phone}</div>}
                {detail.header?.company?.contact_email && <div className="journal-print-muted" dir="ltr">{detail.header.company.contact_email}</div>}
                {detail.header?.company?.address && <div className="journal-print-muted">{detail.header.company.address}</div>}
              </div>
              {detail.header?.logo_url && <img src={detail.header.logo_url} alt="شعار المنشأة" className="journal-print-logo" />}
            </header>
            <h1 className="journal-print-title">القيد اليومي</h1>
            <table className="journal-print-info">
              <tbody>
                <tr>
                  <th>رقم القيد</th><td>{detail.entry_number || '—'}</td>
                  <th>الحالة</th><td>{statusLabel(detail.status)}</td>
                </tr>
                <tr>
                  <th>التاريخ</th><td dir="ltr">{formatDate(detail.entry_date)}</td>
                  <th>الفترة المالية</th><td>{detail.period.name} ({detail.period.starts_on || '—'} — {detail.period.ends_on || '—'})</td>
                </tr>
                <tr><th>الوصف</th><td colSpan="3">{detail.description}</td></tr>
                <tr><th>المرجع</th><td colSpan="3">{detail.reference || '—'}</td></tr>
              </tbody>
            </table>
            <table className="journal-print-lines">
              <thead><tr><th>#</th><th>الحساب</th><th>البيان</th><th>مدين</th><th>دائن</th></tr></thead>
              <tbody>
                {detail.lines.map(line => (
                  <tr key={line.id}>
                    <td>{line.line_number}</td>
                    <td>{line.account_code} — {line.account_name}</td>
                    <td>{line.description || '—'}</td>
                    <td dir="ltr">{line.debit_amount || '—'}</td>
                    <td dir="ltr">{line.credit_amount || '—'}</td>
                  </tr>
                ))}
              </tbody>
              <tfoot>
                <tr><td colSpan="3">الإجماليات وحالة التوازن</td><td dir="ltr">{detail.totals.debit}</td><td dir="ltr">{detail.totals.credit}</td></tr>
                <tr><td colSpan="3">الفرق</td><td colSpan="2" dir="ltr">{detail.totals.difference}</td></tr>
              </tfoot>
            </table>
            <p className={`journal-print-status ${detail.totals.difference === '0.00' ? 'balanced' : 'unbalanced'}`}>
              {detail.totals.difference === '0.00' ? 'متوازن — المدين يساوي الدائن' : `غير متوازن — الفرق ${detail.totals.difference}`}
            </p>
            {detail.header?.footer && <footer className="journal-print-footer">{detail.header.footer}</footer>}
          </div>
          <section role="dialog" aria-modal="true" aria-label="تفاصيل القيد" className="journal-screen-details system-stack mx-auto max-w-5xl rounded-3xl bg-white p-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h2 className="text-xl font-bold">تفاصيل القيد — {statusLabel(detail.status)}</h2>
              <button className="system-button no-print" type="button" onClick={() => setDetail(null)}>إغلاق</button>
            </div>
            <AccountingReportHeader
              header={detail.header}
              title="القيد اليومي"
              period={{
                'رقم القيد': detail.entry_number || '—',
                'التاريخ': detail.entry_date,
                'الفترة المالية': detail.period.name,
                'الحالة': statusLabel(detail.status),
              }}
            />
            <div className="accounting-report-actions no-print flex flex-wrap gap-2">
              <button className="system-button" type="button" onClick={() => window.print()}>طباعة القيد</button>
              <button
                className="system-button"
                type="button"
                disabled={busy}
                onClick={async () => {
                  setBusy(true); setError(''); setMessage('')
                  try {
                    saveDownload(await downloadAccountingJournalPdf(detail.id))
                    setMessage('تم تنزيل القيد بصيغة PDF بنجاح.')
                  } catch (requestError) { setError(requestError.message) } finally { setBusy(false) }
                }}
              >
                تنزيل PDF
              </button>
            </div>
            <p className="break-all font-mono text-xs">{detail.entry_number ? `رقم القيد: ${detail.entry_number}` : 'المعرّف الداخلي'}: {detail.id}</p>
            <p>{detail.period.name} · {detail.period.is_open ? 'الفترة مفتوحة' : 'الفترة مقفلة'}</p>
            <p>التاريخ: <span dir="ltr">{detail.entry_date}</span> · المرجع: {detail.reference || '—'}</p>
            <p>الوصف: {detail.description}</p>
            {detail.created_by_name && <p>أعدّه: {detail.created_by_name}</p>}
            {detail.posted_at && <p>رُحّل بواسطة {detail.posted_by_name || 'مستخدم'} في <span dir="ltr">{detail.posted_at}</span></p>}
            {detail.reversal_reason && <p className="system-alert">سبب العكس: {detail.reversal_reason}</p>}
            {detail.reversal_of && <p className="system-alert">هذا القيد عكس للقيد رقم {detail.reversal_of.entry_number ?? '—'} ({detail.reversal_of.description}).</p>}
            {detail.posted_reversal && <p className="system-alert">يوجد قيد عكسي مرحّل رقم {detail.posted_reversal.entry_number}.</p>}
            <div className="overflow-x-auto">
              <table className="w-full whitespace-nowrap text-right text-sm">
                <thead><tr>{['#', 'الحساب', 'البيان', 'مدين', 'دائن'].map(label => <th className="p-3" key={label}>{label}</th>)}</tr></thead>
                <tbody>{detail.lines.map(line => <tr className="border-t" key={line.id}>
                  <td className="p-3">{line.line_number}</td>
                  <td className="p-3">{line.account_code} — {line.account_name}</td>
                  <td className="p-3">{line.description || '—'}</td>
                  <td className="p-3" dir="ltr">{line.debit_amount || '—'}</td>
                  <td className="p-3" dir="ltr">{line.credit_amount || '—'}</td>
                </tr>)}</tbody>
              </table>
            </div>
            <div className="system-preview grid gap-2 text-sm sm:grid-cols-3">
              <p>المدين: <b dir="ltr">{detail.totals.debit}</b></p>
              <p>الدائن: <b dir="ltr">{detail.totals.credit}</b></p>
              <p className={detail.totals.difference === '0.00' ? '' : 'text-amber-700'}>الفرق: <b dir="ltr">{detail.totals.difference}</b> {differenceLabel(detail.totals)}</p>
            </div>
            {detail.status === 'cancelled' && <p className="system-alert">هذه المسودة ملغاة ومحفوظة لسجل التدقيق.</p>}
            {detail.status === 'rejected' && <p className="system-alert">هذا القيد مرفوض نهائيًا ولا يمكن تعديله أو إعادة إرساله.</p>}
            {detail.status === 'approved' && <p className="system-alert">اعتمد القيد لكنه لا يدخل دفتر الأستاذ أو الأرصدة قبل ترحيله.</p>}
            {detail.status === 'posted' && <p className="system-alert">القيد مرحّل وثابت؛ التصحيح يكون بقيد عكسي جديد.</p>}
            {detail.reversal_attempts?.length > 0 && (
              <section className="system-stack">
                <h3 className="font-bold">طلبات القيود العكسية</h3>
                {detail.reversal_attempts.map(reversal => (
                  <p className="flex flex-wrap items-center gap-2" key={reversal.id}>
                    <span>قيد {reversal.entry_number ?? reversal.id} — {statusLabel(reversal.status)}{reversal.reason ? `: ${reversal.reason}` : ''}</span>
                    <button className="system-button" type="button" disabled={busy} onClick={() => openDetail(reversal.id)}>عرض</button>
                  </p>
                ))}
              </section>
            )}
            {detail.status_history?.length > 0 && (
              <section className="system-stack">
                <h3 className="font-bold">سجل انتقالات الحالة</h3>
                <ol className="system-stack">
                  {detail.status_history.map((item, index) => (
                    <li className="border-t pt-2" key={`${item.created_at}-${index}`}>
                      <strong>{item.from_status ? `${statusLabel(item.from_status)} ← ` : ''}{statusLabel(item.to_status)}</strong>
                      {item.changed_by && <span> · بواسطة {item.changed_by}</span>}
                      {item.created_at && <time className="mr-2" dir="ltr">{item.created_at}</time>}
                      {item.reason && <p>السبب: {item.reason}</p>}
                    </li>
                  ))}
                </ol>
              </section>
            )}
            {decision && (
              <form className="system-preview system-stack" onSubmit={saveDecision}>
                <label className="system-label">{decision === 'return' ? 'سبب إعادة القيد للمُعد' : 'سبب رفض القيد'}
                  <textarea className="system-input" required minLength={10} maxLength={2000} value={decisionReason} disabled={busy} onChange={event => setDecisionReason(event.target.value)} />
                </label>
                <div className="system-actions">
                  <button className="system-button system-button-primary" type="submit" disabled={busy}>{decision === 'return' ? 'تأكيد الإعادة' : 'تأكيد الرفض'}</button>
                  <button className="system-button" type="button" disabled={busy} onClick={() => setDecision(null)}>إلغاء</button>
                </div>
              </form>
            )}
            {reversalForm && (
              <form className="system-preview system-stack" onSubmit={createReversal}>
                <h3 className="font-bold">طلب قيد عكسي</h3>
                <p>سيُنشأ قيد كامل بعكس بنود الأصل، ثم يمر بالمراجعة والاعتماد والترحيل. لن تتغير بيانات القيد المرحّل.</p>
                <label className="system-label">فترة القيد العكسي
                  <select className="system-input" required value={reversalForm.period_id} disabled={busy} onChange={event => setReversalForm(previous => ({ ...previous, period_id: event.target.value }))}>
                    <option value="">اختر الفترة المفتوحة صراحةً</option>
                    {periods.map(period => <option value={period.id} key={period.id}>{period.fiscal_year_name} — {period.name} ({period.starts_on} إلى {period.ends_on})</option>)}
                  </select>
                </label>
                <label className="system-label">تاريخ القيد العكسي
                  <input className="system-input" type="date" required value={reversalForm.entry_date} disabled={busy} onChange={event => setReversalForm(previous => ({ ...previous, entry_date: event.target.value }))} />
                </label>
                <label className="system-label">سبب العكس
                  <textarea className="system-input" required minLength={10} maxLength={2000} value={reversalForm.reason} disabled={busy} onChange={event => setReversalForm(previous => ({ ...previous, reason: event.target.value }))} />
                </label>
                <div className="system-actions">
                  <button className="system-button system-button-primary" type="submit" disabled={busy || periods.length === 0}>إنشاء مسودة القيد العكسي</button>
                  <button className="system-button" type="button" disabled={busy} onClick={() => setReversalForm(null)}>إلغاء</button>
                </div>
              </form>
            )}
            <div className="system-actions">
              {canManage && ['draft', 'returned'].includes(detail.status) && detail.period.is_open && <button className="system-button system-button-primary" type="button" disabled={busy} onClick={editDetail}>تعديل القيد المعاد</button>}
              {canManage && ['draft', 'returned'].includes(detail.status) && <button className="system-button" type="button" disabled={busy} onClick={cancelDraft}>إلغاء القيد</button>}
              {canManage && detail.status === 'draft' && <button className="system-button" type="button" disabled={busy} onClick={deleteDraft}>حذف المسودة نهائيًا</button>}
              {canSubmit && ['draft', 'returned'].includes(detail.status) && <button className="system-button system-button-primary" type="button" disabled={busy} onClick={submitForReview}>إرسال للمراجعة</button>}
              {canReview && detail.status === 'pending_review' && <>
                <button className="system-button system-button-primary" type="button" disabled={busy} onClick={approveEntry}>اعتماد القيد</button>
                <button className="system-button" type="button" disabled={busy} onClick={() => { setDecision('return'); setDecisionReason('') }}>إعادة للمُعد</button>
                <button className="system-button" type="button" disabled={busy} onClick={() => { setDecision('reject'); setDecisionReason('') }}>رفض</button>
              </>}
              {canPost && detail.status === 'approved' && <button className="system-button system-button-primary" type="button" disabled={busy} onClick={postEntry}>ترحيل إلى دفتر الأستاذ</button>}
              {canReverse && canSubmit && detail.status === 'posted' && !detail.reversal_of && !detail.posted_reversal && !activeReversalExists && <button className="system-button" type="button" disabled={busy} onClick={openReversalForm}>إنشاء قيد عكسي</button>}
            </div>
          </section>
        </div>
      )}
    </main>
  )
}
