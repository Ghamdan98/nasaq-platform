import { useEffect, useMemo, useState } from 'react'
import { accountingSetup, createAccountingOpeningBalance, getAccountingOpeningBalances } from '../services/api'
import { hasUserPermission } from '../utils/permissions'

const EMPTY_LINE = () => ({ account_id: '', debit_amount: '', credit_amount: '' })

function minor(value) {
  if (!value) return 0n
  if (!/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/.test(value)) return 0n
  const [whole, fraction = ''] = value.split('.')
  return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'))
}

function amount(value) {
  return `${value / 100n}.${String(value % 100n).padStart(2, '0')}`
}

export default function AccountingOpeningBalancesPage({ user, onNavigate }) {
  const canManage = hasUserPermission(user, 'manage_accounting_journals')
  const canView = canManage || hasUserPermission(user, 'view_accounting_journals')
  const [setup, setSetup] = useState(null)
  const [batches, setBatches] = useState([])
  const [yearId, setYearId] = useState('')
  const [lines, setLines] = useState([EMPTY_LINE(), EMPTY_LINE()])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  const accounts = useMemo(() => {
    const parents = new Set((setup?.accounts || []).filter(account => account.parent_account_id != null).map(account => String(account.parent_account_id)))
    return (setup?.accounts || []).filter(account => account.is_active && !account.is_group && !parents.has(String(account.id)))
  }, [setup])
  const years = setup?.fiscal_years || []
  const totalDebit = lines.reduce((total, line) => total + minor(line.debit_amount), 0n)
  const totalCredit = lines.reduce((total, line) => total + minor(line.credit_amount), 0n)

  const refresh = async () => {
    const [setupResult, batchResult] = await Promise.all([accountingSetup(), getAccountingOpeningBalances()])
    setSetup(setupResult)
    setBatches(batchResult.batches || [])
  }

  useEffect(() => {
    let active = true
    Promise.all([accountingSetup(), getAccountingOpeningBalances()])
      .then(([setupResult, batchResult]) => {
        if (!active) return
        setSetup(setupResult)
        setBatches(batchResult.batches || [])
      })
      .catch(requestError => { if (active) setError(requestError.message) })
    return () => { active = false }
  }, [])

  const updateLine = (index, key, value) => setLines(previous => previous.map((line, lineIndex) => lineIndex === index
    ? { ...line, [key]: value, ...(key === 'debit_amount' ? { credit_amount: '' } : {}), ...(key === 'credit_amount' ? { debit_amount: '' } : {}) }
    : line))

  const save = async event => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setMessage('')
    try {
      const response = await createAccountingOpeningBalance({
        fiscal_year_id: Number(yearId),
        lines: lines.map(line => ({ account_id: Number(line.account_id), debit_amount: line.debit_amount || null, credit_amount: line.credit_amount || null })),
      })
      setMessage('حُفظت دفعة الأرصدة كمسودة قيد. لم تدخل الأستاذ؛ أرسل القيد للمراجعة لاستكمال الاعتماد والترحيل.')
      await refresh()
      onNavigate?.(`/accounting/journals?entry_id=${encodeURIComponent(response.batch.journal_entry_id)}`)
    } catch (requestError) {
      setError(requestError.message)
    } finally {
      setBusy(false)
    }
  }

  if (!canView) return <p className="system-panel" role="alert">ليس لديك صلاحية عرض الأرصدة الافتتاحية.</p>

  return (
    <main dir="rtl" className="system-stack">
      <header className="system-panel system-stack">
        <div>
          <h1 className="text-2xl font-bold">الأرصدة الافتتاحية</h1>
          <p>تُنشأ كمسودة قيد افتتاحي بالريال السعودي، ولا تؤثر في الأستاذ قبل الترحيل.</p>
        </div>
        <p className="system-alert">الإصدار الأول يدعم أرصدة الحسابات العامة فقط. يجب أن يتساوى المدين والدائن؛ لا ينشئ النظام حساب فرق تلقائيًا.</p>
      </header>

      {error && <p className="system-alert system-error" role="alert">{error}</p>}
      {message && <p className="system-alert" role="status">{message}</p>}

      {canManage && (
        <section className="system-panel system-stack">
          <h2 className="text-lg font-bold">إنشاء دفعة افتتاحية</h2>
          <form className="system-stack" onSubmit={save}>
            <label className="system-label">السنة المالية
              <select className="system-input" required value={yearId} disabled={busy} onChange={event => setYearId(event.target.value)}>
                <option value="">اختر سنة مالية</option>
                {years.map(year => <option key={year.id} value={year.id}>{year.name} — {year.starts_on}</option>)}
              </select>
            </label>
            {lines.map((line, index) => (
              <div className="system-preview system-grid" key={index}>
                <label className="system-label">الحساب التفصيلي
                  <select className="system-input" required value={line.account_id} disabled={busy} onChange={event => updateLine(index, 'account_id', event.target.value)}>
                    <option value="">اختر حسابًا</option>
                    {accounts.map(account => <option key={account.id} value={account.id}>{account.code} — {account.name_ar}</option>)}
                  </select>
                </label>
                <label className="system-label">مدين
                  <input className="system-input" inputMode="decimal" value={line.debit_amount} disabled={busy || Boolean(line.credit_amount)} onChange={event => updateLine(index, 'debit_amount', event.target.value)} />
                </label>
                <label className="system-label">دائن
                  <input className="system-input" inputMode="decimal" value={line.credit_amount} disabled={busy || Boolean(line.debit_amount)} onChange={event => updateLine(index, 'credit_amount', event.target.value)} />
                </label>
                {lines.length > 2 && <button className="system-button" type="button" disabled={busy} onClick={() => setLines(previous => previous.filter((_, lineIndex) => lineIndex !== index))}>حذف السطر</button>}
              </div>
            ))}
            <button className="system-button" type="button" disabled={busy || lines.length >= 500} onClick={() => setLines(previous => [...previous, EMPTY_LINE()])}>إضافة حساب</button>
            <div className="system-preview flex flex-wrap gap-6">
              <p>إجمالي المدين: <b dir="ltr">{amount(totalDebit)}</b></p>
              <p>إجمالي الدائن: <b dir="ltr">{amount(totalCredit)}</b></p>
              <p role="status">الفرق: <b dir="ltr">{amount(totalDebit > totalCredit ? totalDebit - totalCredit : totalCredit - totalDebit)}</b></p>
            </div>
            <button className="system-button system-button-primary" type="submit" disabled={busy || !yearId || totalDebit === 0n || totalDebit !== totalCredit}>
              {busy ? 'جارٍ حفظ المسودة…' : 'حفظ كمسودة قيد افتتاحي'}
            </button>
          </form>
        </section>
      )}

      <section className="system-panel system-stack">
        <h2 className="text-lg font-bold">دفعات السنوات المالية</h2>
        {batches.length === 0 ? <p>لا توجد دفعات أرصدة افتتاحية.</p> : batches.map(batch => (
          <article className="system-preview flex flex-wrap items-center justify-between gap-3" key={batch.id}>
            <div>
              <strong>{batch.fiscal_year} — {batch.opening_date}</strong>
              <p className="text-sm">{batch.currency_code} · {batch.entry_number ? `قيد ${batch.entry_number}` : 'مسودة غير مرحلة'} · {batch.journal_status}</p>
            </div>
            <button className="system-button" type="button" onClick={() => onNavigate?.(`/accounting/journals?entry_id=${encodeURIComponent(batch.journal_entry_id)}`)}>فتح القيد</button>
          </article>
        ))}
      </section>
    </main>
  )
}
